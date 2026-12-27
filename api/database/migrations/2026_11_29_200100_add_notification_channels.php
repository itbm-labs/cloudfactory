<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Chat and webhook channels for notifications (docs/notification-channels.md). A channel gets
 * the same events as the email: a message in a chat service, or a signed POST request to a
 * webhook.
 *
 * - notification_channels: a channel with a user is a personal channel. A channel with a
 *   customer and no user is a channel of the account of an owner or a reseller. A channel with
 *   neither is a channel of the administrators of the panel. "config" is encrypted: the address
 *   of the webhook, or the token of the Telegram bot and the chat, and the signing secret of a
 *   generic webhook.
 * - notification_deliveries.channel_id: a delivery to a channel. The panel sends one message
 *   for each channel and key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_channels', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUlid('customer_id')->nullable()->constrained()->cascadeOnDelete();
            // The type of the channel (Types::CLASSES).
            $table->string('type', 20);
            $table->string('name', 100);
            $table->text('config');
            // The events that the channel gets: ["job.failed", ...].
            $table->json('events');
            $table->boolean('enabled')->default(true);
            $table->text('last_error')->nullable();
            $table->timestamp('last_sent_at')->nullable();
            // The failed messages in a row. At NotificationChannel::MAX_FAILURES the panel stops.
            $table->unsignedSmallInteger('failures')->default(0);
            $table->timestamps();
            $table->index(['customer_id', 'user_id']);
        });

        Schema::table('notification_deliveries', function (Blueprint $table) {
            $table->foreignUlid('channel_id')->nullable()->constrained('notification_channels')->cascadeOnDelete();
            $table->unique(['channel_id', 'dedupe_key']);
        });
        // Deleting a customer or user triggers both SET NULL on notification_deliveries and
        // CASCADE on notification_channels -> notification_deliveries. Deferring the channel FK
        // avoids a diamond-cascade violation on PostgreSQL when SET NULL runs before the cascade
        // delete removes the row.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE notification_deliveries ALTER CONSTRAINT notification_deliveries_channel_id_foreign DEFERRABLE INITIALLY DEFERRED');
        }
    }

    public function down(): void
    {
        Schema::table('notification_deliveries', function (Blueprint $table) {
            $table->dropUnique(['channel_id', 'dedupe_key']);
            $table->dropConstrainedForeignId('channel_id');
        });
        Schema::dropIfExists('notification_channels');
    }
};
