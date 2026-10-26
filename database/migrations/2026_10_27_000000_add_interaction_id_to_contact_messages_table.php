<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contact_messages', function (Blueprint $table) {
            $table->foreignId('interaction_id')->nullable()->unique()->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('contact_messages', function (Blueprint $table) {
            $table->dropForeign(['interaction_id']);
        });
        Schema::table('contact_messages', function (Blueprint $table) {
            $table->dropUnique(['interaction_id']);
        });
        Schema::table('contact_messages', function (Blueprint $table) {
            $table->dropColumn('interaction_id');
        });
    }
};
