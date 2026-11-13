<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public_reference_prefixes', function (Blueprint $table) {
            $table->string('prefix', 8)->primary();
            $table->string('entity_kind', 20);
            $table->timestamp('created_at');
            $table->unique(['entity_kind', 'prefix'], 'reference_prefix_kind_unique');
        });
        Schema::create('public_reference_settings', function (Blueprint $table) {
            $table->string('entity_kind', 20)->primary();
            $table->string('current_prefix', 8);
            $table->timestamps();
            $table->foreign(['entity_kind', 'current_prefix'], 'reference_settings_prefix_fk')
                ->references(['entity_kind', 'prefix'])->on('public_reference_prefixes')->restrictOnDelete()->restrictOnUpdate();
        });
        Schema::create('public_references', function (Blueprint $table) {
            $table->id();
            $table->string('entity_kind', 20);
            // Logical link: never cascade on deletion; the code and identity stay reserved.
            $table->unsignedBigInteger('entity_id');
            $table->string('prefix', 8);
            $table->string('public_reference', 32)->unique('public_reference_code_unique');
            $table->timestamp('created_at');
            $table->unique(['entity_kind', 'entity_id'], 'public_reference_entity_unique');
            $table->foreign(['entity_kind', 'prefix'], 'public_reference_prefix_fk')
                ->references(['entity_kind', 'prefix'])->on('public_reference_prefixes')->restrictOnDelete()->restrictOnUpdate();
        });
        foreach (['contact' => 'CON', 'booking_request' => 'SOL', 'booking' => 'RES'] as $kind => $prefix) {
            DB::table('public_reference_prefixes')->insert(['prefix' => $prefix, 'entity_kind' => $kind, 'created_at' => now()]);
            DB::table('public_reference_settings')->insert(['entity_kind' => $kind, 'current_prefix' => $prefix, 'created_at' => now(), 'updated_at' => now()]);
        }
        // MySQL guards also protect against bulk writes which bypass Eloquent events.
        foreach (['public_references', 'public_reference_prefixes'] as $table) {
            foreach (['UPDATE', 'DELETE'] as $event) {
                $name = $table.'_'.strtolower($event).'_guard';
                DB::unprepared("CREATE TRIGGER {$name} BEFORE {$event} ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Issued references and prefixes are immutable'");
            }
        }
        foreach (['contact_messages' => 'contact', 'interactions' => 'booking_request', 'bookings' => 'booking'] as $table => $kind) {
            DB::unprepared("CREATE TRIGGER {$table}_reference_id_guard AFTER INSERT ON {$table} FOR EACH ROW BEGIN IF EXISTS (SELECT 1 FROM public_references WHERE entity_kind = '{$kind}' AND entity_id = NEW.id) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Entity identity is permanently reserved'; END IF; END");
            $originGuard = $table === 'interactions'
                ? " OR (NOT (NEW.origin_type <=> OLD.origin_type) AND EXISTS (SELECT 1 FROM public_references WHERE entity_kind = '{$kind}' AND entity_id = OLD.id))"
                : '';
            DB::unprepared("CREATE TRIGGER {$table}_reference_update_guard BEFORE UPDATE ON {$table} FOR EACH ROW BEGIN IF ((NEW.id <> OLD.id) AND EXISTS (SELECT 1 FROM public_references WHERE entity_kind = '{$kind}' AND entity_id IN (OLD.id, NEW.id))){$originGuard} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Referenced entity identity is immutable'; END IF; END");
        }
    }

    public function down(): void
    {
        foreach (['contact_messages', 'interactions', 'bookings'] as $table) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_reference_id_guard");
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_reference_update_guard");
        }
        foreach (['public_references', 'public_reference_prefixes'] as $table) {
            foreach (['update', 'delete'] as $event) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$table}_{$event}_guard");
            }
        }
        Schema::dropIfExists('public_references');
        Schema::dropIfExists('public_reference_settings');
        Schema::dropIfExists('public_reference_prefixes');
    }
};
