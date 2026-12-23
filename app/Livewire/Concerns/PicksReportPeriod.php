<?php

namespace App\Livewire\Concerns;

use App\Support\ReportPeriod;
use Livewire\Attributes\Url;

/**
 * The period of a report screen, kept in the address bar so a report can
 * be bookmarked or sent: a ready period in one tap, or any two days.
 * Paired with <x-report.period />.
 */
trait PicksReportPeriod
{
    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    /** Starts on today when the address bar brings no period, or a broken one. */
    public function mountPicksReportPeriod(): void
    {
        $this->setPeriod($this->period());
    }

    public function usePreset(string $preset): void
    {
        $presets = ReportPeriod::presets();

        if (isset($presets[$preset])) {
            $this->setPeriod($presets[$preset]['period']);
        }
    }

    public function period(): ReportPeriod
    {
        return ReportPeriod::fromInput($this->from, $this->to);
    }

    private function setPeriod(ReportPeriod $period): void
    {
        $this->from = $period->from->toDateString();
        $this->to = $period->to->toDateString();
    }
}
