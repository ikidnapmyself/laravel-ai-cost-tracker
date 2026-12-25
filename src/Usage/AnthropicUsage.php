<?php

namespace Ikidnapmyself\AiCostTracker\Usage;

use Ikidnapmyself\AiCostTracker\Contracts\UsageSource;
use Ikidnapmyself\AiCostTracker\TokenUsage;

/**
 * Reads `usage` from a Messages API reply. Anthropic's `input_tokens` leaves out cache reads and writes, so they're
 * added back.
 */
final class AnthropicUsage implements UsageSource
{
    use ReadsResponses;

    public function usage(mixed $response): ?TokenUsage
    {
        $usage = $this->body($response)['usage'] ?? null;

        if (! is_array($usage)) {
            return null;
        }

        $uncached = $this->int($usage['input_tokens'] ?? null);
        $output = $this->int($usage['output_tokens'] ?? null);

        if ($uncached === null || $output === null) {
            return null;
        }

        $read = $this->int($usage['cache_read_input_tokens'] ?? null);
        $write = $this->int($usage['cache_creation_input_tokens'] ?? null);

        return new TokenUsage($uncached + ($read ?? 0) + ($write ?? 0), $output, $read, $write);
    }
}
