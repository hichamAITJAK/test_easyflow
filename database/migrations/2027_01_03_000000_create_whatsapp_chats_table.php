<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The inbox (PRD 13.12): one chat per customer and number, who on the
     * team wrote a message, and the photos and voice messages customers
     * send.
     */
    public function up(): void
    {
        Schema::create('whatsapp_chats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts')->cascadeOnDelete();
            $table->text('customer_phone');
            $table->string('customer_phone_hash', 64);
            // The name the customer gave themselves on WhatsApp.
            $table->text('customer_name')->nullable();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('last_message_id')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamp('last_inbound_at')->nullable();
            $table->unsignedInteger('unread_count')->default(0);
            $table->timestamp('bot_paused_until')->nullable();
            $table->timestamps();

            $table->unique(['whatsapp_account_id', 'customer_phone_hash']);
            $table->index(['business_id', 'last_message_at']);
            $table->index(['business_id', 'customer_phone_hash']);
        });

        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->foreignId('chat_id')->nullable()->after('whatsapp_account_id')->constrained('whatsapp_chats')->nullOnDelete();
            $table->foreignId('sent_by')->nullable()->after('campaign_id')->constrained('users')->nullOnDelete();
            $table->string('media_id')->nullable()->after('body');
            $table->string('media_state', 16)->nullable()->after('media_id');
            $table->string('media_path')->nullable()->after('media_state');
            $table->string('media_mime', 100)->nullable()->after('media_path');
            $table->unsignedInteger('media_size')->nullable()->after('media_mime');
            $table->text('media_name')->nullable()->after('media_size');
        });

        $this->backfill();
    }

    /** The messages already here become chats, all read. */
    private function backfill(): void
    {
        /** @var array<string, int> $chats */
        $chats = [];

        DB::table('whatsapp_messages')->orderBy('id')->chunkById(500, function ($messages) use (&$chats): void {
            foreach ($messages as $message) {
                try {
                    $phone = Crypt::decryptString($message->customer_phone);
                } catch (DecryptException) {
                    continue;
                }

                // Same spelling as WhatsAppOptoutService::hash(): 06…
                $digits = preg_replace('/\D/', '', $phone) ?? '';
                $hash = hash('sha256', strlen($digits) < 9 ? $phone : '0'.substr($digits, -9));
                $key = "{$message->whatsapp_account_id}|{$hash}";

                $chats[$key] ??= DB::table('whatsapp_chats')->insertGetId([
                    'business_id' => $message->business_id,
                    'whatsapp_account_id' => $message->whatsapp_account_id,
                    'customer_phone' => $message->customer_phone,
                    'customer_phone_hash' => $hash,
                    'created_at' => $message->created_at,
                    'updated_at' => $message->created_at,
                ]);

                DB::table('whatsapp_messages')->where('id', $message->id)->update(['chat_id' => $chats[$key]]);

                $changes = array_filter([
                    'order_id' => $message->order_id,
                    'last_inbound_at' => $message->direction === 'in' ? $message->created_at : null,
                    // A campaign does not move a chat up the list.
                    ...($message->campaign_id !== null && $message->direction === 'out' ? [] : [
                        'last_message_id' => $message->id,
                        'last_message_at' => $message->created_at,
                    ]),
                ]);

                if ($changes !== []) {
                    DB::table('whatsapp_chats')->where('id', $chats[$key])->update($changes);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('chat_id');
            $table->dropConstrainedForeignId('sent_by');
            $table->dropColumn(['media_id', 'media_state', 'media_path', 'media_mime', 'media_size', 'media_name']);
        });

        Schema::dropIfExists('whatsapp_chats');
    }
};
