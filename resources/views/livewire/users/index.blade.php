<div class="mx-auto flex max-w-5xl flex-col gap-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-ink-muted">من يدخل النظام، وبأي دور.</p>

        <x-button-link :href="route('users.create')">مستخدم جديد</x-button-link>
    </div>

    <div class="overflow-x-auto rounded-lg border border-line bg-surface">
        <table class="w-full text-start">
            <thead class="border-b border-line text-sm text-ink-muted">
                <tr>
                    <th scope="col" class="px-4 py-3 text-start font-medium">الاسم</th>
                    <th scope="col" class="px-4 py-3 text-start font-medium">اسم المستخدم</th>
                    <th scope="col" class="px-4 py-3 text-start font-medium">الجوال</th>
                    <th scope="col" class="px-4 py-3 text-start font-medium">الأدوار</th>
                    <th scope="col" class="px-4 py-3 text-start font-medium">الحالة</th>
                    <th scope="col" class="px-4 py-3"><span class="sr-only">إجراءات</span></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @foreach ($users as $user)
                    {{-- `wire:transition`: when the list changes, each row animates on its own. --}}
                    <tr wire:key="user-{{ $user->id }}" wire:transition class="transition-colors hover:bg-dough/60">
                        <td class="px-4 py-3 font-medium">{{ $user->name }}</td>
                        <td class="px-4 py-3" dir="ltr">{{ $user->username }}</td>
                        <td class="px-4 py-3 tabular-nums" dir="ltr">{{ $user->phone ?? '—' }}</td>
                        <td class="px-4 py-3">
                            <div class="flex flex-wrap gap-1.5">
                                @forelse ($user->roles as $role)
                                    <x-badge>{{ \App\Enums\DefaultRole::labelFor($role->name) }}</x-badge>
                                @empty
                                    <span class="text-sm text-ink-muted">بلا دور</span>
                                @endforelse
                            </div>
                        </td>
                        <td class="px-4 py-3">
                            @if ($user->is_active)
                                <x-badge tone="success">فعّال</x-badge>
                            @else
                                <x-badge tone="danger">موقوف</x-badge>
                            @endif
                        </td>
                        <td class="px-4 py-3">
                            <div class="flex justify-end gap-2">
                                <x-button-link :href="route('users.edit', $user)" variant="secondary" size="sm">تعديل</x-button-link>

                                @if ($user->is_active)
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
                                    <x-button
                                        variant="outline-success"
                                        size="sm"
                                        wire:click="setActive({{ $user->id }}, true)"
                                    >
                                        تفعيل
                                    </x-button>
                                @endif
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
