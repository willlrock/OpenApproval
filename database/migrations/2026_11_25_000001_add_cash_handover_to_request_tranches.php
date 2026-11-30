<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('request_tranches', function (Blueprint $table) {
            $table->json('cash_handover')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('request_tranches', function (Blueprint $table) {
            $table->dropColumn('cash_handover');
        });
    }
};
