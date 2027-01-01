<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->date('starts_on');
            $table->date('ends_on')->index();
            $table->decimal('amount_due', 10, 2);
            $table->char('currency', 3)->default('EUR');
            $table->string('status')->default('en_attente')->index();
            $table->timestamp('activated_at')->nullable();
            $table->foreignId('activated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->date('terminated_on')->nullable();
            $table->foreignId('terminated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('termination_reason')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'starts_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('memberships');
    }
};
