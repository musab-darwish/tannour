<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Enums\ToastType;
use App\Livewire\Customers\Index as CustomersIndex;
use App\Livewire\Users\Editor;
use App\Models\Customer;
use App\Models\User;
use App\Support\Toast;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ToastTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_toast_flashed_before_a_redirect_is_handed_to_the_next_page(): void
    {
        $user = User::factory()->create();

        Toast::flash('حُفظت البيانات.');

        $this->actingAs($user)
            ->get(route('home'))
            ->assertOk()
            ->assertSee('id="flashed-toasts"', escape: false)
            ->assertSee('"message":"حُفظت البيانات."', escape: false)
            ->assertSee('x-data="toasts"', escape: false);

    }

    public function test_several_flashed_toasts_are_kept_in_order(): void
    {
        Toast::flash('الأول');
        Toast::flash('الثاني', ToastType::Warning);

        $this->assertSame([
            ['message' => 'الأول', 'type' => 'success'],
            ['message' => 'الثاني', 'type' => 'warning'],
        ], Toast::pending());
    }

    public function test_a_message_containing_user_input_cannot_break_out_of_the_page(): void
    {
        // A user name chosen to close the JSON <script> and open a new one.
        $hostileName = '</script><script>alert(1)</script>';

        Toast::flash("أُضيف المستخدم {$hostileName}.");

        $html = view('components.toasts')->render();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        // The JSON block never contains a raw closing script tag…
        $this->assertSame(1, substr_count($html, '</script>'));
        // …and the browser gets the exact original text back from JSON.parse.
        preg_match('/<script type="application\/json" id="flashed-toasts">(.*?)<\/script>/s', $html, $json);
        $this->assertSame("أُضيف المستخدم {$hostileName}.", json_decode($json[1], true)[0]['message']);
    }

    public function test_saving_a_user_leaves_a_success_toast_for_the_list_page(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);

        Livewire::actingAs($owner)
            ->test(Editor::class)
            ->set('form.name', 'سامي')
            ->set('form.username', 'sami')
            ->set('form.password', 'secret-pass1')
            ->set('form.roles', [DefaultRole::Cashier->value])
            ->call('save')
            ->assertRedirect(route('users.index'));

        $this->assertSame([['message' => 'أُضيف المستخدم سامي.', 'type' => 'success']], Toast::pending());
    }

    public function test_signing_out_shows_a_toast_on_the_sign_in_page(): void
    {
        $this->actingAs(User::factory()->create())->post(route('logout'));

        $this->get(route('login'))
            ->assertOk()
            ->assertSee('سُجّل خروجك.');
    }

    public function test_a_deactivated_user_is_told_why_they_were_signed_out(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('home'))->assertOk();
        $user->update(['is_active' => false]);
        $this->get(route('home'))->assertRedirect(route('login'));

        $this->get(route('login'))->assertSee('أُوقف حسابك. راجع صاحب المخبز.');
    }

    public function test_an_action_on_the_current_page_dispatches_a_toast_without_reloading(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $customer = Customer::factory()->create(['name' => 'خالد']);

        // Archiving from the list stays on the list, so the toast is dispatched, not flashed.
        Livewire::actingAs(User::factory()->create()->assignRole(DefaultRole::Owner))
            ->test(CustomersIndex::class)
            ->call('setActive', $customer->id, false)
            ->assertNoRedirect()
            ->assertDispatched('toast', message: 'أُرشف خالد.', type: 'success');
    }

    public function test_the_confirm_dialog_puts_the_action_on_its_confirm_button(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $owner = User::factory()->create()->assignRole(DefaultRole::Owner);
        $cashier = User::factory()->create(['name' => 'سامي'])->assignRole(DefaultRole::Cashier);

        $html = $this->actingAs($owner)->get(route('users.index'))->getContent();

        // The action is not on the visible "إيقاف" trigger: only the dialog's confirm button runs it.
        $this->assertMatchesRegularExpression(
            '/<dialog[^>]*>.*wire:click="setActive\('.$cashier->id.', false\)".*<\/dialog>/s',
            $html,
        );
        $this->assertStringContainsString('إيقاف حساب سامي؟', $html);
        $this->assertStringNotContainsString('wire:confirm', $html);
    }
}
