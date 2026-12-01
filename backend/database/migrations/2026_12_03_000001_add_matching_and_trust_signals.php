<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // 0-100 from TrustService. 50+ hides the profile from strangers, 80+ shadowbans pending review.
            $table->unsignedTinyInteger('risk_score')->default(0)->index();
            $table->json('risk_reasons')->nullable();
            $table->timestamp('risk_checked_at')->nullable();
        });

        // What each person's own swipes and chats say about them. Derived data: safe to rebuild
        // at any time with `php artisan frinder:refresh-signals`.
        Schema::create('user_signals', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->json('taste')->nullable();
            $table->unsignedInteger('swipes_count')->default(0);
            $table->float('like_rate')->default(0.4);
            $table->float('reply_rate')->nullable();
            $table->unsignedInteger('reply_minutes')->nullable(); // median time to answer a first message
            $table->timestamp('computed_at')->nullable();
        });

        Schema::table('photos', function (Blueprint $table) {
            // 64-bit difference hash: the same picture re-uploaded by another account has the same hash.
            $table->char('dhash', 16)->nullable()->index();
        });

        Schema::table('messages', function (Blueprint $table) {
            // Categories from ContentFilter (link, phone, money, off_platform…) for the recipient's safety notice.
            $table->json('safety_flags')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('messages', fn (Blueprint $table) => $table->dropColumn('safety_flags'));
        Schema::table('photos', function (Blueprint $table) {
            $table->dropIndex(['dhash']);
            $table->dropColumn('dhash');
        });
        Schema::dropIfExists('user_signals');
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['risk_score']);
            $table->dropColumn(['risk_score', 'risk_reasons', 'risk_checked_at']);
        });
    }
};
