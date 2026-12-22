<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\AttendanceStatus;
use App\Enums\Permission;
use App\Enums\WageType;
use App\Models\Attendance;
use App\Models\User;
use App\Models\Worker;
use App\Support\ActivityLog;
use App\Support\Numbers;
use App\Support\WorkDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Records the day's attendance as one sheet: every working worker, each
 * present, on half a day, on leave or absent, with the hours of those paid
 * by the hour. A past day can be recorded or corrected (someone forgot);
 * a day not yet come cannot.
 *
 * Each save is one entry in the activity log: the lines it changed, old
 * and new, so a correction shows what it replaced.
 *
 * A worker's day inside an approved payroll no longer changes: his line
 * may come back as it was saved, never different.
 */
class AttendanceService
{
    public function __construct(private readonly PayrollLocks $locks) {}

    /**
     * Who is on a day's sheet: those working who had started by then, and
     * anyone already recorded that day (stopped since, still shown).
     *
     * @return Collection<int, Worker>
     */
    public function workersOn(CarbonImmutable $day): Collection
    {
        $date = $day->toDateString();

        return Worker::query()
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $working) => $working->where('is_active', true)->where('started_on', '<=', $date))
                ->orWhereHas('attendances', fn (Builder $recorded) => $recorded->where('work_day', $date)))
            ->with('wages')
            ->orderBy('name')
            ->get();
    }

    /**
     * @param  array<int|string, array{status?: string, hours?: string}>  $entries  by worker id, as typed
     * @return int how many lines changed
     */
    public function record(User $by, string $day, array $entries): int
    {
        Gate::forUser($by)->authorize(Permission::RecordAttendance->value);

        $day = Numbers::normalizeDigits(trim($day));

        Validator::make(['work_day' => $day], [
            'work_day' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.WorkDay::today()->toDateString()],
        ], [
            'work_day.before_or_equal' => 'لا يُسجَّل حضور يوم لم يأتِ بعد.',
        ], ['work_day' => 'اليوم'])->validate();

        $date = CarbonImmutable::parse($day);

        try {
            return DB::transaction(fn (): int => $this->write($by, $date, $entries));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['entries' => 'سجّل غيرك حضور هذا اليوم في اللحظة نفسها. افتح الورقة من جديد.']);
        }
    }

    /**
     * @param  array<int|string, array{status?: string, hours?: string}>  $entries
     */
    private function write(User $by, CarbonImmutable $date, array $entries): int
    {
        $workers = $this->workersOn($date)->keyBy('id');
        // As approving does: the workers first, so an approval and this wait for each other.
        $this->locks->lockWorkers($workers->keys()->all());
        $locked = $this->locks->lockedOn($date, $workers->keys()->all());
        $existing = Attendance::query()->where('work_day', $date->toDateString())->lockForUpdate()->get()->keyBy('worker_id');

        $lines = $this->validated($workers, $date, $entries);

        $old = [];
        $new = [];
        $refused = [];

        foreach ($lines as $workerId => ['status' => $status, 'hours' => $hours]) {
            $line = $existing->get($workerId);

            if ($line && $line->status === $status && $this->sameHours($line->hours, $hours)) {
                continue;
            }

            if (in_array($workerId, $locked, true)) {
                $refused["entries.{$workerId}.status"] = 'هذا اليوم في مسير معتمد، فلا يتغير حضوره.';

                continue;
            }

            $name = $workers[$workerId]->name;

            if ($line) {
                $old[$name] = $line->label();
                $line->update(['status' => $status, 'hours' => $hours, 'recorded_by' => $by->id]);
            } else {
                $line = Attendance::create(['worker_id' => $workerId, 'work_day' => $date, 'status' => $status, 'hours' => $hours, 'recorded_by' => $by->id]);
            }

            $new[$name] = $line->label();
        }

        // Nothing is saved when one line is refused: the sheet is one save.
        if ($refused !== []) {
            throw ValidationException::withMessages($refused);
        }

        if ($new !== []) {
            ActivityLog::record(ActivityDescription::AttendanceRecorded, null, [
                'old' => $old,
                'attributes' => ['work_day' => $date->toDateString(), ...$new],
            ], causer: $by);
        }

        return count($new);
    }

    /**
     * @param  Collection<int, Worker>  $workers  keyed by id
     * @param  array<int|string, array{status?: string, hours?: string}>  $entries
     * @return array<int, array{status: AttendanceStatus, hours: ?string}>
     */
    private function validated(Collection $workers, CarbonImmutable $date, array $entries): array
    {
        $lines = [];
        $errors = [];

        foreach ($entries as $workerId => $entry) {
            $worker = $workers->get((int) $workerId) ?? throw ValidationException::withMessages(['entries' => 'في الورقة عامل لا يُسجَّل حضوره في هذا اليوم.']);

            $status = AttendanceStatus::tryFrom($entry['status'] ?? '');

            if ($status === null) {
                $errors["entries.{$worker->id}.status"] = 'اختر حالته.';

                continue;
            }

            $hours = null;

            // Only hours worked are paid by the hour; the other days carry none.
            if ($status->isWorked() && $worker->wageOn($date)?->type === WageType::Hourly) {
                $hours = Numbers::normalizeDigits(trim($entry['hours'] ?? ''));

                if (! preg_match('/^\d{1,2}(\.\d{1,2})?$/', $hours) || bccomp($hours, '0', 2) <= 0 || bccomp($hours, '24', 2) > 0) {
                    $errors["entries.{$worker->id}.hours"] = 'اكتب ساعات عمله: رقم أكبر من صفر وحتى 24.';

                    continue;
                }
            }

            $lines[$worker->id] = ['status' => $status, 'hours' => $hours];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $lines;
    }

    private function sameHours(?string $saved, ?string $typed): bool
    {
        if ($saved === null || $typed === null) {
            return $saved === $typed;
        }

        return bccomp($saved, $typed, 2) === 0;
    }
}
