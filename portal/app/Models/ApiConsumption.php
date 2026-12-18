<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApiConsumption extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'prompt_tokens' => 'integer',
            'completion_tokens' => 'integer',
            'total_tokens' => 'integer',
            'credits_used' => 'integer',
            'estimated_cost_usd' => 'float',
            'duration_ms' => 'integer',
            'created_at' => 'datetime',
        ];
    }
}
