<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Optional one-sided deck filters: goals[], height_min, height_max, interests[],
            // active_recently, has_bio, min_photos. See User::DEFAULT_DISCOVERY_FILTERS.
            $table->json('discovery_filters')->nullable();

            // hide_distance, hide_age, hide_activity, read_receipts. See User::DEFAULT_PRIVACY_PREFS.
            $table->json('privacy_prefs')->nullable();

            // Incognito: only shown to people this user has already liked. A real column because
            // the discovery query filters on it.
            $table->boolean('incognito')->default(false);

            $table->timestamp('password_changed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['discovery_filters', 'privacy_prefs', 'incognito', 'password_changed_at']);
        });
    }
};
