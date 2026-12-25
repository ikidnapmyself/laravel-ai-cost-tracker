<?php

namespace Ikidnapmyself\AiCostTracker\Billing;

use Carbon\CarbonImmutable;
use Ikidnapmyself\AiCostTracker\Contracts\ProviderBilling;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\Http;

/**
 * Reads the Usage Admin API's messages report, limited to one API key when its id is set. Uncached input, cache
 * reads and cache writes add up to every input token.
 *
 * @phpstan-import-type ModelUsage from ProviderBilling
 */
final class AnthropicBilling implements ProviderBilling
{
    public const URL = 'https://api.anthropic.com/v1/organizations/usage_report/messages';

    public function __construct(private Repository $config) {}

    public function provider(): string
    {
        return 'anthropic';
    }

    public function configured(): bool
    {
        return filled($this->config->get('ai-cost-tracker.billing.anthropic.admin_key'));
    }

    public function day(CarbonImmutable $day): array
    {
        $from = CarbonImmutable::parse($day->toDateString(), 'UTC');
        $keyId = $this->config->get('ai-cost-tracker.billing.anthropic.api_key_id');
        $query = [
            'starting_at' => $from->toIso8601ZuluString(),
            'ending_at' => $from->addDay()->toIso8601ZuluString(),
            'bucket_width' => '1d',
            'group_by' => ['model'],
            ...(filled($keyId) ? ['api_key_ids' => [$keyId]] : []),
        ];
        $usage = [];
        $page = null;

        do {
            $response = Http::timeout(30)
                ->withHeaders(['x-api-key' => (string) $this->config->get('ai-cost-tracker.billing.anthropic.admin_key'), 'anthropic-version' => '2023-06-01'])
                ->get(self::URL, $page === null ? $query : [...$query, 'page' => $page])
                ->throw();

            foreach ((array) $response->json('data') as $bucket) {
                foreach ((array) ($bucket['results'] ?? []) as $result) {
                    $model = (string) ($result['model'] ?? 'unknown');
                    $input = (int) ($result['uncached_input_tokens'] ?? 0)
                        + (int) ($result['cache_read_input_tokens'] ?? 0)
                        + (int) ($result['cache_creation']['ephemeral_5m_input_tokens'] ?? 0)
                        + (int) ($result['cache_creation']['ephemeral_1h_input_tokens'] ?? 0);

                    $usage[$model] = [
                        'input' => ($usage[$model]['input'] ?? 0) + $input,
                        'output' => ($usage[$model]['output'] ?? 0) + (int) ($result['output_tokens'] ?? 0),
                    ];
                }
            }

            $page = $response->json('has_more') === true ? $response->json('next_page') : null;
        } while (is_string($page));

        return $usage;
    }
}
