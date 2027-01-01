<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Times are stored in UTC, but the association's days start at midnight in Paris.
 * Business rules use this class instead of today().
 */
final class ParisCalendar
{
    public static function timezone(): string
    {
        return (string) config('app.display_timezone');
    }

    /**
     * The current day in Paris, in the form of a stored plain date so both can be compared.
     */
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now(self::timezone())->toDateString(), config('app.timezone'));
    }

    /**
     * Add whole days while keeping the same hour in Paris, even across a clock change.
     */
    public static function addDays(CarbonInterface $moment, int $days): CarbonImmutable
    {
        return $moment->toImmutable()
            ->setTimezone(self::timezone())
            ->addDays($days)
            ->setTimezone(config('app.timezone'));
    }
}
