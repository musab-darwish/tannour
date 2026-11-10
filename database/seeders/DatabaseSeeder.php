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
    public const string OWNER_PHONE = '0599000001';

    public const string OWNER_PASSWORD = 'password';

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call(RolesAndPermissionsSeeder::class);

        User::factory()->create([
            'name' => 'صاحب المخبز',
            'phone' => self::OWNER_PHONE,
            'password' => self::OWNER_PASSWORD,
        ])->assignRole(DefaultRole::Owner);
    }
}
