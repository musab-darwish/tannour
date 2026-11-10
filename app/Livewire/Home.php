<?php

namespace App\Livewire;

use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * Temporary landing page that proves the stack works end to end:
 * Arabic RTL layout, Tailwind styles, local time, and a Livewire round trip.
 */
class Home extends Component
{
    public int $clicks = 0;

    public function increment(): void
    {
        $this->clicks++;
    }

    public function render(): View
    {
        return view('livewire.home', [
            'today' => now()->translatedFormat('l j F Y'),
            'time' => now()->format('H:i'),
            'timezone' => config('app.timezone'),
        ]);
    }
}
