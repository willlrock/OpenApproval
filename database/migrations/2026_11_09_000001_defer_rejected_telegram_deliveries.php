<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('request_effects', function (Blueprint $table) {
            $table->json('telegram_deferrals')->nullable();
            $table->timestamp('retry_after_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('request_effects', fn (Blueprint $table) => $table->dropColumn(['telegram_deferrals', 'retry_after_at']));
    }
};
