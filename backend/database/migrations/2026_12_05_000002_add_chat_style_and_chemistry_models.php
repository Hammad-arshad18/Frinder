<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_signals', function (Blueprint $table) {
            // How this person chats (pace, length, who writes first…), from match_outcomes.
            // Written only by `php artisan frinder:chemistry`.
            $table->json('style')->nullable();
            $table->dateTime('style_computed_at')->nullable();
        });

        // One row per nightly training run. At most one is active; the rest are history.
        Schema::create('chemistry_models', function (Blueprint $table) {
            $table->id();
            $table->json('params');
            $table->json('metrics')->nullable();
            $table->boolean('active')->default(false)->index();
            $table->dateTime('trained_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chemistry_models');
        Schema::table('user_signals', fn (Blueprint $table) => $table->dropColumn(['style', 'style_computed_at']));
    }
};
