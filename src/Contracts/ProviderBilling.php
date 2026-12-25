<?php

namespace Ikidnapmyself\AiCostTracker\Contracts;

use Carbon\CarbonImmutable;

/**
 * A provider's own record of the tokens it billed, read from its admin API. One driver per provider.
 *
 * @phpstan-type ModelUsage array{input: int, output: int}
 */
interface ProviderBilling
{
    /**
     * The provider name model calls are recorded under.
     */
    public function provider(): string;

    /**
     * Whether the admin key is set. Without it the provider is skipped.
     */
    public function configured(): bool;

    /**
     * Every input token, cached or not, and every output token, by model, for one UTC day.
     *
     * @return array<string, ModelUsage>
     */
    public function day(CarbonImmutable $day): array;
}
