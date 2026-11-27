<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two features, both additive (new nullable columns and one new table):
 *
 * 1. Company-filled seats on a Group Equb.
 *    A Group Equb now says how many members it needs (max_members, which
 *    already existed) and when member joining closes (members_close_at).
 *    When the closing time passes with seats still empty, the company takes
 *    them (is_company_seat on the membership), so the members who did join
 *    get a full-size draw without waiting for anybody else.
 *
 * 2. Leave requests.
 *    A member who has paid but not won may ask to leave. The request waits
 *    for an admin; on approval the member is refunded what they paid less
 *    the company fee (5% by default).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('equb_groups', function (Blueprint $table) {
            if (! Schema::hasColumn('equb_groups', 'members_close_at')) {
                $table->timestamp('members_close_at')->nullable();
            }
            if (! Schema::hasColumn('equb_groups', 'company_filled_at')) {
                $table->timestamp('company_filled_at')->nullable();
            }
            if (! Schema::hasColumn('equb_groups', 'company_seats')) {
                $table->unsignedInteger('company_seats')->default(0);
            }
        });

        Schema::table('equb_memberships', function (Blueprint $table) {
            if (! Schema::hasColumn('equb_memberships', 'is_company_seat')) {
                $table->boolean('is_company_seat')->default(false)->index();
            }
        });

        if (! Schema::hasTable('equb_leave_requests')) {
            Schema::create('equb_leave_requests', function (Blueprint $table) {
                $table->id();
                $table->foreignId('equb_membership_id')->constrained('equb_memberships')->cascadeOnDelete();
                $table->unsignedBigInteger('member_id')->nullable()->index();
                $table->unsignedBigInteger('equb_group_id')->nullable()->index();
                // pending | approved | rejected | cancelled
                $table->string('status', 20)->default('pending')->index();
                $table->text('reason')->nullable();
                $table->decimal('paid_amount', 14, 2)->default(0);
                $table->decimal('fee_percent', 5, 2)->default(5);
                $table->decimal('fee_amount', 14, 2)->default(0);
                $table->decimal('refund_amount', 14, 2)->default(0);
                $table->unsignedBigInteger('reviewed_by')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->text('admin_note')->nullable();
                $table->timestamp('refunded_at')->nullable();
                $table->string('refund_reference', 120)->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('equb_leave_requests');

        Schema::table('equb_memberships', function (Blueprint $table) {
            if (Schema::hasColumn('equb_memberships', 'is_company_seat')) {
                $table->dropIndex(['is_company_seat']);
                $table->dropColumn('is_company_seat');
            }
        });

        Schema::table('equb_groups', function (Blueprint $table) {
            foreach (['company_seats', 'company_filled_at', 'members_close_at'] as $column) {
                if (Schema::hasColumn('equb_groups', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
