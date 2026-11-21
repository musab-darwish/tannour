<?php

namespace App\Livewire\Transfers;

use App\Enums\PaymentKind;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\Permission;
use App\Enums\ToastType;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Payment;
use App\Services\PaymentService;
use App\Support\Money;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Transfers institutions said they sent, waiting for someone to check the
 * bank: "arrived" settles what they were for, "never arrived" frees it,
 * with a reason. Oldest first. A second tab shows what was decided in the
 * last week, for whoever is asked about it later.
 */
#[Title('تحويلات بانتظار التأكيد')]
class Pending extends Component
{
    use ShowsToasts, WithPagination;

    public const int PER_PAGE = 20;

    public const int RECENT_DAYS = 7;

    /** "pending" (the default) or "recent". From the address bar: read as untrusted. */
    #[Url(as: 'show', except: 'pending')]
    public string $show = 'pending';

    /** The transfer whose rejection is being written. Only the server sets it. */
    #[Locked]
    public ?int $rejectingId = null;

    public string $rejectReason = '';

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once. The service checks it again.
     */
    public function boot(): void
    {
        Gate::authorize(Permission::ConfirmTransfers->value);
    }

    public function updatedShow(): void
    {
        $this->stopRejecting();
        $this->resetPage();
    }

    /** It arrived: it settles what it was for. */
    public function confirm(int $paymentId, PaymentService $payments): void
    {
        $payment = $this->pending($paymentId);

        if ($payment !== null && $this->attempt(fn () => $payments->confirm($payment, auth()->user()))) {
            $this->toast('أُكّدت حوالة '.Money::display($payment->amount).($payment->customer !== null ? " من {$payment->customer->name}" : '').'.');
            $this->dispatch('transfers-decided');
        }
    }

    public function startRejecting(int $paymentId): void
    {
        if ($this->pending($paymentId) !== null) {
            $this->resetValidation();
            $this->rejectReason = '';
            $this->rejectingId = $paymentId;
        }
    }

    public function stopRejecting(): void
    {
        $this->resetValidation();
        $this->reset('rejectingId', 'rejectReason');
    }

    /** It will never arrive: it frees what it held, with why. */
    public function reject(PaymentService $payments): void
    {
        $payment = $this->rejectingId !== null ? $this->pending($this->rejectingId) : null;

        if ($payment === null) {
            $this->stopRejecting();

            return;
        }

        try {
            $payments->reject($payment, auth()->user(), $this->rejectReason);
        } catch (ValidationException $exception) {
            $errors = $exception->errors();

            if (isset($errors['reason'])) {
                throw ValidationException::withMessages(['rejectReason' => $errors['reason']]);
            }

            // Decided meanwhile, from another screen.
            $this->stopRejecting();
            $this->toast($exception->validator->errors()->first(), ToastType::Error);

            return;
        }

        $this->stopRejecting();
        $this->toast('رُفضت حوالة '.Money::display($payment->amount).'، وتحررت فواتيرها.', ToastType::Warning);
        $this->dispatch('transfers-decided');
    }

    public function render(): View
    {
        $transfers = Payment::query()
            ->where('kind', PaymentKind::Payment)
            ->where('method', PaymentMethod::Transfer)
            ->with(['customer', 'transferMethod', 'receivedBy', 'order', 'invoices']);

        $recent = $this->show === 'recent';

        return view('livewire.transfers.pending', [
            'recent' => $recent,
            'pending' => $recent ? collect() : (clone $transfers)->where('status', PaymentStatus::Pending)->orderBy('received_at')->orderBy('id')->get(),
            'decided' => $recent
                ? (clone $transfers)
                    ->with(['confirmedBy', 'rejectedBy'])
                    ->where(fn ($decided) => $decided
                        // Confirmed later than recorded: it had waited for someone.
                        ->where(fn ($confirmed) => $confirmed->where('status', PaymentStatus::Confirmed)->whereColumn('confirmed_at', '>', 'received_at')->where('confirmed_at', '>=', now()->subDays(self::RECENT_DAYS)))
                        ->orWhere(fn ($rejected) => $rejected->where('status', PaymentStatus::Rejected)->where('rejected_at', '>=', now()->subDays(self::RECENT_DAYS))))
                    ->orderByRaw('COALESCE(rejected_at, confirmed_at) DESC')
                    ->orderByDesc('id')
                    ->paginate(self::PER_PAGE)
                : null,
        ]);
    }

    /** A transfer still waiting, or nothing: the id comes from the browser. */
    private function pending(int $paymentId): ?Payment
    {
        $payment = Payment::query()
            ->where('kind', PaymentKind::Payment)
            ->where('status', PaymentStatus::Pending)
            ->with('customer')
            ->find($paymentId);

        if ($payment === null) {
            $this->toast('هذه الحوالة لم تعد بانتظار التأكيد.', ToastType::Error);
        }

        return $payment;
    }
}
