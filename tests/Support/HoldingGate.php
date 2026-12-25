<?php

namespace Ikidnapmyself\AiCostTracker\Tests\Support;

use Ikidnapmyself\AiCostTracker\Authorization;
use Ikidnapmyself\AiCostTracker\Contracts\UsageGate;
use Ikidnapmyself\AiCostTracker\Gates\CapOnlyGate;
use Ikidnapmyself\AiCostTracker\Models\ModelCall;
use Ikidnapmyself\AiCostTracker\UsageRequest;

/**
 * Wraps CapOnlyGate the way a charging gate would: the caps refuse first, then a hold is placed and released.
 */
final class HoldingGate implements UsageGate
{
    /** @var list<array{string, string, string|null}> */
    public static array $log = [];

    public function __construct(private CapOnlyGate $inner) {}

    public function authorize(UsageRequest $request): Authorization
    {
        $authorization = $this->inner->authorize($request);
        self::$log[] = ['hold', $authorization->id, null];

        return $authorization->withReference('hold-'.$authorization->id);
    }

    public function settle(Authorization $authorization, ModelCall $call): void
    {
        $this->inner->settle($authorization, $call);
        self::$log[] = ['charge', $authorization->id, $authorization->reference];
    }

    public function void(Authorization $authorization, ModelCall $call): void
    {
        $this->inner->void($authorization, $call);
        self::$log[] = ['release', $authorization->id, $authorization->reference];
    }
}
