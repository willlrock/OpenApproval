<?php

use App\Support\RequestAmount;

test('decimal line amounts match an integer oracle across 40000 combinations', function () {
    for ($price = 1; $price <= 200; $price++) {
        for ($quantity = 1; $quantity <= 200; $quantity++) {
            $expected = intdiv($price * $quantity + 50, 100);
            $actual = RequestAmount::lineTotalCents($quantity / 100, $price / 100);
            if ($actual !== $expected) {
                $this->fail("Incorrect cents for price $price/100, quantity $quantity/100: $actual != $expected");
            }
        }
    }
    expect(true)->toBeTrue();
});

test('decimal line amounts preserve thousandths and reject oversized products without overflow', function () {
    expect(RequestAmount::lineTotalCents('0.001', '5'))->toBe(1)
        ->and(RequestAmount::lineTotalCents('0.001', '4.99'))->toBe(0)
        ->and(RequestAmount::lineTotalCents('1.005', '1000'))->toBe(100500)
        ->and(RequestAmount::lineTotalCents('9999999.999', '1000000'))->toBe(999999999900000)
        ->and(RequestAmount::lineTotalCents('100000000', '1000000000'))->toBe(RequestAmount::MAX_CENTS + 1)
        ->and(RequestAmount::lineTotalCents('1e300', '1'))->toBe(RequestAmount::MAX_CENTS + 1)
        ->and(RequestAmount::lineTotalCents('100000000', '0'))->toBe(0);
});
