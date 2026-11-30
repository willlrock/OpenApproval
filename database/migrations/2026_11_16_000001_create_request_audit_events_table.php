<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('request_audit_events', function (Blueprint $table) {
            $table->id();
            // Identifiers remain available when an actor or entity is archived.
            $table->unsignedBigInteger('approval_request_id')->index();
            $table->unsignedInteger('revision');
            $table->unsignedBigInteger('actor_id');
            $table->unsignedBigInteger('tranche_id')->nullable();
            $table->string('event', 32);
            $table->json('details');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        if (DB::table('request_audit_events')->exists()) {
            throw new RuntimeException('Preserve request audit history and use a forward migration.');
        }
        Schema::drop('request_audit_events');
    }
};
