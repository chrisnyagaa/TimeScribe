<?php

declare(strict_types=1);

use App\Enums\TimestampTypeEnum;
use App\Models\Project;
use App\Models\Task;
use App\Models\Timestamp;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

it('keeps intervals from the same run linked to an archived task', function (): void {
    $project = Project::create(['name' => 'Website']);
    $task = Task::factory()->for($project)->create();
    $runId = '275c45ab-3cac-49ce-8466-e1280b1a017d';
    $first = $task->timestampItems()->create([
        'type' => TimestampTypeEnum::WORK,
        'project_id' => $project->id,
        'run_id' => $runId,
        'started_at' => '2026-11-01 23:45:00',
        'ended_at' => '2026-11-01 23:59:59',
    ]);
    $second = $task->timestampItems()->create([
        'type' => TimestampTypeEnum::WORK,
        'project_id' => $project->id,
        'run_id' => $runId,
        'started_at' => '2026-11-02 00:00:00',
        'ended_at' => '2026-11-02 00:05:00',
    ]);

    $task->delete();

    $this->assertSoftDeleted($task);
    expect($project->tasks()->count())->toBe(0);
    expect($first->fresh()->task->is($task))->toBeTrue();
    expect($task->timestampItems()->where('run_id', $runId)->pluck('id')->all())->toBe([$second->id, $first->id]);
});

it('keeps a time entry under its project when the task is permanently deleted', function (): void {
    $task = Task::factory()->create();
    $entry = $task->timestampItems()->create([
        'type' => TimestampTypeEnum::WORK,
        'project_id' => $task->project_id,
        'run_id' => 'e96e178d-19ec-4663-82d9-617d08bed870',
        'started_at' => '2026-11-02 10:00:00',
        'ended_at' => '2026-11-02 11:00:00',
    ]);

    $task->forceDelete();

    $this->assertDatabaseHas(Timestamp::class, [
        'id' => $entry->id,
        'project_id' => $task->project_id,
        'task_id' => null,
        'run_id' => $entry->run_id,
    ]);
});

it('preserves existing time entries when upgrading a pre-task database', function (): void {
    $connection = 'pre_task_sqlite';
    config(["database.connections.$connection" => config('database.connections.sqlite')]);
    $database = DB::connection($connection);
    $migration = database_path('migrations/2026_12_04_100000_create_tasks_and_add_task_run_to_timestamps.php');
    $legacyMigrations = array_values(array_filter(
        glob(database_path('migrations/*.php')),
        fn (string $path): bool => basename($path) < basename($migration),
    ));

    try {
        expect(Artisan::call('migrate', [
            '--database' => $connection,
            '--path' => $legacyMigrations,
            '--realpath' => true,
        ]))->toBe(0);
        $projectId = $database->table('projects')->insertGetId(['name' => 'Existing project']);
        $database->table('timestamps')->insert([
            [
                'project_id' => $projectId,
                'type' => 'work',
                'started_at' => '2026-11-01 08:00:00',
                'ended_at' => '2026-11-01 09:00:00',
                'last_ping_at' => '2026-11-01 09:00:00',
                'description' => 'Existing work',
                'source' => 'manual',
                'paid' => true,
                'billable' => true,
                'deleted_at' => null,
            ],
            [
                'project_id' => null,
                'type' => 'break',
                'started_at' => '2026-11-01 09:00:00',
                'ended_at' => null,
                'last_ping_at' => '2026-11-01 09:05:00',
                'description' => null,
                'source' => null,
                'paid' => false,
                'billable' => false,
                'deleted_at' => '2026-11-01 09:06:00',
            ],
        ]);
        $before = $database->table('timestamps')->orderBy('id')->get()->all();

        $exitCode = Artisan::call('migrate', [
            '--database' => $connection,
            '--path' => [$migration],
            '--realpath' => true,
        ]);

        expect($exitCode)->toBe(0);
        $after = $database->table('timestamps')->orderBy('id')->get()->all();
        $expected = array_map(fn (object $row): array => [...(array) $row, 'task_id' => null, 'run_id' => null], $before);
        expect(array_map(fn (object $row): array => (array) $row, $after))->toBe($expected);
    } finally {
        DB::purge($connection);
    }
});
