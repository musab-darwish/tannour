<?php

namespace App\Console\Commands;

use App\Enums\ActivityDescription;
use App\Livewire\Auth\Login;
use App\Models\User;
use App\Support\ActivityLog;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/**
 * Sets a new password from the server's command line.
 *
 * This is the way back in when the bakery owner forgets their password:
 * there is no email to send a reset link to, and no one above them to do
 * it from the users screen. Running it requires access to the server.
 */
#[Signature('app:reset-password')]
#[Description('Set a new password for an account (interactive)')]
class ResetPassword extends Command
{
    public function handle(): int
    {
        $username = User::normalizeUsername((string) $this->ask('اسم المستخدم'));
        $user = User::where('username', $username)->first();

        if (! $user) {
            $this->error('لا يوجد حساب بهذا الاسم.');

            return self::FAILURE;
        }

        $input = [
            // `secret` does not echo what is typed.
            'password' => (string) $this->secret('كلمة المرور الجديدة'),
            'password_confirmation' => (string) $this->secret('تأكيد كلمة المرور'),
        ];

        $validator = Validator::make($input, [
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        DB::transaction(function () use ($user, $input): void {
            // Typed by the person at the server, so it is not a temporary password.
            $user->update([
                'password' => $input['password'],
                'must_change_password' => false,
            ]);

            ActivityLog::record(ActivityDescription::UserPasswordReset, $user);
        });

        RateLimiter::clear(Login::accountThrottleKey($username));

        $this->info("تغيّرت كلمة مرور: {$username}");

        return self::SUCCESS;
    }
}
