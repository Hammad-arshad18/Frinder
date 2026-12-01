<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // long_term | long_term_open | short_term_open | short_term | friends | figuring_out
            $table->string('relationship_goal', 32)->nullable();
            $table->unsignedSmallInteger('height_cm')->nullable();

            // Set while the profile is paused: hidden from other people's decks and likes lists.
            $table->timestamp('paused_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['paused_at']);
            $table->dropColumn(['relationship_goal', 'height_cm', 'paused_at']);
        });
    }
};
