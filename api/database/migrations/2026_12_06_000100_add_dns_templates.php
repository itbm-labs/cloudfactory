<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * DNS zone templates: the records that the panel adds to each new zone (App\Services\Dns\Templates).
 *
 * - The administrator sets the default template of the panel: the row with no reseller.
 * - A reseller sets its own template ("reseller_id"), for its zones and the zones of its
 *   customers (white label).
 * - "records" is a list of records with a name, a type, a TTL, a value, a priority and the
 *   setting of the proxy. The name and the value can have variables, for example {domain}.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dns_templates', function (Blueprint $table) {
            $table->ulid('id')->primary();
            // Null: the default template of the panel.
            $table->foreignUlid('reseller_id')->nullable()->unique()->constrained('customers')->cascadeOnDelete();
            $table->json('records');
            $table->timestamps();
        });
        // A unique index permits more than one null, so this partial index keeps one default
        // template. SQLite and PostgreSQL both have partial indexes on expressions.
        DB::statement('CREATE UNIQUE INDEX dns_templates_default_unique ON dns_templates ((reseller_id IS NULL)) WHERE reseller_id IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('dns_templates');
    }
};
