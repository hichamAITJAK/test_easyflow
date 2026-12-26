<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp Business API module, Phase 1 (PRD section 13.8).
 *
 * whatsapp_accounts: a linked Meta phone number (one per business in
 * Phase 1; the schema already allows several). The access token is
 * encrypted by the model cast and never logged.
 *
 * whatsapp_templates: Meta-approved message bodies, with their review
 * status as Meta last reported it.
 *
 * whatsapp_messages: every message sent or received, with Meta's id so a
 * customer's button tap (which carries the id of the message it answers)
 * maps back to the exact order.
 *
 * whatsapp_automations: "when X happens, send template Y" rules, stored
 * as a {nodes, edges} graph so the Phase 2 canvas edits the same data the
 * Phase 1 drawer form writes.
 *
 * orders.whatsapp_edit_requested: the customer tapped "Edit"; the order
 * jumps to the top of the confirmation queue for a human.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('waba_id');
            $table->string('phone_number_id');
            $table->string('display_phone_number')->nullable();
            $table->string('verified_name')->nullable();
            $table->text('access_token');
            $table->string('status', 32)->default('active');
            $table->string('quality_rating', 32)->nullable();
            $table->string('messaging_tier', 32)->nullable();
            $table->boolean('is_default')->default(true);
            $table->boolean('auto_confirmation_enabled')->default(false);
            $table->foreignId('confirmation_template_id')->nullable();
            $table->foreignId('thank_you_template_id')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'phone_number_id']);
        });

        Schema::create('whatsapp_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts')->cascadeOnDelete();
            $table->string('name');
            $table->string('language', 8)->default('fr');
            $table->string('category', 32)->default('utility');
            $table->string('header_type', 16)->nullable();
            $table->string('header_text')->nullable();
            $table->text('body');
            $table->string('footer')->nullable();
            $table->json('buttons')->nullable();
            $table->string('meta_template_id')->nullable();
            $table->string('status', 32)->default('draft');
            $table->text('rejection_reason')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->unique(['whatsapp_account_id', 'name', 'language']);
            $table->index(['business_id', 'status']);
        });

        Schema::create('whatsapp_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts')->cascadeOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('template_id')->nullable()->constrained('whatsapp_templates')->nullOnDelete();
            $table->foreignId('automation_id')->nullable();
            $table->string('direction', 8);
            $table->text('customer_phone');
            $table->string('customer_phone_hash', 64)->index();
            $table->string('type', 32)->default('text');
            $table->text('body')->nullable();
            $table->string('button_payload')->nullable();
            $table->string('meta_message_id')->nullable()->unique();
            $table->string('reply_to_meta_message_id')->nullable()->index();
            $table->string('conversation_id')->nullable();
            $table->string('status', 16)->default('queued');
            $table->text('error')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'created_at']);
            $table->index(['order_id', 'created_at']);
        });

        Schema::create('whatsapp_automations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts')->cascadeOnDelete();
            $table->string('name');
            $table->string('trigger', 48);
            $table->json('flow');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sent_count')->default(0);
            $table->timestamps();

            $table->index(['business_id', 'trigger', 'is_active']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->boolean('whatsapp_edit_requested')->default(false)->after('is_blacklist_flagged');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('whatsapp_edit_requested');
        });

        Schema::dropIfExists('whatsapp_automations');
        Schema::dropIfExists('whatsapp_messages');
        Schema::dropIfExists('whatsapp_templates');
        Schema::dropIfExists('whatsapp_accounts');
    }
};
