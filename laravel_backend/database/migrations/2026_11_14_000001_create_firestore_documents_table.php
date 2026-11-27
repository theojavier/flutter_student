<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('firestore_documents', function (Blueprint $table): void {
            $table->id();
            $table->string('path', 512)->unique();
            $table->string('parent_path', 512)->default('');
            $table->string('collection_name', 255);
            $table->string('document_id', 255);
            $table->json('data');
            $table->timestamps();

            $table->index(['parent_path', 'collection_name']);
        });

        Schema::create('firebase_accounts', function (Blueprint $table): void {
            $table->string('uid', 128)->primary();
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role', 32);
            $table->string('student_id')->nullable()->index();
            $table->string('external_id')->nullable()->index();
            $table->string('name')->nullable();
            $table->json('profile')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();
        });

        Schema::create('api_tokens', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('uid', 128)->index();
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_tokens');
        Schema::dropIfExists('firebase_accounts');
        Schema::dropIfExists('firestore_documents');
    }
};
