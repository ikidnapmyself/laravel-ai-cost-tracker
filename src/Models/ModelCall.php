<?php

namespace Ikidnapmyself\AiCostTracker\Models;

use Carbon\CarbonImmutable;
use Ikidnapmyself\AiCostTracker\Database\TrackerDatabase;
use Ikidnapmyself\AiCostTracker\ModelCallOutcome;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One call to a model provider and its list-price cost in the provider's currency. Its id is the id of the
 * call's Authorization. Rows are history. settlement_failed_at is an operational flag, the one column that changes
 * after the insert: it's set on insert and cleared once the gate succeeds.
 *
 * @property string $id
 * @property string $subject_type
 * @property string $subject_id
 * @property string|null $actor_type
 * @property string|null $actor_id
 * @property string $provider
 * @property string $model
 * @property ModelCallOutcome $outcome
 * @property string|null $reference
 * @property int|null $input_tokens
 * @property int|null $output_tokens
 * @property int|null $cache_read_tokens
 * @property int|null $cache_write_tokens
 * @property string|null $currency
 * @property int|null $input_nanos
 * @property int|null $output_nanos
 * @property int|null $cache_read_nanos
 * @property int|null $cache_write_nanos
 * @property int|null $cost_nanos
 * @property int $duration_ms
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $settlement_failed_at
 * @property-read Model|null $subject
 * @property-read Model|null $actor
 */
class ModelCall extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $fillable = [
        'subject_type', 'subject_id', 'actor_type', 'actor_id', 'provider', 'model', 'outcome', 'reference',
        'input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_write_tokens',
        'currency', 'input_nanos', 'output_nanos', 'cache_read_nanos', 'cache_write_nanos', 'cost_nanos', 'duration_ms',
    ];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public function getTable(): string
    {
        return TrackerDatabase::table();
    }

    public function getConnectionName(): ?string
    {
        return TrackerDatabase::connectionName() ?? parent::getConnectionName();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function actor(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * A call is unpriced when the price table had no price for its provider and model.
     */
    public function isUnpriced(): bool
    {
        return $this->currency === null;
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeUnpriced(Builder $query): Builder
    {
        return $query->whereNull('currency');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForActor(Builder $query, Model $actor): Builder
    {
        return $query->where('actor_type', $actor->getMorphClass())->where('actor_id', (string) $actor->getKey());
    }

    /**
     * The calls made for one subject, such as every attempt and model behind one piece of work.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeForSubject(Builder $query, Model $subject): Builder
    {
        return $query->where('subject_type', $subject->getMorphClass())->where('subject_id', (string) $subject->getKey());
    }

    /**
     * Calls whose settle or void threw in the gate, or never finished, and haven't been retried successfully. A call
     * is marked from its insert until the gate succeeds, so one still settling shows here for a moment.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeSettlementFailed(Builder $query): Builder
    {
        return $query->whereNotNull('settlement_failed_at');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'outcome' => ModelCallOutcome::class,
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'cache_read_tokens' => 'integer',
            'cache_write_tokens' => 'integer',
            'input_nanos' => 'integer',
            'output_nanos' => 'integer',
            'cache_read_nanos' => 'integer',
            'cache_write_nanos' => 'integer',
            'cost_nanos' => 'integer',
            'duration_ms' => 'integer',
            'created_at' => 'immutable_datetime',
            'settlement_failed_at' => 'immutable_datetime',
        ];
    }
}
