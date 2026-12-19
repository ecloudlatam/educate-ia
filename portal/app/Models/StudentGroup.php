<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StudentGroup extends Model
{
    protected $table = 'student_groups';

    protected $guarded = [];

    public function members(): HasMany
    {
        return $this->hasMany(StudentGroupMember::class, 'student_group_id');
    }
}
