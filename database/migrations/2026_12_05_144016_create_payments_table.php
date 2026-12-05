<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Money is stored as integer minor units (cents) to avoid float errors.
            $table->unsignedBigInteger('amount');
            $table->char('currency', 3);
            $table->string('status', 20)->default('pending');
            $table->string('gateway_reference')->nullable();
            $table->string('failure_reason')->nullable();
            $table->string('idempotency_key', 100);
            $table->timestamps();

            // A retry with the same key must find the original payment, not create a new one.
            $table->unique(['user_id', 'idempotency_key']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
