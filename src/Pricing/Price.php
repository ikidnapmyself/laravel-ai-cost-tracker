<?php

namespace Ikidnapmyself\AiCostTracker\Pricing;

use Ikidnapmyself\AiCostTracker\TokenUsage;
use InvalidArgumentException;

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
     */
    public function cost(TokenUsage $usage): int
    {
        return $usage->uncachedInputTokens() * $this->input
            + ($usage->cacheReadTokens ?? 0) * $this->cacheRead
            + ($usage->cacheWriteTokens ?? 0) * $this->cacheWrite
            + $usage->outputTokens * $this->output;
    }

    /**
     * @param  array<mixed>  $price
     */
    private static function nanos(array $price, string $key): int
    {
        return is_int($price[$key]) ? $price[$key] : throw new InvalidArgumentException("A price's [{$key}] must be an integer of nanos per token.");
    }
}
