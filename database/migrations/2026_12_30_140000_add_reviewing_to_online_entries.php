<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('online_entries', function (Blueprint $table) {
            // the online_entry_revisions row that's in the competition. No foreign key, as the two tables would
            // then each cascade to the other
            $table->unsignedBigInteger('accepted_revision')->nullable()->after('status');
        });

        // What each club, team or competitor in an Online entry became in the competition
        Schema::create('online_entry_links', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('online_entry')->references('id')->on('online_entries')->onDelete('CASCADE');
            // the item's own id, from the entry's contents
            $table->string('item', 64);
            $table->morphs('entity');
            $table->timestamps();
            $table->unique(['online_entry', 'item']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('online_entry_links');
        Schema::table('online_entries', fn (Blueprint $table) => $table->dropColumn('accepted_revision'));
    }
};
