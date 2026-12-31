<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // an Organiser let its Entrant change or withdraw it after entries closed. Empty again once they have
        Schema::table('online_entries', fn (Blueprint $table) => $table->dateTime('changes_allowed_at')->nullable()->after('sent_back_at'));

        // whole pence, below nothing for a refund
        Schema::table('online_entry_payments', fn (Blueprint $table) => $table->integer('amount')->change());
    }

    public function down(): void
    {
        // an unsigned amount can't hold refunds
        DB::table('online_entry_payments')->where('amount', '<', 0)->delete();
        Schema::table('online_entry_payments', fn (Blueprint $table) => $table->unsignedInteger('amount')->change());
        Schema::table('online_entries', fn (Blueprint $table) => $table->dropColumn('changes_allowed_at'));
    }
};
