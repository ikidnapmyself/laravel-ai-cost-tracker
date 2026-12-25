<?php

use GuzzleHttp\Psr7\Response as Psr7Response;
use Ikidnapmyself\AiCostTracker\TokenUsage;
use Ikidnapmyself\AiCostTracker\Usage\AnthropicUsage;
use Ikidnapmyself\AiCostTracker\Usage\GeminiUsage;
use Ikidnapmyself\AiCostTracker\Usage\LaravelAiUsage;
use Ikidnapmyself\AiCostTracker\Usage\OpenAiUsage;
use Illuminate\Http\Client\Response;

it('reads a Chat Completions reply', function () {
    expect((new OpenAiUsage)->usage(['usage' => ['prompt_tokens' => 1_000, 'completion_tokens' => 200, 'prompt_tokens_details' => ['cached_tokens' => 600]]]))
        ->toEqual(new TokenUsage(1_000, 200, 600));
});

it('reads a Responses API reply from an HTTP response', function () {
    $response = new Response(new Psr7Response(200, [], (string) json_encode(['usage' => ['input_tokens' => 50, 'output_tokens' => 20, 'input_tokens_details' => ['cached_tokens' => 0]]])));

    expect((new OpenAiUsage)->usage($response))->toEqual(new TokenUsage(50, 20, 0));
});

it('adds Anthropic cache reads and writes back into input', function () {
    $reply = (string) json_encode(['usage' => ['input_tokens' => 100, 'cache_read_input_tokens' => 800, 'cache_creation_input_tokens' => 50, 'output_tokens' => 30]]);

    expect((new AnthropicUsage)->usage($reply))->toEqual(new TokenUsage(950, 30, 800, 50));
});

it('reads an Anthropic reply without cache fields', function () {
    expect((new AnthropicUsage)->usage(['usage' => ['input_tokens' => 100, 'output_tokens' => 30]]))->toEqual(new TokenUsage(100, 30));
});

it('counts Gemini thinking tokens as output', function () {
    expect((new GeminiUsage)->usage(['usageMetadata' => ['promptTokenCount' => 1_000, 'candidatesTokenCount' => 100, 'thoughtsTokenCount' => 50, 'cachedContentTokenCount' => 400]]))
        ->toEqual(new TokenUsage(1_000, 150, 400));
});

it('reads a laravel/ai style response object', function () {
    $response = (object) ['usage' => (object) ['inputTokens' => 1_000, 'outputTokens' => 100, 'cacheReadInputTokens' => 300, 'cacheWriteInputTokens' => null]];

    expect((new LaravelAiUsage)->usage($response))->toEqual(new TokenUsage(1_000, 100, 300));
});

it('returns null for a response without usage', function (mixed $response) {
    expect((new OpenAiUsage)->usage($response))->toBeNull()
        ->and((new AnthropicUsage)->usage($response))->toBeNull()
        ->and((new GeminiUsage)->usage($response))->toBeNull()
        ->and((new LaravelAiUsage)->usage($response))->toBeNull();
})->with([
    'text' => ['hello'],
    'null' => [null],
    'empty usage' => [['usage' => []]],
    'object' => [(object) ['text' => 'hi']],
]);
