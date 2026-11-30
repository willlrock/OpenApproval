<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_audit_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('actor_id');
            $table->json('previous_access')->nullable();
            $table->json('current_access');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        if (DB::table('access_audit_events')->exists()) {
            throw new RuntimeException('Preserve access audit history and use a forward migration.');
        }
        Schema::drop('access_audit_events');
    }
};
