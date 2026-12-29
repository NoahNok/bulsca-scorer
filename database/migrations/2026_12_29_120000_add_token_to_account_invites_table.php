<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('account_invites', function (Blueprint $table) {
            // sha256 of the secret in the emailed link. Null for invites sent before links had one
            $table->string('token', 64)->nullable()->after('email');
        });
    }

    public function down(): void
    {
        Schema::table('account_invites', function (Blueprint $table) {
            $table->dropColumn('token');
        });
    }
};
