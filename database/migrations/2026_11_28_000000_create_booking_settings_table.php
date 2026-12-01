<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedInteger('reschedule_notice_hours')->default(48);
            $table->unsignedInteger('cancellation_notice_hours')->default(48);
            $table->timestamps();
        });

        DB::table('booking_settings')->insert([
            'id' => 1,
            'reschedule_notice_hours' => 48,
            'cancellation_notice_hours' => 48,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_settings');
    }
};
