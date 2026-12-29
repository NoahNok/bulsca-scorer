<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('online_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('competition')->references('id')->on('competitions')->onUpdate('CASCADE')->onDelete('CASCADE');
            // OnlineEntry::STATUSES
            $table->string('status', 20)->default('draft');
            // what's being filled in (App\Services\OnlineEntries\EntryContent). Text, not json: MySQL reorders a
            // json column's keys, and this is compared with what was last sent
            $table->longText('draft');
            // from the Organiser, when it's sent back
            $table->text('note')->nullable();
            $table->timestamps();
        });

        // Who can see and change an Online entry. One owner each for now, but nothing assumes so
        Schema::create('online_entry_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('online_entry')->references('id')->on('online_entries')->onDelete('CASCADE');
            $table->foreignId('user')->references('id')->on('users')->onUpdate('CASCADE')->onDelete('CASCADE');
            // the entry's, so an account can only be in one per competition
            $table->foreignId('competition')->references('id')->on('competitions')->onUpdate('CASCADE')->onDelete('CASCADE');
            $table->string('role', 20)->default('owner');
            $table->timestamps();
            $table->unique(['competition', 'user']);
        });

        // A fixed copy of what was sent each time
        Schema::create('online_entry_revisions', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('online_entry')->references('id')->on('online_entries')->onDelete('CASCADE');
            $table->foreignId('user')->nullable()->references('id')->on('users')->onUpdate('CASCADE')->nullOnDelete();
            $table->longText('content');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('online_entry_revisions');
        Schema::dropIfExists('online_entry_accounts');
        Schema::dropIfExists('online_entries');
    }
};
