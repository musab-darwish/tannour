<?php

namespace App\Support;

use App\Enums\SettingKey;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The bakery's working day. Baking starts before dawn and may run past
 * midnight, so a day does not start at 00:00 but at the hour set in
 * "بداية يوم العمل" (4 am by default, Gaza time): what happens before it
 * belongs to the day before. A batch baked at 2 am on the 16th is part of
 * the 15th.
 *
 * Production and the daily bread count gather by it. The shift does not:
 * it has its own open and close.
 *
 * A day is named by its date (midnight of that date); it runs from that
 * date at the start hour to the next date at the start hour.
 */
final class WorkDay
{
    /** The working day happening now. */
    public static function today(): CarbonImmutable
    {
        return self::of(now());
    }

    /** The working day a moment belongs to. */
    public static function of(CarbonInterface $moment): CarbonImmutable
    {
        $moment = CarbonImmutable::instance($moment)->setTimezone(config('app.timezone'));

        // Compared by the clock, not by subtracting hours: right on a daylight-saving change the two differ.
        return $moment->lt($moment->setTime(self::startHour(), 0))
            ? $moment->subDay()->startOfDay()
            : $moment->startOfDay();
    }

    /** When a working day starts. */
    public static function start(CarbonInterface $day): CarbonImmutable
    {
        return CarbonImmutable::instance($day)->setTimezone(config('app.timezone'))->startOfDay()->setTime(self::startHour(), 0);
    }

    /** When a working day ends: the next one's start, excluded. */
    public static function end(CarbonInterface $day): CarbonImmutable
    {
        return self::start(CarbonImmutable::instance($day)->startOfDay()->addDay());
    }

    public static function startHour(): int
    {
        return (int) app(SettingsService::class)->get(SettingKey::WorkDayStartHour);
    }
}
