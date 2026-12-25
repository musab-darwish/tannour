<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * The days a report covers: whole working days, from one to another, both
 * included. A working day starts at the hour in the settings (4 am by
 * default), so a sale at 2 am belongs to the day before, as it does in the
 * daily bread count.
 *
 * Read from the address bar as untrusted: a date that is not real falls
 * back to today, and two dates the wrong way round are swapped.
 */
final readonly class ReportPeriod
{
    private function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $to,
    ) {}

    public static function between(CarbonImmutable $from, CarbonImmutable $to): self
    {
        $from = $from->startOfDay();
        $to = $to->startOfDay();

        return $from->gt($to) ? new self($to, $from) : new self($from, $to);
    }

    public static function fromInput(?string $from, ?string $to): self
    {
        $today = WorkDay::today();

        return self::between(TypedDate::parse($from) ?? $today, TypedDate::parse($to) ?? $today);
    }

    /**
     * The ready periods around today, keyed by the name the address bar
     * carries. A week starts on Saturday, as the payroll's does.
     *
     * @return array<string, array{label: string, period: self}>
     */
    public static function presets(): array
    {
        $today = WorkDay::today();
        $lastMonth = $today->startOfMonth()->subMonthNoOverflow();

        return [
            'today' => ['label' => 'اليوم', 'period' => self::between($today, $today)],
            'yesterday' => ['label' => 'أمس', 'period' => self::between($today->subDay(), $today->subDay())],
            'week' => ['label' => 'هذا الأسبوع', 'period' => self::between($today->startOfWeek(CarbonImmutable::SATURDAY), $today)],
            'month' => ['label' => 'هذا الشهر', 'period' => self::between($today->startOfMonth(), $today)],
            'last_month' => ['label' => 'الشهر الماضي', 'period' => self::between($lastMonth, $lastMonth->endOfMonth())],
        ];
    }

    /** The name of the ready period this one is, if any. */
    public function preset(): ?string
    {
        foreach (self::presets() as $key => $preset) {
            if ($preset['period']->equals($this)) {
                return $key;
            }
        }

        return null;
    }

    public function equals(self $other): bool
    {
        return $this->from->equalTo($other->from) && $this->to->equalTo($other->to);
    }

    /** The moment the first day starts. */
    public function start(): CarbonImmutable
    {
        return WorkDay::start($this->from);
    }

    /** The moment the last day ends: the next day's start, excluded. */
    public function end(): CarbonImmutable
    {
        return WorkDay::end($this->to);
    }

    public function days(): int
    {
        return (int) $this->from->diffInDays($this->to) + 1;
    }

    public function isSingleDay(): bool
    {
        return $this->from->equalTo($this->to);
    }

    /** Whether today is still in it, so its figures may yet grow. */
    public function isOpen(): bool
    {
        return ! $this->to->lt(WorkDay::today());
    }

    /**
     * Whether it is whole calendar months, all of them over: from a 1st to
     * the last day of a month that has ended. Money dated by the day it was
     * paid (the rent, the wages) only adds up fairly over such a period.
     */
    public function isWholeMonths(): bool
    {
        return $this->from->day === 1
            && $this->to->day === $this->to->daysInMonth
            && ! $this->isOpen();
    }

    /**
     * Every day in it, oldest first.
     *
     * @return list<CarbonImmutable>
     */
    public function eachDay(): array
    {
        $days = [];

        for ($day = $this->from; $day->lte($this->to); $day = $day->addDay()) {
            $days[] = $day;
        }

        return $days;
    }

    /** "22 ديسمبر 2026" or "1 – 22 ديسمبر 2026", as people say it. */
    public function label(): string
    {
        if ($this->isSingleDay()) {
            return $this->from->translatedFormat('j F Y');
        }

        if ($this->from->isSameMonth($this->to)) {
            return $this->from->format('j').' – '.$this->to->translatedFormat('j F Y');
        }

        return $this->from->isSameYear($this->to)
            ? $this->from->translatedFormat('j F').' – '.$this->to->translatedFormat('j F Y')
            : $this->from->translatedFormat('j F Y').' – '.$this->to->translatedFormat('j F Y');
    }
}
