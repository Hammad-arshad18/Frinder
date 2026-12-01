<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Phase 1 — accounts
            $table->string('email_verification_code')->nullable()->after('email_verified_at');
            $table->timestamp('email_verification_expires_at')->nullable()->after('email_verification_code');
            $table->timestamp('last_login_at')->nullable();
            $table->string('locale', 8)->default('en');
            $table->string('timezone', 64)->nullable();
            $table->softDeletes();

            // Phase 3 — discovery (coordinates are stored rounded to 3 decimals ≈ 100 m)
            $table->decimal('latitude', 8, 3)->nullable();
            $table->decimal('longitude', 8, 3)->nullable();
            $table->timestamp('location_updated_at')->nullable();
            $table->unsignedSmallInteger('max_distance_km')->default(80);
            $table->unsignedTinyInteger('age_min')->default(18);
            $table->unsignedTinyInteger('age_max')->default(60);

            // Phase 7 — richer profiles
            $table->json('interests')->nullable();
            $table->json('prompts')->nullable();
            $table->string('job_title', 80)->nullable();

            // Phase 5 — moderation
            $table->boolean('is_admin')->default(false);
            $table->string('account_status', 16)->default('active'); // active | suspended | banned | shadowbanned
            $table->string('status_reason')->nullable();

            // Phase 6 — notifications
            $table->json('notification_prefs')->nullable();

            $table->index('last_active_at');
            $table->index(['latitude', 'longitude']);
            $table->index('account_status');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['last_active_at']);
            $table->dropIndex(['latitude', 'longitude']);
            $table->dropIndex(['account_status']);
            $table->dropSoftDeletes();
            $table->dropColumn([
                'email_verification_code', 'email_verification_expires_at', 'last_login_at', 'locale',
                'timezone', 'latitude', 'longitude', 'location_updated_at', 'max_distance_km', 'age_min',
                'age_max', 'interests', 'prompts', 'job_title', 'is_admin', 'account_status',
                'status_reason', 'notification_prefs',
            ]);
        });
    }
};
