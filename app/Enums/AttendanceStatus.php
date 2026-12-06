<?php

namespace App\Enums;

/**
 * A worker's day. Leave is a permitted day off and is paid; an absence is
 * not (a manual deduction or bonus covers anything else).
 */
enum AttendanceStatus: string
{
    case Present = 'present';
    case HalfDay = 'half_day';
    case Leave = 'leave';
    case Absent = 'absent';

    public function label(): string
    {
        return match ($this) {
            self::Present => 'حاضر',
            self::HalfDay => 'نصف يوم',
            self::Leave => 'إجازة',
            self::Absent => 'غائب',
        };
    }

    /** How much of a day's wage the day earns: "1", "0.5" or "0". */
    public function paidShare(): string
    {
        return match ($this) {
            self::Present, self::Leave => '1',
            self::HalfDay => '0.5',
            self::Absent => '0',
        };
    }

    /** Whether the worker worked, so an hourly wage needs the hours. */
    public function isWorked(): bool
    {
        return $this === self::Present || $this === self::HalfDay;
    }
}
