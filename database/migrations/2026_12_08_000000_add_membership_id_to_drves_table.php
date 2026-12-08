<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keep the Membership ID a delegate types on the DRF form. Until now it was
 * only used to find the member account, so an ID that matched no account was lost.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('drves', 'membership_id')) {
            Schema::table('drves', function (Blueprint $table) {
                $table->string('membership_id', 50)->nullable()->after('member');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('drves', 'membership_id')) {
            Schema::table('drves', function (Blueprint $table) {
                $table->dropColumn('membership_id');
            });
        }
    }
};
