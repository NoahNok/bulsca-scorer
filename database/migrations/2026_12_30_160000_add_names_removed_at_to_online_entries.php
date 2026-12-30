<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('online_entries', function (Blueprint $table) {
            // when its Entrant took the competitors' names out. It can't be changed or reviewed after that
            $table->dateTime('names_removed_at')->nullable()->after('unsent_since');
        });
    }

    public function down(): void
    {
        Schema::table('online_entries', fn (Blueprint $table) => $table->dropColumn('names_removed_at'));
    }
};
