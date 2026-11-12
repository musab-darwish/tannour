<?php

namespace Tests\Feature;

use App\Enums\ActivityDescription;
use App\Enums\ActivityLogName;
use App\Enums\DefaultRole;
use App\Livewire\Suppliers\Index;
use App\Models\Activity;
use App\Models\Supplier;
use App\Models\User;
use App\Services\SupplierService;
use App\Support\ActivityEntry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

class SupplierTest extends TestCase
{
    use RefreshDatabase;

    private User $accountant;

    private SupplierService $suppliers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->accountant = User::factory()->create()->assignRole(DefaultRole::Accountant);
        $this->suppliers = app(SupplierService::class);
    }

    public function test_a_supplier_is_added_tidied_and_logged(): void
    {
        $supplier = $this->suppliers->create($this->accountant, '  مطحنة   القدس ', '٠٥٩٩-١٢٣ ٤٥٦');

        $this->assertSame('مطحنة القدس', $supplier->name);
        $this->assertSame('0599123456', $supplier->phone);

        $activity = Activity::where('description', ActivityDescription::SupplierCreated->value)->sole();
        $this->assertSame(ActivityLogName::Purchases->value, $activity->log_name);
        $this->assertSame('مطحنة القدس', (new ActivityEntry($activity))->subjectName());
    }

    public function test_the_phone_is_optional_but_must_be_a_phone(): void
    {
        $this->assertNull($this->suppliers->create($this->accountant, 'المحل المجاور')->phone);

        foreach (['abc', '123'] as $phone) {
            try {
                $this->suppliers->create($this->accountant, "مورد {$phone}", $phone);
                $this->fail("Accepted the phone «{$phone}».");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('phone', $exception->errors());
            }
        }
    }

    public function test_names_are_unique_however_they_are_spaced(): void
    {
        $this->suppliers->create($this->accountant, 'مطحنة القدس');

        $this->expectException(ValidationException::class);
        $this->suppliers->create($this->accountant, 'مطحنة  القدس ');
    }

    public function test_a_supplier_is_archived_and_brought_back_never_deleted(): void
    {
        $supplier = $this->suppliers->create($this->accountant, 'موزع الخميرة');

        $this->suppliers->setActive($this->accountant, $supplier, false);
        $this->assertFalse($supplier->fresh()->is_active);
        $this->assertFalse(Supplier::query()->active()->whereKey($supplier->id)->exists());

        $this->suppliers->setActive($this->accountant, $supplier, true);
        $this->assertTrue($supplier->fresh()->is_active);

        $this->expectException(LogicException::class);
        $supplier->delete();
    }

    public function test_only_whoever_manages_purchases_keeps_the_list(): void
    {
        $cashier = User::factory()->create()->assignRole(DefaultRole::Cashier);

        $this->actingAs($cashier)->get(route('suppliers.index'))->assertForbidden();

        $this->expectException(AuthorizationException::class);
        $this->suppliers->create($cashier, 'مورد');
    }

    public function test_the_screen_adds_edits_and_archives(): void
    {
        $page = Livewire::actingAs($this->accountant)->test(Index::class)
            ->set('newName', 'م')
            ->call('add')
            ->assertHasErrors('newName')
            ->set('newName', 'مطحنة القدس')
            ->set('newPhone', 'abc')
            ->call('add')
            ->assertHasErrors('newPhone')
            ->set('newPhone', '0599123456')
            ->call('add')
            ->assertHasNoErrors()
            ->assertSee(['مطحنة القدس', '0599123456', 'نشط']);

        $supplier = Supplier::query()->where('name', 'مطحنة القدس')->sole();

        $page->call('startEditing', $supplier->id)
            ->set('editingPhone', '')
            ->call('saveEdit')
            ->assertHasNoErrors()
            ->assertSet('editingId', null)
            ->call('setActive', $supplier->id, false)
            ->assertSee('مؤرشف');

        $this->assertNull($supplier->fresh()->phone);
        $this->assertFalse($supplier->fresh()->is_active);
    }
}
