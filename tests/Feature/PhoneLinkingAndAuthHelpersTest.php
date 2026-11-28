<?php

require_once __DIR__.'/../../includes/helpers.php';

test('normalize_phone handles arabic digits, spaces, and egyptian prefixes', function () {
    expect(normalize_phone('٠١٠ ١٢٣٤-٥٦٧٨'))->toBe('01012345678')
        ->and(normalize_phone('+201112345678'))->toBe('01112345678')
        ->and(normalize_phone('201212345678'))->toBe('01212345678')
        ->and(normalize_phone('00201512345678'))->toBe('01512345678')
        ->and(normalize_phone('1012345678'))->toBe('01012345678')
        ->and(normalize_phone(''))->toBe('');
});

test('is_valid_egyptian_phone validates 11-digit egyptian mobile prefixes', function () {
    expect(is_valid_egyptian_phone('01012345678'))->toBeTrue()
        ->and(is_valid_egyptian_phone('01112345678'))->toBeTrue()
        ->and(is_valid_egyptian_phone('01212345678'))->toBeTrue()
        ->and(is_valid_egyptian_phone('01512345678'))->toBeTrue()
        ->and(is_valid_egyptian_phone('01312345678'))->toBeFalse()
        ->and(is_valid_egyptian_phone('0101234567'))->toBeFalse()
        ->and(is_valid_egyptian_phone('010123456789'))->toBeFalse();
});

test('phone_lookup_variants returns expected stored formats', function () {
    expect(phone_lookup_variants('01012345678'))->toBe([
        '01012345678',
        '201012345678',
        '+201012345678',
        '00201012345678',
    ]);
});

test('rate_limit helpers track hits and clear lockouts', function () {
    $key = 'test-rate-limit-'.uniqid('', true);

    expect(rate_limit_check($key, 2, 60))->toBe(0);
    rate_limit_hit($key, 60);
    expect(rate_limit_check($key, 2, 60))->toBe(0);
    rate_limit_hit($key, 60);
    expect(rate_limit_check($key, 2, 60))->toBeGreaterThan(0);

    rate_limit_clear($key);
    expect(rate_limit_check($key, 2, 60))->toBe(0);
});
