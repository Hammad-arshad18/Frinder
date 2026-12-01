<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // How each match's conversation went, in numbers only (never message text). Unlike the
        // conversation itself, a row outlives an unmatch or block, so the chemistry model can
        // learn from chats that went nowhere as well as the ones that worked.
        Schema::create('match_outcomes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('match_id')->index(); // not a foreign key: the match may be gone
            $table->foreignId('user_one_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('user_two_id')->constrained('users')->cascadeOnDelete();
            $table->dateTime('matched_at');
            $table->unsignedBigInteger('first_sender_id')->nullable();
            $table->dateTime('first_message_at')->nullable();
            $table->dateTime('last_message_at')->nullable();
            // When the chat first counted as a real conversation (see ConversationOutcomes).
            $table->dateTime('resonant_at')->nullable();
            $table->json('side_one')->nullable();
            $table->json('side_two')->nullable();
            $table->unsignedInteger('turns')->default(0); // changes of speaker
            $table->boolean('contact_exchanged')->default(false);
            $table->dateTime('ended_at')->nullable();
            $table->unsignedBigInteger('ended_by')->nullable();
            $table->string('ended_reason', 24)->nullable(); // unmatch | block | report | account_deleted | unknown
            // False for matches older than this table: their failed neighbours were already
            // deleted, so they would teach the model that every chat works.
            $table->boolean('complete')->default(true);
            $table->dateTime('computed_at')->nullable();
            $table->timestamps();

            $table->unique(['user_one_id', 'user_two_id', 'matched_at']);
            $table->index('user_two_id');
            $table->index('ended_at');
        });

        $now = now();
        DB::table('matches')->orderBy('id')->chunk(500, function ($matches) use ($now) {
            DB::table('match_outcomes')->insert($matches->map(fn ($match) => [
                'match_id' => $match->id,
                'user_one_id' => $match->user_one_id,
                'user_two_id' => $match->user_two_id,
                'matched_at' => $match->created_at ?? $now,
                'complete' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all());
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('match_outcomes');
    }
};
