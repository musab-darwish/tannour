<?php

namespace App\Console\Commands;

use App\Enums\DefaultRole;
use App\Models\User;
use App\Rules\Username;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Creates a bakery owner from the server's command line.
 *
 * This is how the first account comes to exist on a real server: the owner
 * types a password only they know, and nothing with a known password is
 * ever seeded. Running it requires access to the server itself.
 */
#[Signature('app:create-owner')]
#[Description('Create a bakery owner account (interactive)')]
class CreateOwner extends Command
{
    public function handle(): int
    {
        $input = [
            'name' => trim((string) $this->ask('الاسم')),
            'username' => User::normalizeUsername((string) $this->ask('اسم المستخدم للدخول')),
            // `secret` does not echo what is typed.
            'password' => (string) $this->secret('كلمة المرور'),
            'password_confirmation' => (string) $this->secret('تأكيد كلمة المرور'),
        ];

        $validator = Validator::make($input, [
            'name' => ['required', 'string', 'max:100'],
            'username' => ['required', new Username, Rule::unique('users', 'username')],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        DB::transaction(function () use ($input): void {
            // Make sure the roles exist (first run on a fresh database).
            $this->callSilently('db:seed', ['--class' => RolesAndPermissionsSeeder::class, '--force' => true]);

            User::create([
                'name' => $input['name'],
                'username' => $input['username'],
                'password' => $input['password'],
            ])->assignRole(DefaultRole::Owner);
        });

        $this->info("أُنشئ حساب صاحب المخبز: {$input['username']}");

        return self::SUCCESS;
    }
}
