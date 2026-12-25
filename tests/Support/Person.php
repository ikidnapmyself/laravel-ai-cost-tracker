<?php

namespace Ikidnapmyself\AiCostTracker\Tests\Support;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $name
 */
class Person extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $fillable = ['name'];
}
