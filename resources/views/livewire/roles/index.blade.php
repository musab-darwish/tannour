<div class="mx-auto flex max-w-5xl flex-col gap-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-ink-muted">ما الذي يحق لكل دور أن يفعله.</p>

        <a
            href="{{ route('roles.create') }}"
            class="inline-flex items-center justify-center rounded-md bg-crust px-5 py-3 font-medium text-white transition-colors hover:bg-crust-hover"
        >
            دور جديد
        </a>
    </div>

    @if (session('status'))
        <p role="status" class="rounded-md bg-success-soft px-4 py-3 font-medium text-success-ink">{{ session('status') }}</p>
    @endif

    @error('role')
        <p role="alert" class="rounded-md bg-danger-soft px-4 py-3 font-medium text-danger-ink">{{ $message }}</p>
    @enderror

    <div class="overflow-x-auto rounded-lg border border-line bg-surface">
        <table class="w-full text-start">
            <thead class="border-b border-line text-sm text-ink-muted">
                <tr>
                    <th scope="col" class="px-4 py-3 text-start font-medium">الدور</th>
                    <th scope="col" class="px-4 py-3 text-start font-medium">الصلاحيات</th>
                    <th scope="col" class="px-4 py-3 text-start font-medium">المستخدمون</th>
                    <th scope="col" class="px-4 py-3"><span class="sr-only">إجراءات</span></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @foreach ($roles as $role)
                    <tr wire:key="role-{{ $role['id'] }}">
                        <td class="px-4 py-3">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-medium">{{ $role['label'] }}</span>
                                @if ($role['isDefault'])
                                    <x-badge>جاهز</x-badge>
                                @endif
                            </div>
                        </td>
                        <td class="px-4 py-3 tabular-nums">
                            {{ $role['isOwner'] ? 'كل الصلاحيات' : $role['permissionsCount'] }}
                        </td>
                        <td class="px-4 py-3 tabular-nums">{{ $role['usersCount'] }}</td>
                        <td class="px-4 py-3">
                            <div class="flex justify-end gap-2">
                                @if ($role['isOwner'])
                                    <span class="text-sm text-ink-muted">ثابت لا يُعدَّل</span>
                                @else
                                    <a
                                        href="{{ route('roles.edit', $role['id']) }}"
                                        class="rounded-md border border-line px-3 py-2 text-sm font-medium hover:bg-wheat-soft"
                                    >
                                        تعديل
                                    </a>
                                @endif

                                @unless ($role['isDefault'])
                                    <button
                                        type="button"
                                        wire:click="delete({{ $role['id'] }})"
                                        wire:confirm="حذف دور {{ $role['label'] }} نهائياً؟"
                                        class="rounded-md border border-line px-3 py-2 text-sm font-medium text-danger-ink hover:bg-danger-soft"
                                    >
                                        حذف
                                    </button>
                                @endunless
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
