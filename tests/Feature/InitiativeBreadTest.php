<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\InitiativeDistribution;
use App\Livewire\Initiatives\Bread;
use App\Livewire\ProductCounts\Index as ProductCounts;
use App\Models\Activity;
use App\Models\Initiative;
use App\Models\InitiativeBreadExit;
use App\Models\Material;
use App\Models\Product;
use App\Models\ProductionBatch;
use App\Models\User;
use App\Services\InitiativeBalanceService;
use App\Services\InitiativeBreadService;
use App\Services\InitiativeReceiptService;
use App\Services\ProductCountService;
use App\Services\ProductionService;
use App\Support\RefusedInDemo;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class InitiativeBreadTest extends TestCase
{
    use RefreshDatabase;

    private const string TINY_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private User $accountant;

    private User $baker;

    private User $monitor;

    private Initiative $initiative;

    private ProductionBatch $batch;

    private InitiativeBreadService $bread;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);
        $this->baker = User::factory()->create()->assignRole(DefaultRole::ProductionManager);
        $this->monitor = User::factory()->create()->assignRole(DefaultRole::Monitor);
        $this->initiative = Initiative::factory()->create(['name' => 'خبز الشتاء', 'distribution' => InitiativeDistribution::Free, 'subsidized_price' => null]);
        $this->bread = app(InitiativeBreadService::class);

        app(InitiativeReceiptService::class)->receive($this->accountant, $this->initiative, Material::flour(), '100', (string) Str::uuid());
        $this->batch = $this->bake('50');
    }

    private function bake(string $kg): ProductionBatch
    {
        return app(ProductionService::class)->record($this->baker, Product::query()->sole(), $kg, $kg, '', [], (string) Str::uuid(), $this->initiative);
    }

    private function give(string $weight, ?User $by = null, ?string $token = null): InitiativeBreadExit
    {
        return $this->bread->give($by ?? $this->accountant, $this->initiative, $weight, 'لجنة المخيم', 'مخيم النور', 'أبو سامي', $token ?? (string) Str::uuid());
    }

    private function png(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('photo.png', base64_decode(self::TINY_PNG));
    }

    private function assertBread(string $kg): void
    {
        $this->assertSame($kg, app(InitiativeBalanceService::class)->breadOf($this->initiative));
    }

    public function test_bread_given_out_or_spoiled_leaves_the_balance_and_never_more_than_it(): void
    {
        $this->give('٣٠٫٥');
        $this->bread->spoil($this->accountant, $this->initiative, '4.5', 'بات ولم يُوزَّع', (string) Str::uuid());
        $this->assertBread('15.000');

        foreach (['15.001', '0', '-1', 'abc'] as $weight) {
            try {
                $this->give($weight);
                $this->fail("Gave out {$weight}.");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('weight', $exception->errors());
            }
        }

        $this->give('15');
        $this->assertBread('0.000');
    }

    public function test_the_same_request_twice_is_recorded_once(): void
    {
        $token = (string) Str::uuid();

        $this->assertTrue($this->give('40', token: $token)->is($this->give('40', token: $token)));
        $this->assertBread('10.000');
    }

    public function test_only_who_manages_initiatives_records_or_cancels(): void
    {
        $exit = $this->give('5');
        $actions = [
            fn () => $this->give('5', $this->monitor),
            fn () => $this->bread->spoil($this->monitor, $this->initiative, '5', 'بائت من الأمس', (string) Str::uuid()),
            fn () => $this->bread->cancel($this->monitor, $exit, 'سُجّل مرتين'),
        ];

        foreach ($actions as $action) {
            try {
                $action();
                $this->fail('Allowed.');
            } catch (AuthorizationException) {
                $this->assertBread('45.000');
            }
        }

        $this->actingAs($this->monitor)->get(route('initiatives.bread', $this->initiative))->assertForbidden();
    }

    public function test_cancelling_returns_the_bread_once(): void
    {
        $exit = $this->give('20');
        $this->bread->cancel($this->accountant, $exit, 'سُجّل مرتين');
        $this->assertBread('50.000');

        $this->assertSame(1, Activity::query()->where('description', ActivityDescription::InitiativeBreadGiven->value)->count());
        $this->assertSame(1, Activity::query()->where('description', ActivityDescription::InitiativeBreadCancelled->value)->count());

        $this->expectException(ValidationException::class);
        $this->bread->cancel($this->accountant, $exit, 'سُجّل مرتين');
    }

    public function test_bread_meant_for_sale_is_not_given_out(): void
    {
        $this->initiative->update(['distribution' => InitiativeDistribution::Subsidized, 'subsidized_price' => '2.50']);

        Livewire::actingAs($this->accountant)->test(Bread::class, ['initiative' => $this->initiative])
            ->assertSet('spoiled', true)
            ->assertDontSee('وُزّع مجاناً')
            ->set('weight', '2')->set('reason', 'بائت')->call('save')->assertHasNoErrors();

        $this->expectException(ValidationException::class);
        $this->give('5');
    }

    public function test_a_batch_whose_bread_left_cannot_be_rejected_or_withdrawn(): void
    {
        $production = app(ProductionService::class);
        $exit = $this->give('0.001');

        foreach ([fn () => $production->reject($this->monitor, $this->batch, 'الوزن غير صحيح'), fn () => $production->cancel($this->baker, $this->batch, 'الوزن غير صحيح')] as $undo) {
            try {
                $undo();
                $this->fail('The balance went below zero.');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('خبز الشتاء', $exception->errors()['reason'][0]);
            }
        }

        $this->bread->cancel($this->accountant, $exit, 'سُجّل مرتين');
        $production->reject($this->monitor, $this->batch, 'الوزن غير صحيح');
        $this->assertBread('0.000');
    }

    public function test_the_nightly_count_expects_less_bread_by_what_was_given_out(): void
    {
        $product = Product::query()->sole();
        $counts = app(ProductCountService::class);
        $counts->record($this->monitor, $product, '50', '', '', (string) Str::uuid());

        $this->travel(1)->days();
        $this->give('20');
        $this->bread->cancel($this->accountant, $this->give('7'), 'سُجّل مرتين');
        $this->bread->spoil($this->accountant, $this->initiative, '3', 'بات ولم يُوزَّع', (string) Str::uuid());

        Livewire::actingAs($this->monitor)->test(ProductCounts::class)->assertSee(['الموزَّع مجاناً', 'سُجّل 3 كغ تالفاً من خبز المبادرات']);

        $count = $counts->record($this->monitor, $product, '27', '3', 'خبز بائت', (string) Str::uuid());

        $this->assertSame(['20.000', '0.000'], [$count->distributed_kg, $count->difference_kg]);
    }

    public function test_the_photo_is_private_and_shown_only_to_who_manages_initiatives(): void
    {
        Livewire::actingAs($this->accountant)->test(Bread::class, ['initiative' => $this->initiative])
            ->set('weight', '10')->set('organization', 'لجنة المخيم')->set('location', 'مخيم النور')->set('receiver', 'أبو سامي')
            ->set('proof', $this->png())
            ->call('save')->assertHasNoErrors()
            ->assertSet('proof', null)
            ->assertSee(['10 كغ إلى لجنة المخيم', 'صورة التسليم']);

        $exit = InitiativeBreadExit::query()->sole();
        $this->assertMatchesRegularExpression('#^proofs/[A-Za-z0-9]{40}\.png$#', $exit->proof_path);
        Storage::disk('local')->assertExists($exit->proof_path);

        $response = $this->get(route('initiatives.proof', $exit))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('sandbox', $response->headers->get('Content-Security-Policy'));

        $this->actingAs($this->monitor)->get(route('initiatives.proof', $exit))->assertForbidden();
        $this->actingAs($this->accountant)->get(route('initiatives.proof', $this->give('1')))->assertNotFound();
    }

    public function test_only_png_and_jpg_photos_are_taken(): void
    {
        $files = [
            UploadedFile::fake()->createWithContent('photo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
            UploadedFile::fake()->createWithContent('photo.png', '<?php system($_GET["c"]);'),
            '../../.env',
        ];

        foreach ($files as $file) {
            Livewire::actingAs($this->accountant)->test(Bread::class, ['initiative' => $this->initiative])
                ->set('weight', '10')->set('organization', 'لجنة المخيم')->set('location', 'مخيم النور')->set('receiver', 'أبو سامي')
                ->set('proof', $file)
                ->call('save')->assertHasErrors('proof');
        }

        $this->assertSame(0, InitiativeBreadExit::count());
    }

    public function test_the_demo_site_stores_no_photo(): void
    {
        config(['app.demo' => true]);

        Livewire::actingAs($this->accountant)->test(Bread::class, ['initiative' => $this->initiative])->assertDontSee('اختيار صورة');

        $this->expectException(RefusedInDemo::class);
        $this->bread->give($this->accountant, $this->initiative, '5', 'لجنة المخيم', 'مخيم النور', 'أبو سامي', (string) Str::uuid(), $this->png());
    }

    public function test_the_screen_asks_for_who_received_it_and_cancels_with_a_reason(): void
    {
        $page = Livewire::actingAs($this->accountant)->test(Bread::class, ['initiative' => $this->initiative])
            ->set('weight', '10')->call('save')->assertHasErrors('organization')
            ->set('organization', 'لجنة المخيم')->set('location', 'مخيم النور')->call('save')->assertHasErrors('receiver')
            ->set('receiver', 'أبو سامي')->call('save')->assertHasNoErrors();

        $page->call('startCancelling', InitiativeBreadExit::query()->sole()->id)
            ->call('cancel')->assertHasErrors('cancelReason')
            ->set('cancelReason', 'سُجّل مرتين')->call('cancel')->assertHasNoErrors()
            ->assertSee('ملغى: سُجّل مرتين');

        $this->assertBread('50.000');
    }

    public function test_the_database_keeps_the_record_as_it_was(): void
    {
        $exit = $this->give('10');
        $table = fn () => DB::table('initiative_bread_exits')->where('id', $exit->id);

        foreach ([fn () => $table()->update(['bread_kg' => 1]), fn () => $table()->update(['receiver' => 'غيره']), fn () => $table()->delete()] as $change) {
            try {
                $change();
                $this->fail('The record was changed.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('initiative_bread_exits', $exception->getMessage());
            }
        }

        $this->assertBread('40.000');
    }
}
