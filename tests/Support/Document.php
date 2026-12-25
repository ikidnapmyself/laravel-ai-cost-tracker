<?php

namespace Ikidnapmyself\AiCostTracker\Tests\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $title
 */
class Document extends Model
{
    public $timestamps = false;

    protected $fillable = ['title'];
}
