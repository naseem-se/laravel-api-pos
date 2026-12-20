<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// Timestamps are stored in UTC. Anything a person reads as "today" or
// "9 pm" goes through here to use the restaurant's own clock.
class BusinessTime
{
    public static function now(): Carbon
    {
        return now(config('app.business_timezone'));
    }

    // Local midnight, expressed in UTC so it can be compared with stored values.
    public static function startOfDay(int $daysAgo = 0): Carbon
    {
        return static::now()->subDays($daysAgo)->startOfDay()->utc();
    }

    public static function local(CarbonInterface $time): CarbonInterface
    {
        return $time->copy()->setTimezone(config('app.business_timezone'));
    }

    // shortcut: uses today's UTC offset for every row, so it is an hour off across a
    // daylight-saving change. Upgrade to named zones if sold outside Pakistan.
    public static function sql(string $column): string
    {
        $minutes = static::now()->utcOffset();

        return DB::connection()->getDriverName() === 'sqlite'
            ? "datetime($column, '$minutes minutes')"
            : "DATE_ADD($column, INTERVAL $minutes MINUTE)";
    }
}
