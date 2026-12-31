<?php

use App\Models\OnlineEntry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // what a bank transfer for it is marked with. Unique everywhere, as competitions can share a bank account
        Schema::table('online_entries', fn (Blueprint $table) => $table->string('reference', 10)->nullable()->unique()->after('competition'));

        foreach (DB::table('online_entries')->pluck('id') as $id) {
            DB::table('online_entries')->where('id', $id)->update(['reference' => OnlineEntry::newReference()]);
        }
    }

    public function down(): void
    {
        Schema::table('online_entries', fn (Blueprint $table) => $table->dropColumn('reference'));
    }
};
