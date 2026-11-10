<?php

namespace Tests\Feature;

use App\Livewire\Home;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class HomePageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create(['name' => 'أحمد الكاشير']));
    }

    public function test_home_page_renders_inside_the_rtl_app_layout(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('dir="rtl"', escape: false)
            ->assertSee('lang="ar"', escape: false)
            ->assertSee('aria-label="القائمة الرئيسية"', escape: false)
            ->assertSee('دليل الهوية — '.config('app.name'))
            ->assertSee('أحمد الكاشير')
            ->assertSeeLivewire(Home::class);
    }

    public function test_current_page_is_marked_active_in_the_navigation(): void
    {
        $this->get(route('home'))
            ->assertSee('aria-current="page"', escape: false);
    }

    public function test_selecting_a_quick_weight_updates_the_selection(): void
    {
        Livewire::test(Home::class)
            ->assertSet('selectedWeight', '1')
            ->call('selectWeight', '1.5')
            ->assertSet('selectedWeight', '1.5');
    }

    public function test_an_unknown_weight_from_the_browser_is_ignored(): void
    {
        Livewire::test(Home::class)
            ->call('selectWeight', '999')
            ->assertSet('selectedWeight', '1');
    }
}
