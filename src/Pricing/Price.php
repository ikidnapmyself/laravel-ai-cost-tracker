<?php

namespace Ikidnapmyself\AiCostTracker\Pricing;

use Ikidnapmyself\AiCostTracker\TokenUsage;
use InvalidArgumentException;
use OverflowException;

/**
 * A model's list price in nanos of the provider's currency per token.
 */
final readonly class Price
{
    public function __construct(
        public string $currency,
        public int $input,
        public int $output,
        public int $cacheRead,
        public int $cacheWrite,
    ) {
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new InvalidArgumentException("A price's currency must be a three-letter ISO 4217 code, got [{$currency}].");
        }

        if (min($input, $output, $cacheRead, $cacheWrite) < 0) {
            throw new InvalidArgumentException('A price may not be negative.');
        }
    }

    /**
     * @param  array<mixed>  $price
     */
    public static function fromArray(array $price): self
    {
        foreach (['currency', 'input', 'output'] as $key) {
            if (! array_key_exists($key, $price)) {
                throw new InvalidArgumentException("A price needs [{$key}].");
            }
        }

        $input = self::nanos($price, 'input');

        return new self(
            is_string($price['currency']) ? $price['currency'] : '',
            $input,
            self::nanos($price, 'output'),
            array_key_exists('cache_read', $price) ? self::nanos($price, 'cache_read') : $input,
            array_key_exists('cache_write', $price) ? self::nanos($price, 'cache_write') : $input,
        );
    }

    /**
     * Uncached input at the input price, cache reads and writes at their own, output at the output price.
     *
     * @throws InvalidArgumentException when a token count is negative
     * @throws OverflowException when the cost doesn't fit in an integer
     */
    public function cost(TokenUsage $usage): int
    {
        if (min($usage->inputTokens, $usage->outputTokens, $usage->cacheReadTokens ?? 0, $usage->cacheWriteTokens ?? 0) < 0) {
            throw new InvalidArgumentException('Token counts may not be negative.');
        }

        $cost = 0;

        foreach ([
            [$usage->uncachedInputTokens(), $this->input],
            [$usage->cacheReadTokens ?? 0, $this->cacheRead],
            [$usage->cacheWriteTokens ?? 0, $this->cacheWrite],
            [$usage->outputTokens, $this->output],
        ] as [$tokens, $nanos]) {
            if ($nanos > 0 && ($tokens > intdiv(PHP_INT_MAX, $nanos) || $tokens * $nanos > PHP_INT_MAX - $cost)) {
                throw new OverflowException('The cost is too large for an integer of nanos.');
            }

            $cost += $tokens * $nanos;
        }

        return $cost;
    }

    /**
     * @param  array<mixed>  $price
     */
    private static function nanos(array $price, string $key): int
    {
        return is_int($price[$key]) ? $price[$key] : throw new InvalidArgumentException("A price's [{$key}] must be an integer of nanos per token.");
    }
}
