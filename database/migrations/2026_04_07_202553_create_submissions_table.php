<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('form_id')->constrained()->cascadeOnDelete();
            $table->uuid('uuid')->unique();
            $table->string('status')->default('draft');
            $table->unsignedInteger('current_step')->default(1);
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index('status');
        });

        Schema::table('entity_records', function (Blueprint $table) {
            $table->foreign('submission_id')->references('id')->on('submissions')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('entity_records', function (Blueprint $table) {
            $table->dropForeign(['submission_id']);
        });

        Schema::dropIfExists('submissions');
    }
};
