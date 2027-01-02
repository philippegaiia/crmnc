<?php

namespace App\Services\PublicRegister;

use Carbon\CarbonImmutable;

/**
 * Everything the public may know about a registered product.
 */
final readonly class RegisterProduct
{
    /**
     * @param  CarbonImmutable|null  $derogationUntil  Null with a derogation means it is permanent.
     */
    public function __construct(
        public string $name,
        public string $brand,
        public bool $hasDerogation = false,
        public ?CarbonImmutable $derogationUntil = null,
    ) {}
}
