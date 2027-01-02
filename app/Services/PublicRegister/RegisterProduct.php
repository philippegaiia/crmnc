<?php

namespace App\Services\PublicRegister;

use App\Services\PublicRegisterSearch;
use Carbon\CarbonImmutable;

/**
 * Everything the public may know about a registered product.
 */
final readonly class RegisterProduct
{
    /**
     * @param  CarbonImmutable|null  $derogationUntil  Null with a derogation means it is permanent, unless its period is hidden.
     */
    public function __construct(
        public string $name,
        public string $brand,
        public bool $hasDerogation = false,
        public ?CarbonImmutable $derogationUntil = null,
        public bool $isDerogationPeriodHidden = false,
    ) {}

    /**
     * For a product whose maker must stay unnamed: the same period on the maker's own entry would give the maker away.
     */
    public function withoutDerogationPeriod(): self
    {
        return new self($this->name, $this->brand, $this->hasDerogation, isDerogationPeriodHidden: true);
    }

    public function derogationLabel(): ?string
    {
        return match (true) {
            ! $this->hasDerogation => null,
            $this->isDerogationPeriodHidden => 'Dérogation',
            $this->derogationUntil === null => 'Dérogation permanente',
            default => 'Dérogation jusqu’au '.PublicRegisterSearch::date($this->derogationUntil),
        };
    }
}
