<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // People asked to help with an Online entry who haven't answered. Once they accept they're in
        // online_entry_accounts, as a helper
        Schema::create('online_entry_invites', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('online_entry')->references('id')->on('online_entries')->onDelete('CASCADE');
            $table->string('email');
            // a hash of the emailed link's secret
            $table->string('token', 64);
            $table->foreignId('invited_by')->nullable()->references('id')->on('users')->onUpdate('CASCADE')->nullOnDelete();
            $table->timestamps();
            $table->unique(['online_entry', 'email']);
        });

        // which open page last saved the draft, so another one can't save over it without seeing it
        Schema::table('online_entries', fn (Blueprint $table) => $table->string('draft_editor', 32)->nullable()->after('draft'));

        // an Enter button on the competition's public pages while entries are open
        Schema::table('entry_forms', fn (Blueprint $table) => $table->boolean('show_enter')->default(true)->after('enabled'));
    }

    public function down(): void
    {
        Schema::table('entry_forms', fn (Blueprint $table) => $table->dropColumn('show_enter'));
        Schema::table('online_entries', fn (Blueprint $table) => $table->dropColumn('draft_editor'));
        Schema::dropIfExists('online_entry_invites');
    }
};
