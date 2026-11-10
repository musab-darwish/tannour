<div class="mx-auto flex min-h-screen max-w-md flex-col items-center justify-center gap-6 p-6 text-center">
    <div>
        <h1 class="text-5xl font-bold">{{ config('app.name') }}</h1>
        <p class="mt-2 text-stone-600">نظام إدارة المخبز البلدي</p>
    </div>

    <dl class="w-full divide-y divide-stone-200 rounded-xl border border-stone-200 bg-white text-start">
        <div class="flex justify-between gap-4 p-4">
            <dt class="text-stone-600">اليوم</dt>
            <dd class="font-medium">{{ $today }}</dd>
        </div>
        <div class="flex justify-between gap-4 p-4">
            <dt class="text-stone-600">الوقت</dt>
            <dd class="font-medium">{{ $time }} <span class="text-stone-500">({{ $timezone }})</span></dd>
        </div>
        <div class="flex justify-between gap-4 p-4">
            <dt class="text-stone-600">عدد الضغطات</dt>
            <dd class="font-medium" data-test="clicks">{{ $clicks }}</dd>
        </div>
    </dl>

    <button
        type="button"
        wire:click="increment"
        class="w-full rounded-xl bg-stone-800 px-6 py-4 text-lg font-medium text-white hover:bg-stone-900"
    >
        تجربة Livewire
    </button>
</div>
