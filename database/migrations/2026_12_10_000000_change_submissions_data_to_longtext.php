<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // `json` can't hold Crypt base64 payloads (encrypted forms) on Postgres/MySQL.
    public function up(): void
    {
        Schema::table('submissions', function (Blueprint $table) {
            $table->longText('data')->nullable()->change();
        });
    }

    // Not safely reversible once encrypted rows exist: ciphertext isn't valid JSON.
    public function down(): void
    {
        Schema::table('submissions', function (Blueprint $table) {
            $table->json('data')->nullable()->change();
        });
    }
};