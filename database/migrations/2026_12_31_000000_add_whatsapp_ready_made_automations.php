<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ready-made automations (PRD 13.6).
 *
 * whatsapp_automations.recipe: which ready-made one this row came from, so
 * installing them again never makes a second copy.
 *
 * whatsapp_alerts: a customer waiting for a person, with or without an
 * order. `pauses_until` keeps the bot out of that chat meanwhile.
 *
 * orders.whatsapp_call_required: 'first' (no confirmation request at all)
 * or 'confirm' (a tap on Confirm still waits for an agent's call).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_automations', function (Blueprint $table) {
            $table->string('recipe', 40)->nullable()->after('name');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->string('whatsapp_call_required', 10)->nullable()->after('whatsapp_agent_requested');
            $table->json('whatsapp_tags')->nullable()->after('whatsapp_call_required');
            $table->text('whatsapp_location')->nullable()->after('whatsapp_tags');
        });

        Schema::create('whatsapp_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts')->cascadeOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->cascadeOnDelete();
            $table->text('customer_phone');
            $table->string('customer_phone_hash', 64);
            $table->string('reason', 40);
            $table->string('automation_name', 160)->nullable();
            $table->text('message')->nullable();
            $table->timestamp('pauses_until')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['business_id', 'resolved_at', 'updated_at'], 'wa_alerts_open_index');
            $table->index(['business_id', 'customer_phone_hash'], 'wa_alerts_phone_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_alerts');
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn(['whatsapp_call_required', 'whatsapp_tags', 'whatsapp_location']));
        Schema::table('whatsapp_automations', fn (Blueprint $table) => $table->dropColumn('recipe'));
    }
};
