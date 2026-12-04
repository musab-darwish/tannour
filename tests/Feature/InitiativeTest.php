<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\InitiativeDistribution;
use App\Livewire\Initiatives\Editor;
use App\Livewire\Initiatives\Index;
use App\Livewire\Initiatives\Sponsors;
use App\Models\Activity;
use App\Models\Initiative;
use App\Models\Sponsor;
use App\Models\User;
use App\Services\InitiativeService;
use App\Support\ActivityEntry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InitiativeTest extends TestCase
{
    use RefreshDatabase;

    private User $accountant;

    private Sponsor $sponsor;

    private InitiativeService $initiatives;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);
        $this->sponsor = Sponsor::factory()->create(['name' => 'جمعية الأمل']);
        $this->initiatives = app(InitiativeService::class);
    }

    /**
     * @param  array<string, string>  $changes
     * @return array<string, string>
     */
    private function input(array $changes = []): array
    {
        return [
            'sponsor_id' => (string) $this->sponsor->id,
            'name' => 'خبز لمراكز الإيواء',
            'starts_on' => '2026-12-01',
            'ends_on' => '',
            'distribution' => 'mixed',
            'subsidized_price' => '2.5',
            ...$changes,
        ];
    }

    public function test_the_daily_limit_is_optional_and_only_for_sold_bread(): void
    {
        $initiative = $this->initiatives->save($this->accountant, null, $this->input(['per_person_limit_kg' => '٢٫٥']))->fresh();
        $this->assertSame('2.500', $initiative->per_person_limit_kg);

        $this->initiatives->save($this->accountant, $initiative, $this->input(['per_person_limit_kg' => '2.5', 'distribution' => 'free']));
        $this->assertNull($initiative->fresh()->per_person_limit_kg);
    }

    public function test_an_initiative_is_saved_tidied_open_ended(): void
    {
        $initiative = $this->initiatives->save($this->accountant, null, $this->input(['name' => '  خبز   للجميع ', 'subsidized_price' => '٢٫٥']))->fresh();

        $this->assertSame('خبز للجميع', $initiative->name);
        $this->assertSame('2.50', $initiative->subsidized_price);
        $this->assertNull($initiative->ends_on);
        $this->assertSame(InitiativeDistribution::Mixed, $initiative->distribution);
    }

    public function test_bread_given_away_keeps_no_price(): void
    {
        $initiative = $this->initiatives->save($this->accountant, null, $this->input(['distribution' => 'free']));

        $this->assertNull($initiative->fresh()->subsidized_price);
    }

    /**
     * @return array<string, array{string, array<string, string>}>
     */
    public static function badInput(): array
    {
        return [
            'no sponsor' => ['sponsor_id', ['sponsor_id' => '']],
            'a sponsor that does not exist' => ['sponsor_id', ['sponsor_id' => '999999']],
            'no name' => ['name', ['name' => ' ']],
            'a name the sponsor already has' => ['name', ['name' => 'مبادرة  قائمة']],
            'no start' => ['starts_on', ['starts_on' => '']],
            'an end before the start' => ['ends_on', ['ends_on' => '2026-11-30']],
            'an unknown way of giving out' => ['distribution', ['distribution' => 'other']],
            'sold without a price' => ['subsidized_price', ['subsidized_price' => '']],
            'sold for nothing' => ['subsidized_price', ['subsidized_price' => '0']],
            'a negative price' => ['subsidized_price', ['subsidized_price' => '-2']],
            'a limit of nothing' => ['per_person_limit_kg', ['per_person_limit_kg' => '0']],
            'a limit in words' => ['per_person_limit_kg', ['per_person_limit_kg' => 'كيلو']],
            'three decimals' => ['subsidized_price', ['subsidized_price' => '2.555']],
        ];
    }

    /**
     * @param  array<string, string>  $changes
     */
    #[DataProvider('badInput')]
    public function test_what_is_refused(string $field, array $changes): void
    {
        Initiative::factory()->create(['sponsor_id' => $this->sponsor->id, 'name' => 'مبادرة قائمة']);

        try {
            $this->initiatives->save($this->accountant, null, $this->input($changes));
            $this->fail('Accepted.');
        } catch (ValidationException $exception) {
            $this->assertSame([$field], array_keys($exception->errors()));
        }

        $this->assertSame(1, Initiative::count());
    }

    public function test_the_database_refuses_a_sale_without_a_price_too(): void
    {
        $this->expectException(QueryException::class);

        Initiative::factory()->create(['distribution' => InitiativeDistribution::Subsidized]);
    }

    public function test_it_runs_through_its_last_working_day(): void
    {
        $initiative = Initiative::factory()->create(['starts_on' => '2026-12-02', 'ends_on' => '2026-12-05']);

        // Two in the morning still belongs to the working day before.
        $this->travelTo(Carbon::parse('2026-12-02 02:00'));
        $this->assertFalse($initiative->hasStarted());

        $this->travelTo(Carbon::parse('2026-12-06 02:00'));
        $this->assertTrue($initiative->hasStarted());
        $this->assertFalse($initiative->hasEnded());

        $this->travelTo(Carbon::parse('2026-12-06 06:00'));
        $this->assertTrue($initiative->hasEnded());
    }

    public function test_a_change_is_logged_readably(): void
    {
        $initiative = $this->initiatives->save($this->accountant, null, $this->input());
        $other = $this->initiatives->saveSponsor($this->accountant, null, 'أهل الحي');

        // Loaded before the change, as a screen would have it.
        $this->assertSame('جمعية الأمل', $initiative->sponsor->name);
        $this->initiatives->save($this->accountant, $initiative, $this->input(['sponsor_id' => (string) $other->id, 'starts_on' => '2026-12-03', 'subsidized_price' => '3']));

        $entry = new ActivityEntry(Activity::where('description', ActivityDescription::InitiativeUpdated->value)->sole());
        $changes = collect($entry->changes())->mapWithKeys(fn (array $row): array => [$row['label'] => [$row['old'], $row['new']]])->all();

        $this->assertSame('خبز لمراكز الإيواء', $entry->subjectName());
        $this->assertEqualsCanonicalizing(['الجهة الداعمة', 'من تاريخ', 'سعر الكيلو المدعوم'], array_keys($changes));
        $this->assertSame(['جمعية الأمل', 'أهل الحي'], $changes['الجهة الداعمة']);
        $this->assertSame(['1 ديسمبر 2026', '3 ديسمبر 2026'], $changes['من تاريخ']);
        $this->assertStringContainsString('3.00', $changes['سعر الكيلو المدعوم'][1]);
    }

    public function test_neither_is_ever_deleted(): void
    {
        $initiative = Initiative::factory()->create();

        foreach ([$initiative, $initiative->sponsor] as $record) {
            try {
                $record->delete();
                $this->fail('Deleted.');
            } catch (LogicException) {
                $this->assertTrue($record->fresh()->exists);
            }
        }
    }

    public function test_only_whoever_manages_initiatives_gets_in(): void
    {
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);
        $initiative = Initiative::factory()->create();

        foreach ([route('initiatives.index'), route('initiatives.create'), route('initiatives.sponsors'), route('initiatives.edit', $initiative)] as $url) {
            $this->actingAs($cashier)->get($url)->assertForbidden();
            $this->actingAs($this->accountant)->get($url)->assertOk();
        }

        foreach ([
            fn () => $this->initiatives->save($cashier, null, $this->input()),
            fn () => $this->initiatives->saveSponsor($cashier, null, 'جهة'),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('The service let the cashier through.');
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_screens_add_and_edit(): void
    {
        Livewire::actingAs($this->accountant)->test(Sponsors::class)
            ->set('name', 'جمعية  الأمل')->call('save')->assertHasErrors('name')
            ->set('name', 'أهل الحي')->set('contact', 'أبو سمير')->call('save')->assertHasNoErrors()
            ->assertSet('name', '')->assertSee(['أهل الحي', 'أبو سمير'])
            ->call('edit', $this->sponsor->id)->assertSet('name', 'جمعية الأمل')
            ->set('name', 'جمعية الأمل الخيرية')->call('save')->assertHasNoErrors()
            ->assertSet('editingId', null)
            ->call('edit', $this->sponsor->id)->call('cancel')->assertSet('name', '');
        $this->assertSame(2, Sponsor::count());

        Livewire::actingAs($this->accountant)->test(Editor::class)
            ->assertDontSee('سعر الكيلو المدعوم')
            ->set('form.name', 'خبز الشتاء')
            ->set('form.distribution', 'subsidized')
            ->assertSee('سعر الكيلو المدعوم')
            ->call('save')
            ->assertHasErrors(['form.sponsor_id', 'form.subsidized_price'])
            ->set('form.sponsor_id', (string) $this->sponsor->id)
            ->set('form.subsidized_price', '2')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('initiatives.index'));

        $initiative = Initiative::query()->sole();
        Livewire::actingAs($this->accountant)->test(Index::class)->assertSee(['خبز الشتاء', 'جمعية الأمل الخيرية', 'جارية', 'بلا تاريخ نهاية']);

        Livewire::actingAs($this->accountant)->test(Editor::class, ['initiative' => $initiative])
            ->assertSet('form.subsidized_price', '2.00')
            ->set('form.ends_on', $initiative->starts_on->toDateString())
            ->call('save')
            ->assertHasNoErrors();
        $this->assertNotNull($initiative->fresh()->ends_on);
    }

    public function test_the_initiative_being_edited_cannot_be_swapped_for_another(): void
    {
        [$one, $other] = Initiative::factory()->count(2)->create();

        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::actingAs($this->accountant)->test(Editor::class, ['initiative' => $one])->set('form.initiative', $other->id);
    }
}
