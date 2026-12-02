<?php

use App\Exceptions\BusinessRuleException;
use App\Jobs\SendNotificationJob;
use App\Models\Notification;
use App\Services\Notification\RetryNotificationService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->travelTo(now()->startOfSecond());
    $this->seed(RolePermissionSeeder::class);
});

it('sends a failed notification back to pending, with the attempts zeroed, and dispatches the job', function () {
    $failed = Notification::factory()->failed()->create();

    $retried = app(RetryNotificationService::class)->execute($failed);

    expect($retried->status)->toBe('pending')
        ->and($retried->attempts)->toBe(0)
        ->and($retried->failed_at)->toBeNull()
        ->and($retried->last_error)->toBeNull()
        ->and($retried->last_error_at)->toBeNull()
        ->and($retried->locked_until)->toBeNull()
        ->and($retried->next_attempt_at->equalTo(now()))->toBeTrue()
        ->and($retried->dispatched_at->equalTo(now()))->toBeTrue();

    Queue::assertPushed(SendNotificationJob::class, fn ($job) => $job->notificationId === $failed->id);
});

it('refuses to retry what is not failed', function (string $state) {
    $notification = Notification::factory()->{$state}()->create();

    expect(fn () => app(RetryNotificationService::class)->execute($notification))
        ->toThrow(BusinessRuleException::class, 'Só uma notificação com falha pode ser reenviada.');

    Queue::assertNothingPushed();
})->with(['sent', 'waiting']);

it('keeps the notification pending when the queue is down, for the sweep to dispatch', function () {
    $failed = Notification::factory()->failed()->create();
    $this->mock(Dispatcher::class, fn ($mock) => $mock->shouldReceive('dispatch')->andThrow(new RuntimeException('redis fora do ar')));

    $retried = app(RetryNotificationService::class)->execute($failed);

    expect($retried->status)->toBe('pending')->and($retried->dispatched_at)->toBeNull();
});

it('retries every failed notification from the command, and only those', function () {
    $a = Notification::factory()->failed()->create();
    $b = Notification::factory()->failed()->create();
    $sent = Notification::factory()->sent()->create();

    $this->artisan('notifications:retry-failed')->assertSuccessful();

    expect($a->fresh()->status)->toBe('pending')->and($b->fresh()->status)->toBe('pending')->and($sent->fresh()->status)->toBe('sent');
    Queue::assertPushed(SendNotificationJob::class, 2);
});

it('retries just one notification with --id', function () {
    $a = Notification::factory()->failed()->create();
    $b = Notification::factory()->failed()->create();

    $this->artisan('notifications:retry-failed', ['--id' => $a->id])->assertSuccessful();

    expect($a->fresh()->status)->toBe('pending')->and($b->fresh()->status)->toBe('failed');
});
