<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\Permission;
use App\Enums\StockDirection;
use App\Enums\StockMovementType;
use App\Models\Initiative;
use App\Models\InitiativeReceipt;
use App\Models\Material;
use App\Models\User;
use App\Support\ActivityLog;
use App\Support\Numbers;
use App\Support\WorkDay;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * What arrives from sponsors. A material goes into stock in the same
 * operation; money is recorded for the sponsor's report only, and never
 * enters a drawer. Only what really arrived is recorded.
 *
 * The request token works as in a sale: the same request twice records it
 * once.
 */
class InitiativeReceiptService
{
    public function __construct(
        private readonly StockService $stock,
        private readonly InitiativeBalanceService $balances,
    ) {}

    /**
     * @param  ?Material  $material  null: $quantity is an amount of money
     */
    public function receive(User $by, Initiative $initiative, ?Material $material, string $quantity, string $requestToken, string $notes = ''): InitiativeReceipt
    {
        Gate::forUser($by)->authorize(Permission::ManageInitiatives->value);

        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $requestToken) !== 1) {
            throw ValidationException::withMessages(['request' => 'طلب غير صالح. أعد تحميل الصفحة.']);
        }

        $quantity = Numbers::normalizeDigits(trim($quantity));
        $notes = trim($notes);

        if (preg_match($material !== null ? '/^\d{1,6}(\.\d{1,3})?$/' : '/^\d{1,7}(\.\d{1,2})?$/', $quantity) !== 1 || bccomp($quantity, '0', 3) <= 0) {
            throw ValidationException::withMessages([
                'quantity' => $material !== null
                    ? 'الكمية رقم أكبر من صفر، بثلاث خانات عشرية على الأكثر.'
                    : 'المبلغ رقم أكبر من صفر، بخانتين عشريتين على الأكثر.',
            ]);
        }

        if ($material !== null && ! $material->is_active) {
            throw ValidationException::withMessages(['material' => "{$material->name} موقوفة."]);
        }

        if (mb_strlen($notes) > 200) {
            throw ValidationException::withMessages(['notes' => 'الملاحظة 200 حرف على الأكثر.']);
        }

        try {
            return DB::transaction(function () use ($by, $initiative, $material, $quantity, $requestToken, $notes): InitiativeReceipt {
                $receipt = InitiativeReceipt::create([
                    'initiative_id' => $initiative->id,
                    'material_id' => $material?->id,
                    'quantity' => $material !== null ? $quantity : null,
                    'amount' => $material !== null ? null : $quantity,
                    'notes' => $notes === '' ? null : $notes,
                    'received_by' => $by->id,
                    'request_token' => $requestToken,
                ]);

                if ($material !== null) {
                    $this->stock->record($material, StockDirection::In, $quantity, StockMovementType::Donation, $by, $receipt);
                }

                ActivityLog::record(ActivityDescription::DonationReceived, $initiative, [
                    'attributes' => ['donation' => $receipt->label(), 'notes' => $receipt->notes],
                ], causer: $by);

                return $receipt;
            });
        } catch (UniqueConstraintViolationException $exception) {
            // The same request again: what it recorded the first time.
            return InitiativeReceipt::query()
                ->where(['request_token' => $requestToken, 'received_by' => $by->id, 'initiative_id' => $initiative->id])
                ->first() ?? throw $exception;
        }
    }

    /**
     * Cancel one entered by mistake. What it brought into stock goes back
     * out, so it is refused once the store no longer holds it, or once the
     * initiative's flour was baked. Money is refused once spent: by what is
     * left now, and by what was left on each day from its arrival, since
     * money that came later did not pay for what was spent before it.
     */
    public function cancel(User $by, InitiativeReceipt $receipt, string $reason): InitiativeReceipt
    {
        Gate::forUser($by)->authorize(Permission::ManageInitiatives->value);

        $reason = trim($reason);

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'اكتب سبب الإلغاء (من 5 أحرف حتى 500).']);
        }

        return DB::transaction(function () use ($by, $receipt, $reason): InitiativeReceipt {
            // The initiative first: no batch takes its flour meanwhile.
            $initiative = Initiative::query()->lockForUpdate()->findOrFail($receipt->initiative_id);
            $receipt = InitiativeReceipt::query()->lockForUpdate()->findOrFail($receipt->id);

            if ($receipt->isCancelled()) {
                throw ValidationException::withMessages(['reason' => 'أُلغي هذا الاستلام من قبل.']);
            }

            if ($receipt->material?->isFlour() && bccomp((string) $receipt->quantity, $this->balances->flourOf($initiative), 3) > 0) {
                throw ValidationException::withMessages(['reason' => 'خُبز من هذا الطحين، فلا يُلغى استلامه.']);
            }

            // Not once spent, nor once an expense dated before more money came
            // counted on it: no period of the initiative's report starts below zero.
            if ($receipt->amount !== null && bccomp((string) $receipt->amount, $this->balances->moneyFrom($initiative, WorkDay::of($receipt->created_at)), 2) > 0) {
                throw ValidationException::withMessages(['reason' => 'صُرف من هذا المال، فلا يُلغى استلامه قبل إلغاء مصاريفه.']);
            }

            if ($receipt->material !== null) {
                $this->stock->record($receipt->material, StockDirection::Out, (string) $receipt->quantity, StockMovementType::DonationCancelled, $by, $receipt);
            }

            $receipt->update(['cancelled_at' => now(), 'cancelled_by' => $by->id, 'cancelled_reason' => $reason]);

            ActivityLog::record(ActivityDescription::DonationCancelled, $receipt->initiative, [
                'attributes' => ['donation' => $receipt->label(), 'note' => $reason],
            ], causer: $by);

            return $receipt;
        });
    }

    /** Money received for an initiative. */
    public function moneyReceived(Initiative $initiative): string
    {
        return bcadd((string) InitiativeReceipt::query()->standing()->where('initiative_id', $initiative->id)->sum('amount'), '0', 2);
    }
}
