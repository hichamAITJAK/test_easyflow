<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Campaigns and opt-outs (PRD 13.7, Phase 3).
 *
 * whatsapp_campaigns: one bulk send. `variables` maps each template
 * variable to where its value comes from; `audience` holds the filters.
 *
 * whatsapp_campaign_recipients: who gets it. Filled at launch for a
 * filtered audience, at save for an uploaded file. Delivery and read
 * state live on the linked message.
 *
 * customer_optouts: phones that asked to stop. Campaigns only; order
 * messages still go out.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_campaigns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts')->cascadeOnDelete();
            $table->foreignId('template_id')->nullable()->constrained('whatsapp_templates')->nullOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 120);
            $table->string('status', 16)->default('draft');
            $table->string('pause_reason', 24)->nullable();
            $table->string('audience_type', 16)->default('customers');
            $table->json('audience')->nullable();
            $table->json('variables')->nullable();
            $table->boolean('respect_quiet_hours')->default(true);
            $table->unsignedInteger('recipients_count')->default(0);
            $table->dateTime('scheduled_at')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'id']);
            $table->index(['status', 'scheduled_at']);
        });

        Schema::create('whatsapp_campaign_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained('whatsapp_campaigns')->cascadeOnDelete();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->text('name')->nullable();
            $table->text('phone')->nullable();
            $table->string('phone_hash', 64);
            $table->string('city')->nullable();
            $table->string('status', 16)->default('pending');
            $table->foreignId('message_id')->nullable()->constrained('whatsapp_messages')->nullOnDelete();
            $table->foreignId('reply_message_id')->nullable()->constrained('whatsapp_messages')->nullOnDelete();
            $table->string('clicked_button', 64)->nullable();
            $table->dateTime('replied_at')->nullable();
            $table->dateTime('opted_out_at')->nullable();
            $table->timestamps();

            $table->unique(['campaign_id', 'phone_hash']);
            $table->index(['campaign_id', 'status', 'id']);
            $table->index(['business_id', 'phone_hash']);
        });

        Schema::create('customer_optouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->string('phone_hash', 64);
            $table->text('phone')->nullable();
            $table->string('source', 16);
            $table->dateTime('opted_out_at');
            $table->timestamps();

            $table->unique(['business_id', 'phone_hash']);
        });

        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->foreignId('campaign_id')->nullable()->after('automation_id')
                ->constrained('whatsapp_campaigns')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_messages', fn (Blueprint $table) => $table->dropConstrainedForeignId('campaign_id'));
        Schema::dropIfExists('customer_optouts');
        Schema::dropIfExists('whatsapp_campaign_recipients');
        Schema::dropIfExists('whatsapp_campaigns');
    }
};
