<?php

use Ikidnapmyself\AiCostTracker\Database\TrackerDatabase;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return TrackerDatabase::connectionName();
    }

    public function up(): void
    {
        Schema::create(TrackerDatabase::table(), function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('subject_type');
            $table->string('subject_id', 64);
            $table->string('actor_type')->nullable();
            $table->string('actor_id', 64)->nullable();
            $table->string('provider', 64);
            $table->string('model', 191);
            $table->string('outcome', 16);
            $table->string('reference', 191)->nullable();
            $table->bigInteger('input_tokens')->nullable();
            $table->bigInteger('output_tokens')->nullable();
            $table->bigInteger('cache_read_tokens')->nullable();
            $table->bigInteger('cache_write_tokens')->nullable();
            $table->char('currency', 3)->nullable();
            $table->bigInteger('input_nanos')->nullable();
            $table->bigInteger('output_nanos')->nullable();
            $table->bigInteger('cache_read_nanos')->nullable();
            $table->bigInteger('cache_write_nanos')->nullable();
            $table->bigInteger('cost_nanos')->nullable();
            $table->integer('duration_ms');
            $table->dateTime('created_at', 6);
            $table->dateTime('settlement_failed_at', 6)->nullable()->index();
            $table->index(['subject_type', 'subject_id']);
            $table->index(['actor_type', 'actor_id', 'created_at']);
            $table->index(['created_at', 'provider', 'model']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(TrackerDatabase::table());
    }
};
