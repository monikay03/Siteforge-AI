<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProjectRevision extends Model
{
    public $timestamps = false;

    protected $fillable = ['action', 'section', 'site_data', 'open_questions', 'created_at'];

    protected $casts = [
        'site_data' => 'array',
        'open_questions' => 'array',
        'created_at' => 'datetime',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
