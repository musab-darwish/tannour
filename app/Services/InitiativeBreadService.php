<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\Permission;
use App\Models\Initiative;
use App\Models\InitiativeBreadExit;
use App\Models\User;
use App\Support\ActivityLog;
use App\Support\DemoMode;
use App\Support\Numbers;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * An initiative's bread that leaves without being sold: given out for free,
 * with who received it and perhaps a photo, or spoiled. Never more than the
 * initiative's bread balance: its row stays locked until the record is
 * saved, so two people never give out the same bread.
 *
 * The photo arrives already checked by the screen (an image, PNG or JPG)
 * and is kept on the private disk under a random name.
 */
class InitiativeBreadService
{
    public const string PROOF_DISK = 'local';

    public const string PROOF_DIRECTORY = 'proofs';

    public function __construct(private readonly InitiativeBalanceService $balances) {}

    public function give(
        User $by,
        Initiative $initiative,
        string $weight,
        string $organization,
        string $location,
        string $receiver,
        string $requestToken,
        ?UploadedFile $proof = null,
    ): InitiativeBreadExit {
        Gate::forUser($by)->authorize(Permission::ManageInitiatives->value);

        if (! $initiative->distribution->isGiven()) {
            throw ValidationException::withMessages(['weight' => 'خبز هذه المبادرة للبيع المدعوم، لا للتوزيع المجاني.']);
        }

        if ($proof !== null) {
            DemoMode::refuse();
        }

        return $this->record($by, $initiative, $weight, $requestToken, [
            'organization' => $this->text($organization, 'organization', 'اكتب الجهة المستلمة', 120),
            'location' => $this->text($location, 'location', 'اكتب المخيم أو مركز الإيواء', 120),
            'receiver' => $this->text($receiver, 'receiver', 'اكتب اسم من استلم الخبز', 120),
        ], $proof);
    }

    public function spoil(User $by, Initiative $initiative, string $weight, string $reason, string $requestToken): InitiativeBreadExit
    {
        Gate::forUser($by)->authorize(Permission::ManageInitiatives->value);

        return $this->record($by, $initiative, $weight, $requestToken, [
            'waste_reason' => $this->text($reason, 'reason', 'اكتب سبب التلف', 300),
        ]);
    }

    /** Cancel one entered by mistake: its bread returns to the initiative's balance. */
    public function cancel(User $by, InitiativeBreadExit $exit, string $reason): InitiativeBreadExit
    {
        Gate::forUser($by)->authorize(Permission::ManageInitiatives->value);

        $reason = trim($reason);

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'اكتب سبب الإلغاء (من 5 أحرف حتى 500).']);
        }

        return DB::transaction(function () use ($by, $exit, $reason): InitiativeBreadExit {
            $exit = InitiativeBreadExit::query()->lockForUpdate()->findOrFail($exit->id);

            if ($exit->isCancelled()) {
                throw ValidationException::withMessages(['reason' => 'أُلغي هذا التسجيل من قبل.']);
            }

            $exit->update(['cancelled_at' => now(), 'cancelled_by' => $by->id, 'cancelled_reason' => $reason]);

            ActivityLog::record(ActivityDescription::InitiativeBreadCancelled, $exit->initiative, [
                'attributes' => [
                    'quantity' => $exit->bread_kg,
                    ...($exit->isWaste() ? [] : ['organization' => $exit->organization]),
                    'note' => $reason,
                ],
            ], causer: $by);

            return $exit;
        });
    }

    /**
     * @param  array{organization?: string, location?: string, receiver?: string, waste_reason?: string}  $details
     */
    private function record(User $by, Initiative $initiative, string $weight, string $requestToken, array $details, ?UploadedFile $proof = null): InitiativeBreadExit
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $requestToken) !== 1) {
            throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        $weight = Numbers::normalizeDigits(trim($weight));

        if (preg_match('/^\d{1,4}(\.\d{1,3})?$/', $weight) !== 1 || bccomp($weight, '0', 3) <= 0) {
            throw ValidationException::withMessages(['weight' => 'الوزن رقم أكبر من صفر حتى 9999.999 كغ، بثلاث خانات عشرية على الأكثر.']);
        }

        return DB::transaction(function () use ($by, $initiative, $weight, $requestToken, $details, $proof): InitiativeBreadExit {
            $initiative = Initiative::query()->lockForUpdate()->findOrFail($initiative->id);

            // The same request again: what it recorded the first time.
            $done = InitiativeBreadExit::query()
                ->where(['request_token' => $requestToken, 'recorded_by' => $by->id, 'initiative_id' => $initiative->id])
                ->first();

            if ($done !== null) {
                return $done;
            }

            $left = $this->balances->breadOf($initiative);

            if (bccomp($weight, $left, 3) > 0) {
                throw ValidationException::withMessages(['weight' => 'رصيد خبز المبادرة '.Numbers::trimDecimal($left).' كغ فقط.']);
            }

            $exit = InitiativeBreadExit::create([
                'initiative_id' => $initiative->id,
                'bread_kg' => $weight,
                ...$details,
                'proof_path' => $proof !== null ? $this->store($proof) : null,
                'recorded_by' => $by->id,
                'request_token' => $requestToken,
            ]);

            ActivityLog::record($exit->isWaste() ? ActivityDescription::InitiativeBreadSpoiled : ActivityDescription::InitiativeBreadGiven, $initiative, [
                'attributes' => $exit->isWaste()
                    ? ['quantity' => $weight, 'note' => $exit->waste_reason]
                    : ['quantity' => $weight, 'organization' => $exit->organization, 'location' => $exit->location, 'receiver' => $exit->receiver],
            ], causer: $by);

            return $exit;
        });
    }

    private function store(UploadedFile $proof): string
    {
        $path = $proof->store(self::PROOF_DIRECTORY, self::PROOF_DISK);

        // A record must not claim a photo that was never saved.
        return $path !== false ? $path : throw new RuntimeException('The proof photo could not be stored.');
    }

    private function text(string $value, string $field, string $message, int $max): string
    {
        $value = trim($value);

        if (mb_strlen($value) < 3 || mb_strlen($value) > $max) {
            throw ValidationException::withMessages([$field => "{$message} (من 3 أحرف حتى {$max})."]);
        }

        return $value;
    }
}
