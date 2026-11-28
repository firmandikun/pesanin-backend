<?php

namespace App\Support\TikTok;

use RuntimeException;

class TikTokShopException extends RuntimeException
{
    public function __construct(string $message, public readonly ?string $errorCode = null)
    {
        parent::__construct($message);
    }
}
