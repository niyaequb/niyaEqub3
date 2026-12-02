<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bans: who is blocked from the app, why, by whom, and until when.
 *
 * A ban is a row, never a flag that gets overwritten, so the history of every
 * ban — including ones that were lifted — stays readable. A user is banned
 * while they have a row with lifted_at null and banned_until null or in the
 * future.
 *
 * The phone number is copied in so a banned person cannot simply delete their
 * account and register again with the same number.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('phone', 32)->nullable()->index();
            $table->string('name')->nullable();
            $table->string('type', 20)->default('permanent'); // permanent | temporary
            $table->string('category', 40)->nullable(); // fraud, abuse, non_payment, ...
            $table->text('reason');
            $table->timestamp('banned_until')->nullable();
            $table->foreignId('banned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('lifted_at')->nullable();
            $table->foreignId('lifted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('lift_reason')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'lifted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bans');
    }
};
