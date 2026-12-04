<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            Schema::create('tasks', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('project_id')->constrained()->cascadeOnDelete();
                $table->string('name');
                $table->text('description')->nullable();
                $table->timestamps();
                $table->softDeletes();
                $table->index('project_id');
            });

            // SQLite can add the nullable foreign key inline without rebuilding the history table.
            DB::statement('ALTER TABLE "timestamps" ADD COLUMN "task_id" INTEGER REFERENCES "tasks" ("id") ON DELETE SET NULL');

            Schema::table('timestamps', function (Blueprint $table): void {
                $table->uuid('run_id')->nullable();
                $table->index('task_id');
                $table->index('run_id');
            });
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            Schema::table('timestamps', function (Blueprint $table): void {
                $table->dropIndex(['task_id']);
                $table->dropIndex(['run_id']);
                $table->dropColumn(['task_id', 'run_id']);
            });

            Schema::dropIfExists('tasks');
        });
    }
};
