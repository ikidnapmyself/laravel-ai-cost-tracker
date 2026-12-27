<?php

use Ikidnapmyself\AiCostTracker\Authorization;
use Ikidnapmyself\AiCostTracker\Contracts\UsageGate;
use Ikidnapmyself\AiCostTracker\Exceptions\UsageRefused;
use Ikidnapmyself\AiCostTracker\Gates\CapOnlyGate;
use Ikidnapmyself\AiCostTracker\Models\ModelCall;
use Ikidnapmyself\AiCostTracker\TokenUsage;
use Ikidnapmyself\AiCostTracker\Tracker;
use Ikidnapmyself\AiCostTracker\UsageRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

it('reserves the last cap slot while a call is in flight', function () {
    config(['ai-cost-tracker.caps.daily_total' => 1]);
    $tracker = app(Tracker::class);
    $request = usageRequest();
    $tracker->authorize($request);

    expect(fn () => $tracker->authorize($request))->toThrow(UsageRefused::class);
});

it('rejects fractional cap configuration', function () {
    config(['ai-cost-tracker.caps.daily_total' => 1.5]);

    app(CapOnlyGate::class)->limit('daily_total');
})->throws(InvalidArgumentException::class);

it('records a call even when its calculated cost overflows', function () {
    Exceptions::fake();
    config(['ai-cost-tracker.prices' => ['anthropic' => [
        'claude-test-1.5' => ['currency' => 'USD', 'input' => PHP_INT_MAX, 'output' => 1],
    ]]]);
    $tracker = app(Tracker::class);
    $call = $tracker->settle($tracker->authorize(usageRequest()), new TokenUsage(2, 0));

    expect($call)->not->toBeNull()
        ->and($call?->cost_nanos)->toBeNull()
        ->and(ModelCall::query()->count())->toBe(1);
});

it('records token counts beyond the signed 32-bit boundary', function () {
    if (DB::getDriverName() === 'sqlite') {
        test()->markTestSkipped('SQLite does not enforce the integer column width.');
    }

    Exceptions::fake();
    $tracker = app(Tracker::class);
    $call = $tracker->settle($tracker->authorize(usageRequest()), new TokenUsage(2_147_483_648, 0));

    expect($call?->input_tokens)->toBe(2_147_483_648);
});

it('does not call the gate again when the same authorization is settled twice', function () {
    Exceptions::fake();
    $gate = new class implements UsageGate
    {
        public int $settlements = 0;

        public function authorize(UsageRequest $request): Authorization
        {
            return new Authorization($request);
        }

        public function settle(Authorization $authorization, ModelCall $call): void
        {
            $this->settlements++;
        }

        public function void(Authorization $authorization, ModelCall $call): void {}
    };
    app()->instance(UsageGate::class, $gate);
    $tracker = app(Tracker::class);
    $authorization = $tracker->authorize(usageRequest());
    $tracker->settle($authorization, new TokenUsage(10, 0));
    $tracker->settle($authorization, new TokenUsage(10, 0));

    expect($gate->settlements)->toBe(1);
});

it('retains the recorded call when a caller transaction rolls back after settlement', function () {
    $tracker = app(Tracker::class);
    $request = usageRequest();
    DB::beginTransaction();
    try {
        $call = $tracker->settle($tracker->authorize($request), new TokenUsage(10, 0));
    } finally {
        DB::rollBack();
    }

    expect(ModelCall::query()->find($call?->id))->not->toBeNull();
});

it('reports a retry as failed when the failure marker cannot be cleared', function () {
    Exceptions::fake();
    $gate = new class implements UsageGate
    {
        public bool $fail = true;

        public function authorize(UsageRequest $request): Authorization
        {
            return new Authorization($request);
        }

        public function settle(Authorization $authorization, ModelCall $call): void
        {
            if ($this->fail) {
                throw new RuntimeException('settlement unavailable');
            }
        }

        public function void(Authorization $authorization, ModelCall $call): void {}
    };
    app()->instance(UsageGate::class, $gate);
    $tracker = app(Tracker::class);
    $call = $tracker->settle($tracker->authorize(usageRequest()), new TokenUsage(10, 0));
    $gate->fail = false;
    ModelCall::updating(function (ModelCall $updated): void {
        if ($updated->settlement_failed_at === null) {
            throw new RuntimeException('marker update unavailable');
        }
    });

    try {
        expect($tracker->retry($call->fresh()))->toBeFalse()
            ->and($call->fresh()->settlement_failed_at)->not->toBeNull();
    } finally {
        ModelCall::flushEventListeners();
    }
});
