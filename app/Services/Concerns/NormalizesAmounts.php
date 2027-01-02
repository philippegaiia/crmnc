<?php

namespace App\Services\Concerns;

trait NormalizesAmounts
{
    /**
     * Accept amounts as people type them in French: « 1 150,50 ».
     */
    private static function normalizeAmount(mixed $amount): mixed
    {
        return is_string($amount)
            ? str_replace(',', '.', (string) preg_replace('/[\s\x{00A0}\x{202F}€]/u', '', $amount))
            : $amount;
    }
}
