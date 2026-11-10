<?php

namespace App\Livewire\Concerns;

use App\Enums\ToastType;
use App\Support\Toast;
use Closure;
use Illuminate\Validation\ValidationException;

/**
 * Feedback for Livewire components, as toast notifications.
 */
trait ShowsToasts
{
    /**
     * Show a toast on the page the user is on (no reload).
     */
    protected function toast(string $message, ToastType $type = ToastType::Success): void
    {
        $this->dispatch('toast', message: $message, type: $type->value);
    }

    /**
     * Keep a toast for the next page. Use it right before a redirect:
     * an event dispatched now would be lost when the page changes.
     */
    protected function toastAfterRedirect(string $message, ToastType $type = ToastType::Success): void
    {
        Toast::flash($message, $type);
    }

    /**
     * Run an action from a list or a button, where there is no form field to
     * attach an error to. A business rule it breaks is shown as an error toast.
     *
     * @return bool whether the action went through
     */
    protected function attempt(Closure $action): bool
    {
        try {
            $action();

            return true;
        } catch (ValidationException $exception) {
            $this->toast($exception->validator->errors()->first(), ToastType::Error);

            return false;
        }
    }
}
