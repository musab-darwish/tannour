<?php

namespace App\Livewire\Orders;

use App\Enums\OrderStatus;
use App\Livewire\Concerns\ShowsToasts;
use App\Models\Order;
use App\Services\OrderService;
use App\Support\WorkDay;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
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
 * show only to whoever handles institution invoices.
 */
#[Title('طلبات المؤسسات')]
class Index extends Component
{
    use ShowsToasts, WithPagination;

    public const int PER_PAGE = 20;

    /** "open" (the default) or "closed". From the address bar: read as untrusted. */
    #[Url(as: 'show', except: 'open')]
    public string $show = 'open';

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

    public function render(): View
    {
        $closed = $this->show === 'closed';

        return view('livewire.orders.index', [
            'closed' => $closed,
            'groups' => $closed ? collect() : $this->openGroups(),
            'finished' => $closed
                ? Order::query()
                    ->whereIn('status', [OrderStatus::Delivered, OrderStatus::Cancelled])
                    ->with('customer')
                    ->latest('deliver_at')
                    ->latest('id')
                    ->paginate(self::PER_PAGE)
                : null,
            'canManage' => Gate::allows('manage', Order::class),
            'canMove' => Gate::allows('updateStatus', Order::class),
        ]);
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
