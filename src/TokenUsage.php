<?php

namespace Ikidnapmyself\AiCostTracker;

/**
 * The tokens one call used, as the provider counts them.
 */
final readonly class TokenUsage
{
    /**
     * @param  int  $inputTokens  every input token, cached or not
     * @param  int|null  $cacheReadTokens  input tokens read from the prompt cache, null when the provider didn't say
     * @param  int|null  $cacheWriteTokens  input tokens written to the prompt cache, null when the provider didn't say
     */
    public function __construct(
        public int $inputTokens,
        public int $outputTokens,
        public ?int $cacheReadTokens = null,
        public ?int $cacheWriteTokens = null,
    ) {}

    public function uncachedInputTokens(): int
    {
        return max(0, $this->inputTokens - ($this->cacheReadTokens ?? 0) - ($this->cacheWriteTokens ?? 0));
    }
}
