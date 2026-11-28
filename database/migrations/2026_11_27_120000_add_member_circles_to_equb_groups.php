<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Member groups inside a platform Equb ("Raha Daily 1", "Raha Daily 2"…).
 *
 * Set from "Members manage" on the View Equb Group page:
 *
 *   on the Equb      circle_size           members per group
 *                    circle_close_rule     full | months | first_draw
 *                    circle_close_months   for the months rule
 *
 *   on each group    is_circle             a group the system made inside an Equb
 *                    circle_number         1, 2, 3… within that Equb
 *                    close_on_first_draw   closes (and the company fills its empty
 *                                          seats) when the Equb's first draw runs
 *
 * A group reuses max_members (its size), members_close_at (its closing time)
 * and the company-seat columns that Group Equbs already have.
 *
 * Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('equb_groups', function (Blueprint $table) {
            if (! Schema::hasColumn('equb_groups', 'circle_size')) {
                $table->unsignedInteger('circle_size')->nullable();
            }
            if (! Schema::hasColumn('equb_groups', 'circle_close_rule')) {
                $table->string('circle_close_rule', 20)->nullable();
            }
            if (! Schema::hasColumn('equb_groups', 'circle_close_months')) {
                $table->unsignedTinyInteger('circle_close_months')->nullable();
            }
            if (! Schema::hasColumn('equb_groups', 'is_circle')) {
                $table->boolean('is_circle')->default(false)->index();
            }
            if (! Schema::hasColumn('equb_groups', 'circle_number')) {
                $table->unsignedInteger('circle_number')->nullable();
            }
            if (! Schema::hasColumn('equb_groups', 'close_on_first_draw')) {
                $table->boolean('close_on_first_draw')->default(false);
            }
        });
    }

    public function down(): void
    {
        Schema::table('equb_groups', function (Blueprint $table) {
            if (Schema::hasColumn('equb_groups', 'is_circle')) {
                $table->dropIndex(['is_circle']);
            }
            foreach (['circle_size', 'circle_close_rule', 'circle_close_months', 'is_circle', 'circle_number', 'close_on_first_draw'] as $column) {
                if (Schema::hasColumn('equb_groups', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
