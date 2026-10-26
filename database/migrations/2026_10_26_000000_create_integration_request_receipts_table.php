<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integration_request_receipts', function (Blueprint $table) {
            $table->id();
            // Deliberately no cascading FK: retain the receipt even if the result/source is removed.
            $table->unsignedBigInteger('source_id');
            $table->string('operation', 40);
            $table->uuid('idempotency_key');
            $table->char('request_hash', 64);
            $table->unsignedBigInteger('interaction_id')->nullable();
            $table->json('response')->nullable();
            $table->timestamps();
            $table->unique(['source_id', 'operation', 'idempotency_key'], 'integration_receipts_scope_unique');
        });

        Schema::create('integration_customer_email_locks', function (Blueprint $table) {
            $table->char('email_hash', 64)->primary();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_customer_email_locks');
        Schema::dropIfExists('integration_request_receipts');
    }
};
