<?php

namespace App\Livewire\Concerns;

use App\Models\Shift;
use App\Support\TypedTime;
use App\Support\WorkDay;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * A moment during a shift, written after it: a page of the paper book, or
 * when the shift ended. The time is enough while the shift is in its own
 * working day, where each hour comes once. In one left open from an earlier
 * day 07:00 may have come more than once, so the day is asked for too.
 */
trait WritesPastMoment
{
    /** As the time field sends it: 10:20. */
    public string $time = '';

    /** The working day (2026-11-16), where it is asked for. It starts empty, never guessed. */
    public string $day = '';

    /** The day chosen answers what was asked for it, and may settle a time refused on the other day. */
    public function updatedDay(): void
    {
        $this->resetValidation(['day', 'time']);
    }

    /**
     * The working days to choose from, the latest first; none where the
     * time alone is enough.
     *
     * @return array<string, string>
     */
    private function workDays(?Shift $shift): array
    {
        if ($shift === null || ! $shift->isLeftOver()) {
            return [];
        }

        $today = WorkDay::today();
        $first = WorkDay::of($shift->opened_at);
        $days = [];

        for ($day = $today; $day->gte($first); $day = $day->subDay()) {
            $days[$day->format('Y-m-d')] = match (true) {
                $day->equalTo($today) => 'اليوم، ',
                $day->equalTo($today->subDay()) => 'أمس، ',
                default => '',
            }.$day->translatedFormat('l j F');
        }

        return $days;
    }

    /** The moment written; null until its time, and its day where asked for, are right. */
    private function writtenMoment(?Shift $shift): ?CarbonImmutable
    {
        $days = $this->workDays($shift);

        if ($days === []) {
            return TypedTime::latest($this->time);
        }

        return isset($days[$this->day])
            ? TypedTime::onWorkDay($this->time, CarbonImmutable::parse($this->day, config('app.timezone')))
            : null;
    }

    /** The moment written, or what is missing from it under its own field. */
    private function requireWrittenMoment(?Shift $shift, string $dayMessage, string $timeMessage): CarbonImmutable
    {
        $days = $this->workDays($shift);
        $errors = [];

        if ($days !== [] && ! isset($days[$this->day])) {
            $errors['day'] = $dayMessage;
        }

        if (TypedTime::latest($this->time) === null) {
            $errors['time'] = $timeMessage;
        }

        return $errors === [] ? $this->writtenMoment($shift) : throw ValidationException::withMessages($errors);
    }
}
