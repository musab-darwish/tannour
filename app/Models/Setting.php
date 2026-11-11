<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * One saved setting. Read and write through App\Services\SettingsService,
 * which knows the defaults and the validation of each key.
 */
#[Fillable(['key', 'value'])]
class Setting extends Model {}
