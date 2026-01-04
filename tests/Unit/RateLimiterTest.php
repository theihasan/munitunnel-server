<?php

use App\Support\RateLimiter;

beforeEach(function () {
    RateLimiter::reset();
});

test('rate limiter allows within window', function () {
    $now = 1000;
    expect(RateLimiter::allow('ip:1', 2, 60, $now))->toBeTrue();
    expect(RateLimiter::allow('ip:1', 2, 60, $now + 1))->toBeTrue();
    expect(RateLimiter::allow('ip:1', 2, 60, $now + 2))->toBeFalse();
});

test('rate limiter resets after window', function () {
    $now = 2000;
    expect(RateLimiter::allow('ip:2', 1, 10, $now))->toBeTrue();
    expect(RateLimiter::allow('ip:2', 1, 10, $now + 1))->toBeFalse();
    expect(RateLimiter::allow('ip:2', 1, 10, $now + 11))->toBeTrue();
});

test('rate limiter disabled when limit or window is zero', function () {
    $now = 3000;
    expect(RateLimiter::allow('ip:3', 0, 10, $now))->toBeTrue();
    expect(RateLimiter::allow('ip:4', 10, 0, $now))->toBeTrue();
});
