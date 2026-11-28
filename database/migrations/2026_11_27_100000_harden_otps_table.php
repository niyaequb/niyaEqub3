<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One-time codes, made reliable and hard to abuse (see App\Services\Auth\OtpService).
 *
 * Additive only: new nullable columns and indexes on `otps`.
 *
 *   request_id               ties a verify call to the send that produced the code
 *   attempts                 wrong guesses so far; the code dies after 5
 *   delivery_status          pending | sent | retrying | failed
 *   delivery_attempts        SMS sends tried for this code, across both providers
 *   delivered_via            AFRO | GEEZ — whichever got it through
 *   next_retry_at            when the background retry should try again
 *   code_encrypted           the code, encrypted with APP_KEY, so a failed SMS can
 *                            be re-sent; `code` itself now holds only a hash
 *   verification_token_hash  proof of a verified phone, used once by
 *                            register / reset-password / delete-account
 *   consumed_at              when that proof was used
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('otps', function (Blueprint $table) {
            if (! Schema::hasColumn('otps', 'request_id')) {
                $table->string('request_id', 64)->nullable()->index();
            }
            if (! Schema::hasColumn('otps', 'attempts')) {
                $table->unsignedTinyInteger('attempts')->default(0);
            }
            if (! Schema::hasColumn('otps', 'delivery_status')) {
                $table->string('delivery_status', 20)->default('pending')->index();
            }
            if (! Schema::hasColumn('otps', 'delivery_attempts')) {
                $table->unsignedTinyInteger('delivery_attempts')->default(0);
            }
            if (! Schema::hasColumn('otps', 'delivered_via')) {
                $table->string('delivered_via', 20)->nullable();
            }
            if (! Schema::hasColumn('otps', 'last_delivery_at')) {
                $table->timestamp('last_delivery_at')->nullable();
            }
            if (! Schema::hasColumn('otps', 'next_retry_at')) {
                $table->timestamp('next_retry_at')->nullable();
            }
            if (! Schema::hasColumn('otps', 'code_encrypted')) {
                $table->text('code_encrypted')->nullable();
            }
            if (! Schema::hasColumn('otps', 'verification_token_hash')) {
                $table->string('verification_token_hash', 64)->nullable();
            }
            if (! Schema::hasColumn('otps', 'consumed_at')) {
                $table->timestamp('consumed_at')->nullable();
            }
            if (! Schema::hasColumn('otps', 'ip')) {
                $table->string('ip', 45)->nullable();
            }
        });

        Schema::table('otps', function (Blueprint $table) {
            $table->index(['phone', 'created_at'], 'otps_phone_created_index');
        });
    }

    public function down(): void
    {
        Schema::table('otps', function (Blueprint $table) {
            $table->dropIndex('otps_phone_created_index');
        });

        Schema::table('otps', function (Blueprint $table) {
            foreach (['request_id', 'delivery_status'] as $indexed) {
                if (Schema::hasColumn('otps', $indexed)) {
                    $table->dropIndex([$indexed]);
                }
            }
            foreach ([
                'request_id', 'attempts', 'delivery_status', 'delivery_attempts', 'delivered_via',
                'last_delivery_at', 'next_retry_at', 'code_encrypted', 'verification_token_hash',
                'consumed_at', 'ip',
            ] as $column) {
                if (Schema::hasColumn('otps', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
