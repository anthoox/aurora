<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('integration_request_receipts', function (Blueprint $table) {
            // Logical reference, no cascade: a deleted result must not free an old key.
            $table->unsignedBigInteger('contact_message_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('integration_request_receipts', function (Blueprint $table) {
            $table->dropColumn('contact_message_id');
        });
    }
};
