<?php

namespace Ikidnapmyself\AiCostTracker;

use Carbon\CarbonImmutable;
use Closure;
use Ikidnapmyself\AiCostTracker\Contracts\UsageGate;
use Ikidnapmyself\AiCostTracker\Contracts\UsageSource;
use Ikidnapmyself\AiCostTracker\Events\SettlementFailed;
use Ikidnapmyself\AiCostTracker\Exceptions\UsageRefused;
use Ikidnapmyself\AiCostTracker\Models\ModelCall;
use Ikidnapmyself\AiCostTracker\Pricing\Prices;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Throwable;

/**
 * Sends every call through the gate and records its outcome, tokens and list-price cost. Only authorize() throws:
 * once the provider has answered, a failure to record or to settle is reported and the call goes on.
 */
final class Tracker
{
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
        $call = $this->record($authorization, ModelCallOutcome::Accepted, $usage, $durationMs);
        $this->pass($authorization, $call);

        return $call->exists ? $call : null;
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

        $call = $this->record($authorization, $outcome, $usage, $durationMs);
        $this->pass($authorization, $call);

        return $call->exists ? $call : null;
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

        $subject = $call->subject;

        if (! $subject instanceof Model) {
            throw new InvalidArgumentException("The subject of model call {$call->id} no longer exists.");
        }

        $actor = $call->actor_type === null ? null : $call->actor;
        $request = new UsageRequest($call->provider, $call->model, $subject, $actor instanceof Model ? $actor : null);

        if (! $this->pass(new Authorization($request, $call->reference, $call->id), $call)) {
            return false;
        }

        if ($call->settlement_failed_at !== null) {
            $this->mark($call, null);
        }

        return true;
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
        $call = (new ModelCall)->forceFill(['id' => $authorization->id, 'outcome' => $outcome, 'reference' => $authorization->reference]);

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
                'cost_nanos' => $price === null || $usage === null ? null : $price->cost($usage),
                'duration_ms' => max(0, $durationMs ?? $authorization->elapsedMs()),
            ]);
            // A savepoint, so a failed insert inside the caller's transaction doesn't abort it on PostgreSQL.
            $call->getConnection()->transaction(fn (): bool => $call->save());
        } catch (Throwable $e) {
            report($e);
        }

        return $call;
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
