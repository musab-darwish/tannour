<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\DefaultRole;
use App\Enums\Permission;
use App\Enums\SettingKey;
use App\Livewire\Settings\Index;
use App\Models\Activity;
use App\Models\Setting;
use App\Models\User;
use App\Services\SettingsService;
use App\Support\ActivityEntry;
use App\Support\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase;

    /** A real 1×1 PNG: the GD extension, which fake images need, is not installed. */
    private const string TINY_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private User $owner;

    private SettingsService $settings;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->owner = User::factory()->create(['name' => 'أبو خالد'])->assignRole(DefaultRole::Owner);
        $this->actingAs($this->owner);
        $this->settings = app(SettingsService::class);

        Storage::fake(SettingsService::LOGO_DISK);
    }

    /**
     * Every editable setting at its current value, with some replaced.
     *
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    private function values(array $overrides = []): array
    {
        $values = [];

        foreach (SettingKey::editable() as $key) {
            $values[$key->value] = $this->settings->get($key);
        }

        return [...$values, ...$overrides];
    }

    private function png(string $name = 'logo.png'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, base64_decode(self::TINY_PNG));
    }

    // ---- Reading ------------------------------------------------------------

    public function test_every_setting_has_a_working_default_with_nothing_saved(): void
    {
        $this->assertSame(0, Setting::count());
        $this->assertSame('1.000', $this->settings->get(SettingKey::FlourToBreadRatio));
        $this->assertSame('25.000', $this->settings->get(SettingKey::StandardBagWeightKg));
        $this->assertSame('0.10', $this->settings->get(SettingKey::RoundingStep));
        $this->assertSame('₪', $this->settings->get(SettingKey::CurrencyDisplay));
        $this->assertSame(['1', '1.5', '2', '3'], $this->settings->quickWeights());
    }

    public function test_every_default_passes_its_own_validation(): void
    {
        $this->settings->save($this->values(), $this->owner);

        $this->assertSame(0, Setting::count());
    }

    // ---- Saving ---------------------------------------------------------------

    public function test_a_saved_value_replaces_the_default(): void
    {
        $this->settings->save($this->values([SettingKey::StandardBagWeightKg->value => '50']), $this->owner);

        $this->assertSame('50.000', $this->settings->get(SettingKey::StandardBagWeightKg));
    }

    public function test_only_what_changed_is_written(): void
    {
        $this->settings->save($this->values([SettingKey::BakeryName->value => 'مخبز الأمل']), $this->owner);

        $this->assertSame([SettingKey::BakeryName->value], Setting::pluck('key')->all());
    }

    public function test_the_same_number_written_differently_is_not_a_change(): void
    {
        $this->settings->save($this->values([SettingKey::StandardBagWeightKg->value => '25.0']), $this->owner);

        $this->assertSame(0, Setting::count());
        $this->assertSame(0, Activity::where('description', ActivityDescription::SettingsChanged->value)->count());
    }

    public function test_quick_weights_are_stored_sorted_and_tidy(): void
    {
        $this->settings->save($this->values([SettingKey::QuickWeights->value => '3, 0.5 ,1.50']), $this->owner);

        $this->assertSame(['0.5', '1.5', '3'], $this->settings->quickWeights());
    }

    public function test_arabic_digits_and_commas_are_accepted(): void
    {
        $this->settings->save($this->values([
            SettingKey::QuickWeights->value => '١، ٢٫٥',
            SettingKey::FlourToBreadRatio->value => '١٫٢',
        ]), $this->owner);

        $this->assertSame(['1', '2.5'], $this->settings->quickWeights());
        $this->assertSame('1.200', $this->settings->get(SettingKey::FlourToBreadRatio));
    }

    public function test_the_service_refuses_invalid_values_whatever_the_screen_sent(): void
    {
        $invalid = [
            [SettingKey::FlourToBreadRatio->value => '0'],
            [SettingKey::FlourToBreadRatio->value => 'abc'],
            [SettingKey::FlourToBreadRatio->value => '9'],
            [SettingKey::StandardBagWeightKg->value => '-5'],
            [SettingKey::RoundingStep->value => '0.33'],
            [SettingKey::CurrencyDisplay->value => '$'],
            [SettingKey::BakeryName->value => ''],
            [SettingKey::BakeryPhone->value => 'abc'],
            [SettingKey::MinFlourStockKg->value => '-1'],
            [SettingKey::QuickWeights->value => ''],
            [SettingKey::QuickWeights->value => '1,1.0'],
            [SettingKey::QuickWeights->value => '0,1'],
            [SettingKey::QuickWeights->value => '1,2,3,4,5,6,7'],
            [SettingKey::QuickWeights->value => '1,,2'],
        ];

        foreach ($invalid as $override) {
            try {
                $this->settings->save($this->values($override), $this->owner);
                $this->fail('Accepted '.json_encode($override, JSON_UNESCAPED_UNICODE));
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, Setting::count());
    }

    public function test_keys_outside_the_catalog_are_never_saved(): void
    {
        $this->settings->save($this->values([
            SettingKey::BakeryName->value => 'مخبز الأمل',
            'is_admin' => '1',
            SettingKey::BakeryLogo->value => '../../.env',
        ]), $this->owner);

        $this->assertSame([SettingKey::BakeryName->value], Setting::pluck('key')->all());
    }

    // ---- Currency ---------------------------------------------------------------

    public function test_amounts_follow_the_chosen_currency_form(): void
    {
        $this->assertSame('6.50 ₪', Money::display('6.5'));

        $this->settings->save($this->values([SettingKey::CurrencyDisplay->value => 'شيكل']), $this->owner);

        $this->assertSame('6.50 شيكل', Money::display('6.5'));
        $this->assertStringContainsString('شيكل', Blade::render('<x-money amount="6.5" />'));
    }

    // ---- Access -------------------------------------------------------------------

    public function test_only_those_allowed_can_open_the_screen(): void
    {
        $this->get(route('settings.index'))->assertOk()->assertSee('بيانات المخبز');

        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);

        $this->actingAs($cashier)->get(route('settings.index'))->assertForbidden();
        $this->actingAs($cashier)->get(route('home'))->assertDontSee(route('settings.index'));
        Livewire::actingAs($cashier)->test(Index::class)->assertForbidden();
    }

    public function test_the_permission_can_be_granted_to_a_role(): void
    {
        $accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);
        $accountant->givePermissionTo(Permission::ManageSettings);

        $this->actingAs($accountant)->get(route('settings.index'))->assertOk();
    }

    // ---- The screen -----------------------------------------------------------------

    public function test_the_form_opens_with_readable_values_and_saves_with_a_toast(): void
    {
        Livewire::test(Index::class)
            ->assertSet('values.standard_bag_weight_kg', '25')
            ->assertSet('values.quick_weights', '1, 1.5, 2, 3')
            ->set('values.bakery_name', 'مخبز الأمل')
            ->set('values.standard_bag_weight_kg', '50')
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('toast', message: 'حُفظت الإعدادات.', type: 'success');

        $this->assertSame('مخبز الأمل', $this->settings->get(SettingKey::BakeryName));
        $this->assertSame('50.000', $this->settings->get(SettingKey::StandardBagWeightKg));
    }

    public function test_errors_appear_in_arabic_with_the_settings_name(): void
    {
        Livewire::test(Index::class)
            ->set('values.bakery_name', '')
            ->set('values.flour_to_bread_ratio', '0')
            ->call('save')
            ->assertHasErrors(['values.bakery_name' => 'required', 'values.flour_to_bread_ratio' => 'gt'])
            ->assertSee('حقل اسم المخبز مطلوب.');

        $this->assertSame(0, Setting::count());
    }

    public function test_a_value_sent_as_an_array_is_rejected_cleanly(): void
    {
        Livewire::test(Index::class)
            ->set('values.bakery_name', ['not', 'a', 'string'])
            ->call('save')
            ->assertHasErrors('values.bakery_name');
    }

    // ---- Logo ---------------------------------------------------------------------------

    public function test_a_logo_can_be_uploaded_and_served_to_signed_in_users(): void
    {
        Livewire::test(Index::class)
            ->set('logo', $this->png())
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('logo', null);

        $path = $this->settings->get(SettingKey::BakeryLogo);

        Storage::disk(SettingsService::LOGO_DISK)->assertExists($path);

        $response = $this->get(route('branding.logo'));
        $response->assertOk();
        $response->assertHeader('X-Content-Type-Options', 'nosniff');

        auth()->logout();
        $this->get(route('branding.logo'))->assertRedirect(route('login'));
    }

    public function test_dangerous_or_wrong_files_are_refused_as_a_logo(): void
    {
        $bad = [
            UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
            UploadedFile::fake()->createWithContent('logo.png', '<?php system($_GET["c"]);'),
            UploadedFile::fake()->createWithContent('logo.php', base64_decode(self::TINY_PNG).'<?php'),
            UploadedFile::fake()->create('big.png', 2048, 'image/png'),
        ];

        foreach ($bad as $file) {
            Livewire::test(Index::class)
                ->set('logo', $file)
                ->assertHasErrors('logo');
        }

        $this->assertSame('', $this->settings->get(SettingKey::BakeryLogo));
    }

    public function test_an_image_hiding_code_is_stored_harmlessly_under_a_random_image_name(): void
    {
        // Valid PNG bytes with PHP appended: it passes as an image, so what
        // matters is that it can never run.
        $polyglot = UploadedFile::fake()->createWithContent('shell.png', base64_decode(self::TINY_PNG).'<?php system("id");');

        Livewire::test(Index::class)->set('logo', $polyglot)->call('save')->assertHasNoErrors();

        $path = $this->settings->get(SettingKey::BakeryLogo);

        // A random name with an image extension, nothing kept from the original.
        $this->assertMatchesRegularExpression('#^branding/[A-Za-z0-9]{40}\.png$#', $path);

        // Outside the web root, and returned only as an inert image.
        $this->assertFileDoesNotExist(public_path($path));

        $response = $this->get(route('branding.logo'));
        $response->assertHeader('Content-Type', 'image/png');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('sandbox', $response->headers->get('Content-Security-Policy'));
    }

    public function test_a_forged_value_for_the_upload_is_refused(): void
    {
        foreach (['../../.env', 'livewire-file:../../../.env', 'C:\\Windows\\win.ini'] as $forged) {
            Livewire::test(Index::class)
                ->set('logo', $forged)
                ->assertHasErrors('logo');
        }

        $this->assertSame('', $this->settings->get(SettingKey::BakeryLogo));
    }

    public function test_the_upload_endpoint_itself_accepts_only_small_images(): void
    {
        $rules = config('livewire.temporary_file_upload.rules');

        $this->assertContains('image', $rules);
        $this->assertContains('mimes:png,jpg,jpeg', $rules);
        $this->assertNotContains('svg', config('livewire.temporary_file_upload.preview_mimes'));
    }

    public function test_the_upload_endpoint_refuses_a_request_without_a_valid_signature(): void
    {
        $this->post(route('livewire.upload-file'), ['files' => [$this->png()]])->assertUnauthorized();
    }

    public function test_a_user_without_the_permission_cannot_start_an_upload(): void
    {
        $manager = User::factory()->create()->assignRole(DefaultRole::Accountant);
        $manager->givePermissionTo(Permission::ManageSettings);

        $page = Livewire::actingAs($manager)->test(Index::class);

        $manager->revokePermissionTo(Permission::ManageSettings);
        auth()->setUser($manager->fresh());

        $page->call('_startUpload', 'logo', [['name' => 'x.png', 'size' => 10, 'type' => 'image/png']], false)
            ->assertForbidden();
    }

    public function test_private_files_have_no_public_route(): void
    {
        $this->settings->setLogo($this->png(), $this->owner);
        $path = $this->settings->get(SettingKey::BakeryLogo);

        $this->assertFalse(app('router')->has('storage.local'));
        $this->get('/storage/'.$path)->assertNotFound();
    }

    public function test_replacing_the_logo_removes_the_old_file(): void
    {
        $this->settings->setLogo($this->png('first.png'), $this->owner);
        $first = $this->settings->get(SettingKey::BakeryLogo);

        $this->settings->setLogo($this->png('second.png'), $this->owner);
        $second = $this->settings->get(SettingKey::BakeryLogo);

        $this->assertNotSame($first, $second);
        Storage::disk(SettingsService::LOGO_DISK)->assertMissing($first);
        Storage::disk(SettingsService::LOGO_DISK)->assertExists($second);
    }

    public function test_a_logo_can_be_removed(): void
    {
        $this->settings->setLogo($this->png(), $this->owner);
        $path = $this->settings->get(SettingKey::BakeryLogo);

        Livewire::test(Index::class)
            ->call('removeLogo')
            ->assertDispatched('toast', message: 'حُذف الشعار.', type: 'success');

        $this->assertSame('', app(SettingsService::class)->get(SettingKey::BakeryLogo));
        Storage::disk(SettingsService::LOGO_DISK)->assertMissing($path);
        $this->get(route('branding.logo'))->assertNotFound();
    }

    // ---- Activity log ------------------------------------------------------------------

    public function test_changes_are_logged_with_old_and_new_values_in_arabic(): void
    {
        $this->settings->save($this->values([
            SettingKey::StandardBagWeightKg->value => '50',
            SettingKey::CurrencyDisplay->value => 'شيكل',
        ]), $this->owner);

        $activity = Activity::where('description', ActivityDescription::SettingsChanged->value)->firstOrFail();
        $entry = new ActivityEntry($activity);

        $this->assertTrue($activity->causer->is($this->owner));
        $this->assertSame('settings', $activity->log_name);
        $this->assertNull($entry->subjectName());
        $this->assertSame('عدّل الإعدادات', $entry->label());

        $bag = collect($entry->changes())->firstWhere('label', 'وزن الكيس القياسي (كغ)');
        $this->assertSame('25.000', $bag['old']);
        $this->assertSame('50.000', $bag['new']);
    }

    public function test_saving_without_changes_logs_nothing(): void
    {
        Livewire::test(Index::class)->call('save')->assertHasNoErrors();

        $this->assertSame(0, Activity::where('description', ActivityDescription::SettingsChanged->value)->count());
    }

    public function test_the_log_says_the_logo_changed_without_exposing_its_path(): void
    {
        $this->settings->setLogo($this->png(), $this->owner);

        $entry = new ActivityEntry(Activity::where('description', ActivityDescription::SettingsChanged->value)->firstOrFail());
        $row = $entry->changes()[0];

        $this->assertSame('الشعار', $row['label']);
        $this->assertSame('—', $row['old']);
        $this->assertSame('مرفوع', $row['new']);
    }
}
