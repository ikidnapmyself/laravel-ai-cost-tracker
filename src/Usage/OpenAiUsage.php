<?php

namespace Ikidnapmyself\AiCostTracker\Usage;

use Ikidnapmyself\AiCostTracker\Contracts\UsageSource;
use Ikidnapmyself\AiCostTracker\TokenUsage;

/**
 * Reads `usage` from a Chat Completions or Responses API reply. Input tokens already include the cached ones, and
 * OpenAI doesn't bill cache writes.
 */
final class OpenAiUsage implements UsageSource
{
    use ReadsResponses;

    public function usage(mixed $response): ?TokenUsage
    {
        $usage = $this->body($response)['usage'] ?? null;

        if (! is_array($usage)) {
            return null;
        }

        $input = $this->int($usage['input_tokens'] ?? $usage['prompt_tokens'] ?? null);
        $output = $this->int($usage['output_tokens'] ?? $usage['completion_tokens'] ?? null);

        if ($input === null || $output === null) {
            return null;
        }

        $details = $usage['input_tokens_details'] ?? $usage['prompt_tokens_details'] ?? null;

        return new TokenUsage($input, $output, is_array($details) ? $this->int($details['cached_tokens'] ?? null) : null);
    }
}
