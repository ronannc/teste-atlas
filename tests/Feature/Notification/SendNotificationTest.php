<?php

use App\Jobs\SendNotificationJob;
use App\Models\Event;
use App\Models\Notification;
use App\Models\Reservation;
use App\Models\Seat;
use App\Models\Sector;
use App\Models\User;
use App\Services\Notification\CircuitPermit;
use App\Services\Notification\NotificationCircuitBreaker;
use App\Services\Notification\SendNotificationService;
use App\Services\Reservation\ConfirmReservationService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

const PROVIDER_URL = 'http://provider:8080/api/notifications';

beforeEach(function () {
    $this->travelTo(now()->startOfSecond());
    config([
        'notifications.provider_url' => 'http://provider:8080',
        'notifications.max_attempts' => 6,
        'notifications.backoff_seconds' => [10, 30, 120, 600, 1800],
        'notifications.breaker.threshold' => 5,
        'notifications.breaker.cooldown_seconds' => 60,
        'notifications.breaker.max_open_seconds' => 300,
    ]);
    $this->seed(RolePermissionSeeder::class);
    $this->organizer = User::factory()->organizer()->create();
    $this->customer = User::factory()->customer()->withCpf()->create(['name' => 'Maria da Silva', 'email' => 'maria@mail.test']);
    $this->event = Event::factory()->ownedBy($this->organizer)->salesOpen()->create(['name' => 'Show do Atlas', 'venue' => 'Teatro Central']);
    Sector::factory()->for($this->event)->withSeats()->create(['name' => 'Pista', 'rows_count' => 1, 'seats_per_row' => 6]);
    $this->seats = Seat::query()->where('event_id', $this->event->id)->orderBy('number')->get();
});

/** Compra confirmada de verdade (ingressos e outbox), pelo mesmo serviço da API. */
function purchaseWithNotification(object $test, array $seatIndexes = [0, 1], ?User $buyer = null): Notification
{
    $buyer ??= $test->customer;
    $ids = collect($seatIndexes)->map(fn ($i) => $test->seats[$i]->id)->all();
    $id = actingWithToken($buyer)->postJson("/api/v1/events/{$test->event->id}/reservations", ['seat_ids' => $ids])
        ->assertCreated()->json('data.id');

    app(ConfirmReservationService::class)->execute(Reservation::query()->findOrFail($id));

    // Esquece o despacho inicial da confirmação: cada teste confere só o que o envio agenda.
    Queue::fake();

    return Notification::query()->where('reservation_id', $id)->firstOrFail();
}

function sendNotification(Notification $notification): Notification
{
    app(SendNotificationService::class)->execute($notification->id);

    return $notification->fresh();
}

function fakeProvider(mixed $response): void
{
    Http::fake([PROVIDER_URL => is_array($response) ? Http::response($response) : $response]);
}

it('sends the e-mail to the provider by service name and marks it sent only on a 2xx', function () {
    $notification = purchaseWithNotification($this);
    fakeProvider(['message' => 'Notificação enviada.', 'copies' => 1]);

    $sent = sendNotification($notification);

    expect($sent->status)->toBe('sent')
        ->and($sent->attempts)->toBe(1)
        ->and($sent->sent_at)->not->toBeNull()
        ->and($sent->next_attempt_at)->toBeNull()
        ->and($sent->locked_until)->toBeNull();

    Http::assertSent(fn (Request $request) => $request->url() === PROVIDER_URL
        && $request->method() === 'POST'
        && $request->header('Idempotency-Key') === [$notification->uuid]);
    Http::assertSentCount(1);
});

it('sends every ticket of the purchase in one e-mail and never the CPF or the buyer name', function () {
    $notification = purchaseWithNotification($this, [0, 1, 2]);
    fakeProvider(['message' => 'ok', 'copies' => 1]);

    sendNotification($notification);

    Http::assertSent(function (Request $request) {
        $body = $request->data();
        $codes = collect($body['data']['tickets'])->pluck('code');

        return $body['to'] === 'maria@mail.test'
            && $body['type'] === 'ticket_issued'
            && $body['data']['event_name'] === 'Show do Atlas'
            && $body['data']['venue'] === 'Teatro Central'
            && $codes->count() === 3 && $codes->unique()->count() === 3
            && collect($body['data']['tickets'])->pluck('label')->all() === ['A-1', 'A-2', 'A-3']
            && collect($body['data']['tickets'])->every(fn ($t) => $t['sector_name'] === 'Pista')
            && ! str_contains($request->body(), '52998224725')
            && ! str_contains($request->body(), 'Maria da Silva')
            && ! array_key_exists('cpf', $body['data']);
    });
});

it('schedules a retry with the backoff and keeps the notification pending on retryable errors', function (callable $provider, string $error) {
    $notification = purchaseWithNotification($this);
    Http::fake([PROVIDER_URL => $provider]);

    $result = sendNotification($notification);

    expect($result->status)->toBe('pending')
        ->and($result->attempts)->toBe(1)
        ->and($result->last_error)->toBe($error)
        ->and($result->next_attempt_at->equalTo(now()->addSeconds(10)))->toBeTrue()
        ->and($result->locked_until)->toBeNull();

    Queue::assertPushed(SendNotificationJob::class, fn ($job) => $job->notificationId === $notification->id && $job->delay === 10);
})->with([
    '500' => [fn () => Http::response([], 500), 'HTTP 500'],
    '503 sem Retry-After' => [fn () => Http::response([], 503), 'HTTP 503'],
    '429' => [fn () => Http::response([], 429), 'HTTP 429'],
    'tempo limite' => [fn () => throw new ConnectionException('cURL error 28: Operation timed out after 3001 milliseconds'), 'tempo limite'],
    'conexão recusada' => [fn () => throw new ConnectionException('cURL error 7: Failed to connect to provider'), 'falha de conexão'],
]);

it('waits longer after each failure, following the backoff list', function () {
    $notification = purchaseWithNotification($this);
    Http::fake([PROVIDER_URL => Http::response([], 500)]);
    $waits = [];

    foreach (range(1, 5) as $_) {
        $notification->forceFill(['next_attempt_at' => now()])->save();
        $notification = sendNotification($notification);
        $waits[] = (int) now()->diffInSeconds($notification->next_attempt_at);
        app(NotificationCircuitBreaker::class)->recordSuccess(new CircuitPermit(false));
    }

    expect($waits)->toBe([10, 30, 120, 600, 1800]);
});

it('marks the notification failed after the last attempt, with the error, and keeps the purchase valid', function () {
    $notification = purchaseWithNotification($this);
    $notification->forceFill(['attempts' => 5])->save();
    fakeProvider(Http::response([], 500));

    $failed = sendNotification($notification);

    expect($failed->status)->toBe('failed')
        ->and($failed->attempts)->toBe(6)
        ->and($failed->last_error)->toBe('HTTP 500')
        ->and($failed->failed_at)->not->toBeNull()
        ->and($failed->next_attempt_at)->toBeNull()
        ->and($failed->reservation->confirmed_at)->not->toBeNull()
        ->and($failed->reservation->tickets()->count())->toBe(2);

    Queue::assertNotPushed(SendNotificationJob::class);

    // A compra e os ingressos continuam acessíveis ao comprador.
    actingWithToken($this->customer)->getJson('/api/v1/tickets')->assertOk()->assertJsonPath('meta.total', 2);
});

it('fails at once, without retrying, when the provider refuses the payload (4xx)', function () {
    $notification = purchaseWithNotification($this);
    fakeProvider(Http::response(['message' => 'invalid'], 422));

    $failed = sendNotification($notification);

    expect($failed->status)->toBe('failed')
        ->and($failed->attempts)->toBe(1)
        ->and($failed->last_error)->toBe('recusada pelo provedor (HTTP 422)');

    Queue::assertNotPushed(SendNotificationJob::class);
    expect(app(NotificationCircuitBreaker::class)->status()['consecutive_failures'])->toBe(0);
});

it('opens the circuit on a 503 with Retry-After, does not spend an attempt and waits for the circuit', function () {
    $notification = purchaseWithNotification($this);
    fakeProvider(Http::response([], 503, ['Retry-After' => '30']));

    $waiting = sendNotification($notification);

    expect($waiting->status)->toBe('pending')
        ->and($waiting->attempts)->toBe(0)
        ->and($waiting->last_error)->toBe('circuito aberto: provedor fora do ar')
        ->and($waiting->last_error_at->equalTo(now()))->toBeTrue()
        ->and($waiting->next_attempt_at->equalTo(now()->addSeconds(30)))->toBeTrue()
        ->and(app(NotificationCircuitBreaker::class)->status()['state'])->toBe('open');

    Queue::assertPushed(SendNotificationJob::class, fn ($job) => $job->delay === 30);
});

it('keeps the last error as history after a later success, with the time it happened', function () {
    $notification = purchaseWithNotification($this);
    Http::fake([PROVIDER_URL => Http::sequence()->push([], 500)->push(['message' => 'ok', 'copies' => 1])]);
    $failed = sendNotification($notification);
    $errorTime = now();

    $this->travel(11)->seconds();
    $sent = sendNotification($failed);

    expect($sent->status)->toBe('sent')
        ->and($sent->last_error)->toBe('HTTP 500')
        ->and($sent->last_error_at->equalTo($errorTime))->toBeTrue();
});

it('marks an isolated failure without the circuit prefix, and a failure that opens the circuit with it', function () {
    $isolated = purchaseWithNotification($this);
    fakeProvider(Http::response([], 500));
    $result = sendNotification($isolated);

    expect($result->last_error)->toBe('HTTP 500')->and($result->last_error)->not->toStartWith(Notification::CIRCUIT_OPEN);

    $breaker = app(NotificationCircuitBreaker::class);
    $breaker->recordFailure($breaker->attempt(), 'fora do ar', retryAfter: 60);
    $this->travel(61)->seconds();
    $second = purchaseWithNotification($this, [2], User::factory()->customer()->withCpf('111.444.777-35')->create());
    $result = sendNotification($second);

    expect($result->last_error)->toBe('circuito aberto: HTTP 500')->and($result->attempts)->toBe(0);
});

it('refreshes last_error_at on every wait for the open circuit and keeps the original reason', function () {
    $notification = purchaseWithNotification($this);
    fakeProvider(Http::response([], 503, ['Retry-After' => '300']));
    $first = sendNotification($notification);
    $firstTime = $first->last_error_at;

    $this->travel(31)->seconds();
    $first->forceFill(['next_attempt_at' => now()])->save();
    $waiting = sendNotification($first);

    Http::assertSentCount(1);
    expect($waiting->last_error)->toBe('circuito aberto: provedor fora do ar')
        ->and($waiting->last_error_at->gt($firstTime))->toBeTrue()
        ->and($waiting->attempts)->toBe(0);
});

it('labels a wait for the open circuit even when the notification had no earlier error', function () {
    $notification = purchaseWithNotification($this);
    $breaker = app(NotificationCircuitBreaker::class);
    $breaker->recordFailure($breaker->attempt(), 'fora do ar', retryAfter: 60);
    Http::fake();

    $waiting = sendNotification($notification);

    expect($waiting->last_error)->toBe('circuito aberto')->and($waiting->last_error_at)->not->toBeNull();
});

it('does not treat a skipped notification as a provider error', function () {
    $notification = purchaseWithNotification($this);
    $this->customer->delete();
    Http::fake();

    $skipped = sendNotification($notification);

    expect($skipped->status)->toBe('skipped')->and($skipped->last_error)->toBe('destinatário removido')->and($skipped->last_error_at)->toBeNull();
});

it('does not call the provider while the circuit is open, and does not spend an attempt', function () {
    $notification = purchaseWithNotification($this);
    $breaker = app(NotificationCircuitBreaker::class);
    $breaker->recordFailure($breaker->attempt(), 'fora do ar', retryAfter: 40);
    Http::fake();

    $waiting = sendNotification($notification);

    Http::assertNothingSent();
    expect($waiting->status)->toBe('pending')
        ->and($waiting->attempts)->toBe(0)
        ->and($waiting->locked_until)->toBeNull()
        ->and($waiting->next_attempt_at->gte(now()->addSeconds(40)))->toBeTrue();

    Queue::assertPushed(SendNotificationJob::class, fn ($job) => $job->delay >= 40 && $job->delay <= 43);
});

it('opens the circuit after the threshold of isolated failures, and the failure that opens it spends no attempt', function () {
    Http::fake([PROVIDER_URL => Http::response([], 500)]);
    $attempts = [];

    foreach (range(1, 5) as $i) {
        $buyer = User::factory()->customer()->withCpf(['111.444.777-35', '123.456.789-09', '390.533.447-05', '168.995.350-09', '935.411.347-80'][$i - 1])->create();
        $notification = purchaseWithNotification($this, [$i - 1], $buyer);
        $attempts[] = sendNotification($notification)->attempts;
    }

    expect($attempts)->toBe([1, 1, 1, 1, 0])
        ->and(app(NotificationCircuitBreaker::class)->status()['state'])->toBe('open');
});

it('closes the circuit when the half-open probe succeeds and sends the waiting notification', function () {
    $notification = purchaseWithNotification($this);
    $breaker = app(NotificationCircuitBreaker::class);
    $breaker->recordFailure($breaker->attempt(), 'fora do ar', retryAfter: 30);
    $this->travel(31)->seconds();
    fakeProvider(['message' => 'ok', 'copies' => 1]);

    $sent = sendNotification($notification);

    expect($sent->status)->toBe('sent')->and($breaker->status()['state'])->toBe('closed');
});

it('reopens the circuit and keeps waiting when the probe fails', function () {
    $notification = purchaseWithNotification($this);
    $breaker = app(NotificationCircuitBreaker::class);
    $breaker->recordFailure($breaker->attempt(), 'fora do ar', retryAfter: 30);
    $this->travel(31)->seconds();
    fakeProvider(Http::response([], 503, ['Retry-After' => '30']));

    $waiting = sendNotification($notification);

    expect($waiting->status)->toBe('pending')->and($waiting->attempts)->toBe(0)->and($breaker->status()['state'])->toBe('open');
});

it('never sends the same notification twice at the same time (claim)', function () {
    $notification = purchaseWithNotification($this);
    $notification->forceFill(['locked_until' => now()->addSeconds(20)])->save();
    Http::fake();

    sendNotification($notification);

    Http::assertNothingSent();
    expect($notification->fresh()->status)->toBe('pending');
});

it('does nothing for a notification that is not due, already sent or failed', function () {
    $notDue = purchaseWithNotification($this);
    $notDue->forceFill(['next_attempt_at' => now()->addMinute()])->save();
    $sent = Notification::factory()->sent()->create();
    $failed = Notification::factory()->failed()->create();
    Http::fake();

    sendNotification($notDue);
    sendNotification($sent);
    sendNotification($failed);

    Http::assertNothingSent();
});

it('skips the notification when the buyer was removed, keeping the ticket valid', function () {
    $notification = purchaseWithNotification($this);
    actingWithToken($this->customer)->deleteJson("/api/v1/customers/{$this->customer->id}", ['password' => 'password'])->assertNoContent();
    Http::fake();

    $skipped = sendNotification($notification);

    Http::assertNothingSent();
    expect($skipped->status)->toBe('skipped')
        ->and($skipped->last_error)->toBe('destinatário removido')
        ->and($skipped->reservation->tickets()->count())->toBe(2);
});

it('skips the notification when the buyer is soft-deleted, even without anonymization', function () {
    $notification = purchaseWithNotification($this);
    $this->customer->delete();
    Http::fake();

    expect(sendNotification($notification)->status)->toBe('skipped');
    Http::assertNothingSent();
});

it('skips the notification when the purchase was cancelled before the e-mail left', function () {
    $notification = purchaseWithNotification($this);
    actingWithToken($this->customer)->postJson("/api/v1/reservations/{$notification->reservation_id}/cancel")->assertOk();
    Http::fake();

    $skipped = sendNotification($notification);

    Http::assertNothingSent();
    expect($skipped->status)->toBe('skipped')->and($skipped->last_error)->toBe('compra cancelada antes do envio');
});

it('runs through the job on the notifications queue', function () {
    $notification = purchaseWithNotification($this);
    fakeProvider(['message' => 'ok', 'copies' => 1]);

    $job = new SendNotificationJob($notification->id);
    $job->handle(app(SendNotificationService::class));

    expect($job->queue)->toBe('notifications')->and($job->tries)->toBe(1)
        ->and($notification->fresh()->status)->toBe('sent');
});
