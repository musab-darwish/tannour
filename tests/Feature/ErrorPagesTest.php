<?php

namespace Tests\Feature;

use App\Enums\DefaultRole;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

/**
 * With APP_DEBUG off, as on the server, people see Tannour's Arabic error
 * pages, never Laravel's English ones nor anything about the error itself.
 */
class ErrorPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        Route::middleware('web')->group(function (): void {
            Route::get('/_test/expired', fn () => abort(419));
            Route::get('/_test/broken', fn () => throw new RuntimeException('SQLSTATE secret details'));
            Route::get('/_test/gone', fn () => abort(410));
        });
    }

    public function test_a_missing_page_says_so_in_arabic(): void
    {
        $this->get('/no-such-page')
            ->assertNotFound()
            ->assertSee('dir="rtl"', false)
            ->assertSee(['404', 'الصفحة غير موجودة', 'الصفحة الرئيسية'])
            ->assertDontSee('Not Found');
    }

    public function test_a_forbidden_page_says_who_to_ask(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->actingAs(User::factory()->create()->assignRole(DefaultRole::Cashier))
            ->get(route('users.index'))
            ->assertForbidden()
            ->assertSee(['لا تملك صلاحية هذه الصفحة', 'صاحب المخبز'])
            ->assertDontSee('This action is unauthorized');
    }

    public function test_a_server_error_shows_nothing_of_the_error_itself(): void
    {
        $this->get('/_test/broken')
            ->assertServerError()
            ->assertSee(['حدث خطأ غير متوقع', 'كل عملية تُحفظ كاملة أو لا تُحفظ'])
            ->assertDontSee('SQLSTATE')
            ->assertDontSee('RuntimeException');
    }

    public function test_an_expired_page_links_back_only_inside_the_site(): void
    {
        $this->get('/_test/expired', ['Referer' => url('/sell')])
            ->assertStatus(419)
            ->assertSee('انتهت صلاحية الصفحة')
            ->assertSee('href="'.url('/sell').'"', false);

        $this->get('/_test/expired', ['Referer' => 'https://evil.example/phish'])
            ->assertStatus(419)
            ->assertDontSee('evil.example')
            ->assertSee('href="'.url('/').'"', false);
    }

    public function test_any_other_client_error_falls_back_to_the_arabic_page(): void
    {
        $this->get('/_test/gone')
            ->assertStatus(410)
            ->assertSee(['410', 'تعذّر تنفيذ الطلب']);
    }
}
