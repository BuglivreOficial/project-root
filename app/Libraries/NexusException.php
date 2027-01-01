<?php

declare(strict_types=1);

namespace App\Libraries;

use RuntimeException;

/**
 * Falha ao consultar a Nexus. O código é o status HTTP que a nossa API deve responder.
 */
class NexusException extends RuntimeException
{
    public function __construct(string $message, int $status, public readonly ?int $retryAfter = null)
    {
        parent::__construct($message, $status);
    }
}
