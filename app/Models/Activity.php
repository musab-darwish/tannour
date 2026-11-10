<?php

namespace App\Models;

use App\Enums\ActivityDescription;
use LogicException;
use Spatie\Activitylog\Models\Activity as BaseActivity;

/**
 * One entry of the activity log: who did what, when, and the values before
 * and after.
 *
 * Read-only once written. Refused here for code that goes through the
 * model, and by database triggers for anything else (see the
 * make_activity_log_append_only migration).
 */
class Activity extends BaseActivity
{
    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('سجل النشاطات للقراءة فقط: لا يُعدَّل.'));
        static::deleting(fn (): never => throw new LogicException('سجل النشاطات للقراءة فقط: لا يُحذف.'));
    }

    /**
     * The known action this entry records, if any.
     */
    public function action(): ?ActivityDescription
    {
        return ActivityDescription::tryFrom($this->description);
    }
}
