<?php

namespace App\Services\PublicRegister;

final readonly class RegisterResult
{
    /**
     * @param  list<RegisterEntry>  $entries
     * @param  list<RegisterProduct>  $matchingProducts
     */
    public function __construct(
        public string $answer,
        public array $entries,
        private array $matchingProducts = [],
    ) {}

    public function matches(RegisterProduct $product): bool
    {
        return in_array($product, $this->matchingProducts, true);
    }
}
