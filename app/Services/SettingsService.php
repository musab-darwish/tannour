<?php

namespace App\Services;

use App\Enums\ActivityDescription;
use App\Enums\Permission;
use App\Enums\SettingKey;
use App\Models\Setting;
use App\Models\TransferMethod;
use App\Models\User;
use App\Support\ActivityLog;
use App\Support\DemoMode;
use App\Support\Numbers;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

/**
 * Reads and saves the general settings. Reading is open to the code that
 * needs a value; changing them is for whoever manages the settings
 * (checked here).
 *
 * All rows are loaded in one query, the first time a setting is needed in a
 * request. A key with no saved row answers with its default.
 */
class SettingsService
{
    /** Private disk: the logo is served through an authenticated route. */
    public const string LOGO_DISK = 'local';

    /** @var array<string, string|null>|null */
    private ?array $saved = null;

    public function get(SettingKey $key): string
    {
        $this->saved ??= Setting::query()->pluck('value', 'key')->all();

        return $this->saved[$key->value] ?? $key->default();
    }

    /**
     * The bakery's details as printed on an invoice, kept with it so a
     * reprint years later shows what the customer got.
     *
     * @return array{bakery_name: string, bakery_address: ?string, bakery_phone: ?string}
     */
    public function issuerSnapshot(): array
    {
        $optional = fn (SettingKey $key): ?string => $this->get($key) !== '' ? $this->get($key) : null;

        return [
            'bakery_name' => $this->get(SettingKey::BakeryName),
            'bakery_address' => $optional(SettingKey::BakeryAddress),
            'bakery_phone' => $optional(SettingKey::BakeryPhone),
        ];
    }

    /**
     * The bakery as an institution's invoice shows it: also where to pay by
     * transfer, the active methods that have an account number. Kept with
     * the invoice, so a number changed later never changes what an
     * institution was given.
     *
     * @return array{bakery_name: string, bakery_address: ?string, bakery_phone: ?string, transfer_accounts: list<array{name: string, holder: ?string, number: string}>}
     */
    public function institutionIssuerSnapshot(): array
    {
        return [
            ...$this->issuerSnapshot(),
            'transfer_accounts' => TransferMethod::query()
                ->active()
                ->whereNotNull('account_number')
                ->where('account_number', '!=', '')
                ->orderBy('name')
                ->get()
                ->map(fn (TransferMethod $method): array => [
                    'name' => $method->name,
                    'holder' => $method->account_holder,
                    'number' => $method->account_number,
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * The quick-weight buttons for the sale screen, smallest first.
     *
     * @return list<string>
     */
    public function quickWeights(): array
    {
        return explode(',', $this->get(SettingKey::QuickWeights));
    }

    /**
     * Save the text settings. Only keys in the catalog are read, whatever
     * else was sent, and only what actually changed is written and logged.
     *
     * @param  array<string, mixed>  $values  keyed by SettingKey value
     */
    public function save(array $values, User $actor): void
    {
        Gate::forUser($actor)->authorize(Permission::ManageSettings->value);
        DemoMode::refuse();

        $input = [];
        $rules = [];

        foreach (SettingKey::editable() as $key) {
            $value = $values[$key->value] ?? null;
            $input[$key->value] = is_string($value) ? Numbers::normalizeDigits($value) : $value;
            $rules[$key->value] = $key->rules();
        }

        Validator::make($input, $rules)->validate();

        $changes = [];

        foreach (SettingKey::editable() as $key) {
            $new = $this->canonical($key, (string) $input[$key->value]);
            $old = $this->get($key);

            if ($new !== $old) {
                $changes['old'][$key->value] = $old;
                $changes['attributes'][$key->value] = $new;
            }
        }

        if ($changes !== []) {
            $this->write($changes, $actor);
        }
    }

    /**
     * Replace the logo. The file name is random, so an old copy in a
     * browser cache is never mistaken for the new one.
     */
    public function setLogo(UploadedFile $file, User $actor): void
    {
        Gate::forUser($actor)->authorize(Permission::ManageSettings->value);
        DemoMode::refuse();

        $old = $this->get(SettingKey::BakeryLogo);
        $path = $file->store('branding', self::LOGO_DISK);

        $this->write([
            'old' => [SettingKey::BakeryLogo->value => $old],
            'attributes' => [SettingKey::BakeryLogo->value => $path],
        ], $actor);

        $this->deleteFile($old);
    }

    public function removeLogo(User $actor): void
    {
        Gate::forUser($actor)->authorize(Permission::ManageSettings->value);
        DemoMode::refuse();

        $old = $this->get(SettingKey::BakeryLogo);

        if ($old === '') {
            return;
        }

        $this->write([
            'old' => [SettingKey::BakeryLogo->value => $old],
            'attributes' => [SettingKey::BakeryLogo->value => ''],
        ], $actor);

        $this->deleteFile($old);
    }

    /**
     * The form of a value that is stored and compared: "25" and "25.0" are
     * the same weight, and "2, 1" is the same list as "1,2".
     */
    private function canonical(SettingKey $key, string $value): string
    {
        if ($key->isDecimal()) {
            return bcadd($value, '0', 3);
        }

        if (in_array($key, [SettingKey::MaxCashierPurchase, SettingKey::ShiftShortageAlert], true)) {
            return bcadd($value, '0', 2);
        }

        if (in_array($key, [SettingKey::StaleDepositDays, SettingKey::MaxBatchLossPercent, SettingKey::CostRiseAlertPercent, SettingKey::DefaultPaymentTermsDays], true)) {
            return (string) (int) $value;   // "030" is 30
        }

        if ($key === SettingKey::QuickWeights) {
            $weights = array_map('trim', explode(',', $value));
            usort($weights, fn (string $a, string $b): int => bccomp($a, $b, 3));

            return implode(',', array_map(Numbers::trimDecimal(...), $weights));
        }

        return trim($value);
    }

    /**
     * @param  array{old: array<string, string>, attributes: array<string, string>}  $changes
     */
    private function write(array $changes, User $actor): void
    {
        DB::transaction(function () use ($changes, $actor): void {
            foreach ($changes['attributes'] as $key => $value) {
                Setting::query()->updateOrCreate(['key' => $key], ['value' => $value]);
            }

            ActivityLog::record(ActivityDescription::SettingsChanged, changes: $changes, causer: $actor);
        });

        $this->saved = null;
    }

    private function deleteFile(string $path): void
    {
        if ($path !== '') {
            Storage::disk(self::LOGO_DISK)->delete($path);
        }
    }
}
