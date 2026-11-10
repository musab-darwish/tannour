<?php

namespace App\Support;

use App\Enums\ToastType;

/**
 * Toasts that must survive a redirect.
 *
 * They are flashed to the session, and the next page hands them to the
 * toast region (see components/toasts.blade.php). For a toast on the page
 * the user is already on, a Livewire component dispatches a `toast` browser
 * event instead (see App\Livewire\Concerns\ShowsToasts).
 */
class Toast
{
    public const string SESSION_KEY = 'toasts';

    public static function flash(string $message, ToastType $type = ToastType::Success): void
    {
        $toasts = session()->get(self::SESSION_KEY, []);
        $toasts[] = ['message' => $message, 'type' => $type->value];

        session()->flash(self::SESSION_KEY, $toasts);
    }

    /**
     * Toasts waiting to be shown on this page.
     *
     * @return list<array{message: string, type: string}>
     */
    public static function pending(): array
    {
        return session()->get(self::SESSION_KEY, []);
    }
}
