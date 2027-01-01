<?php

namespace App\Services\PublicRegister;

use Carbon\CarbonImmutable;

/**
 * Everything the public may know about a member, or about a brand made by a member that must stay unnamed (white label).
 */
final readonly class RegisterEntry
{
    /**
     * @param  list<RegisterProduct>  $products
     */
    public function __construct(
        public string $name,
        public bool $isMember,
        public array $products = [],
        public ?string $town = null,
        public ?string $area = null,
        public ?string $website = null,
        public ?CarbonImmutable $attestedUntil = null,
    ) {}

    public function place(): string
    {
        return implode(', ', array_filter([$this->town, $this->area], filled(...)));
    }

    public function websiteLabel(): string
    {
        return (string) preg_replace('/^www\./i', '', (string) parse_url((string) $this->website, PHP_URL_HOST));
    }
}
