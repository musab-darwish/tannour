<?php

namespace App\Livewire\Transfers;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The number beside "transfers waiting" in the sidebar: how many wait for
 * someone to check the bank. Counted again as soon as one is decided on
 * the transfers page, not only on the next page load. The sidebar shows it
 * only to whoever confirms transfers; it holds no data of its own.
 */
class WaitingCount extends Component
{
    #[On('transfers-decided')]
    public function refreshCount(): void {}

    public function render(): View
    {
        return view('livewire.transfers.waiting-count', [
            'waiting' => Payment::query()->where('status', PaymentStatus::Pending)->count(),
        ]);
    }
}
