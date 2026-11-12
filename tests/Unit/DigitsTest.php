<?php

use App\Platform\Support\Digits;

/*
 * EB-8: one server reader for digits typed on a Bangla keyboard.
 */

it('reads Bangla digits as 0-9 and leaves everything else as typed', function () {
    expect(Digits::latin('০১৭১২ ৩৪৫৬৭৮'))->toBe('01712 345678')
        ->and(Digits::latin('+৮৮০-১৮১১'))->toBe('+880-1811')
        ->and(Digits::latin('Road ১২, Dhaka'))->toBe('Road 12, Dhaka')
        ->and(Digits::latin(''))->toBe('');
});
