<?php

namespace Ikidnapmyself\AiCostTracker\Usage;

use Ikidnapmyself\AiCostTracker\Contracts\UsageSource;
use Ikidnapmyself\AiCostTracker\TokenUsage;

/**
 * Reads `usageMetadata` from a Gemini API reply. Thinking tokens are billed as output.
 */
final class GeminiUsage implements UsageSource
{
    use ReadsResponses;

    public function usage(mixed $response): ?TokenUsage
    {
        $usage = $this->body($response)['usageMetadata'] ?? null;

        if (! is_array($usage)) {
            return null;
        }

        $input = $this->int($usage['promptTokenCount'] ?? null);

        if ($input === null) {
            return null;
        }

        $output = ($this->int($usage['candidatesTokenCount'] ?? null) ?? 0) + ($this->int($usage['thoughtsTokenCount'] ?? null) ?? 0);

        return new TokenUsage($input, $output, $this->int($usage['cachedContentTokenCount'] ?? null));
    }
}
