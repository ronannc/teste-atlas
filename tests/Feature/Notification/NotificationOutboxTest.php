<?php

use App\Jobs\SendNotificationJob;
use App\Models\Event;
use App\Models\Notification;
use App\Models\Reservation;
use App\Models\Seat;
use App\Models\Sector;
use App\Models\Ticket;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config(['services.payments.webhook_token' => 'outbox-test-token']);
    $this->seed(RolePermissionSeeder::class);
    $this->organizer = User::factory()->organizer()->create();
    $this->customer = User::factory()->customer()->withCpf()->create();
    $this->event = Event::factory()->ownedBy($this->organizer)->salesOpen()->create();
    Sector::factory()->for($this->event)->withSeats()->create(['rows_count' => 1, 'seats_per_row' => 4]);
    $this->seats = Seat::query()->where('event_id', $this->event->id)->orderBy('number')->get();
});

function reserveForOutbox(object $test, array $indexes = [0, 1]): int
{
    $ids = collect($indexes)->map(fn ($i) => $test->seats[$i]->id)->all();

    return actingWithToken($test->customer)->postJson("/api/v1/events/{$test->event->id}/reservations", ['seat_ids' => $ids])
        ->assertCreated()->json('data.id');
}

function confirmForOutbox(object $test, int $id)
{
    app('auth')->forgetGuards();
    $test->flushHeaders();

    return $test->withToken('outbox-test-token')->postJson("/api/v1/webhooks/reservations/{$id}/confirm");
}

it('creates one pending notification, in the same step as the tickets, and dispatches the job on the notifications queue', function () {
    $id = reserveForOutbox($this);

    confirmForOutbox($this, $id)->assertOk();

    $notification = Notification::query()->sole();
    expect($notification->reservation_id)->toBe($id)
        ->and($notification->user_id)->toBe($this->customer->id)
        ->and($notification->type)->toBe('ticket_issued')
        ->and($notification->status)->toBe('pending')
        ->and($notification->attempts)->toBe(0)
        ->and($notification->uuid)->toMatch('/^[0-9a-f-]{36}$/')
        ->and(Ticket::query()->where('reservation_id', $id)->count())->toBe(2);

    Queue::assertPushed(SendNotificationJob::class, 1);
    Queue::assertPushed(SendNotificationJob::class, fn ($job) => $job->notificationId === $notification->id && $job->queue === 'notifications');
});

it('is idempotent: a repeated webhook creates no second notification and no second job', function () {
    $id = reserveForOutbox($this);

    confirmForOutbox($this, $id)->assertOk();
    confirmForOutbox($this, $id)->assertOk();
    confirmForOutbox($this, $id)->assertOk();

    expect(Notification::query()->count())->toBe(1);
    Queue::assertPushed(SendNotificationJob::class, 1);
});

it('has a unique index on the purchase and type', function () {
    $id = reserveForOutbox($this);
    confirmForOutbox($this, $id)->assertOk();
    $reservation = Reservation::query()->findOrFail($id);

    expect(fn () => Notification::newFor($reservation)->save())->toThrow(UniqueConstraintViolationException::class);
});

it('creates no notification when the confirmation is refused', function () {
    $id = reserveForOutbox($this);
    Reservation::query()->whereKey($id)->update(['expires_at' => now()->subSecond()]);

    confirmForOutbox($this, $id)->assertStatus(409);

    expect(Notification::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('keeps the confirmation working, with the notification pending, when the queue is down', function () {
    $id = reserveForOutbox($this);
    $this->mock(Dispatcher::class, fn ($mock) => $mock->shouldReceive('dispatch')->andThrow(new RuntimeException('redis fora do ar')));

    confirmForOutbox($this, $id)->assertOk()->assertJsonPath('data.state', 'confirmed');

    $notification = Notification::query()->sole();
    expect($notification->status)->toBe('pending')
        ->and($notification->next_attempt_at)->not->toBeNull()
        ->and(Ticket::query()->where('reservation_id', $id)->count())->toBe(2);
});

it('rolls the whole confirmation back when the notification cannot be recorded', function () {
    $id = reserveForOutbox($this);
    DB::beforeExecuting(function (string $sql) {
        if (str_starts_with($sql, 'insert into `notifications`')) {
            throw new RuntimeException('falha ao gravar a notificação');
        }
    });

    confirmForOutbox($this, $id)->assertStatus(500);

    expect(Reservation::query()->findOrFail($id)->confirmed_at)->toBeNull()
        ->and(Ticket::query()->count())->toBe(0)
        ->and(Notification::query()->count())->toBe(0);
});

it('confirmation does not call the provider at all: the API never waits for it', function () {
    $id = reserveForOutbox($this);

    // Qualquer chamada HTTP aqui falharia (Http::preventStrayRequests nos testes).
    confirmForOutbox($this, $id)->assertOk();

    Queue::assertPushed(SendNotificationJob::class, 1);
});
