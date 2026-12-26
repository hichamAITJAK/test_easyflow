<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 (PRD 13.3, 13.8): a business may link several numbers and
 * assign one to each store; a store with no row sends from the default
 * number. One row per store, so a store never has two numbers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_whatsapp_account', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts')->cascadeOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_whatsapp_account');
    }
};
