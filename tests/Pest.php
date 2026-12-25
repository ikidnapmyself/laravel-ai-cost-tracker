<?php

use Ikidnapmyself\AiCostTracker\Tests\Support\Document;
use Ikidnapmyself\AiCostTracker\Tests\Support\ModelCallFactory;
use Ikidnapmyself\AiCostTracker\Tests\Support\Person;
use Ikidnapmyself\AiCostTracker\Tests\TestCase;
use Ikidnapmyself\AiCostTracker\UsageRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');
pest()->extend(TestCase::class)->in('Unit');

function document(): Document
{
    return Document::query()->create(['title' => 'A document']);
}

function person(string $name = 'Ada'): Person
{
    return Person::query()->create(['name' => $name]);
}

function calls(): ModelCallFactory
{
    return ModelCallFactory::new();
}

function usageRequest(string $provider = 'anthropic', string $model = 'claude-test-1.5', ?Person $actor = null): UsageRequest
{
    return new UsageRequest($provider, $model, document(), $actor);
}
