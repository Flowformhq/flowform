<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Provider OAuth tokens were stored in plain text but never used; sign-in doesn't need them.
    public function up(): void
    {
        DB::table('social_accounts')->update([
            'token' => null,
            'refresh_token' => null,
            'token_expires_at' => null,
        ]);
    }

    public function down(): void
    {
        //
    }
};
