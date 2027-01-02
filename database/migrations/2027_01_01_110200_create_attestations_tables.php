<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attestations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('membership_id')->constrained()->restrictOnDelete();
            $table->string('number')->unique();
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('sequence');
            $table->string('status')->index();
            $table->timestamp('issued_at');
            $table->foreignId('issued_by')->constrained('users')->restrictOnDelete();
            $table->date('valid_from');
            $table->date('valid_until')->index();
            $table->string('template_version');
            $table->json('snapshot');
            $table->foreignId('replaces_id')->nullable()->unique()->constrained('attestations')->restrictOnDelete();
            $table->text('replacement_reason')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('revocation_reason')->nullable();
            $table->timestamps();
            $table->unique(['year', 'sequence']);
        });

        DB::statement("CREATE UNIQUE INDEX attestations_one_issued_per_membership ON attestations (membership_id) WHERE status = 'emise'");

        Schema::create('attestation_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attestation_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->json('snapshot');
            $table->timestamps();
            $table->unique(['attestation_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attestation_products');
        Schema::dropIfExists('attestations');
    }
};
