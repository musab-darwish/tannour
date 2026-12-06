<div class="mx-auto flex max-w-4xl flex-col gap-5">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <p class="text-ink-muted">من يعمل في المخبز وما أجر كل واحد اليوم. اضغط اسم العامل لتعديل بياناته أو تغيير أجره.</p>
        <x-button-link :href="route('workers.create')" class="shrink-0">عامل جديد</x-button-link>
    </div>

    @if ($workers->isEmpty())
        <div class="rounded-lg border border-dashed border-line bg-surface px-4 py-10 text-center text-ink-muted">
            لا يوجد عمال بعد. أضف أول عامل مع أجره.
        </div>
    @else
        <x-table>
            <thead>
                <tr>
                    <th scope="col">العامل</th>
                    <th scope="col">الوظيفة</th>
                    <th scope="col">الأجر اليوم</th>
                    <th scope="col">يُصرف</th>
                    <th scope="col">الحالة</th>
                    <th scope="col"><span class="sr-only">إجراءات</span></th>
                </tr>
            </thead>
            <tbody>
                @foreach ($workers as $worker)
                    @php($wage = $worker->wageOn($today))
                    <tr wire:key="worker-{{ $worker->id }}" @class(['transition-colors md:hover:bg-dough/60', 'opacity-60' => ! $worker->is_active])>
                        <td class="cell-title">
                            <a href="{{ route('workers.edit', $worker) }}" wire:navigate class="text-crust underline-offset-4 hover:underline">{{ $worker->name }}</a>
                        </td>
                        <td data-label="الوظيفة">{{ $worker->job }}</td>
                        <td data-label="الأجر اليوم">
                            @if ($wage)
                                <x-money :amount="$wage->amount" class="font-bold" />
                                <span class="text-sm text-ink-muted">{{ $wage->type->per() }}</span>
                            @else
                                {{-- Starts on a later day: no wage yet. --}}
                                <span class="text-ink-muted">يبدأ {{ $worker->started_on->translatedFormat('j F') }}</span>
                            @endif
                        </td>
                        <td data-label="يُصرف">{{ $worker->pay_frequency->label() }}</td>
                        <td data-label="الحالة">
                            @if ($worker->is_active)
                                <x-badge tone="success">يعمل</x-badge>
                            @else
                                <x-badge tone="neutral">متوقف</x-badge>
                            @endif
                        </td>
                        <td class="cell-actions">
                            <div class="flex gap-2 md:justify-end">
                                @if ($worker->is_active)
                                    <x-confirm
                                        :title="'إيقاف '.$worker->name.'؟'"
                                        message="لن يظهر في الحضور ولا في الرواتب الجديدة، ويبقى سجله وأجوره كما هي. يمكن إعادته لاحقاً."
                                        confirm-label="إيقاف"
                                        wire:click="setActive({{ $worker->id }}, false)"
                                    >
                                        <x-slot:trigger>
                                            <x-button variant="outline-danger" size="sm">إيقاف</x-button>
                                        </x-slot:trigger>
                                    </x-confirm>
                                @else
                                    <x-button variant="outline-success" size="sm" wire:click="setActive({{ $worker->id }}, true)">إعادة</x-button>
                                @endif
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif
</div>
