<?php

use Ikidnapmyself\AiCostTracker\Contracts\UsageGate;
use Ikidnapmyself\AiCostTracker\Exceptions\UsageRefused;
use Ikidnapmyself\AiCostTracker\Gates\CapOnlyGate;
use Ikidnapmyself\AiCostTracker\ModelCallOutcome;
use Ikidnapmyself\AiCostTracker\Models\ModelCall;
use Ikidnapmyself\AiCostTracker\Tracker;

function gate(): CapOnlyGate
{
    return app(CapOnlyGate::class);
}

it('is the default gate', function () {
    expect(app(UsageGate::class))->toBeInstanceOf(CapOnlyGate::class);
});

it('allows every call without caps and charges nobody', function () {
    $actor = person();
    calls()->by($actor)->count(50)->create();

    $authorization = gate()->authorize(usageRequest(actor: $actor));

    expect($authorization->request->actor)->toBe($actor)
        ->and(gate()->left($actor))->toBeNull()
        ->and(ModelCall::count())->toBe(50);
});

it('counts only the settled calls of the actor today', function () {
    config(['ai-cost-tracker.caps.daily_per_actor' => 10]);
    $actor = person();
    calls()->by($actor)->count(3)->create();
    calls()->by($actor)->create(['outcome' => ModelCallOutcome::Rejected]);
    calls()->by($actor)->create(['outcome' => ModelCallOutcome::Failed]);
    calls()->by($actor)->create(['created_at' => now()->subDay()]);
    calls()->by(person('Grace'))->create();
    calls()->create();

    expect(gate()->used($actor))->toBe(3)
        ->and(gate()->left($actor))->toBe(7)
        ->and(gate()->used())->toBe(5)
        ->and(gate()->used($actor, now()->subDay()))->toBe(1);
});

it('counts a call made just before midnight in the right day', function () {
    $this->travelTo(now()->setTime(12, 0));
    $actor = person();
    calls()->by($actor)->create(['created_at' => now()->subDay()->setTime(23, 59, 59, 999_999)]);
    calls()->by($actor)->create(['created_at' => now()->startOfDay()]);

    expect(gate()->used($actor))->toBe(1)
        ->and(gate()->used($actor, now()->subDay()))->toBe(1);
});

it('never goes below zero', function () {
    config(['ai-cost-tracker.caps.daily_per_actor' => 1]);
    $actor = person();
    calls()->by($actor)->count(2)->create();

    expect(gate()->left($actor))->toBe(0);
});

it('refuses an actor at the daily cap and allows others', function () {
    config(['ai-cost-tracker.caps.daily_per_actor' => 2]);
    $actor = person();
    calls()->by($actor)->count(2)->create();

    expect(fn () => gate()->authorize(usageRequest(actor: $actor)))
        ->toThrow(UsageRefused::class, 'The daily cap of 2 calls per actor is reached.');
    expect(gate()->authorize(usageRequest(actor: person('Grace'))))->not->toBeNull()
        ->and(gate()->authorize(usageRequest()))->not->toBeNull();
});

it('refuses everyone at the daily total', function () {
    config(['ai-cost-tracker.caps.daily_total' => 3]);
    calls()->count(3)->create();

    try {
        gate()->authorize(usageRequest(actor: person()));
        $this->fail('The call was allowed.');
    } catch (UsageRefused $e) {
        expect($e->limit)->toBe(3)->and($e->used)->toBe(3);
    }
});

it('lets a refused tracked call never run or be recorded', function () {
    config(['ai-cost-tracker.caps.daily_per_actor' => 1]);
    $actor = person();
    calls()->by($actor)->create();
    $ran = false;

    expect(fn () => app(Tracker::class)->track(usageRequest(actor: $actor), function () use (&$ran) {
        $ran = true;
    }))->toThrow(UsageRefused::class);

    expect($ran)->toBeFalse()
        ->and(ModelCall::count())->toBe(1);
});

it('lets rejected and failed attempts retry without using the cap', function () {
    config(['ai-cost-tracker.caps.daily_per_actor' => 1]);
    $actor = person();
    $tracker = app(Tracker::class);

    $tracker->void($tracker->authorize(usageRequest(actor: $actor)), outcome: ModelCallOutcome::Rejected);
    $tracker->void($tracker->authorize(usageRequest(actor: $actor)));
    $tracker->settle($tracker->authorize(usageRequest(actor: $actor)), null);

    expect(fn () => $tracker->authorize(usageRequest(actor: $actor)))->toThrow(UsageRefused::class);
});
