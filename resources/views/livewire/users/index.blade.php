<div class="mx-auto flex max-w-5xl flex-col gap-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-ink-muted">من يدخل النظام، وبأي دور.</p>

        <x-button-link :href="route('users.create')" class="max-sm:w-full">مستخدم جديد</x-button-link>
    </div>

    <x-table>
        <thead>
            <tr>
                <th scope="col">الاسم</th>
                <th scope="col">اسم المستخدم</th>
                <th scope="col">الجوال</th>
                <th scope="col">الأدوار</th>
                <th scope="col">الحالة</th>
                <th scope="col"><span class="sr-only">إجراءات</span></th>
            </tr>
        </thead>
        <tbody>
            @foreach ($users as $user)
                {{-- `wire:transition`: when the list changes, each row animates on its own. --}}
                <tr wire:key="user-{{ $user->id }}" wire:transition class="transition-colors md:hover:bg-dough/60">
                    <td class="cell-title">
                        {{ $user->name }}
                        @if ($user->is(auth()->user()))
                            <span class="ms-1.5 text-sm font-normal text-ink-muted">(حسابك)</span>
                        @endif
                    </td>
                    <td data-label="اسم المستخدم"><span dir="ltr">{{ $user->username }}</span></td>
                    <td data-label="الجوال"><span dir="ltr" class="tabular-nums">{{ $user->phone ?? '—' }}</span></td>
                    <td data-label="الأدوار">
                        <div class="flex flex-wrap justify-end gap-1.5 md:justify-start">
                            @forelse ($user->roles as $role)
                                <x-badge>{{ \App\Enums\DefaultRole::labelFor($role->name) }}</x-badge>
                            @empty
                                <span class="text-sm text-ink-muted">بلا دور</span>
                            @endforelse
                        </div>
                    </td>
                    <td data-label="الحالة">
                        @if ($user->is_active)
                            <x-badge tone="success">فعّال</x-badge>
                        @else
                            <x-badge tone="danger">موقوف</x-badge>
                        @endif
                    </td>
                    <td class="cell-actions">
                        <div class="flex gap-2 md:justify-end">
                            <x-button-link :href="route('users.edit', $user)" variant="secondary" size="sm">تعديل</x-button-link>

                            @if ($user->is(auth()->user()))
                                {{-- Nobody deactivates their own account (the service refuses it): no button that always fails. --}}
                            @elseif ($user->is_active)
                                <x-confirm
                                    :title="'إيقاف حساب '.$user->name.'؟'"
                                    message="لن يستطيع الدخول حتى تعيد تفعيله، وتبقى سجلاته كما هي."
                                    confirm-label="إيقاف الحساب"
                                    wire:click="setActive({{ $user->id }}, false)"
                                >
                                    <x-slot:trigger>
                                        <x-button variant="outline-danger" size="sm">إيقاف</x-button>
                                    </x-slot:trigger>
                                </x-confirm>
                            @else
                                <x-button variant="outline-success" size="sm" wire:click="setActive({{ $user->id }}, true)">
                                    تفعيل
                                </x-button>
                            @endif
                        </div>
                    </td>
                </tr>
            @endforeach
        </tbody>
    </x-table>
</div>
