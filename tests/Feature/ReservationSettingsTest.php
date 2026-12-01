<?php

use Illuminate\Support\Facades\Schema;

it('has a single system-wide reservation ttl, 10 minutes by default', function () {
    expect(config('reservations.ttl_minutes'))->toBe(10);
});

it('does not keep a reservation ttl on events', function () {
    expect(Schema::hasColumn('events', 'reservation_ttl_minutes'))->toBeFalse();
});
