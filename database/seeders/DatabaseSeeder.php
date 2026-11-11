<?php

namespace Database\Seeders;

use App\Enums\DefaultRole;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Development sign-in for the seeded bakery owner.
     * These are demo values for local use only — never seed them in production.
     */
    public const string OWNER_USERNAME = 'owner';

    public const string OWNER_PASSWORD = 'password';

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([RolesAndPermissionsSeeder::class, TransferMethodSeeder::class]);

        // The demo owner has a publicly known password. On a real server the
        // first owner is created with `php artisan app:create-owner` instead.
        if (app()->isProduction()) {
            return;
        }

        User::factory()->create([
            'name' => 'صاحب المخبز',
            'username' => self::OWNER_USERNAME,
            'password' => self::OWNER_PASSWORD,
        ])->assignRole(DefaultRole::Owner);

        $this->call([PriceSeeder::class, CustomerSeeder::class]);
    }
}
