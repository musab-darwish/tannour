<?php

namespace App\Support;

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * A change the demo site does not allow. On a screen it becomes a toast
 * (see AppServiceProvider); anywhere else, a plain 403.
 */
class RefusedInDemo extends AccessDeniedHttpException
{
    public function __construct()
    {
        parent::__construct('غير متاح في نسخة العرض.');
    }
}
