<?php

use App\Platform\Support\FreePhone;
use Illuminate\Support\Facades\Validator;

/*
 * EB-9: one check for every free phone field (Hrm, Accounting, Compliance, Recruitment).
 */

it('accepts mobile and landline numbers and rejects letters', function (string $phone, bool $ok) {
    expect(Validator::make(['phone' => $phone], ['phone' => FreePhone::rules()])->passes())->toBe($ok);
})->with([
    ['01712345678', true],
    ['+880 1712-345678', true],
    ['(02) 9123456', true],
    ['1234', false],
    ['01712abc678', false],
    ['+8801712345678901234567890123456', false],
]);

it('reads Bangla digits before the check and leaves other values alone', function () {
    expect(FreePhone::read('০১৭১২ ৩৪৫৬৭৮'))->toBe('01712 345678')
        ->and(FreePhone::read(null))->toBeNull()
        ->and(FreePhone::read(['x']))->toBe(['x'])
        ->and(Validator::make(['phone' => FreePhone::read('০১৭১২৩৪৫৬৭৮')], ['phone' => FreePhone::rules()])->passes())->toBeTrue();
});
