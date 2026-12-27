<?php

use Ikidnapmyself\AiCostTracker\Authorization;
use Ikidnapmyself\AiCostTracker\Contracts\UsageGate;
use Ikidnapmyself\AiCostTracker\Events\SettlementFailed;
use Ikidnapmyself\AiCostTracker\Exceptions\UsageRefused;
use Ikidnapmyself\AiCostTracker\ModelCallOutcome;
use Ikidnapmyself\AiCostTracker\Models\ModelCall;
use Ikidnapmyself\AiCostTracker\Tests\Support\Document;
use Ikidnapmyself\AiCostTracker\Tests\Support\HoldingGate;
use Ikidnapmyself\AiCostTracker\TokenUsage;
use Ikidnapmyself\AiCostTracker\Tracker;
use Ikidnapmyself\AiCostTracker\UsageRequest;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;

/**
 * A gate that throws in settle and void until it's told to stop, and logs what it was given.
 */
function flakyGate(): UsageGate
{
    $gate = new class implements UsageGate
    {
        public bool $failing = true;

        /** @var list<array{string, string, string|null}> */
        public array $log = [];

        public function authorize(UsageRequest $request): Authorization
        {
            return new Authorization($request, 'hold-1');
        }

        public function settle(Authorization $authorization, ModelCall $call): void
        {
            $this->log[] = ['settle', $authorization->id, $authorization->reference];
            $this->failing && throw new RuntimeException('ledger down');
        }

        public function void(Authorization $authorization, ModelCall $call): void
        {
            $this->log[] = ['void', $authorization->id, $authorization->reference];
            $this->failing && throw new RuntimeException('ledger down');
        }
    };
    app()->instance(UsageGate::class, $gate);

    return $gate;
}

it('keys the record on the authorization id', function () {
    $authorization = app(Tracker::class)->authorize(usageRequest());

    $call = app(Tracker::class)->settle($authorization, new TokenUsage(10, 5));

    expect($call?->id)->toBe($authorization->id)
        ->and(ModelCall::query()->sole()->id)->toBe($authorization->id);
});

it('keeps the authorization id on an unsaved record when recording fails', function () {
    Exceptions::fake();
    $gate = flakyGate();
    $gate->failing = false;
    $authorization = app(Tracker::class)->authorize(new UsageRequest('anthropic', 'claude-test-1.5', new Document));

    app(Tracker::class)->settle($authorization, new TokenUsage(10, 5));

    expect($gate->log)->toBe([['settle', $authorization->id, 'hold-1']])
        ->and(ModelCall::count())->toBe(0);
});

it('keeps the id and start time when a reference is added', function () {
    $authorization = new Authorization(usageRequest());
    $held = $authorization->withReference('hold-9');

    expect($held->id)->toBe($authorization->id)
        ->and($held->startedAt)->toBe($authorization->startedAt)
        ->and($held->reference)->toBe('hold-9')
        ->and($authorization->reference)->toBeNull();
});

it('returns the reply when the gate throws in settle, and marks and announces the failure', function () {
    Exceptions::fake();
    Event::fake([SettlementFailed::class]);
    flakyGate();

    $reply = app(Tracker::class)->track(usageRequest(), fn (): array => ['usage' => ['input_tokens' => 10, 'output_tokens' => 5]]);

    $call = ModelCall::query()->sole();
    expect($reply['usage']['input_tokens'])->toBe(10)
        ->and($call->outcome)->toBe(ModelCallOutcome::Accepted)
        ->and($call->settlement_failed_at)->not->toBeNull()
        ->and(ModelCall::query()->settlementFailed()->count())->toBe(1);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'ledger down');
    Event::assertDispatched(SettlementFailed::class, fn (SettlementFailed $event): bool => $event->call->id === $call->id
        && $event->authorization->id === $call->id
        && $event->exception->getMessage() === 'ledger down');
});

it('rethrows the provider failure, not the gate failure, when void throws', function () {
    Exceptions::fake();
    flakyGate();

    expect(fn () => app(Tracker::class)->track(usageRequest(), fn () => throw new LogicException('provider down')))
        ->toThrow(LogicException::class, 'provider down')
        ->and(ModelCall::query()->sole())
        ->outcome->toBe(ModelCallOutcome::Failed)
        ->settlement_failed_at->not->toBeNull();
});

it('reports a failing listener instead of throwing it', function () {
    Exceptions::fake();
    flakyGate();
    Event::listen(SettlementFailed::class, fn () => throw new DomainException('listener down'));

    $call = app(Tracker::class)->settle(app(Tracker::class)->authorize(usageRequest()), new TokenUsage(10, 5));

    expect($call?->settlement_failed_at)->not->toBeNull();
    Exceptions::assertReported(DomainException::class);
});

it('retries a failed settlement with the same id and reference and clears the mark', function () {
    Exceptions::fake();
    $gate = flakyGate();
    $actor = person();
    $call = app(Tracker::class)->settle(app(Tracker::class)->authorize(usageRequest(actor: $actor)), new TokenUsage(10, 5));

    expect(app(Tracker::class)->retry($call->fresh()))->toBeFalse()
        ->and($call->fresh()->settlement_failed_at)->not->toBeNull();

    $gate->failing = false;

    expect(app(Tracker::class)->retry($call->fresh()))->toBeTrue()
        ->and($call->fresh()->settlement_failed_at)->toBeNull()
        ->and($gate->log)->toBe(array_fill(0, 3, ['settle', $call->id, 'hold-1']));
});

it('retries a failed void as a void', function () {
    Exceptions::fake();
    $gate = flakyGate();
    $call = app(Tracker::class)->void(app(Tracker::class)->authorize(usageRequest()), new TokenUsage(10, 5), ModelCallOutcome::Rejected);
    $gate->failing = false;

    expect(app(Tracker::class)->retry($call->fresh()))->toBeTrue()
        ->and(array_column($gate->log, 0))->toBe(['void', 'void']);
});

it('refuses to retry a call that was never recorded', function () {
    app(Tracker::class)->retry(new ModelCall);
})->throws(InvalidArgumentException::class);

it('groups several calls for one piece of work by their subject', function () {
    $work = document();
    $request = new UsageRequest('anthropic', 'claude-test-1.5', $work);
    $tracker = app(Tracker::class);

    $tracker->void($tracker->authorize($request), new TokenUsage(1_000, 100), ModelCallOutcome::Rejected);
    $tracker->settle($tracker->authorize($request), new TokenUsage(1_000, 100));
    $tracker->settle($tracker->authorize(new UsageRequest('openai', 'gpt-test', $work)), new TokenUsage(1_000, 100));
    $tracker->settle($tracker->authorize(usageRequest()), new TokenUsage(1_000, 100));

    $calls = ModelCall::query()->forSubject($work);
    expect($calls->count())->toBe(3)
        ->and((int) $calls->sum('cost_nanos'))->toBe(3_000_000 * 2 + 1_400_000);
});

it('composes with CapOnlyGate as an inner gate', function () {
    HoldingGate::$log = [];
    config(['ai-cost-tracker.gate' => HoldingGate::class, 'ai-cost-tracker.caps.daily_total' => 1]);
    $tracker = app(Tracker::class);

    $authorization = $tracker->authorize(usageRequest());
    $call = $tracker->settle($authorization, new TokenUsage(10, 5));

    expect($call?->reference)->toBe('hold-'.$authorization->id)
        ->and(HoldingGate::$log)->toBe([['hold', $authorization->id, null], ['charge', $authorization->id, 'hold-'.$authorization->id]])
        ->and(fn () => $tracker->authorize(usageRequest()))->toThrow(UsageRefused::class);
});

it('retries every failed settlement from the command', function () {
    Exceptions::fake();
    $gate = flakyGate();
    $tracker = app(Tracker::class);
    $tracker->settle($tracker->authorize(usageRequest()), new TokenUsage(10, 5));
    $tracker->void($tracker->authorize(usageRequest()), new TokenUsage(10, 5), ModelCallOutcome::Rejected);

    $this->artisan('ai-cost-tracker:retry-settlements', ['--min-age' => 0])
        ->expectsOutputToContain('0 settled, 2 still failing.')
        ->assertFailed();

    $gate->failing = false;

    $this->artisan('ai-cost-tracker:retry-settlements', ['--min-age' => 0])->expectsOutputToContain('2 settled.')->assertSuccessful();
    $this->artisan('ai-cost-tracker:retry-settlements', ['--min-age' => 0])->expectsOutputToContain('No failed settlements.')->assertSuccessful();
    expect(ModelCall::query()->settlementFailed()->count())->toBe(0);
});

it('names a call whose subject is gone and keeps going', function () {
    Exceptions::fake();
    $gate = flakyGate();
    $tracker = app(Tracker::class);
    $gone = $tracker->settle($tracker->authorize(usageRequest()), new TokenUsage(10, 5));
    $tracker->settle($tracker->authorize(usageRequest()), new TokenUsage(10, 5));
    Document::query()->whereKey($gone->subject_id)->delete();
    $gate->failing = false;

    $this->artisan('ai-cost-tracker:retry-settlements', ['--min-age' => 0])
        ->expectsOutputToContain("The subject of model call {$gone->id} no longer exists.")
        ->expectsOutputToContain('1 settled, 1 still failing.')
        ->assertFailed();
});

it('marks the record before the gate runs, so a call is never left unsettled without a mark', function () {
    $gate = new class implements UsageGate
    {
        public bool $markedDuringSettle = false;

        public function authorize(UsageRequest $request): Authorization
        {
            return new Authorization($request);
        }

        public function settle(Authorization $authorization, ModelCall $call): void
        {
            $this->markedDuringSettle = ModelCall::query()->find($authorization->id)?->settlement_failed_at !== null;
        }

        public function void(Authorization $authorization, ModelCall $call): void {}
    };
    app()->instance(UsageGate::class, $gate);
    $tracker = app(Tracker::class);

    $call = $tracker->settle($tracker->authorize(usageRequest()), new TokenUsage(10, 5));

    expect($gate->markedDuringSettle)->toBeTrue()
        ->and($call?->fresh()?->settlement_failed_at)->toBeNull();
});

it('leaves calls marked within the minimum age to finish settling', function () {
    Exceptions::fake();
    $gate = flakyGate();
    $tracker = app(Tracker::class);
    $tracker->settle($tracker->authorize(usageRequest()), new TokenUsage(10, 5));
    $gate->failing = false;

    $this->artisan('ai-cost-tracker:retry-settlements')->expectsOutputToContain('No failed settlements.')->assertSuccessful();

    $this->travel(61)->seconds();

    $this->artisan('ai-cost-tracker:retry-settlements')->expectsOutputToContain('1 settled.')->assertSuccessful();
});

it('does not retry an in-flight or already completed settlement', function (ModelCallOutcome $outcome) {
    $gate = new class implements UsageGate
    {
        public int $calls = 0;

        public ?Closure $during = null;

        public function authorize(UsageRequest $request): Authorization
        {
            return new Authorization($request);
        }

        public function settle(Authorization $authorization, ModelCall $call): void
        {
            $this->calls++;
            ($this->during)($call);
        }

        public function void(Authorization $authorization, ModelCall $call): void
        {
            $this->settle($authorization, $call);
        }
    };
    app()->instance(UsageGate::class, $gate);
    $tracker = app(Tracker::class);
    $stale = null;
    $gate->during = function (ModelCall $call) use (&$stale): void {
        $stale = ModelCall::query()->findOrFail($call->id);
        $this->travel(61)->seconds();

        expect(app(Tracker::class)->retry($stale))->toBeFalse();
        $this->artisan('ai-cost-tracker:retry-settlements')
            ->expectsOutputToContain('0 settled, 1 still failing.')
            ->assertFailed();
    };
    $authorization = $tracker->authorize(usageRequest());

    $call = $outcome === ModelCallOutcome::Accepted
        ? $tracker->settle($authorization, new TokenUsage(10, 5))
        : $tracker->void($authorization, new TokenUsage(10, 5), $outcome);

    expect($call?->fresh()->settlement_failed_at)->toBeNull()
        ->and($tracker->retry($stale))->toBeTrue()
        ->and($gate->calls)->toBe(1);
})->with([ModelCallOutcome::Accepted, ModelCallOutcome::Rejected]);

it('does not settle again when a retry completes before initial settlement', function () {
    $gate = flakyGate();
    $gate->failing = false;
    $event = 'eloquent.created: '.ModelCall::class;
    Event::listen($event, fn (ModelCall $call) => app(Tracker::class)->retry($call->fresh()));

    try {
        $tracker = app(Tracker::class);
        $call = $tracker->settle($tracker->authorize(usageRequest()), new TokenUsage(10, 5));

        expect($call?->fresh()->settlement_failed_at)->toBeNull()
            ->and($gate->log)->toBe([['settle', $call->id, 'hold-1']]);
    } finally {
        Event::forget($event);
    }
});

it('holds a SQLite write lock while the gate is running', function () {
    if (DB::connection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('SQLite-specific lock behavior.');
    }

    $schema = DB::selectOne("select sql from sqlite_master where type = 'table' and name = 'model_calls'")->sql;
    $path = tempnam(sys_get_temp_dir(), 'tracker-lock-');
    $config = config('database.connections.sqlite');
    $config['database'] = $path;
    config(['database.connections.settlement_lock' => $config, 'database.connections.settlement_probe' => $config]);
    DB::connection('settlement_lock')->unprepared($schema);
    DB::connection('settlement_probe')->statement('PRAGMA busy_timeout = 1');
    config(['ai-cost-tracker.database.connection' => 'settlement_lock']);

    try {
        $gate = new class implements UsageGate
        {
            public bool $blocked = false;

            public function authorize(UsageRequest $request): Authorization
            {
                return new Authorization($request);
            }

            public function settle(Authorization $authorization, ModelCall $call): void
            {
                try {
                    DB::connection('settlement_probe')->table($call->getTable())->where('id', $call->id)
                        ->update(['settlement_failed_at' => null]);
                } catch (QueryException $e) {
                    $this->blocked = str_contains($e->getMessage(), 'database is locked');
                }
            }

            public function void(Authorization $authorization, ModelCall $call): void {}
        };
        app()->instance(UsageGate::class, $gate);
        $tracker = app(Tracker::class);
        $call = $tracker->settle($tracker->authorize(usageRequest()), new TokenUsage(10, 5));

        expect($gate->blocked)->toBeTrue()
            ->and($call?->fresh()->settlement_failed_at)->toBeNull();
    } finally {
        config(['ai-cost-tracker.database.connection' => null]);
        DB::purge('settlement_probe');
        DB::purge('settlement_lock');
        unlink($path);
    }
});
