<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An organisation's Entry forms to start others from. Copied in, so nothing points back here
        Schema::create('entry_form_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation')->references('id')->on('organisations')->onUpdate('CASCADE')->onDelete('CASCADE');
            $table->string('name', 100);
            // EntryFormTemplate::SETTINGS
            $table->longText('settings');
            $table->longText('questions');
            $table->timestamps();
            $table->unique(['organisation', 'name']);
        });

        // The same in every form a Question is copied to, so its answers can be copied between them
        Schema::table('entry_form_questions', fn (Blueprint $table) => $table->uuid('template_key')->nullable()->after('position'));
    }

    public function down(): void
    {
        Schema::table('entry_form_questions', fn (Blueprint $table) => $table->dropColumn('template_key'));
        Schema::dropIfExists('entry_form_templates');
    }
};
