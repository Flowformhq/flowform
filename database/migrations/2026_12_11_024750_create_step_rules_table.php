<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('step_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('step_id')->constrained()->cascadeOnDelete();
            $table->foreignId('depends_on_field_id')->constrained('fields')->cascadeOnDelete();
            $table->string('operator');
            $table->string('value')->nullable();
            $table->string('action');
            $table->foreignId('target_step_id')->nullable()->constrained('steps')->cascadeOnDelete();
            $table->unsignedInteger('order')->default(0);
            $table->timestamps();

            $table->index(['step_id', 'order', 'id']);
            $table->index('target_step_id');
            $table->index('depends_on_field_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('step_rules');
    }
};
