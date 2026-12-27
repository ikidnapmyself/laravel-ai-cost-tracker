<?php

namespace Ikidnapmyself\AiCostTracker;

use Carbon\CarbonImmutable;
use Closure;
use Ikidnapmyself\AiCostTracker\Contracts\UsageGate;
use Ikidnapmyself\AiCostTracker\Contracts\UsageSource;
use Ikidnapmyself\AiCostTracker\Events\SettlementFailed;
use Ikidnapmyself\AiCostTracker\Exceptions\UsageRefused;
use Ikidnapmyself\AiCostTracker\Models\ModelCall;
use Ikidnapmyself\AiCostTracker\Pricing\Price;
use Ikidnapmyself\AiCostTracker\Pricing\Prices;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use OverflowException;
use Throwable;

/**
 * Sends every call through the gate and records its outcome, tokens and list-price cost. Only authorize() throws:
 * once the provider has answered, a failure to record or to settle is reported and the call goes on.
 */
final class Tracker
{
    /** @var array<string, true> */
    private static array $settling = [];

    public function __construct(
        private UsageGate $gate,
        private Prices $prices,
        private Container $container,
        private Repository $config,
        private Dispatcher $events,
    ) {}

    /**
     * @throws UsageRefused when the gate refuses the call
     */
    public function authorize(UsageRequest $request): Authorization
    {
        return $this->gate->authorize($request);
    }

    /**
     * Records a successful call and settles it with the gate. Null when recording failed.
     *
     * @param  int|null  $durationMs  the call's wall time, or the time since it was authorized
     */
    public function settle(Authorization $authorization, ?TokenUsage $usage, ?int $durationMs = null): ?ModelCall
    {
        return $this->finish($authorization, $this->record($authorization, ModelCallOutcome::Accepted, $usage, $durationMs));
    }

    /**
     * Records a rejected or failed call and voids it with the gate. A rejected reply keeps the tokens the provider
     * billed for it. Null when recording failed.
     *
     * @param  int|null  $durationMs  the call's wall time, or the time since it was authorized
     *
     * @throws InvalidArgumentException when the outcome is accepted
     */
    public function void(
        Authorization $authorization,
        ?TokenUsage $usage = null,
        ModelCallOutcome $outcome = ModelCallOutcome::Failed,
        ?int $durationMs = null,
    ): ?ModelCall {
        if ($outcome === ModelCallOutcome::Accepted) {
            throw new InvalidArgumentException('An accepted call is settled, not voided.');
        }

        return $this->finish($authorization, $this->record($authorization, $outcome, $usage, $durationMs));
    }

    /**
     * Authorizes, makes the call, and settles it with the usage read from its response. A call that throws is
     * voided as failed and the exception is rethrown.
     *
     * @template TResponse
     *
     * @param  Closure(): TResponse  $call
     * @return TResponse
     *
     * @throws UsageRefused when the gate refuses the call, which is then never made
     */
    public function track(UsageRequest $request, Closure $call, ?UsageSource $source = null): mixed
    {
        $authorization = $this->authorize($request);

        try {
            $response = $call();
        } catch (Throwable $e) {
            $this->void($authorization);

            throw $e;
        }

        $this->settle($authorization, $this->usageOf($request->provider, $response, $source));

        return $response;
    }

    /**
     * Runs the gate again for a recorded call whose settlement failed, with an authorization of the same id and
     * reference. True when the gate succeeded, which clears the mark.
     *
     * @throws InvalidArgumentException when the call isn't recorded or its subject no longer exists
     */
    public function retry(ModelCall $call): bool
    {
        if (! $call->exists) {
            throw new InvalidArgumentException('Only a recorded call can be retried.');
        }

        return $this->withSettlementLock($call, function () use ($call): bool {
            $subject = $call->subject;

            if (! $subject instanceof Model) {
                throw new InvalidArgumentException("The subject of model call {$call->id} no longer exists.");
            }

            $actor = $call->actor_type === null ? null : $call->actor;
            $request = new UsageRequest($call->provider, $call->model, $subject, $actor instanceof Model ? $actor : null);

            if (! $this->pass(new Authorization($request, $call->reference, $call->id), $call)) {
                return false;
            }

            $this->mark($call, null);

            return true;
        });
    }

    private function finish(Authorization $authorization, ModelCall $call): ?ModelCall
    {
        if (! $call->exists) {
            $this->pass($authorization, $call);

            return null;
        }

        try {
            $this->withSettlementLock($call, function () use ($authorization, $call): bool {
                if (! $this->pass($authorization, $call)) {
                    return false;
                }

                $this->mark($call, null);

                return true;
            });
        } catch (Throwable $e) {
            report($e);
        }

        return $call;
    }

    /** @param Closure(): bool $settle */
    private function withSettlementLock(ModelCall $call, Closure $settle): bool
    {
        if (isset(self::$settling[$call->id])) {
            return false;
        }

        self::$settling[$call->id] = true;

        try {
            $connection = $call->getConnection();

            return $connection->transaction(function () use ($connection, $call, $settle): bool {
                // SQLite ignores FOR UPDATE, so acquire its write lock before reading the marker.
                $connection->table($call->getTable())->where('id', $call->id)
                    ->update(['settlement_failed_at' => $connection->raw('settlement_failed_at')]);

                $locked = $call->newQuery()->whereKey($call->id)->lockForUpdate()->firstOrFail();
                $call->setRawAttributes($locked->getAttributes(), true);
                $call->unsetRelations();

                return $call->settlement_failed_at === null || $settle();
            });
        } catch (InvalidArgumentException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);

            return false;
        } finally {
            unset(self::$settling[$call->id]);
        }
    }

    private function pass(Authorization $authorization, ModelCall $call): bool
    {
        try {
            $call->outcome === ModelCallOutcome::Accepted
                ? $this->gate->settle($authorization, $call)
                : $this->gate->void($authorization, $call);

            return true;
        } catch (Throwable $e) {
            report($e);

            if ($call->exists) {
                $this->mark($call, CarbonImmutable::now());
            }

            try {
                $this->events->dispatch(new SettlementFailed($authorization, $call, $e));
            } catch (Throwable $listenerFailure) {
                report($listenerFailure);
            }

            return false;
        }
    }

    private function mark(ModelCall $call, ?CarbonImmutable $failedAt): void
    {
        try {
            $call->getConnection()->transaction(fn (): bool => $call->forceFill(['settlement_failed_at' => $failedAt])->save());
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function record(Authorization $authorization, ModelCallOutcome $outcome, ?TokenUsage $usage, ?int $durationMs): ModelCall
    {
        $request = $authorization->request;
        $call = (new ModelCall)->forceFill([
            'id' => $authorization->id,
            'outcome' => $outcome,
            'reference' => $authorization->reference,
            // Marked until the gate succeeds, so a process that dies before then leaves a call to retry.
            'settlement_failed_at' => CarbonImmutable::now(),
        ]);

        try {
            $price = $this->prices->for($request->provider, $request->model);
            $subjectKey = $request->subject->getKey();
            $actorKey = $request->actor?->getKey();

            $call->fill([
                'subject_type' => $request->subject->getMorphClass(),
                'subject_id' => $subjectKey === null ? null : (string) $subjectKey,
                'actor_type' => $request->actor?->getMorphClass(),
                'actor_id' => $actorKey === null ? null : (string) $actorKey,
                'provider' => $request->provider,
                'model' => $request->model,
                'input_tokens' => $usage?->inputTokens,
                'output_tokens' => $usage?->outputTokens,
                'cache_read_tokens' => $usage?->cacheReadTokens,
                'cache_write_tokens' => $usage?->cacheWriteTokens,
                'currency' => $price?->currency,
                'input_nanos' => $price?->input,
                'output_nanos' => $price?->output,
                'cache_read_nanos' => $price?->cacheRead,
                'cache_write_nanos' => $price?->cacheWrite,
                'cost_nanos' => $this->cost($price, $usage),
                'duration_ms' => max(0, $durationMs ?? $authorization->elapsedMs()),
            ]);
            // A savepoint, so a failed insert inside the caller's transaction doesn't abort it on PostgreSQL.
            $call->getConnection()->transaction(fn (): bool => $call->save());
        } catch (Throwable $e) {
            report($e);
        }

        return $call;
    }

    /**
     * Null when there's no price or no usage, or when the usage can't be priced. The call is recorded either way.
     */
    private function cost(?Price $price, ?TokenUsage $usage): ?int
    {
        if ($price === null || $usage === null) {
            return null;
        }

        try {
            return $price->cost($usage);
        } catch (InvalidArgumentException|OverflowException $e) {
            report($e);

            return null;
        }
    }

    private function usageOf(string $provider, mixed $response, ?UsageSource $source): ?TokenUsage
    {
        try {
            $source ??= $this->sourceFor($provider);

            return $source?->usage($response);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    private function sourceFor(string $provider): ?UsageSource
    {
        $sources = $this->config->get('ai-cost-tracker.usage_sources');
        $class = is_array($sources) ? ($sources[$provider] ?? null) : null;

        if (! is_string($class)) {
            return null;
        }

        $source = $this->container->make($class);

        return $source instanceof UsageSource ? $source : throw new InvalidArgumentException("ai-cost-tracker.usage_sources.{$provider} must implement ".UsageSource::class.'.');
    }
}
