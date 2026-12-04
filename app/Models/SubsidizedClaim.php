<?php

namespace App\Models;

use App\Support\WorkDay;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Someone bought from an initiative that has a daily limit per person. Their
 * ID number is never stored: only its hash, keyed with the app's secret and
 * mixed with the initiative and the day, so it cannot be followed from one
 * day to the next. Deleted after a week (see routes/console.php).
 *
 * @property int $invoice_id
 * @property string $id_hash
 */
#[Fillable(['invoice_id', 'id_hash'])]
class SubsidizedClaim extends Model
{
    use MassPrunable;

    public const null UPDATED_AT = null;

    public static function hash(Initiative $initiative, string $personId): string
    {
        return hash_hmac('sha256', implode('|', [$initiative->id, WorkDay::today()->toDateString(), $personId]), config('app.key'));
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subWeek());
    }

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
