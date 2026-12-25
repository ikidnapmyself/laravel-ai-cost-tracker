<?php

namespace Ikidnapmyself\AiCostTracker\Billing;

use Carbon\CarbonImmutable;
use Ikidnapmyself\AiCostTracker\Contracts\ProviderBilling;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\Http;

/**
 * Reads the organization's completions usage report, limited to one API key when its id is set. Its input tokens
 * already include the cached ones.
 *
 * @phpstan-import-type ModelUsage from ProviderBilling
 */
final class OpenAiBilling implements ProviderBilling
{
    public const URL = 'https://api.openai.com/v1/organization/usage/completions';

    public function __construct(private Repository $config) {}

    public function provider(): string
    {
        return 'openai';
    }

    public function configured(): bool
    {
        return filled($this->config->get('ai-cost-tracker.billing.openai.admin_key'));
    }

    public function day(CarbonImmutable $day): array
    {
        $from = CarbonImmutable::parse($day->toDateString(), 'UTC');
        $keyId = $this->config->get('ai-cost-tracker.billing.openai.api_key_id');
        $query = [
            'start_time' => $from->getTimestamp(),
            'end_time' => $from->addDay()->getTimestamp(),
            'bucket_width' => '1d',
            'group_by' => ['model'],
            ...(filled($keyId) ? ['api_key_ids' => [$keyId]] : []),
        ];
        $usage = [];
        $page = null;

        do {
            $response = Http::timeout(30)
                ->withToken((string) $this->config->get('ai-cost-tracker.billing.openai.admin_key'))
                ->get(self::URL.'?'.self::query($page === null ? $query : [...$query, 'page' => $page]))
                ->throw();

            foreach ((array) $response->json('data') as $bucket) {
                foreach ((array) ($bucket['results'] ?? []) as $result) {
                    $model = (string) ($result['model'] ?? 'unknown');

                    $usage[$model] = [
                        'input' => ($usage[$model]['input'] ?? 0) + (int) ($result['input_tokens'] ?? 0),
                        'output' => ($usage[$model]['output'] ?? 0) + (int) ($result['output_tokens'] ?? 0),
                    ];
                }
            }

            $page = $response->json('has_more') === true ? $response->json('next_page') : null;
        } while (is_string($page));

        return $usage;
    }

    /**
     * OpenAI reads a list as the key repeated, `group_by=model`, not as `group_by[0]=model`.
     *
     * @param  array<string, scalar|list<scalar>>  $query
     */
    private static function query(array $query): string
    {
        $pairs = [];

        foreach ($query as $key => $value) {
            foreach (is_array($value) ? $value : [$value] as $item) {
                $pairs[] = rawurlencode($key).'='.rawurlencode((string) $item);
            }
        }

        return implode('&', $pairs);
    }
}
