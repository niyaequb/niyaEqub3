<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ref No and Reason on a contribution, and who recorded it.
 *
 * Asked for with the new Create Equb Payment page: an operator recording a
 * manual top-up (money a member handed over or transferred outside the app)
 * has to say what the money is (Ref No: the bank slip, receipt or transfer
 * number) and why it is being entered by hand (Reason). recorded_by is the
 * admin user who entered it, so the Activity log and the payment itself both
 * answer "who approved this money".
 *
 * Additive only: every existing row keeps working with the new columns null.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('equb_payments', function (Blueprint $table) {
            if (! Schema::hasColumn('equb_payments', 'ref_no')) {
                $table->string('ref_no', 100)->nullable()->after('reference')->index();
            }
            if (! Schema::hasColumn('equb_payments', 'reason')) {
                $table->text('reason')->nullable()->after('ref_no');
            }
            if (! Schema::hasColumn('equb_payments', 'recorded_by')) {
                $table->foreignId('recorded_by')->nullable()->after('reason')
                    ->constrained('users')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('equb_payments', function (Blueprint $table) {
            if (Schema::hasColumn('equb_payments', 'recorded_by')) {
                $table->dropConstrainedForeignId('recorded_by');
            }
            foreach (['reason', 'ref_no'] as $column) {
                if (Schema::hasColumn('equb_payments', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
