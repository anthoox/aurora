<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('interactions', function (Blueprint $table) {
            $table->string('booking_mode', 20)->nullable();
            $table->date('requested_date')->nullable();
            $table->time('requested_time')->nullable();
            $table->string('submitted_first_name')->nullable();
            $table->string('submitted_last_name')->nullable();
            $table->string('submitted_email')->nullable();
            $table->string('submitted_phone')->nullable();
            $table->json('custom_fields')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('interactions', function (Blueprint $table) {
            $table->dropColumn([
                'booking_mode', 'requested_date', 'requested_time',
                'submitted_first_name', 'submitted_last_name', 'submitted_email', 'submitted_phone', 'custom_fields',
            ]);
        });
    }
};
