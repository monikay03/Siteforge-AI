<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
class Evidence extends Model
{
    protected $fillable = ['kind','label','url','content','status','metadata'];
    protected $casts = ['metadata'=>'array'];
    public function businessFacts(): HasMany { return $this->hasMany(BusinessFact::class); }
}
