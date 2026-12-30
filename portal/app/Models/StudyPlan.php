<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StudyPlan extends Model
{
    protected $table = 'study_plans';

    protected $hidden = ['command_context'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'section_ids' => 'array',
            'plan_json' => 'array',
            'page_start' => 'integer',
            'page_end' => 'integer',
            'version' => 'integer',
            'total_tokens' => 'integer',
        ];
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class, 'material_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(StudyPlanMessage::class, 'study_plan_id')->orderBy('id');
    }
}
