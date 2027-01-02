<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_status_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->string('from_status')->nullable();
            $table->string('to_status');
            $table->text('reason')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->index(['company_id', 'id']);
        });

        // Opening line for the companies created before the history existed.
        DB::table('commercial_status_histories')->insertUsing(
            ['company_id', 'to_status', 'created_at'],
            fn (Builder $query) => $query->from('companies')->select('id', 'commercial_status')->selectRaw('COALESCE(created_at, CURRENT_TIMESTAMP)'),
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_status_histories');
    }
};
