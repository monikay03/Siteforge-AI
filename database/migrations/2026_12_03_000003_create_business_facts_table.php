<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_facts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('evidence_id')->constrained('evidence')->cascadeOnDelete();
            $table->string('fact_key', 64);
            $table->text('value');
            $table->text('excerpt')->nullable();
            $table->char('value_hash', 64);
            $table->string('status', 24)->default('needs_review');
            $table->char('conflict_group', 64)->nullable()->index();
            $table->timestamps();
            $table->unique(['evidence_id', 'fact_key', 'value_hash'], 'business_facts_source_value_unique');
            $table->index(['project_id', 'fact_key', 'status'], 'business_facts_review_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_facts');
    }
};
