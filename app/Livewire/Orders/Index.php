<?php

namespace App\Livewire\Orders;

use App\Enums\OrderStatus;
use App\Enums\ToastType;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Order;
use App\Services\OrderService;
use App\Services\SettingsService;
use App\Support\Numbers;
use App\Support\WorkDay;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Institutions' orders, by when they are due. The open ones are grouped by
 * working day (late from an earlier day, today, tomorrow, later), so the
 * bakery sees at a glance what to bake for when; finished ones (delivered
 * or cancelled) are on their own tab, newest first.
 *
 * Whoever moves orders through the bakery does it from here, one step
 * forward or one back (a button pressed by mistake). Prices and totals
 * show only to whoever handles institution invoices, and so does
 * delivering: the weight handed over, a review of what the invoice will
 * say, then the invoice itself, opened to be printed for the driver.
 */
#[Title('طلبات المؤسسات')]
class Index extends Component
{
    use ShowsToasts, WithPagination;

    public const int PER_PAGE = 20;

    /** "open" (the default) or "closed". From the address bar: read as untrusted. */
    #[Url(as: 'show', except: 'open')]
    public string $show = 'open';

    /** The order being delivered. Only the server sets it, from an open order. */
    #[Locked]
    public ?int $deliveringId = null;

    /** Weighing first, then reviewing what the invoice will say. */
    #[Locked]
    public bool $reviewingDelivery = false;

    /** One per delivery opened: a double tap delivers once. */
    #[Locked]
    public string $deliveryToken = '';

    /** Kilos as typed, kept as text: never through a float. */
    public string $deliveredKg = '';

    /** Who took the bread, when known: someone from the institution came for it. */
    public string $recipientName = '';

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once.
     */
    public function boot(): void
    {
        Gate::authorize('viewAny', Order::class);
    }

    public function updatedShow(): void
    {
        $this->stopDelivering();
        $this->resetPage();
    }

    /**
     * Move an order one step. Both values come from the browser: an unknown
     * status opens nothing, and the service checks the rest.
     */
    public function move(int $orderId, string $status, OrderService $orders): void
    {
        Gate::authorize('updateStatus', Order::class);

        $target = OrderStatus::tryFrom($status);
        $order = Order::query()->find($orderId);

        if ($target === null || $order === null) {
            return;
        }

        if ($this->attempt(fn () => $orders->moveTo(auth()->user(), $order, $target))) {
            $this->toast("الطلب #{$order->id}: {$target->label()}.");
        }
    }

    /** Open the delivery of an order, its weight starting as what was asked. */
    public function startDelivering(int $orderId): void
    {
        Gate::authorize('manage', Order::class);

        $order = Order::query()->whereIn('status', OrderStatus::open())->find($orderId);

        if ($order === null) {
            $this->toast('الطلب لم يعد مفتوحاً.', ToastType::Error);

            return;
        }

        $this->resetValidation();
        $this->deliveringId = $order->id;
        $this->deliveredKg = Numbers::trimDecimal($order->weight_kg);
        $this->recipientName = '';
        $this->reviewingDelivery = false;
        $this->deliveryToken = (string) Str::uuid();
    }

    public function stopDelivering(): void
    {
        $this->resetValidation();
        $this->reset('deliveringId', 'deliveredKg', 'recipientName', 'reviewingDelivery', 'deliveryToken');
    }

    /** Check the weight, then show what the invoice will say before issuing it. */
    public function reviewDelivery(OrderService $orders): void
    {
        Gate::authorize('manage', Order::class);

        $order = $this->deliveringOrder();

        if ($order === null) {
            $this->stopDelivering();
            $this->toast('الطلب لم يعد مفتوحاً: سُلّم أو أُلغي من شاشة أخرى.', ToastType::Error);

            return;
        }

        $this->resetValidation();

        try {
            $orders->deliveryFigures($this->deliveredKg, $order->unit_price);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['deliveredKg' => $exception->validator->errors()->first()]);
        }

        $this->reviewingDelivery = true;
    }

    public function backToWeight(): void
    {
        $this->reviewingDelivery = false;
    }

    /** Issue the invoice, and open it: the driver takes it with the bread. */
    public function deliver(OrderService $orders): void
    {
        Gate::authorize('manage', Order::class);

        $order = $this->deliveringOrder();

        if ($order === null) {
            // Delivered or cancelled meanwhile, from another screen.
            $this->stopDelivering();
            $this->toast('الطلب لم يعد مفتوحاً: سُلّم أو أُلغي من شاشة أخرى.', ToastType::Error);

            return;
        }

        if (! $this->reviewingDelivery) {
            return;
        }

        try {
            $invoice = $orders->deliver(auth()->user(), $order, $this->deliveredKg, $this->deliveryToken, $this->recipientName);
        } catch (ValidationException $exception) {
            $errors = $exception->errors();

            if (isset($errors['recipient_name'])) {
                throw ValidationException::withMessages(['recipientName' => $errors['recipient_name']]);
            }

            if (isset($errors['weight_kg'])) {
                $this->reviewingDelivery = false;

                throw ValidationException::withMessages(['deliveredKg' => $errors['weight_kg']]);
            }

            // Delivered or cancelled meanwhile, from another screen.
            $this->stopDelivering();
            $this->toast($exception->validator->errors()->first(), ToastType::Error);

            return;
        }

        $this->toastAfterRedirect("سُلِّم الطلب #{$order->id}، وصدرت الفاتورة {$invoice->number} على {$order->customer->name}.");
        $this->redirectRoute('invoices.show', $invoice, navigate: true);
    }

    public function render(): View
    {
        $closed = $this->show === 'closed';

        return view('livewire.orders.index', [
            'closed' => $closed,
            'groups' => $closed ? collect() : $this->openGroups(),
            'finished' => $closed
                ? Order::query()
                    ->whereIn('status', [OrderStatus::Delivered, OrderStatus::Cancelled])
                    ->with(['customer', 'invoice'])
                    ->latest('deliver_at')
                    ->latest('id')
                    ->paginate(self::PER_PAGE)
                : null,
            'canManage' => Gate::allows('manage', Order::class),
            'canMove' => Gate::allows('updateStatus', Order::class),
            'review' => $this->deliveryReview(),
        ]);
    }

    /**
     * What the invoice will say, while reviewing a delivery.
     *
     * @return array{weight: string, total: string, difference: string, due_date: Carbon, transfer_accounts: int}|null
     */
    private function deliveryReview(): ?array
    {
        $order = $this->reviewingDelivery ? $this->deliveringOrder() : null;

        if ($order === null) {
            return null;
        }

        try {
            $figures = app(OrderService::class)->deliveryFigures($this->deliveredKg, $order->unit_price);
        } catch (ValidationException) {
            return null;
        }

        return [
            'weight' => $figures['weight'],
            'total' => $figures['total'],
            'difference' => bcsub($figures['weight'], $order->weight_kg, 3),
            'due_date' => today()->addDays($order->customer->paymentTermsDays()),
            'transfer_accounts' => count(app(SettingsService::class)->institutionIssuerSnapshot()['transfer_accounts']),
        ];
    }

    /** The order being delivered, while it is still open. */
    private function deliveringOrder(): ?Order
    {
        return $this->deliveringId !== null
            ? Order::query()->with('customer')->whereIn('status', OrderStatus::open())->find($this->deliveringId)
            : null;
    }

    /**
     * The open orders, soonest first, under the working day they are due.
     * Empty groups are left out.
     *
     * @return Collection<string, array{title: string, orders: EloquentCollection<int, Order>, kilos: string}>
     */
    private function openGroups(): Collection
    {
        $today = WorkDay::today();
        $todayStarts = WorkDay::start($today);
        $tomorrowStarts = WorkDay::end($today);
        $laterStarts = WorkDay::end($today->addDay());

        $orders = Order::query()
            ->whereIn('status', OrderStatus::open())
            ->with('customer')
            ->orderBy('deliver_at')
            ->orderBy('id')
            ->get();

        return collect([
            'late' => ['title' => 'متأخرة من أيام سابقة', 'orders' => $orders->filter(fn (Order $order): bool => $order->deliver_at->lt($todayStarts))],
            'today' => ['title' => 'اليوم', 'orders' => $orders->filter(fn (Order $order): bool => $order->deliver_at->gte($todayStarts) && $order->deliver_at->lt($tomorrowStarts))],
            'tomorrow' => ['title' => 'غداً', 'orders' => $orders->filter(fn (Order $order): bool => $order->deliver_at->gte($tomorrowStarts) && $order->deliver_at->lt($laterStarts))],
            'later' => ['title' => 'لاحقاً', 'orders' => $orders->filter(fn (Order $order): bool => $order->deliver_at->gte($laterStarts))],
        ])
            ->filter(fn (array $group): bool => $group['orders']->isNotEmpty())
            // What the bakery bakes for institutions that day, to plan the ovens.
            ->map(fn (array $group): array => [
                ...$group,
                'kilos' => $group['orders']->reduce(fn (string $sum, Order $order): string => bcadd($sum, $order->weight_kg, 3), '0'),
            ]);
    }
}
