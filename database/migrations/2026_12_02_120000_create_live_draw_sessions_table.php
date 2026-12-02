<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A live draw broadcast to the mobile app.
 *
 * Opened from Equb Draws → Live Draw with "Activate live". While it is open,
 * every member who holds a place in one of the groups on the wheel sees the
 * same wheel in the app, spinning at the same moment as the host's, and the
 * winners as they are revealed.
 *
 * `state` is the whole picture the app needs (slices, the current spin, the
 * winners so far) and `seq` goes up by one on every change, so the app only
 * redraws when something actually happened.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('live_draw_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('equb_group_id')->constrained('equb_groups')->cascadeOnDelete();
            $table->string('equb_name')->nullable();
            $table->unsignedInteger('round_number')->nullable();
            $table->string('status', 20)->default('live')->index(); // live | ended
            $table->json('groups')->nullable();     // id => {label, name, seats, owner}
            $table->json('group_ids')->nullable();  // every group that was on the wheel
            $table->json('state')->nullable();
            $table->unsignedInteger('seq')->default(0);
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_event_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('live_draw_sessions');
    }
};
