<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_settings', function (Blueprint $table) {
            $table->timestamp('ai_paused_at')->nullable();
            $table->boolean('clippy_enabled')->default(true);
        });
        Schema::table('job_assessments', function (Blueprint $table) {
            // The model a Claude Code run was asked for, so a run stopped by a pause starts again with the same one.
            $table->string('run_model')->nullable();
        });
        Schema::create('clippy_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role');
            $table->string('status');
            $table->text('text')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clippy_messages');
        Schema::table('job_assessments', function (Blueprint $table) {
            $table->dropColumn('run_model');
        });
        Schema::table('app_settings', function (Blueprint $table) {
            $table->dropColumn(['ai_paused_at', 'clippy_enabled']);
        });
    }
};
