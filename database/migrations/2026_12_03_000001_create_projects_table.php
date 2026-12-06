<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('projects', function(Blueprint $t) {
            $t->id(); $t->string('owner_token',64)->index(); $t->string('business_name'); $t->string('city')->nullable();
            $t->string('status')->default('draft'); $t->string('slug')->nullable()->unique();
            $t->json('sources')->nullable(); $t->json('site_data')->nullable(); $t->json('open_questions')->nullable(); $t->timestamps();
        });
        Schema::create('evidence', function(Blueprint $t) {
            $t->id(); $t->foreignId('project_id')->constrained()->cascadeOnDelete(); $t->string('kind'); $t->string('label');
            $t->text('url')->nullable(); $t->longText('content')->nullable(); $t->string('status')->default('ready'); $t->json('metadata')->nullable(); $t->timestamps();
        });
    }
    public function down(): void { Schema::dropIfExists('evidence'); Schema::dropIfExists('projects'); }
};
