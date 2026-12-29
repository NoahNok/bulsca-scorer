<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('entry_forms', function (Blueprint $table) {
            $table->id();
            // one Entry form per competition
            $table->foreignId('competition')->unique()->references('id')->on('competitions')->onUpdate('CASCADE')->onDelete('CASCADE');

            $table->boolean('enabled')->default(false);
            // both UTC. No opening time means it's open as soon as it's turned on
            $table->dateTime('opens_at')->nullable();
            $table->dateTime('closes_at')->nullable();

            // club, team or individual (EntryForm::ENTERS)
            $table->string('enters', 20)->default('club');
            $table->boolean('ask_competitors')->default(true);
            $table->boolean('ask_leagues')->default(true);
            $table->boolean('ask_seeds')->default(true);

            $table->text('intro')->nullable();

            // only ever warn the Organiser
            $table->unsignedInteger('club_limit')->nullable();
            $table->unsignedInteger('team_limit')->nullable();
            $table->unsignedInteger('competitor_limit')->nullable();

            // the Entry code, in capitals. Readable, as Organisers give it out. Null when none is needed
            $table->string('code', 20)->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('entry_forms');
    }
};
