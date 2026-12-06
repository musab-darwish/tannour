<?php

namespace App\Livewire\Attendance;

use App\Enums\AttendanceStatus;
use App\Enums\Permission;
use App\Enums\WageType;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Attendance;
use App\Services\AttendanceService;
use App\Support\Numbers;
use App\Support\TypedDate;
use App\Support\WorkDay;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The day's attendance on one sheet. Everyone starts as present, so only
 * the exceptions need a tap; a day already recorded opens as it was saved.
 */
#[Title('الحضور')]
class Sheet extends Component
{
    use ShowsToasts;

    #[Url]
    public string $day = '';

    /** @var array<int|string, array{status: string, hours: string}> by worker id */
    public array $entries = [];

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once.
     */
    public function boot(): void
    {
        Gate::authorize(Permission::RecordAttendance->value);
    }

    public function mount(AttendanceService $attendance): void
    {
        $this->loadDay($attendance);
    }

    public function updatedDay(AttendanceService $attendance): void
    {
        $this->resetValidation();
        $this->loadDay($attendance);
    }

    public function save(AttendanceService $attendance): void
    {
        $this->resetValidation();

        $changed = $attendance->record(auth()->user(), $this->day, $this->entries);

        // Show what was stored ("٧٫٥" typed reads back as 7.5).
        $this->loadDay($attendance);

        $this->toast($changed === 0 ? 'لا تغيير في حضور هذا اليوم.' : "حُفظ حضور {$this->date()->translatedFormat('l j F')}.");
    }

    public function render(AttendanceService $attendance): View
    {
        $date = $this->date();
        $saved = Attendance::query()->with('recordedBy')->where('work_day', $date->toDateString())->latest('updated_at')->first();

        return view('livewire.attendance.sheet', [
            'workers' => $attendance->workersOn($date),
            'statuses' => AttendanceStatus::cases(),
            'date' => $date,
            'isToday' => $date->isSameDay(WorkDay::today()),
            'lastSaved' => $saved,
            'hourly' => WageType::Hourly,
        ]);
    }

    /** The day typed in the address or the picker; today if it is not a day, or not come yet. */
    private function date(): CarbonImmutable
    {
        $today = WorkDay::today();
        $typed = TypedDate::parse($this->day);

        return $typed === null || $typed->isAfter($today) ? $today : $typed;
    }

    private function loadDay(AttendanceService $attendance): void
    {
        $date = $this->date();
        $this->day = $date->toDateString();

        $saved = Attendance::query()->where('work_day', $this->day)->get()->keyBy('worker_id');

        $this->entries = [];

        foreach ($attendance->workersOn($date) as $worker) {
            $line = $saved->get($worker->id);

            $this->entries[$worker->id] = [
                'status' => $line?->status->value ?? AttendanceStatus::Present->value,
                'hours' => $line?->hours === null ? '' : Numbers::trimDecimal($line->hours),
            ];
        }
    }
}
