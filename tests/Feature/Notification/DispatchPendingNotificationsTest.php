<?php

use App\Jobs\SendNotificationJob;
use App\Models\Notification;
use App\Services\Notification\NotificationDispatcher;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->travelTo(now()->startOfSecond());
    $this->seed(RolePermissionSeeder::class);
    config(['notifications.sweep_grace_seconds' => 120]);
});

function overdue(array $state = []): Notification
{
    return Notification::factory()->create(array_merge(['next_attempt_at' => now()->subMinutes(5)], $state));
}

it('redispatches what stayed pending and overdue, and records the dispatch', function () {
    $lost = overdue();

    $this->artisan('notifications:dispatch-pending')->assertSuccessful();

    Queue::assertPushed(SendNotificationJob::class, 1);
    Queue::assertPushed(SendNotificationJob::class, fn ($job) => $job->notificationId === $lost->id && $job->queue === 'notifications');
    expect($lost->fresh()->dispatched_at->equalTo(now()))->toBeTrue();
});

it('picks up a confirmation whose dispatch never happened (queue down at the time)', function () {
    $notification = Notification::factory()->create(['next_attempt_at' => now()->subMinutes(3), 'dispatched_at' => null]);

    $this->artisan('notifications:dispatch-pending')->assertSuccessful();

    Queue::assertPushed(SendNotificationJob::class, fn ($job) => $job->notificationId === $notification->id);
});

it('leaves alone what is not overdue yet, and what a worker is sending right now', function () {
    Notification::factory()->waiting(600)->create();
    Notification::factory()->create(['next_attempt_at' => now()->subSeconds(30)]); // atrasada, mas dentro da folga
    overdue(['locked_until' => now()->addSeconds(20)]);

    $this->artisan('notifications:dispatch-pending')->assertSuccessful();

    Queue::assertNothingPushed();
});

it('leaves alone what is already sent, failed or skipped', function () {
    Notification::factory()->sent()->create(['next_attempt_at' => now()->subHour()]);
    Notification::factory()->failed()->create(['next_attempt_at' => now()->subHour()]);
    overdue(['status' => Notification::SKIPPED]);

    $this->artisan('notifications:dispatch-pending')->assertSuccessful();

    Queue::assertNothingPushed();
});

it('does not flood a slow queue: a recent dispatch is not repeated, an old one is', function () {
    $recent = overdue(['dispatched_at' => now()->subSeconds(30)]);
    $old = overdue(['dispatched_at' => now()->subMinutes(10)]);

    $this->artisan('notifications:dispatch-pending')->assertSuccessful();

    Queue::assertPushed(SendNotificationJob::class, 1);
    Queue::assertPushed(SendNotificationJob::class, fn ($job) => $job->notificationId === $old->id);
    expect($recent->fresh()->dispatched_at->equalTo(now()->subSeconds(30)))->toBeTrue();
});

it('does not dispatch the same notification again on the next sweep', function () {
    overdue();

    $this->artisan('notifications:dispatch-pending')->assertSuccessful();
    $this->artisan('notifications:dispatch-pending')->assertSuccessful();

    Queue::assertPushed(SendNotificationJob::class, 1);
});

it('dispatches more than one batch', function () {
    Notification::factory()->count(250)->create(['next_attempt_at' => now()->subMinutes(5)]);

    $this->artisan('notifications:dispatch-pending')->assertSuccessful();

    Queue::assertPushed(SendNotificationJob::class, 250);
});

it('stops quietly when the queue is down, keeping everything pending for the next sweep', function () {
    $lost = overdue();
    $this->mock(Dispatcher::class, fn ($mock) => $mock->shouldReceive('dispatch')->andThrow(new RuntimeException('redis fora do ar')));

    $this->artisan('notifications:dispatch-pending')->assertSuccessful();

    expect($lost->fresh()->status)->toBe('pending')->and($lost->fresh()->dispatched_at)->toBeNull();
});

it('does not record a dispatch that failed', function () {
    $notification = Notification::factory()->create();
    $this->mock(Dispatcher::class, fn ($mock) => $mock->shouldReceive('dispatch')->andThrow(new RuntimeException('redis fora do ar')));

    expect(fn () => app(NotificationDispatcher::class)->dispatch($notification))->toThrow(RuntimeException::class)
        ->and($notification->fresh()->dispatched_at)->toBeNull();
});

it('records the dispatch time and the delay of a normal dispatch', function () {
    $notification = Notification::factory()->create();

    app(NotificationDispatcher::class)->dispatch($notification, 30);

    Queue::assertPushed(SendNotificationJob::class, fn ($job) => $job->delay === 30);
    expect($notification->fresh()->dispatched_at->equalTo(now()))->toBeTrue();
});

it('is scheduled every minute, one run at a time', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($e) => str_contains($e->command, 'notifications:dispatch-pending'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('* * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->onOneServer)->toBeTrue();
});
