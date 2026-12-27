<?php

use Ikidnapmyself\AiCostTracker\Authorization;
use Ikidnapmyself\AiCostTracker\Contracts\UsageGate;
use Ikidnapmyself\AiCostTracker\ModelCallOutcome;
use Ikidnapmyself\AiCostTracker\Models\ModelCall;
use Ikidnapmyself\AiCostTracker\Tests\Support\Document;
use Ikidnapmyself\AiCostTracker\TokenUsage;
use Ikidnapmyself\AiCostTracker\Tracker;
use Ikidnapmyself\AiCostTracker\Usage\LaravelAiUsage;
use Ikidnapmyself\AiCostTracker\UsageRequest;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

function tracker(): Tracker
{
    return app(Tracker::class);
}

it('records a rejected then an accepted attempt and settles only the accepted one', function () {
    $actor = person();
    $request = usageRequest(actor: $actor);

    tracker()->void(tracker()->authorize($request), new TokenUsage(1_000, 300), ModelCallOutcome::Rejected, 700);
    tracker()->settle(tracker()->authorize($request), new TokenUsage(1_000, 200), 800);

    $calls = ModelCall::query()->orderBy('duration_ms')->get();
    expect($calls->pluck('outcome')->all())->toBe([ModelCallOutcome::Rejected, ModelCallOutcome::Accepted])
        ->and($calls->pluck('subject_id')->unique()->all())->toBe([(string) $request->subject->getKey()])
        ->and($calls->pluck('subject_type')->unique()->all())->toBe([Document::class])
        ->and($calls->pluck('actor_id')->unique()->all())->toBe([$actor->id])
        ->and($calls->pluck('provider')->unique()->all())->toBe(['anthropic'])
        ->and($calls->pluck('currency')->unique()->all())->toBe(['USD'])
        ->and($calls->first()?->cost_nanos)->toBe(1_000 * 2_000 + 300 * 10_000);
});

it('records a provider failure with no tokens or cost', function () {
    $call = tracker()->void(tracker()->authorize(usageRequest()), durationMs: 50);

    expect($call?->fresh())
        ->outcome->toBe(ModelCallOutcome::Failed)
        ->input_tokens->toBeNull()
        ->output_tokens->toBeNull()
        ->cost_nanos->toBeNull()
        ->currency->toBe('USD');
});

it('records the tokens of a reply it could not use', function () {
    $call = tracker()->void(tracker()->authorize(usageRequest()), new TokenUsage(1_000, 8_000, cacheReadTokens: 400), ModelCallOutcome::Rejected);

    expect($call?->fresh())
        ->outcome->toBe(ModelCallOutcome::Rejected)
        ->input_tokens->toBe(1_000)
        ->output_tokens->toBe(8_000)
        ->cache_read_tokens->toBe(400)
        ->cost_nanos->toBeGreaterThan(0);
});

it('stores the prices at call time and the cost', function () {
    $call = tracker()->settle(tracker()->authorize(usageRequest()), new TokenUsage(1_000, 100), 900);
    config(['ai-cost-tracker.prices' => []]);

    expect($call?->fresh())
        ->input_nanos->toBe(2_000)
        ->output_nanos->toBe(10_000)
        ->cache_read_nanos->toBe(200)
        ->cache_write_nanos->toBe(2_500)
        ->cost_nanos->toBe(3_000_000)
        ->duration_ms->toBe(900)
        ->actor_type->toBeNull();
});

it('records an unpriced model, flags it and leaves its cost null', function () {
    $call = tracker()->settle(tracker()->authorize(usageRequest('openai', 'gpt-unknown')), new TokenUsage(1_000, 100), 900);

    expect($call?->fresh())
        ->input_tokens->toBe(1_000)
        ->currency->toBeNull()
        ->input_nanos->toBeNull()
        ->cost_nanos->toBeNull()
        ->isUnpriced()->toBeTrue()
        ->and(ModelCall::query()->unpriced()->count())->toBe(1);
});

it('treats a malformed price as unpriced and reports it', function () {
    Exceptions::fake();
    config(['ai-cost-tracker.prices.openai' => ['gpt-bad' => ['currency' => 'dollars', 'input' => 1, 'output' => 1]]]);

    $call = tracker()->settle(tracker()->authorize(usageRequest('openai', 'gpt-bad')), new TokenUsage(10, 10), 5);

    expect($call?->isUnpriced())->toBeTrue();
    Exceptions::assertReported(InvalidArgumentException::class);
});

it('reports a recording failure instead of throwing it', function () {
    Exceptions::fake();

    $call = tracker()->settle(tracker()->authorize(new UsageRequest('anthropic', 'claude-test-1.5', new Document)), null, 900);

    expect($call)->toBeNull()
        ->and(ModelCall::count())->toBe(0);
    Exceptions::assertReported(QueryException::class);
});

it('still hands an unsaved record to the gate when recording fails', function () {
    Exceptions::fake();
    $gate = new class implements UsageGate
    {
        public array $settled = [];

        public function authorize(UsageRequest $request): Authorization
        {
            return new Authorization($request, 'hold-1');
        }

        public function settle(Authorization $authorization, ModelCall $call): void
        {
            $this->settled[] = [$authorization->reference, $call->exists, $call->cost_nanos];
        }

        public function void(Authorization $authorization, ModelCall $call): void {}
    };
    app()->instance(UsageGate::class, $gate);

    tracker()->settle(tracker()->authorize(new UsageRequest('anthropic', 'claude-test-1.5', new Document)), new TokenUsage(1_000, 100), 5);

    expect($gate->settled)->toBe([['hold-1', false, 3_000_000]]);
});

it('refuses to void an accepted call', function () {
    tracker()->void(tracker()->authorize(usageRequest()), outcome: ModelCallOutcome::Accepted);
})->throws(InvalidArgumentException::class);

it('tracks a call and reads its usage with the provider default source', function () {
    $reply = tracker()->track(usageRequest(), fn (): array => [
        'content' => [['type' => 'text', 'text' => 'Hi']],
        'usage' => ['input_tokens' => 100, 'cache_read_input_tokens' => 800, 'cache_creation_input_tokens' => 100, 'output_tokens' => 50],
    ]);

    expect($reply['content'][0]['text'])->toBe('Hi')
        ->and(ModelCall::query()->sole())
        ->outcome->toBe(ModelCallOutcome::Accepted)
        ->input_tokens->toBe(1_000)
        ->cache_read_tokens->toBe(800)
        ->cache_write_tokens->toBe(100)
        ->cost_nanos->toBe(100 * 2_000 + 800 * 200 + 100 * 2_500 + 50 * 10_000)
        ->duration_ms->toBeGreaterThanOrEqual(0);
});

it('tracks a call with a given usage source', function () {
    tracker()->track(usageRequest(), fn (): object => (object) ['usage' => (object) ['inputTokens' => 10, 'outputTokens' => 5]], new LaravelAiUsage);

    expect(ModelCall::query()->sole())->input_tokens->toBe(10)->output_tokens->toBe(5);
});

it('settles with no tokens when the response has no usage it can read', function () {
    tracker()->track(usageRequest('acme', 'model-x'), fn (): string => 'plain text');

    expect(ModelCall::query()->sole())
        ->outcome->toBe(ModelCallOutcome::Accepted)
        ->input_tokens->toBeNull()
        ->cost_nanos->toBeNull();
});

it('voids a tracked call that throws and rethrows the exception', function () {
    expect(fn () => tracker()->track(usageRequest(), fn () => throw new RuntimeException('provider down')))
        ->toThrow(RuntimeException::class, 'provider down')
        ->and(ModelCall::query()->sole()->outcome)->toBe(ModelCallOutcome::Failed);
});

it('leaves the caller transaction usable when recording fails', function () {
    Exceptions::fake();

    DB::transaction(function () {
        tracker()->settle(tracker()->authorize(new UsageRequest('anthropic', 'claude-test-1.5', new Document)), null, 900);
        document();
    });

    expect(Document::count())->toBe(1);
});

it('records a call whose cost overflows, with its tokens and no cost', function () {
    Exceptions::fake();
    config(['ai-cost-tracker.prices.anthropic' => ['claude-test-1.5' => ['currency' => 'USD', 'input' => PHP_INT_MAX, 'output' => 1]]]);

    $call = tracker()->settle(tracker()->authorize(usageRequest()), new TokenUsage(2, 0));

    expect($call?->fresh())->input_tokens->toBe(2)->currency->toBe('USD')->cost_nanos->toBeNull();
    Exceptions::assertReported(OverflowException::class);
});

it('records a call with a negative token count and no cost', function () {
    Exceptions::fake();

    $call = tracker()->settle(tracker()->authorize(usageRequest()), new TokenUsage(10, -1));

    expect($call?->fresh())->output_tokens->toBe(-1)->cost_nanos->toBeNull();
    Exceptions::assertReported(InvalidArgumentException::class);
});

it('stores token counts beyond the 32-bit range', function () {
    $call = tracker()->settle(tracker()->authorize(usageRequest()), new TokenUsage(3_000_000_000, 0));

    expect($call?->fresh()?->input_tokens)->toBe(3_000_000_000);
});
