<?php

use Ikidnapmyself\AiCostTracker\Pricing\Price;
use Ikidnapmyself\AiCostTracker\TokenUsage;
use Ikidnapmyself\AiCostTracker\Usage\OpenAiUsage;

it('rejects negative token usage before it can produce a negative cost', function () {
    expect(fn () => new TokenUsage(0, -1))->toThrow(InvalidArgumentException::class);
});

it('rejects cache token counts exceeding the total input', function () {
    expect(fn () => new TokenUsage(100, 0, cacheReadTokens: 300))->toThrow(InvalidArgumentException::class);
});

it('rejects fractional token counts in provider responses', function () {
    $usage = (new OpenAiUsage)->usage(['usage' => ['input_tokens' => '1.9', 'output_tokens' => 0]]);

    expect($usage)->toBeNull();
});

it('handles an out-of-range price calculation without converting money to a float', function () {
    $price = new Price('USD', 1, 1, 1, 1);

    expect(fn () => $price->cost(new TokenUsage(PHP_INT_MAX, 1)))
        ->toThrow(OverflowException::class);
});
