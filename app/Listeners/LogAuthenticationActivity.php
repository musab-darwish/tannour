<?php

namespace App\Listeners;

use App\Enums\ActivityDescription;
use App\Models\User;
use App\Support\ActivityLog;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;

/**
 * Writes sign-ins, sign-outs and failed attempts to the activity log, with
 * the device's IP address (added by App\Support\ActivityLog).
 *
 * Laravel finds the handle* methods by their event type, so no manual
 * registration is needed.
 */
class LogAuthenticationActivity
{
    public function handleLogin(Login $event): void
    {
        if ($event->user instanceof User) {
            ActivityLog::record(ActivityDescription::SignedIn, $event->user, causer: $event->user);
        }
    }

    public function handleLogout(Logout $event): void
    {
        if ($event->user instanceof User) {
            ActivityLog::record(ActivityDescription::SignedOut, $event->user, causer: $event->user);
        }
    }

    /**
     * Only the username that was typed is kept. The event also carries the
     * password that was tried; it is never written anywhere.
     */
    public function handleFailed(Failed $event): void
    {
        ActivityLog::record(
            ActivityDescription::SignInFailed,
            $event->user instanceof User ? $event->user : null,
            properties: ['username' => (string) ($event->credentials['username'] ?? '')],
        );
    }
}
