<?php

namespace App\Services;

final class QboFailure extends \RuntimeException
{
    public function __construct(public string $reason, public bool $temporary = false, public int $delay = 0)
    {
        parent::__construct($reason);
    }
}
