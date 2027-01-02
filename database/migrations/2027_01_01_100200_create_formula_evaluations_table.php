<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('formula_evaluations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('formula_version_id')->unique()->constrained()->restrictOnDelete();
            $table->unsignedInteger('grid_version');
            $table->string('workflow_status')->index();
            $table->timestamp('received_at');
            $table->timestamp('complete_at')->nullable();
            $table->unsignedSmallInteger('sla_days')->nullable();
            $table->timestamp('due_at')->nullable()->index();
            $table->timestamp('paused_at')->nullable();
            $table->unsignedBigInteger('total_paused_seconds')->default(0);
            $table->foreignId('evaluator_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('status_comment')->nullable();
            $table->string('decision')->nullable()->index();
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('summary')->nullable();
            $table->timestamps();
        });

        Schema::create('evaluation_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('formula_evaluation_id')->constrained()->restrictOnDelete();
            $table->string('criterion');
            $table->boolean('is_required')->default(true);
            $table->unsignedSmallInteger('position');
            $table->string('result')->nullable();
            $table->text('comment')->nullable();
            $table->foreignId('evidence_document_id')->nullable()->constrained('documents')->restrictOnDelete();
            $table->foreignId('evaluator_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();

            $table->unique(['formula_evaluation_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('evaluation_checks');
        Schema::dropIfExists('formula_evaluations');
    }
};
