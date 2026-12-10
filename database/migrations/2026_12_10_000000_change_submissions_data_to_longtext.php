<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * submissions.data must hold BOTH plain JSON (unencrypted forms)
     * and Laravel Crypt base64 payloads (encrypted forms, see
     * Submission::setDataAttribute). A `json` column makes PostgreSQL/
     * MySQL reject encrypted submissions; SQLite silently tolerates it,
     * which hid the bug. longText accepts both shapes and existing
     * rows remain readable through the existing accessor/mutator.
     */
    public function up(): void
    {
        Schema::table('submissions', function (Blueprint $table) {
            $table->longText('data')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('submissions', function (Blueprint $table) {
            $table->json('data')->nullable()->change();
        });
    }
};