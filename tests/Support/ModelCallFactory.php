<?php

namespace Ikidnapmyself\AiCostTracker\Tests\Support;

use Ikidnapmyself\AiCostTracker\ModelCallOutcome;
use Ikidnapmyself\AiCostTracker\Models\ModelCall;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;

/**
 * @extends Factory<ModelCall>
 */
class ModelCallFactory extends Factory
{
    protected $model = ModelCall::class;

    public function definition(): array
    {
        return [
            'subject_type' => (new Document)->getMorphClass(),
            'subject_id' => fn (): string => (string) Document::query()->create(['title' => 'A document'])->getKey(),
            'provider' => 'anthropic',
            'model' => 'claude-test-1.5',
            'outcome' => ModelCallOutcome::Accepted,
            'input_tokens' => 1_000,
            'output_tokens' => 200,
            'currency' => 'USD',
            'input_nanos' => 2_000,
            'output_nanos' => 10_000,
            'cache_read_nanos' => 200,
            'cache_write_nanos' => 2_500,
            'cost_nanos' => 4_000_000,
            'duration_ms' => 1_500,
        ];
    }

    public function by(Model $actor): self
    {
        return $this->state(['actor_type' => $actor->getMorphClass(), 'actor_id' => (string) $actor->getKey()]);
    }
}
