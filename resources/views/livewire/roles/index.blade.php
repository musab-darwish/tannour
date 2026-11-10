<div class="mx-auto flex max-w-5xl flex-col gap-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-ink-muted">ما الذي يحق لكل دور أن يفعله.</p>

        <x-button-link :href="route('roles.create')">دور جديد</x-button-link>
    </div>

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
                    <tr wire:key="role-{{ $role['id'] }}" wire:transition class="transition-colors hover:bg-dough/60">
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
                                    <x-button-link :href="route('roles.edit', $role['id'])" variant="secondary" size="sm">تعديل</x-button-link>
                                @endif

                                @unless ($role['isDefault'])
                                    <x-confirm
                                        :title="'حذف دور '.$role['label'].'؟'"
                                        message="يُحذف الدور نهائياً. لا يُحذف دور ما زال مستخدمون يحملونه."
                                        confirm-label="حذف الدور"
                                        wire:click="delete({{ $role['id'] }})"
                                    >
                                        <x-slot:trigger>
                                            <x-button variant="outline-danger" size="sm">حذف</x-button>
                                        </x-slot:trigger>
                                    </x-confirm>
                                @endunless
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
