<?php

namespace App\Models;

use App\Enums\SequenceName;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * One numbering counter. Use App\Services\SequenceService, never this
 * model directly: the service is what makes the numbers safe.
 *
 * @property SequenceName $name
 * @property int $next_value
 */
#[Fillable(['name', 'next_value'])]
class Sequence extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'name' => SequenceName::class,
            'next_value' => 'integer',
        ];
    }
}
