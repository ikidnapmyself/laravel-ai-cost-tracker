<?php

namespace Ikidnapmyself\AiCostTracker\Pricing;

use Illuminate\Contracts\Config\Repository;
use Throwable;

final class Prices
{
    public function __construct(private Repository $config) {}

    /**
     * Looked up by key, not dot path, since model names may contain dots. A malformed price is reported and the
     * model is treated as unpriced.
     */
    public function for(string $provider, string $model): ?Price
    {
        $prices = $this->config->get('ai-cost-tracker.prices');
        $price = is_array($prices) && is_array($prices[$provider] ?? null) ? ($prices[$provider][$model] ?? null) : null;

        if (! is_array($price)) {
            return null;
        }

        try {
            return Price::fromArray($price);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
