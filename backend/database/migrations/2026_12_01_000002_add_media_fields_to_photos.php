<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('photos', function (Blueprint $table) {
            // Legacy URL photos keep `url`; uploaded photos use disk + paths.
            $table->string('url')->nullable()->change();
            $table->string('disk', 32)->nullable()->after('url');
            $table->string('path')->nullable()->after('disk');
            $table->string('medium_path')->nullable()->after('path');
            $table->string('thumb_path')->nullable()->after('medium_path');
            $table->unsignedSmallInteger('width')->nullable();
            $table->unsignedSmallInteger('height')->nullable();
            $table->string('placeholder_color', 7)->nullable();
            // pending | approved | rejected — pending photos are visible to their owner only.
            $table->string('status', 16)->default('approved');
            $table->string('rejection_reason')->nullable();

            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('photos', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'status']);
            $table->dropColumn([
                'disk', 'path', 'medium_path', 'thumb_path', 'width', 'height',
                'placeholder_color', 'status', 'rejection_reason',
            ]);
        });
    }
};
