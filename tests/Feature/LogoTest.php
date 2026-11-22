<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * The mark of تنّور (a balance whose pivot is a loaf) beside the name,
 * and the browser tab's icon, on every kind of page.
 */
class LogoTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_sign_in_page_and_the_app_carry_the_mark_and_the_tab_icon(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->get(route('login'))
            ->assertOk()
            ->assertSee('<svg viewBox="0 0 64 64" aria-hidden="true"', false)
            ->assertSee('favicon.svg');

        $this->actingAs(User::factory()->create()->assignRole(DefaultRole::Owner))
            ->get(route('home'))
            ->assertOk()
            ->assertSee('<svg viewBox="0 0 64 64" aria-hidden="true"', false)
            ->assertSee('favicon.svg');

        $this->get('/no-such-page')->assertNotFound()->assertSee('favicon.svg');
        $this->assertFileExists(public_path('favicon.svg'));
    }

    public function test_the_mark_has_a_single_color_form_for_print(): void
    {
        $mono = Blade::render('<x-logo tone="mono" class="size-8" />');
        $color = Blade::render('<x-logo class="size-8" />');

        $this->assertStringContainsString('currentColor', $mono);
        $this->assertStringNotContainsString('fill-wheat', $mono);
        $this->assertStringContainsString('fill-wheat', $color);
        $this->assertStringContainsString('size-8', $color);
    }
}
