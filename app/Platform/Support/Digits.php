<?php

namespace App\Platform\Support;

/**
 * Digits typed on a Bangla keyboard read as 0-9, the same everywhere on the
 * server (the browser's copy is resources/js/lib/numbers.js). Nothing else
 * in the text changes.
 */
final class Digits
{
    private const BANGLA = ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9'];

    /** "০১৭১২ ৩৪৫৬৭৮" -> "01712 345678". */
    public static function latin(string $text): string
    {
        return strtr($text, self::BANGLA);
    }
}
