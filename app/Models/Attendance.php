<?php

namespace App\Models;

use App\Enums\AttendanceStatus;
use App\Support\Numbers;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A worker's working day. Written only through AttendanceService, which
 * logs each saved sheet as one entry (who changed what, old and new).
 *
 * @property int $worker_id
 * @property CarbonImmutable $work_day
 * @property AttendanceStatus $status
 * @property ?string $hours
 * @property int $recorded_by
 */
#[Fillable(['worker_id', 'work_day', 'status', 'hours', 'recorded_by'])]
class Attendance extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'work_day' => 'immutable_date',
            'status' => AttendanceStatus::class,
            'hours' => 'decimal:2',
        ];
    }

    /** "نصف يوم، 4 ساعات". */
    public function label(): string
    {
        return $this->status->label().($this->hours === null ? '' : '، '.Numbers::trimDecimal($this->hours).' ساعة');
    }

    /**
     * @return BelongsTo<Worker, $this>
     */
    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
