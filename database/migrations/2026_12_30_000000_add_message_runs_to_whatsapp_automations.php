<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Keyword automations (PRD 13.6, Phase 3): a run may be started by a
 * customer's message, with or without an order behind it. The phone hash
 * is what "at most once an hour per customer" is checked on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_automation_runs', function (Blueprint $table) {
            $table->unsignedBigInteger('order_id')->nullable()->change();
            $table->string('customer_phone_hash', 64)->nullable()->after('order_id');
            $table->index(['automation_id', 'customer_phone_hash', 'created_at'], 'wa_runs_automation_phone_index');
        });
    }

    public function down(): void
    {
        DB::table('whatsapp_automation_runs')->whereNull('order_id')->delete();

        Schema::table('whatsapp_automation_runs', function (Blueprint $table) {
            $table->dropIndex('wa_runs_automation_phone_index');
            $table->dropColumn('customer_phone_hash');
            $table->unsignedBigInteger('order_id')->nullable(false)->change();
        });
    }
};
