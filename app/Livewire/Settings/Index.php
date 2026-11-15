<?php

namespace App\Livewire\Settings;

use App\Enums\Permission;
use App\Enums\SettingKey;
use App\Livewire\Concerns\ShowsToasts;
use App\Services\SettingsService;
use App\Support\Numbers;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

#[Title('الإعدادات')]
class Index extends Component
{
    use ShowsToasts, WithFileUploads;

    /**
     * The text settings, keyed by SettingKey value.
     *
     * @var array<string, mixed>
     */
    public array $values = [];

    /**
     * A newly chosen logo, until it is saved.
     *
     * @var TemporaryUploadedFile|null
     */
    public $logo = null;

    /**
     * Runs on every request, so a permission removed while the page is
     * open takes effect at once.
     */
    public function boot(): void
    {
        Gate::authorize(Permission::ManageSettings->value);
    }

    public function mount(SettingsService $settings): void
    {
        $this->fillFrom($settings);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = [
            // PNG and JPEG only: an SVG can carry scripts.
            'logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg', 'max:1024', 'dimensions:max_width=2000,max_height=2000'],
        ];

        foreach (SettingKey::editable() as $key) {
            $rules["values.{$key->value}"] = $key->rules();
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function validationAttributes(): array
    {
        $attributes = [];

        foreach (SettingKey::editable() as $key) {
            $attributes["values.{$key->value}"] = $key->label();
        }

        return $attributes;
    }

    public function updatedLogo(): void
    {
        $this->validateOnly('logo');
    }

    public function save(SettingsService $settings): void
    {
        foreach ($this->values as $key => $value) {
            if (is_string($value)) {
                $this->values[$key] = Numbers::normalizeDigits($value);
            }
        }

        $this->validate();

        $settings->save($this->values, auth()->user());

        if ($this->logo) {
            $settings->setLogo($this->logo, auth()->user());
            $this->reset('logo');
        }

        $this->fillFrom($settings);
        $this->toast('حُفظت الإعدادات.');
    }

    public function discardLogo(): void
    {
        $this->reset('logo');
        $this->resetValidation('logo');
    }

    public function removeLogo(SettingsService $settings): void
    {
        $settings->removeLogo(auth()->user());
        $this->toast('حُذف الشعار.');
    }

    public function render(SettingsService $settings): View
    {
        return view('livewire.settings.index', [
            'hasLogo' => $settings->get(SettingKey::BakeryLogo) !== '',
            'logoVersion' => md5($settings->get(SettingKey::BakeryLogo)),
            'roundingSteps' => SettingKey::ROUNDING_STEPS,
            'currencyForms' => SettingKey::CURRENCY_FORMS,
            'workDayHours' => SettingKey::WORK_DAY_HOURS,
        ]);
    }

    private function fillFrom(SettingsService $settings): void
    {
        foreach (SettingKey::editable() as $key) {
            $value = $settings->get($key);

            $this->values[$key->value] = match (true) {
                $key->isDecimal() => Numbers::trimDecimal($value),
                $key === SettingKey::QuickWeights => str_replace(',', ', ', $value),
                default => $value,
            };
        }
    }
}
