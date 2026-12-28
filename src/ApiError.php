<?php
declare(strict_types=1);

namespace WM;

final class ApiError extends \RuntimeException
{
    public function __construct(public readonly int $status, string $message, public readonly array $extra = [])
    {
        parent::__construct($message);
    }
}
