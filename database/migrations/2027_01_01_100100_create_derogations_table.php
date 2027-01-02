<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('derogations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_ingredient_id')->constrained()->restrictOnDelete();
            $table->string('scope')->index();
            $table->foreignId('formula_version_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('formula_line_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->restrictOnDelete();
            $table->decimal('max_percentage', 8, 4)->nullable();
            $table->text('reason');
            $table->text('conditions')->nullable();
            $table->char('ingredient_fingerprint', 64);
            $table->foreignId('granted_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('granted_at');
            $table->date('effective_from');
            $table->boolean('is_permanent')->default(false);
            $table->date('expires_at')->nullable()->index();
            $table->timestamp('lifted_at')->nullable();
            $table->foreignId('lifted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('lift_reason')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('derogations');
    }
};
