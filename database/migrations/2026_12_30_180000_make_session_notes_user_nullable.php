<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Keep session notes in the campaign when their author deletes the account.
     */
    public function up(): void
    {
        Schema::table('session_notes', function (Blueprint $table): void {
            $table->dropForeign(['user_id']);
        });

        Schema::table('session_notes', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->nullable()->change();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    /**
     * The column stays nullable: notes without an author could not be converted back.
     */
    public function down(): void
    {
        Schema::table('session_notes', function (Blueprint $table): void {
            $table->dropForeign(['user_id']);
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }
};
