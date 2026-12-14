<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

final class EvolutionApiException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $httpStatus = null)
    {
        parent::__construct($message);
    }
}
