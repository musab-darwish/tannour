<?php

namespace Tests\Feature;

use Tests\TestCase;

class AppConfigurationTest extends TestCase
{
    public function test_application_runs_on_the_bakery_local_time(): void
    {
        $this->assertSame('Asia/Gaza', config('app.timezone'));
        $this->assertSame('Asia/Gaza', now()->timezoneName);
    }

    public function test_application_locale_is_arabic(): void
    {
        $this->assertSame('ar', app()->getLocale());
    }

    public function test_dates_are_formatted_with_western_digits(): void
    {
        $formatted = now()->setDate(2026, 11, 10)->translatedFormat('j F Y');

        $this->assertStringContainsString('10', $formatted);
        $this->assertStringContainsString('2026', $formatted);
        $this->assertDoesNotMatchRegularExpression('/[٠-٩]/u', $formatted);
    }
}
