<?php

namespace XeWidget;

/** An answer to an app (/v1) that isn't a success: a `type` programs act on, a message people read, an HTTP status. */
final class ApiError extends \RuntimeException
{
    public function __construct(public readonly string $type, string $message, public readonly int $status = 400)
    {
        parent::__construct($message);
    }
}
