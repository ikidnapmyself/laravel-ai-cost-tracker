<?php

namespace Ikidnapmyself\AiCostTracker\Exceptions;

use RuntimeException;

/**
 * A gate refused a call before it was made. Nothing was sent to the provider.
 */
class UsageRefused extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $limit = null, public readonly ?int $used = null)
    {
        parent::__construct($message);
    }
}
