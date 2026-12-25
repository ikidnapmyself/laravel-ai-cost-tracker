<?php

namespace Ikidnapmyself\AiCostTracker;

use Illuminate\Support\Str;

/**
 * A gate's permission for one call. Its id exists from authorization onward and becomes the id of the call's record,
 * so it can key billing exactly once even when recording fails. The gate may keep its own reference in it, such as
 * a hold it placed, to find again when the call is settled or voided.
 */
final readonly class Authorization
{
    public string $id;

    /**
     * hrtime() in nanoseconds when the call was authorized.
     */
    public int $startedAt;

    public function __construct(
        public UsageRequest $request,
        public ?string $reference = null,
        ?string $id = null,
        ?int $startedAt = null,
    ) {
        $this->id = $id ?? (string) Str::uuid7();
        $this->startedAt = $startedAt ?? hrtime(true);
    }

    /**
     * The same authorization with the given reference, for a gate that wraps another.
     */
    public function withReference(?string $reference): self
    {
        return new self($this->request, $reference, $this->id, $this->startedAt);
    }

    public function elapsedMs(): int
    {
        return intdiv(hrtime(true) - $this->startedAt, 1_000_000);
    }
}
