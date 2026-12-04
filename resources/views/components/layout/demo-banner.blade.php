{{-- On the demo site only: what this is, and the way to another role. --}}
@if (\App\Support\DemoMode::on())
    <div class="flex flex-wrap items-center justify-center gap-x-4 gap-y-1 bg-wheat-soft px-4 py-2 text-center text-sm">
        <p><span class="font-bold">نسخة عرض.</span> جرّب بحرية: البيانات وهمية، وتُعاد كل 6 ساعات.</p>

        @auth
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="font-bold text-crust underline underline-offset-4 hover:text-crust-hover">جرّب دوراً آخر</button>
            </form>
        @endauth
    </div>
@endif
