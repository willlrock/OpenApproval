<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('request_drafts', fn (Blueprint $table) => $table->timestamp('expiration_warned_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('request_drafts', fn (Blueprint $table) => $table->dropColumn('expiration_warned_at'));
    }
};
