<?php

namespace App\Services;

use Symfony\Component\HttpKernel\Exception\HttpException;

class OperatorSessionFailure extends HttpException
{
    public function __construct(int $status, public readonly string $reason, string $message)
    {
        parent::__construct($status, $message, null, ['Cache-Control' => 'no-store']);
    }
}
