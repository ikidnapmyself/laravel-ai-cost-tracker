<?php

use Ikidnapmyself\AiCostTracker\Pricing\Price;
use Ikidnapmyself\AiCostTracker\Reports\UsageReport;
use Ikidnapmyself\AiCostTracker\TokenUsage;
use Ikidnapmyself\AiCostTracker\Usage\OpenAiUsage;

it('rejects negative token counts rather than producing a negative cost', function () {
    new TokenUsage(0, -2);
})->throws(InvalidArgumentException::class);

it('rejects cache token counts exceeding the input total', function () {
    new TokenUsage(100, 0, cacheReadTokens: 80, cacheWriteTokens: 30);
})->throws(InvalidArgumentException::class);

it('does not silently truncate fractional provider token counts', function () {
    $usage = (new OpenAiUsage)->usage(['usage' => ['input_tokens' => '2.5', 'output_tokens' => 1]]);

    expect($usage)->toBeNull();
});

it('rejects an unassigned currency code', function () {
    Price::fromArray(['currency' => 'ZZZ', 'input' => 1, 'output' => 1]);
})->throws(InvalidArgumentException::class);

it('calculates the hit rate without overflowing intermediate multiplication', function () {
    $method = new ReflectionMethod(UsageReport::class, 'hitRate');

    expect($method->invoke(null, PHP_INT_MAX, PHP_INT_MAX))->toBe(10_000);
});
