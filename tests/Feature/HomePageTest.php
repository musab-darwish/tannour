<?php

namespace Tests\Feature;

use App\Livewire\Home;
use Livewire\Livewire;
use Tests\TestCase;

class HomePageTest extends TestCase
{
    public function test_home_page_renders_the_livewire_component_in_an_rtl_layout(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('dir="rtl"', escape: false)
            ->assertSee('lang="ar"', escape: false)
            ->assertSeeLivewire(Home::class)
            ->assertSee(config('app.name'));
    }

    public function test_clicking_the_button_increments_the_counter_on_the_server(): void
    {
        Livewire::test(Home::class)
            ->assertSet('clicks', 0)
            ->call('increment')
            ->call('increment')
            ->assertSet('clicks', 2);
    }
}
