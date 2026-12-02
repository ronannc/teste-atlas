<?php

use App\Services\Notification\CircuitPermit;
use App\Services\Notification\NotificationCircuitBreaker;
use Illuminate\Support\Facades\Cache;

beforeEach(function () {
    Cache::flush();
    config([
        'notifications.breaker.threshold' => 5,
        'notifications.breaker.cooldown_seconds' => 60,
        'notifications.breaker.max_open_seconds' => 300,
    ]);
    $this->breaker = new NotificationCircuitBreaker;
});

function failTimes(NotificationCircuitBreaker $breaker, int $times, string $error = 'timeout'): void
{
    foreach (range(1, $times) as $_) {
        $permit = $breaker->attempt();
        expect($permit)->not->toBeNull();
        $breaker->recordFailure($permit, $error);
    }
}

it('starts closed and lets calls through', function () {
    $permit = $this->breaker->attempt();

    expect($permit)->not->toBeNull()
        ->and($permit->probe)->toBeFalse()
        ->and($this->breaker->status()['state'])->toBe('closed');
});

it('stays closed below the failure threshold and opens at the threshold', function () {
    failTimes($this->breaker, 4);
    expect($this->breaker->status()['state'])->toBe('closed')->and($this->breaker->attempt())->not->toBeNull();

    failTimes($this->breaker, 1);

    $status = $this->breaker->status();
    expect($status['state'])->toBe('open')
        ->and($status['consecutive_failures'])->toBe(5)
        ->and($status['last_error'])->toBe('timeout')
        ->and($status['opened_at'])->not->toBeNull()
        ->and($status['reopens_at'])->not->toBeNull()
        ->and($this->breaker->attempt())->toBeNull()
        ->and($this->breaker->secondsUntilRetry())->toBeBetween(1, 60);
});

it('resets the failure count on a success', function () {
    failTimes($this->breaker, 4);
    $this->breaker->recordSuccess($this->breaker->attempt());

    failTimes($this->breaker, 4);

    expect($this->breaker->status()['state'])->toBe('closed')->and($this->breaker->status()['consecutive_failures'])->toBe(4);
});

it('opens at once on a 503 with Retry-After, for as long as the provider asks, up to the cap', function () {
    $permit = $this->breaker->attempt();
    $this->breaker->recordFailure($permit, 'fora do ar', retryAfter: 120);

    expect($this->breaker->status()['state'])->toBe('open')
        ->and($this->breaker->secondsUntilRetry())->toBeBetween(115, 120);

    Cache::flush();
    $this->breaker->recordFailure(new CircuitPermit(false), 'fora do ar', retryAfter: 99999);

    expect($this->breaker->secondsUntilRetry())->toBeBetween(295, 300);
});

it('becomes half-open after the time, lets exactly one probe through and closes on success', function () {
    $this->travelTo(now()->startOfSecond());
    failTimes($this->breaker, 5);
    expect($this->breaker->attempt())->toBeNull();

    $this->travel(61)->seconds();

    expect($this->breaker->status()['state'])->toBe('half_open');
    $probe = $this->breaker->attempt();
    expect($probe)->not->toBeNull()->and($probe->probe)->toBeTrue()
        ->and($this->breaker->attempt())->toBeNull()
        ->and($this->breaker->secondsUntilRetry())->toBe(5);

    $this->breaker->recordSuccess($probe);

    $status = $this->breaker->status();
    expect($status['state'])->toBe('closed')
        ->and($status['consecutive_failures'])->toBe(0)
        ->and($status['last_success_at'])->not->toBeNull()
        ->and($this->breaker->attempt())->not->toBeNull();
});

it('reopens when the probe fails, and allows a new probe later', function () {
    $this->travelTo(now()->startOfSecond());
    failTimes($this->breaker, 5);
    $this->travel(61)->seconds();

    $probe = $this->breaker->attempt();
    $this->breaker->recordFailure($probe, '503');

    expect($this->breaker->status()['state'])->toBe('open')->and($this->breaker->attempt())->toBeNull();

    $this->travel(61)->seconds();
    $second = $this->breaker->attempt();

    expect($second)->not->toBeNull()->and($second->probe)->toBeTrue();
});

it('records the last failure and success times for the dashboard', function () {
    $this->breaker->recordFailure($this->breaker->attempt(), 'conexão recusada');
    $afterFailure = $this->breaker->status();
    $this->breaker->recordSuccess($this->breaker->attempt());

    expect($afterFailure['last_failure_at'])->not->toBeNull()
        ->and($afterFailure['last_success_at'])->toBeNull()
        ->and($this->breaker->status()['last_success_at'])->not->toBeNull()
        ->and($this->breaker->status()['last_error'])->toBe('conexão recusada');
});

it('reopens on a failed probe even when the circuit was opened by a Retry-After with few failures counted', function () {
    $this->travelTo(now()->startOfSecond());
    $this->breaker->recordFailure($this->breaker->attempt(), 'fora do ar', retryAfter: 30);
    $this->travel(31)->seconds();

    $probe = $this->breaker->attempt();
    $this->breaker->recordFailure($probe, 'timeout');

    expect($this->breaker->status()['consecutive_failures'])->toBe(2)
        ->and($this->breaker->status()['state'])->toBe('open')
        ->and($this->breaker->attempt())->toBeNull();
});
