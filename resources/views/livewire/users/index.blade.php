<div class="mx-auto flex max-w-5xl flex-col gap-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-ink-muted">من يدخل النظام، وبأي دور.</p>

        <a
            href="{{ route('users.create') }}"
            class="inline-flex items-center justify-center rounded-md bg-crust px-5 py-3 font-medium text-white transition-colors hover:bg-crust-hover"
        >
            مستخدم جديد
        </a>
    </div>

    @if (session('status'))
        <p role="status" class="rounded-md bg-success-soft px-4 py-3 font-medium text-success-ink">{{ session('status') }}</p>
    @endif

    @foreach (['is_active', 'roles'] as $errorKey)
        @error($errorKey)
            <p role="alert" class="rounded-md bg-danger-soft px-4 py-3 font-medium text-danger-ink">{{ $message }}</p>
        @enderror
    @endforeach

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
                    <tr wire:key="user-{{ $user->id }}">
                        <td class="px-4 py-3 font-medium">{{ $user->name }}</td>
                        <td class="px-4 py-3" dir="ltr">{{ $user->username }}</td>
                        <td class="px-4 py-3 tabular-nums" dir="ltr">{{ $user->phone ?? "—" }}</td>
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
                                <a
                                    href="{{ route('users.edit', $user) }}"
                                    class="rounded-md border border-line px-3 py-2 text-sm font-medium hover:bg-wheat-soft"
                                >
                                    تعديل
                                </a>

                                @if ($user->is_active)
                                    <button
                                        type="button"
                                        wire:click="setActive({{ $user->id }}, false)"
                                        wire:confirm="إيقاف حساب {{ $user->name }}؟ لن يستطيع الدخول حتى تعيد تفعيله."
                                        class="rounded-md border border-line px-3 py-2 text-sm font-medium text-danger-ink hover:bg-danger-soft"
                                    >
                                        إيقاف
                                    </button>
                                @else
                                    <button
                                        type="button"
                                        wire:click="setActive({{ $user->id }}, true)"
                                        class="rounded-md border border-line px-3 py-2 text-sm font-medium text-success-ink hover:bg-success-soft"
                                    >
                                        تفعيل
                                    </button>
                                @endif
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
