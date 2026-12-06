<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Project extends Model
{
    protected $fillable = ['owner_token','user_id','business_name','business_category','city','business_website','business_listing_url','phone','email','address','business_description','design_styles','social_links','status','slug','sources','site_data','open_questions'];
    protected $casts = ['social_links'=>'array','sources'=>'array','site_data'=>'array','open_questions'=>'array'];
    public function evidence(): HasMany { return $this->hasMany(Evidence::class); }
    public function businessFacts(): HasMany { return $this->hasMany(BusinessFact::class); }
    public function revisions(): HasMany { return $this->hasMany(ProjectRevision::class); }
    public function inquiries(): HasMany { return $this->hasMany(Inquiry::class); }
    public function user(): \Illuminate\Database\Eloquent\Relations\BelongsTo { return $this->belongsTo(User::class); }
    public function owns(string $token): bool { return hash_equals((string)$this->owner_token, $token); }
}
