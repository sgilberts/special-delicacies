<?php

namespace App\Services\Deployment\GitHub;

use RuntimeException;

/**
 * A GitHub request that could not be completed, carrying a message that is
 * safe to show an administrator. It never contains the credential.
 */
class GitHubException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 0)
    {
        parent::__construct($message);
    }
}
