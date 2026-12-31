<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entry_forms', function (Blueprint $table) {
            // who Entrants ask. Shown to anyone with the link
            $table->string('contact_email')->nullable()->after('intro');
            $table->boolean('remind_waiting')->default(true)->after('remind_sent_back');
            // when Organisers were last emailed about what's waiting for review, so it's once a day at most
            $table->dateTime('waiting_email_at')->nullable()->after('closed_email_for');
        });

        // when it was last sent, or withdrawn, for an Organiser to look at
        Schema::table('online_entries', fn (Blueprint $table) => $table->dateTime('waiting_since')->nullable()->after('unsent_since'));
    }

    public function down(): void
    {
        Schema::table('online_entries', fn (Blueprint $table) => $table->dropColumn('waiting_since'));
        Schema::table('entry_forms', fn (Blueprint $table) => $table->dropColumn(['contact_email', 'remind_waiting', 'waiting_email_at']));
    }
};
