<div class="mx-auto flex max-w-5xl flex-col gap-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-ink-muted">ما الذي يحق لكل دور أن يفعله.</p>

        <x-button-link :href="route('roles.create')" class="max-sm:w-full">دور جديد</x-button-link>
    </div>

    <x-table>
        <thead>
            <tr>
                <th scope="col">الدور</th>
                <th scope="col">الصلاحيات</th>
                <th scope="col">المستخدمون</th>
                <th scope="col"><span class="sr-only">إجراءات</span></th>
            </tr>
        </thead>
        <tbody>
            @foreach ($roles as $role)
                <tr wire:key="role-{{ $role['id'] }}" wire:transition class="transition-colors md:hover:bg-dough/60">
                    <td class="cell-title">
                        <div class="flex flex-wrap items-center gap-2">
                            <span>{{ $role['label'] }}</span>
                            @if ($role['isDefault'])
                                <x-badge>جاهز</x-badge>
                            @endif
                        </div>
                    </td>
                    <td data-label="الصلاحيات" class="tabular-nums">
                        {{ $role['isOwner'] ? 'كل الصلاحيات' : $role['permissionsCount'] }}
                    </td>
                    <td data-label="المستخدمون" class="tabular-nums">{{ $role['usersCount'] }}</td>
                    <td class="cell-actions">
                        <div class="flex gap-2 md:justify-end">
                            @if ($role['isOwner'])
                                <span class="py-2 text-sm text-ink-muted">ثابت لا يُعدَّل</span>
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
    </x-table>
</div>
