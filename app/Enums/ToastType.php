<?php

namespace App\Enums;

/**
 * The kinds of toast notification. Each maps to a status color with the
 * same meaning everywhere in the system.
 */
enum ToastType: string
{
    case Success = 'success';
    case Error = 'error';
    case Warning = 'warning';
    case Info = 'info';
}
