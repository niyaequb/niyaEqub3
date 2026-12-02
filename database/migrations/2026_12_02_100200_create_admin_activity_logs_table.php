<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Everything a back-office user does in the admin website.
 *
 * Who (user, and the role they held at the time — copied, so a later role
 * change does not rewrite history), what (action and a plain description),
 * on which record, what changed (old and new values), and from where (IP,
 * browser, URL). Written by App\Support\Audit\ActivityLogger, never edited.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_activity_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('user_name')->nullable();
            $table->string('user_phone', 32)->nullable();
            $table->string('role', 100)->nullable()->index();
            $table->string('action', 40)->index(); // created, updated, deleted, approved, login, ...
            $table->string('event', 60)->nullable()->index(); // finer grain: payment.approved, ban.lifted ...
            $table->string('subject_type')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('subject_label')->nullable();
            $table->text('description')->nullable();
            $table->json('changes')->nullable();
            $table->decimal('amount', 14, 2)->nullable(); // money involved, when there is any
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->string('url', 500)->nullable();
            $table->string('method', 10)->nullable();
            $table->timestamp('created_at')->nullable()->index();

            $table->index(['subject_type', 'subject_id']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_activity_logs');
    }
};
