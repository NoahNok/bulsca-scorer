<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Which reminder emails go out, all on unless an Organiser turns them off
        Schema::table('entry_forms', function (Blueprint $table) {
            $table->boolean('remind_unsent')->default(true)->after('code');
            $table->boolean('remind_sent_back')->default(true)->after('remind_unsent');
            $table->boolean('remind_closed')->default(true)->after('remind_sent_back');
            // the closing time Organisers were last emailed about, so they hear once for each
            $table->dateTime('closed_email_for')->nullable()->after('remind_closed');
        });

        Schema::table('online_entries', function (Blueprint $table) {
            $table->dateTime('sent_back_at')->nullable()->after('note');
            // when what's in the draft first differed from what was sent. Null when it doesn't
            $table->dateTime('unsent_since')->nullable()->after('sent_back_at');
        });

        // An Entrant can turn reminders off for one Online entry, or for all of them
        Schema::table('online_entry_accounts', fn (Blueprint $table) => $table->boolean('reminders')->default(true)->after('role'));
        Schema::table('users', fn (Blueprint $table) => $table->boolean('entry_reminders')->default(true));

        // Each reminder, recorded before it's sent so it never goes out twice
        Schema::create('online_entry_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('online_entry')->references('id')->on('online_entries')->onDelete('CASCADE');
            // App\Services\OnlineEntries\EntryReminders
            $table->string('kind', 20);
            // the time it's worked out from. Moving the closing time plans new reminders
            $table->dateTime('counts_from');
            $table->dateTime('sent_at');
            $table->unique(['online_entry', 'kind', 'counts_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('online_entry_reminders');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('entry_reminders'));
        Schema::table('online_entry_accounts', fn (Blueprint $table) => $table->dropColumn('reminders'));
        Schema::table('online_entries', fn (Blueprint $table) => $table->dropColumn(['sent_back_at', 'unsent_since']));
        Schema::table('entry_forms', fn (Blueprint $table) => $table->dropColumn(['remind_unsent', 'remind_sent_back', 'remind_closed', 'closed_email_for']));
    }
};
