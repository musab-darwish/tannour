<?php

namespace App\Livewire\Forms;

use App\Enums\InitiativeDistribution;
use App\Models\Initiative;
use App\Services\InitiativeService;
use App\Support\Numbers;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Form;

/**
 * The fields of the create/edit initiative screen. The service checks them.
 */
class InitiativeForm extends Form
{
    /** The initiative being edited (null for a new one). Only the server sets it. */
    #[Locked]
    public ?Initiative $initiative = null;

    public string $sponsor_id = '';

    public string $name = '';

    public string $starts_on = '';

    /** Empty: open until an end is known. */
    public string $ends_on = '';

    public string $distribution = 'free';

    public string $subsidized_price = '';

    /** Kilos one person may buy in a day; empty: no limit. */
    public string $per_person_limit_kg = '';

    public function setInitiative(Initiative $initiative): void
    {
        $this->initiative = $initiative;
        $this->sponsor_id = (string) $initiative->sponsor_id;
        $this->name = $initiative->name;
        $this->starts_on = $initiative->starts_on->toDateString();
        $this->ends_on = (string) $initiative->ends_on?->toDateString();
        $this->distribution = $initiative->distribution->value;
        $this->subsidized_price = (string) $initiative->subsidized_price;
        $this->per_person_limit_kg = Numbers::trimDecimal((string) $initiative->per_person_limit_kg);
    }

    public function isSold(): bool
    {
        return InitiativeDistribution::tryFrom($this->distribution)?->isSold() ?? false;
    }

    public function save(InitiativeService $initiatives): Initiative
    {
        $this->resetValidation();

        try {
            return $initiatives->save(auth()->user(), $this->initiative, $this->except('initiative'));
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn (array $messages, string $field): array => ["form.{$field}" => $messages])
                ->all());
        }
    }
}
