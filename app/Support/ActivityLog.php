<?php

namespace App\Support;

use App\Enums\ActivityDescription;
use App\Models\Activity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Writes an entry to the activity log in one consistent shape:
 *
 *  - description: a stable key (App\Enums\ActivityDescription);
 *  - log name:    the area it belongs to, for filtering;
 *  - causer:      the signed-in user (filled in by the package), or none
 *                 for the system and for sign-in attempts;
 *  - changes:     ['old' => [...], 'attributes' => [...]] — before and after;
 *  - properties:  context such as the device's IP address.
 *
 * Model changes to users are logged automatically (User uses LogsActivity);
 * this class is for what a model event cannot see: roles and permissions
 * (stored in pivot tables), passwords (never logged as values) and sign-ins.
 */
class ActivityLog
{
    /**
     * @param  array{old?: array<string, mixed>, attributes?: array<string, mixed>}  $changes
     * @param  array<string, mixed>  $properties
     */
    public static function record(
        ActivityDescription $description,
        ?Model $subject = null,
        array $changes = [],
        array $properties = [],
        ?Model $causer = null,
    ): ?Activity {
        $logger = activity($description->logName()->value)
            ->event($description->value)
            ->withChanges($changes)
            ->withProperties([...self::requestContext(), ...$properties]);

        if ($subject) {
            $logger->performedOn($subject);
        }

        if ($causer) {
            $logger->causedBy($causer);
        }

        /** @var Activity|null */
        return $logger->log($description->value);
    }

    /**
     * Only the entries of a list that changed, as before/after.
     * Order does not matter: ['a', 'b'] and ['b', 'a'] are the same.
     *
     * @param  array<string, list<string>>  $old
     * @param  array<string, list<string>>  $new
     * @return array{old?: array<string, list<string>>, attributes?: array<string, list<string>>}
     */
    public static function listChanges(array $old, array $new): array
    {
        $changes = [];

        foreach ($new as $key => $values) {
            $before = $old[$key] ?? [];
            sort($before);
            sort($values);

            if ($before !== $values) {
                $changes['old'][$key] = $before;
                $changes['attributes'][$key] = $values;
            }
        }

        return $changes;
    }

    /**
     * Where the request came from. Recorded with every entry so a sign-in
     * or a change can be traced to a device.
     *
     * @return array{ip?: string, user_agent?: string}
     */
    private static function requestContext(): array
    {
        // On the demo site every visitor can read the log: no one's address is kept.
        if (DemoMode::on() || (app()->runningInConsole() && ! app()->runningUnitTests())) {
            return [];
        }

        return array_filter([
            'ip' => request()->ip(),
            'user_agent' => Str::limit((string) request()->userAgent(), 250, ''),
        ]);
    }
}
