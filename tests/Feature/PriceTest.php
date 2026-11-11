<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\Permission;
use App\Enums\PriceType;
use App\Livewire\Prices\Index;
use App\Models\Activity;
use App\Models\Price;
use App\Models\User;
use App\Services\PriceService;
use App\Support\ActivityEntry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use LogicException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PriceTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private PriceService $prices;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create(['name' => 'أبو خالد'])->assignRole(DefaultRole::Owner);
        $this->actingAs($this->owner);
        $this->prices = app(PriceService::class);
    }

    private function priceStarting(string $value, \DateTimeInterface $moment, PriceType $type = PriceType::BreadPerKg): Price
    {
        return Price::factory()->ofType($type, $value)->startingAt($moment)->create(['created_by' => $this->owner->id]);
    }

    // ---- Which price applies ------------------------------------------------

    public function test_there_is_no_current_price_before_one_is_set(): void
    {
        $this->assertNull($this->prices->current(PriceType::BreadPerKg));
    }

    public function test_the_latest_started_price_is_the_current_one(): void
    {
        $this->priceStarting('5.00', now()->subDays(30));
        $this->priceStarting('6.00', now()->subDays(5));

        $this->assertSame('6.00', $this->prices->current(PriceType::BreadPerKg)->value);
    }

    public function test_the_price_at_a_past_moment_can_be_looked_up(): void
    {
        $this->priceStarting('5.00', now()->subDays(30));
        $this->priceStarting('6.00', now()->subDays(5));

        $this->assertSame('5.00', $this->prices->current(PriceType::BreadPerKg, now()->subDays(10))->value);
    }

    public function test_a_future_price_applies_only_when_its_time_comes(): void
    {
        $this->priceStarting('5.00', now()->subDays(30));
        $this->priceStarting('7.00', now()->addDays(3));

        $this->assertSame('5.00', $this->prices->current(PriceType::BreadPerKg)->value);

        $this->travel(4)->days();

        $this->assertSame('7.00', $this->prices->current(PriceType::BreadPerKg)->value);
    }

    public function test_a_correction_for_the_same_start_wins_over_the_mistake(): void
    {
        $start = now()->addDays(3)->startOfDay();
        $this->priceStarting('60.00', $start);
        $this->priceStarting('6.00', $start);

        $this->assertSame('6.00', $this->prices->current(PriceType::BreadPerKg, $start)->value);
    }

    public function test_price_types_do_not_affect_each_other(): void
    {
        $this->priceStarting('6.00', now()->subDay());
        $this->priceStarting('2.00', now()->subDay(), PriceType::BakingFeePerKg);

        $this->assertSame('6.00', $this->prices->current(PriceType::BreadPerKg)->value);
        $this->assertSame('2.00', $this->prices->current(PriceType::BakingFeePerKg)->value);
        $this->assertNull($this->prices->current(PriceType::BakingFeePerBag));
    }

    // ---- Rules in the service --------------------------------------------------

    public function test_a_price_cannot_start_in_the_past(): void
    {
        $this->expectException(ValidationException::class);

        $this->prices->set(PriceType::BreadPerKg, '6.00', now()->subDay(), null, $this->owner);
    }

    public function test_the_service_refuses_invalid_values_whatever_the_screen_sent(): void
    {
        foreach (['0', '0.00', '-5', 'abc', '6.555', '10000', '1e3', ''] as $value) {
            try {
                $this->prices->set(PriceType::BreadPerKg, $value, null, null, $this->owner);
                $this->fail("Accepted [{$value}]");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, Price::count());
    }

    public function test_a_price_keeps_its_exact_decimal_value(): void
    {
        $price = $this->prices->set(PriceType::BreadPerKg, '9999.99', null, null, $this->owner);

        $this->assertSame('9999.99', $price->fresh()->value);
    }

    // ---- Permanence ----------------------------------------------------------

    public function test_a_saved_price_cannot_be_changed_or_deleted_through_the_model(): void
    {
        $price = $this->priceStarting('6.00', now()->subDay());

        foreach ([fn () => $price->update(['value' => '1.00']), fn () => $price->delete()] as $attempt) {
            try {
                $attempt();
                $this->fail('A saved price was changed.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame('6.00', $price->fresh()->value);
    }

    public function test_the_database_refuses_changes_that_bypass_the_model(): void
    {
        $this->priceStarting('6.00', now()->subDay());

        foreach ([
            fn () => DB::table('prices')->update(['value' => '1.00']),
            fn () => DB::table('prices')->delete(),
        ] as $bypass) {
            try {
                $bypass();
                $this->fail('The database accepted a change to a price.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('append-only', $exception->getMessage());
            }
        }

        $this->assertSame('6.00', Price::query()->firstOrFail()->value);
    }

    // ---- Access -----------------------------------------------------------------

    public function test_only_those_allowed_can_open_the_screen_or_save(): void
    {
        $this->get(route('prices.index'))->assertOk()->assertSee('سعر كيلو الخبز');

        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);

        $this->actingAs($cashier)->get(route('prices.index'))->assertForbidden();
        $this->actingAs($cashier)->get(route('home'))->assertDontSee(route('prices.index'));
        Livewire::actingAs($cashier)->test(Index::class)->assertForbidden();
    }

    public function test_the_permission_can_be_granted_to_one_person(): void
    {
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $cashier->givePermissionTo(Permission::ManagePrices);

        $this->actingAs($cashier)->get(route('prices.index'))->assertOk();
    }

    public function test_losing_the_permission_with_the_page_open_stops_the_save(): void
    {
        $manager = User::factory()->create()->assignRole(DefaultRole::Cashier);
        Role::findByName(DefaultRole::Cashier->value)->givePermissionTo(Permission::ManagePrices);

        $page = Livewire::actingAs($manager)->test(Index::class)
            ->call('startEditing', PriceType::BreadPerKg->value)
            ->set('value', '6.00')
            ->call('review');

        Role::findByName(DefaultRole::Cashier->value)->revokePermissionTo(Permission::ManagePrices);
        auth()->setUser($manager->fresh());

        $page->call('save')->assertForbidden();

        $this->assertSame(0, Price::count());
    }

    // ---- The screen ---------------------------------------------------------------

    public function test_setting_a_price_goes_through_review_then_saves_and_confirms(): void
    {
        $this->priceStarting('5.50', now()->subDays(5));

        Livewire::test(Index::class)
            ->call('startEditing', PriceType::BreadPerKg->value)
            ->set('value', '6')
            ->set('note', 'ارتفاع الطحين')
            ->call('review')
            ->assertHasNoErrors()
            ->assertSet('reviewing', true)
            ->assertSee('ابتداءً من الآن')
            ->assertSee('5.50')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('editing', null)
            ->assertDispatched('toast', message: 'سعر كيلو الخبز صار 6.00 ₪.', type: 'success');

        $current = $this->prices->current(PriceType::BreadPerKg);
        $this->assertSame('6.00', $current->value);
        $this->assertSame('ارتفاع الطحين', $current->note);
        $this->assertTrue($current->createdBy->is($this->owner));
    }

    public function test_nothing_is_saved_by_the_review_step(): void
    {
        Livewire::test(Index::class)
            ->call('startEditing', PriceType::BreadPerKg->value)
            ->set('value', '6')
            ->call('review');

        $this->assertSame(0, Price::count());
    }

    public function test_a_future_price_is_scheduled_from_the_start_of_that_day(): void
    {
        $date = now()->addDays(7)->toDateString();

        Livewire::test(Index::class)
            ->call('startEditing', PriceType::BreadPerKg->value)
            ->set('value', '7.25')
            ->set('startMode', 'date')
            ->set('startDate', $date)
            ->call('review')
            ->call('save')
            ->assertHasNoErrors();

        $price = Price::query()->firstOrFail();

        $this->assertSame("{$date} 00:00:00", $price->effective_from->toDateTimeString());
        $this->assertNull($this->prices->current(PriceType::BreadPerKg));
        $this->assertTrue($this->prices->upcoming(PriceType::BreadPerKg)->first()->is($price));
    }

    public function test_the_form_validates_value_and_date_in_arabic(): void
    {
        $page = Livewire::test(Index::class)->call('startEditing', PriceType::BreadPerKg->value);

        $page->set('value', '')->call('review')->assertHasErrors(['value' => 'required'])->assertSee('حقل السعر مطلوب.');
        $page->set('value', 'abc')->call('review')->assertHasErrors('value')->assertSet('reviewing', false);
        $page->set('value', '0')->call('review')->assertHasErrors(['value' => 'gt']);
        $page->set('value', '6.555')->call('review')->assertHasErrors('value');

        $page->set('value', '6')->set('startMode', 'date')->set('startDate', '')
            ->call('review')->assertHasErrors(['startDate' => 'required']);
        $page->set('startDate', now()->toDateString())
            ->call('review')->assertHasErrors(['startDate' => 'after']);
    }

    public function test_arabic_digits_from_a_phone_keyboard_are_accepted(): void
    {
        Livewire::test(Index::class)
            ->call('startEditing', PriceType::BreadPerKg->value)
            ->set('value', '٦٫٥')
            ->call('review')
            ->assertHasNoErrors()
            ->assertSet('value', '6.5');
    }

    public function test_the_review_warns_about_a_suspiciously_large_change(): void
    {
        $this->priceStarting('6.00', now()->subDay());
        $warning = 'الفرق عن السعر الحالي كبير';

        $page = Livewire::test(Index::class)->call('startEditing', PriceType::BreadPerKg->value);

        $page->set('value', '60')->call('review')->assertSee($warning);
        $page->call('backToForm')->set('value', '2')->call('review')->assertSee($warning);
        $page->call('backToForm')->set('value', '6.50')->call('review')->assertDontSee($warning);
    }

    public function test_an_unknown_price_type_from_the_browser_is_ignored(): void
    {
        Livewire::test(Index::class)
            ->call('startEditing', 'free_bread')
            ->assertOk()
            ->assertSet('editing', null);
    }

    public function test_the_browser_cannot_skip_the_review_step(): void
    {
        $page = Livewire::test(Index::class)
            ->call('startEditing', PriceType::BreadPerKg->value)
            ->set('value', '6');

        // Calling save directly, without going through review, saves nothing.
        $page->call('save');
        $this->assertSame(0, Price::count());

        // And the step cannot be faked: the property is locked to the server.
        $this->expectException(CannotUpdateLockedPropertyException::class);
        $page->set('reviewing', true);
    }

    public function test_history_shows_each_prices_status(): void
    {
        $this->priceStarting('5.00', now()->subDays(30));
        $this->priceStarting('6.00', now()->subDays(5));
        $this->priceStarting('7.00', now()->addDays(5));

        $this->get(route('prices.index'))
            ->assertSeeInOrder(['سجل الأسعار', 'قادم', 'ساري', 'سابق']);
    }

    // ---- Activity log ----------------------------------------------------------

    public function test_a_new_price_is_logged_with_the_old_and_new_values(): void
    {
        $this->priceStarting('5.50', now()->subDays(5));

        $this->prices->set(PriceType::BreadPerKg, '6.00', null, 'ارتفاع الطحين', $this->owner);

        $activity = Activity::where('description', ActivityDescription::PriceChanged->value)->firstOrFail();
        $entry = new ActivityEntry($activity);

        $this->assertTrue($activity->causer->is($this->owner));
        $this->assertSame('prices', $activity->log_name);
        $this->assertSame('سعر كيلو الخبز', $entry->subjectName());

        $value = collect($entry->changes())->firstWhere('label', 'القيمة');
        $this->assertSame('5.50 ₪', $value['old']);
        $this->assertSame('6.00 ₪', $value['new']);
    }

    public function test_the_first_price_is_logged_with_no_old_value(): void
    {
        $this->prices->set(PriceType::BreadPerKg, '6.00', null, null, $this->owner);

        $entry = new ActivityEntry(Activity::where('description', ActivityDescription::PriceChanged->value)->firstOrFail());
        $value = collect($entry->changes())->firstWhere('label', 'القيمة');

        $this->assertSame('—', $value['old']);
        $this->assertSame('6.00 ₪', $value['new']);
    }
}
