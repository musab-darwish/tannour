<?php

namespace App\Livewire\Activity;

use App\Enums\ActivityLogName;
use App\Enums\Permission;
use App\Models\Activity;
use App\Models\User;
use App\Support\ActivityEntry;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Throwable;

/**
 * The activity log, read-only: newest first, grouped by day, filterable.
 *
 * The filters live in the address bar (#[Url]), so a filtered view can be
 * bookmarked or sent to someone. Everything read from it is treated as
 * untrusted input: an unknown value is simply ignored.
 */
#[Title('سجل النشاطات')]
class Index extends Component
{
    use WithPagination;

    public const int PER_PAGE = 25;

    #[Url(as: 'area', except: '')]
    public string $area = '';

    #[Url(as: 'user', except: '')]
    public string $user = '';

    #[Url(as: 'from', except: '')]
    public string $from = '';

    #[Url(as: 'to', except: '')]
    public string $to = '';

    /**
     * Runs on every request — the first page load and every filter change —
     * so a permission removed while the page is open takes effect at once.
     */
    public function boot(): void
    {
        Gate::authorize(Permission::ViewActivityLog->value);
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['area', 'user', 'from', 'to'], true)) {
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset('area', 'user', 'from', 'to');
        $this->resetPage();
    }

    public function hasFilters(): bool
    {
        return $this->area !== '' || $this->user !== '' || $this->from !== '' || $this->to !== '';
    }

    public function render(): View
    {
        $page = $this->filtered(Activity::query())
            ->with(['causer', 'subject'])
            ->latest('id')
            ->paginate(self::PER_PAGE);

        return view('livewire.activity.index', [
            'page' => $page,
            'days' => $page->getCollection()
                ->map(fn (Activity $activity): ActivityEntry => new ActivityEntry($activity))
                ->groupBy(fn (ActivityEntry $entry): string => $entry->time()->toDateString()),
            'areas' => ActivityLogName::cases(),
            'people' => User::query()->orderBy('name')->pluck('name', 'id'),
        ]);
    }

    /**
     * Heading for a day of entries.
     */
    public function dayLabel(string $date): string
    {
        $day = Carbon::parse($date);

        return match (true) {
            $day->isToday() => 'اليوم',
            $day->isYesterday() => 'أمس',
            default => $day->translatedFormat('l j F Y'),
        };
    }

    /**
     * @param  Builder<Activity>  $query
     * @return Builder<Activity>
     */
    private function filtered(Builder $query): Builder
    {
        $area = ActivityLogName::tryFrom($this->area);
        $from = $this->parseDate($this->from);
        $to = $this->parseDate($this->to);

        return $query
            ->when($area, fn (Builder $q) => $q->where('log_name', $area->value))
            ->when(ctype_digit($this->user), fn (Builder $q) => $q
                ->where('causer_type', (new User)->getMorphClass())
                ->where('causer_id', (int) $this->user))
            ->when($from, fn (Builder $q) => $q->where('created_at', '>=', $from->startOfDay()))
            ->when($to, fn (Builder $q) => $q->where('created_at', '<=', $to->endOfDay()));
    }

    private function parseDate(string $value): ?Carbon
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        try {
            $date = Carbon::createFromFormat('!Y-m-d', $value);
        } catch (Throwable) {
            return null;
        }

        // Reject dates PHP would silently roll over, like 2026-02-31.
        return $date && $date->format('Y-m-d') === $value ? $date : null;
    }
}
