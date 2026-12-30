<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What an Organiser says they've received. Never edited or deleted, only reversed
        Schema::create('online_entry_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('online_entry')->references('id')->on('online_entries')->onDelete('CASCADE');
            // whole pence
            $table->unsignedInteger('amount');
            $table->date('paid_on');
            $table->string('note', 200)->nullable();
            $table->foreignId('recorded_by')->nullable()->references('id')->on('users')->onUpdate('CASCADE')->nullOnDelete();
            $table->dateTime('reversed_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->references('id')->on('users')->onUpdate('CASCADE')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('entry_forms', function (Blueprint $table) {
            // a UK day. Without one there are no automatic payment reminders
            $table->date('pay_by')->nullable()->after('how_to_pay');
            $table->boolean('remind_payment')->default(true)->after('remind_closed');
        });
    }

    public function down(): void
    {
        Schema::table('entry_forms', fn (Blueprint $table) => $table->dropColumn(['pay_by', 'remind_payment']));
        Schema::dropIfExists('online_entry_payments');
    }
};
