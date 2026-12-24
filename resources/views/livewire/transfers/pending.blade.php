<div class="mx-auto flex max-w-4xl flex-col gap-5">
    <p class="text-ink-muted">حوالات قالت المؤسسات إنها أرسلتها. افتح تطبيق البنك: ما وصل أكّده فيُسدَّد ما دُفع له، وما لن يصل ارفضه بسببه.</p>

    <div class="flex gap-2 max-sm:*:flex-1" role="tablist" aria-label="عرض التحويلات">
        <x-button :variant="$recent ? 'secondary' : 'primary'" size="sm" role="tab" :aria-selected="$recent ? 'false' : 'true'" wire:click="$set('show', 'pending')">بانتظار التأكيد</x-button>
        <x-button :variant="$recent ? 'primary' : 'secondary'" size="sm" role="tab" :aria-selected="$recent ? 'true' : 'false'" wire:click="$set('show', 'recent')">قُرّرت مؤخراً</x-button>
    </div>

    @if (! $recent)
        @forelse ($pending as $transfer)
            @php
                $spread = $transfer->invoices->reduce(fn (string $sum, $invoice): string => bcadd($sum, $invoice->pivot->amount, 2), '0.00');
                $credit = bcsub($transfer->amount, $spread, 2);
            @endphp
            <article wire:key="transfer-{{ $transfer->id }}" class="flex animate-fade-in flex-col gap-3 rounded-lg border border-line bg-surface p-4">
                <div class="flex flex-wrap items-start justify-between gap-x-3 gap-y-2">
                    <div class="min-w-0">
                        <p class="text-lg font-bold"><x-money :amount="$transfer->amount" /></p>
                        <p class="font-medium">{{ $transfer->customer?->name ?? 'بلا عميل' }}</p>
                    </div>
                    <x-badge tone="warning">{{ $transfer->received_at->diffInMinutes() < 1 ? 'الآن' : $transfer->received_at->diffForHumans() }}</x-badge>
                </div>

                <dl class="grid grid-cols-1 gap-x-4 gap-y-2 sm:grid-cols-2">
                    <div>
                        <dt class="text-sm text-ink-muted">الحوالة</dt>
                        <dd class="font-bold"><span dir="ltr">{{ $transfer->reference }}</span> <span class="font-normal text-ink-muted">· {{ $transfer->transferMethod?->name }}</span></dd>
                    </div>
                    <div>
                        <dt class="text-sm text-ink-muted">سجّلها</dt>
                        <dd>{{ $transfer->receivedBy->name }}، <span class="tabular-nums">{{ $transfer->received_at->translatedFormat('j F، H:i') }}</span></dd>
                    </div>
                    <div class="sm:col-span-2">
                        <dt class="text-sm text-ink-muted">لأجل</dt>
                        <dd class="flex flex-wrap gap-x-3 gap-y-1">
                            @foreach ($transfer->invoices as $invoice)
                                <a href="{{ route('invoices.show', $invoice) }}" wire:navigate class="text-crust underline-offset-4 hover:underline">
                                    فاتورة <span class="tabular-nums">{{ $invoice->number }}</span>: <x-money :amount="$invoice->pivot->amount" />
                                </a>
                            @endforeach
                            @if ($transfer->order)
                                <span>دفعة مقدمة للطلب #<span class="tabular-nums">{{ $transfer->order_id }}</span></span>
                            @endif
                            @if (bccomp($credit, '0', 2) > 0 && ! $transfer->order)
                                <span>رصيد للمؤسسة: <x-money :amount="$credit" /></span>
                            @endif
                        </dd>
                    </div>
                </dl>

                @if ($rejectingId === $transfer->id)
                    {{-- Never arriving: why, before it is final. --}}
                    <div class="flex animate-fade-in flex-col gap-3 rounded-md border border-danger/40 bg-danger-soft/40 p-3 sm:p-4">
                        <x-form.input name="rejectReason" label="لماذا لن تصل؟" autocomplete="off" placeholder="مثلاً: لا يوجد تحويل بهذا الرقم في كشف البنك" hint="ارفض فقط ما تأكدت أنه لن يصل (رقم خطأ أو حوالة غير موجودة). المتأخرة اتركها معلّقة: الرقم المرفوض لا يُستخدم مرة أخرى." autofocus />
                        <div class="flex flex-wrap gap-2 max-sm:*:flex-1">
                            <x-confirm
                                :title="'رفض حوالة '.\App\Support\Money::display($transfer->amount).'؟'"
                                :message="'تتحرر الفواتير التي حجزتها، ويبقى الرقم '.$transfer->reference.' محجوزاً فلا يُقبل مرة أخرى. لا يمكن التراجع.'"
                                confirm-label="رفض الحوالة"
                                cancel-label="تراجع"
                                wire:click="reject"
                            >
                                <x-slot:trigger>
                                    <x-button variant="danger" size="sm">رفض الحوالة</x-button>
                                </x-slot:trigger>
                            </x-confirm>
                            <x-button variant="secondary" size="sm" wire:click="stopRejecting">تراجع</x-button>
                        </div>
                    </div>
                @else
                    <div class="flex flex-wrap gap-2 max-sm:*:flex-1">
                        <x-confirm
                            :title="'وصلت الحوالة؟'"
                            :message="'تأكد في تطبيق '.($transfer->transferMethod?->name ?? 'البنك').' من وصول '.\App\Support\Money::display($transfer->amount).' برقم '.$transfer->reference.($transfer->customer ? ' من '.$transfer->customer->name : '').'. بعد التأكيد يُسدَّد بها ما دُفعت له.'"
                            confirm-label="نعم، وصلت"
                            cancel-label="تراجع"
                            tone="neutral"
                            wire:click="confirm({{ $transfer->id }})"
                        >
                            <x-slot:trigger>
                                <x-button variant="outline-success" size="sm">وصلت</x-button>
                            </x-slot:trigger>
                        </x-confirm>
                        <x-button variant="outline-danger" size="sm" wire:click="startRejecting({{ $transfer->id }})">لم تصل</x-button>
                    </div>
                @endif
            </article>
        @empty
            <p class="rounded-lg border border-dashed border-line bg-surface px-4 py-6 text-center text-ink-muted">لا حوالات بانتظار التأكيد.</p>
        @endforelse
    @else
        @if ($decided->isEmpty())
            <p class="rounded-lg border border-dashed border-line bg-surface px-4 py-6 text-center text-ink-muted">لم تُقرَّر حوالات في آخر {{ \App\Support\Arabic::count(\App\Livewire\Transfers\Pending::RECENT_DAYS, 'يوم', 'يومين', 'أيام', 'يوماً') }}.</p>
        @else
            <ul class="flex flex-col divide-y divide-line rounded-lg border border-line bg-surface px-4">
                @foreach ($decided as $transfer)
                    <li wire:key="decided-{{ $transfer->id }}" class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-3">
                        <p class="min-w-0">
                            <span class="font-bold"><x-money :amount="$transfer->amount" /></span>
                            <span>{{ $transfer->customer?->name }}</span>
                            <span class="text-sm text-ink-muted"><span dir="ltr">{{ $transfer->reference }}</span> · {{ $transfer->transferMethod?->name }}</span>
                        </p>
                        <x-badge :tone="$transfer->status->tone()">{{ $transfer->status->label() }}</x-badge>
                        <p class="basis-full text-sm text-ink-muted">
                            @if ($transfer->status === \App\Enums\PaymentStatus::Rejected)
                                رفضها {{ $transfer->rejectedBy?->name }}، <span class="tabular-nums">{{ $transfer->rejected_at?->translatedFormat('j F، H:i') }}</span>: {{ $transfer->rejected_reason }}
                            @else
                                أكّدها {{ $transfer->confirmedBy?->name }}، <span class="tabular-nums">{{ $transfer->confirmed_at?->translatedFormat('j F، H:i') }}</span>
                            @endif
                        </p>
                    </li>
                @endforeach
            </ul>

            <x-pagination :paginator="$decided" />
        @endif
    @endif
</div>
