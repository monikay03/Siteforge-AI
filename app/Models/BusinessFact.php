<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessFact extends Model
{
    protected $fillable = ['project_id', 'evidence_id', 'fact_key', 'value', 'excerpt', 'value_hash', 'status', 'conflict_group'];

    public function project(): BelongsTo { return $this->belongsTo(Project::class); }
    public function evidence(): BelongsTo { return $this->belongsTo(Evidence::class); }
}
