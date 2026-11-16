<?php

namespace Tests\Unit;

use App\Enums\ActivityDescription;
use App\Enums\ActivityLogName;
use PHPUnit\Framework\TestCase;
use ReflectionEnum;

/**
 * Every value of every enum the screens show has its Arabic wording: a
 * case added without one would show an empty badge or a raw key.
 */
class EnumLabelsTest extends TestCase
{
    /** Methods that turn an enum value into words for people. */
    private const array WORDING = ['label', 'pluralLabel', 'perLabel', 'unit', 'description', 'symbol', 'tone'];

    public function test_every_case_of_every_enum_has_its_wording(): void
    {
        $checked = 0;

        foreach (glob(dirname(__DIR__, 2).'/app/Enums/*.php') as $file) {
            $class = 'App\\Enums\\'.basename($file, '.php');
            $enum = new ReflectionEnum($class);

            foreach (self::WORDING as $method) {
                if (! $enum->hasMethod($method) || $enum->getMethod($method)->getNumberOfRequiredParameters() > 0 || $enum->getMethod($method)->isStatic()) {
                    continue;
                }

                foreach ($class::cases() as $case) {
                    $text = $case->{$method}();
                    $this->assertIsString($text, "{$class}::{$case->name}->{$method}()");
                    $this->assertNotSame('', trim($text), "{$class}::{$case->name}->{$method}() is empty");
                    $checked++;
                }
            }
        }

        $this->assertGreaterThan(100, $checked);
    }

    public function test_every_activity_has_a_section_of_the_log(): void
    {
        foreach (ActivityDescription::cases() as $description) {
            $this->assertInstanceOf(ActivityLogName::class, $description->logName(), $description->value);
        }
    }
}
