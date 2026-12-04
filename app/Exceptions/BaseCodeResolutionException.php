<?php

namespace App\Exceptions;

class BaseCodeResolutionException extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message, public readonly ?string $issueCode = null, public readonly array $issueValues = [])
    {
        parent::__construct($message);
    }
}
