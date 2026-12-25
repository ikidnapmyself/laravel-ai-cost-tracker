<?php

namespace Ikidnapmyself\AiCostTracker\Usage;

use Ikidnapmyself\AiCostTracker\Contracts\UsageSource;
use Ikidnapmyself\AiCostTracker\TokenUsage;

/**
 * Reads the `usage` of a laravel/ai response, or of any object whose `usage` has `inputTokens` and `outputTokens`,
 * with `cacheReadInputTokens` and `cacheWriteInputTokens` when set. Input tokens already include the cached ones.
 */
final class LaravelAiUsage implements UsageSource
{
    use ReadsResponses;

    public function usage(mixed $response): ?TokenUsage
    {
        $usage = is_object($response) && isset($response->usage) && is_object($response->usage) ? $response->usage : null;

        if ($usage === null) {
            return null;
        }

        $input = $this->int($usage->inputTokens ?? null);
        $output = $this->int($usage->outputTokens ?? null);

        if ($input === null || $output === null) {
            return null;
        }

        return new TokenUsage($input, $output, $this->int($usage->cacheReadInputTokens ?? null), $this->int($usage->cacheWriteInputTokens ?? null));
    }
}
