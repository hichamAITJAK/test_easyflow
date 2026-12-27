<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How Meta priced each message, as its status webhook tells it, and the
     * monthly amount (USD) the business does not want to go over.
     */
    public function up(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->string('billing_category', 32)->nullable()->after('error');
            $table->boolean('billed')->nullable()->after('billing_category');
        });

        Schema::table('businesses', function (Blueprint $table) {
            $table->decimal('whatsapp_monthly_budget', 10, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn('whatsapp_monthly_budget');
        });

        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->dropColumn(['billing_category', 'billed']);
        });
    }
};
