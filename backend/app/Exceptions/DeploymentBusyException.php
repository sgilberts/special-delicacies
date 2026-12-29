<?php

namespace App\Exceptions;

use RuntimeException;

/** Another deployment operation holds the lock. */
class DeploymentBusyException extends RuntimeException
{
}
