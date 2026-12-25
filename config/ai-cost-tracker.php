<?php

use Ikidnapmyself\AiCostTracker\Billing\AnthropicBilling;
use Ikidnapmyself\AiCostTracker\Billing\OpenAiBilling;
use Ikidnapmyself\AiCostTracker\Gates\CapOnlyGate;
use Ikidnapmyself\AiCostTracker\Usage\AnthropicUsage;
use Ikidnapmyself\AiCostTracker\Usage\GeminiUsage;
use Ikidnapmyself\AiCostTracker\Usage\OpenAiUsage;

return [

    /*
     * The connection and table model calls are stored in. A null connection is the app's default.
     */
    'database' => [
        'connection' => env('AI_COST_TRACKER_DB_CONNECTION'),
        'table' => 'model_calls',
    ],

    /*
     * The UsageGate every call goes through: authorize before it, settle after a successful one, void after a failed
     * one. CapOnlyGate enforces the caps below and charges nobody.
     */
    'gate' => CapOnlyGate::class,

    /*
     * Settled calls per day, counted in the app's timezone. Null is no cap. The per-actor cap applies only to calls
     * made with an actor.
     */
    'caps' => [
        'daily_per_actor' => null,
        'daily_total' => null,
    ],

    /*
     * List prices in nanos of the provider's currency per token: $2 per million tokens is 2_000. Keyed by provider,
     * then by model exactly as the call names it. There's no default currency and no conversion. A model without a
     * price is recorded and flagged as unpriced. `cache_read` and `cache_write` fall back to `input` when left out.
     *
     * 'anthropic' => [
     *     'claude-sonnet-4-5' => ['currency' => 'USD', 'input' => 3_000, 'output' => 15_000, 'cache_read' => 300, 'cache_write' => 3_750],
     * ],
     */
    'prices' => [],

    /*
     * How a provider's response is turned into token counts when `Tracker::track()` isn't given a UsageSource. These read raw
     * provider replies. If you call models through laravel/ai, map each provider to LaravelAiUsage::class instead.
     */
    'usage_sources' => [
        'openai' => OpenAiUsage::class,
        'anthropic' => AnthropicUsage::class,
        'gemini' => GeminiUsage::class,
    ],

    /*
     * Reconciliation reads each provider's own usage report through its admin API. A provider without an admin key
     * is skipped, and the result says so. An API key id limits the report to the key this app calls with.
     */
    'billing' => [
        'drivers' => [
            OpenAiBilling::class,
            AnthropicBilling::class,
        ],
        'openai' => [
            'admin_key' => env('OPENAI_ADMIN_KEY'),
            'api_key_id' => env('OPENAI_API_KEY_ID'),
        ],
        'anthropic' => [
            'admin_key' => env('ANTHROPIC_ADMIN_KEY'),
            'api_key_id' => env('ANTHROPIC_API_KEY_ID'),
        ],
    ],

    /*
     * Recorded and reported tokens may differ by this share of the larger side, or by `min_tokens`, whichever is
     * more, before a model is reported as mismatched.
     */
    'reconcile' => [
        'tolerance' => 0.02,
        'min_tokens' => 1_000,
    ],

];
