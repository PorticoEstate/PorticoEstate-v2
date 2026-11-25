<?php

namespace App\modules\bookingfrontend\helpers;

/**
 * PATCH and PUT /bookingfrontend/applications/partials/{id} change an application only while it is in the cart, that
 * is while its stored status is NEWPARTIAL1 (operator ruling 2026-11-25). The service throws this from inside the
 * transaction that would write, after locking the application's row, and the controller answers 403 and changes nothing.
 */
class NotInCartException extends \Exception
{
    public const MESSAGE = 'Only an application in the cart can be changed';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
