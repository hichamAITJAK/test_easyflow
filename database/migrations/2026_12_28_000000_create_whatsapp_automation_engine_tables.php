<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The automation engine (PRD 13.6, Phase 2).
 *
 * whatsapp_automation_runs: one traversal of one flow for one order, with
 * what happened at each step ("trigger → condition ✓ → sent X").
 *
 * whatsapp_scheduled_steps: a wait materialized as a row; the run resumes
 * at `node_id` once `run_at` is due.
 *
 * whatsapp_accounts.quiet_start / quiet_end: local HH:MM between which
 * automations hold their messages. Both null = no quiet hours.
 *
 * orders.whatsapp_agent_requested: an automation handed the order to an
 * agent; like an edit request, it leads the confirmation queue.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_automation_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('automation_id')->constrained('whatsapp_automations')->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('status', 16)->default('running');
            $table->json('steps');
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['automation_id', 'id']);
        });

        Schema::create('whatsapp_scheduled_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('automation_id')->constrained('whatsapp_automations')->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('run_id')->constrained('whatsapp_automation_runs')->cascadeOnDelete();
            $table->string('node_id', 40);
            $table->dateTime('run_at');
            $table->string('status', 16)->default('pending');
            $table->timestamps();

            $table->index(['status', 'run_at']);
        });

        Schema::table('whatsapp_accounts', function (Blueprint $table) {
            $table->string('quiet_start', 5)->nullable()->after('thank_you_template_id');
            $table->string('quiet_end', 5)->nullable()->after('quiet_start');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->boolean('whatsapp_agent_requested')->default(false)->after('whatsapp_edit_requested');
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('whatsapp_agent_requested'));
        Schema::table('whatsapp_accounts', fn (Blueprint $table) => $table->dropColumn(['quiet_start', 'quiet_end']));
        Schema::dropIfExists('whatsapp_scheduled_steps');
        Schema::dropIfExists('whatsapp_automation_runs');
    }
};
