<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\Permission;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DatabaseSeederTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Seeds an empty database exactly like `migrate:fresh --seed` does.
     * DatabaseSeeder runs without model events, which once left the
     * permission cache stale while the roles were being created.
     */
    public function test_full_seed_on_an_empty_database_creates_an_owner_who_can_do_everything(): void
    {
        $this->seed(DatabaseSeeder::class);

        $owner = User::where('username', DatabaseSeeder::OWNER_USERNAME)->firstOrFail();

        $this->assertTrue($owner->hasRole(DefaultRole::Owner));
        $this->assertTrue($owner->can(Permission::ManagePrices->value));
    }
}
