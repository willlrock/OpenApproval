<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_publications', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('approval_request_id')->index();
            $table->unsignedInteger('revision');
            $table->string('code', 48)->unique();
            $table->json('snapshot');
            $table->string('pdf_path')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('revoked_by')->nullable();
            $table->text('revocation_reason')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('document_publications')->exists()) {
            throw new RuntimeException('Preserve issued document verification records when rolling back.');
        }
        Schema::drop('document_publications');
    }
};
