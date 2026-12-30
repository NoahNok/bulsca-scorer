<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Money is always whole pence
        Schema::table('entry_forms', function (Blueprint $table) {
            $table->unsignedInteger('club_price')->nullable()->after('competitor_limit');
            $table->unsignedInteger('team_price')->nullable()->after('club_price');
            $table->unsignedInteger('competitor_price')->nullable()->after('team_price');
            $table->text('how_to_pay')->nullable()->after('competitor_price');
            // how long after the competition answers are deleted
            $table->unsignedTinyInteger('keep_months')->default(6)->after('how_to_pay');
        });

        Schema::create('entry_form_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entry_form')->references('id')->on('entry_forms')->onDelete('CASCADE');
            // EntryFormQuestion::SCOPES and App\Services\OnlineEntries\Questions\QuestionType::TYPES
            $table->string('scope', 20);
            $table->string('type', 20);
            $table->string('label', 200);
            $table->text('help')->nullable();
            $table->boolean('required')->default(false);
            // [{id, label, price}], for a choice. Ids never change
            $table->longText('choices')->nullable();
            $table->unsignedInteger('unit_price')->nullable();
            $table->integer('min')->nullable();
            $table->integer('max')->nullable();
            $table->unsignedInteger('position')->default(0);
            // removed once something's been sent: no longer asked, but what was sent still makes sense
            $table->dateTime('archived_at')->nullable();
            $table->timestamps();
        });

        // Answers for the whole entry. A team's or competitor's are with it, in the contents
        Schema::table('online_entries', function (Blueprint $table) {
            $table->longText('answers')->nullable()->after('draft');
            $table->dateTime('answers_deleted_at')->nullable()->after('names_removed_at');
        });

        Schema::table('online_entry_revisions', function (Blueprint $table) {
            $table->longText('answers')->nullable()->after('content');
            // the Questions as they were asked, and what it came to at the prices then
            $table->longText('questions')->nullable()->after('answers');
            $table->longText('prices')->nullable()->after('questions');
            $table->unsignedBigInteger('total')->default(0)->after('prices');
        });
    }

    public function down(): void
    {
        Schema::table('online_entry_revisions', fn (Blueprint $table) => $table->dropColumn(['answers', 'questions', 'prices', 'total']));
        Schema::table('online_entries', fn (Blueprint $table) => $table->dropColumn(['answers', 'answers_deleted_at']));
        Schema::dropIfExists('entry_form_questions');
        Schema::table('entry_forms', fn (Blueprint $table) => $table->dropColumn(['club_price', 'team_price', 'competitor_price', 'how_to_pay', 'keep_months']));
    }
};
