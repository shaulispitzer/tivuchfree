<?php

namespace App\Support;

/**
 * Determines where advertisements appear in a paginated property list.
 */
final class PropertyListAds
{
    public const FIRST_AD_AFTER = 1;

    public const INTERVAL = 5;

    /**
     * Zero-based indexes into the current page of properties after which an ad should appear.
     *
     * The first ad follows the property at global list position FIRST_AD_AFTER,
     * and each later ad follows INTERVAL properties after the previous one.
     *
     * @return list<int>
     */
    public static function insertAfterIndexes(int $propertyCount, int $from = 1): array
    {
        $indexes = [];

        for ($index = 0; $index < $propertyCount; $index++) {
            $positionsPastFirstAd = $from + $index - self::FIRST_AD_AFTER;

            if ($positionsPastFirstAd >= 0 && $positionsPastFirstAd % self::INTERVAL === 0) {
                $indexes[] = $index;
            }
        }

        return $indexes;
    }

    /**
     * Number of ads shown on earlier pages, so the ad rotation continues across pages.
     */
    public static function countBefore(int $from): int
    {
        if ($from <= self::FIRST_AD_AFTER) {
            return 0;
        }

        return intdiv($from - 1 - self::FIRST_AD_AFTER, self::INTERVAL) + 1;
    }
}
