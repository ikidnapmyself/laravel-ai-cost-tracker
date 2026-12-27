<?php

use Ikidnapmyself\AiCostTracker\Pricing\Price;
use Ikidnapmyself\AiCostTracker\Pricing\Prices;
use Ikidnapmyself\AiCostTracker\TokenUsage;

it('prices uncached input, cache reads, cache writes and output separately', function () {
    $price = Price::fromArray(['currency' => 'USD', 'input' => 2_000, 'output' => 10_000, 'cache_read' => 200, 'cache_write' => 2_500]);

    expect($price->cost(new TokenUsage(1_000, 100)))->toBe(3_000_000)
        ->and($price->cost(new TokenUsage(1_000, 100, cacheReadTokens: 600, cacheWriteTokens: 300)))->toBe(100 * 2_000 + 600 * 200 + 300 * 2_500 + 100 * 10_000);
});

it('prices cache reads and writes at the input price when they are left out', function () {
    $price = Price::fromArray(['currency' => 'EUR', 'input' => 1_000, 'output' => 3_000]);

    expect($price->cacheRead)->toBe(1_000)
        ->and($price->cacheWrite)->toBe(1_000)
        ->and($price->cost(new TokenUsage(1_000, 0, cacheReadTokens: 400)))->toBe(1_000_000);
});

it('never prices more cached tokens than input as negative uncached input', function () {
    $price = Price::fromArray(['currency' => 'USD', 'input' => 1_000, 'output' => 0, 'cache_read' => 100]);

    expect($price->cost(new TokenUsage(100, 0, cacheReadTokens: 300)))->toBe(300 * 100);
});

it('rejects a malformed price', function (array $price) {
    Price::fromArray($price);
})->with([
    'no currency' => [['input' => 1, 'output' => 1]],
    'lower-case currency' => [['currency' => 'usd', 'input' => 1, 'output' => 1]],
    'float nanos' => [['currency' => 'USD', 'input' => 1.5, 'output' => 1]],
    'negative' => [['currency' => 'USD', 'input' => -1, 'output' => 1]],
    'no output' => [['currency' => 'USD', 'input' => 1]],
])->throws(InvalidArgumentException::class);

it('looks a price up by model name even when the name has dots', function () {
    expect(app(Prices::class)->for('anthropic', 'claude-test-1.5')?->input)->toBe(2_000)
        ->and(app(Prices::class)->for('anthropic', 'claude-test-2'))->toBeNull()
        ->and(app(Prices::class)->for('acme', 'claude-test-1.5'))->toBeNull();
});

it('refuses to price a negative token count', function () {
    Price::fromArray(['currency' => 'USD', 'input' => 1, 'output' => 1])->cost(new TokenUsage(10, -1));
})->throws(InvalidArgumentException::class);

it('refuses a cost too large for an integer instead of turning it into a float', function () {
    Price::fromArray(['currency' => 'USD', 'input' => 2, 'output' => 1])->cost(new TokenUsage(PHP_INT_MAX, 0));
})->throws(OverflowException::class);
