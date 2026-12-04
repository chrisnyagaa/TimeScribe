<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Events\ProjectChanged;
use App\Http\Requests\StoreTaskRequest;
use App\Models\Project;
use App\Models\Task;
use App\Services\TimestampService;
use Illuminate\Http\RedirectResponse;

class TaskController extends Controller
{
    public function store(StoreTaskRequest $request, Project $project): RedirectResponse
    {
        $project->tasks()->create($request->validated());
        broadcast(new ProjectChanged);

        return to_route('project.show', $project);
    }

    public function update(StoreTaskRequest $request, Project $project, Task $task): RedirectResponse
    {
        $task->update($request->validated());
        broadcast(new ProjectChanged);

        return to_route('project.show', $project);
    }

    public function destroy(Project $project, Task $task): RedirectResponse
    {
        TimestampService::archiveTrackingTarget($task);

        return to_route('project.show', $project);
    }

    public function start(Project $project, Task $task): RedirectResponse
    {
        TimestampService::startWork($project, $task);

        return back();
    }

    public function stop(Project $project, Task $task): RedirectResponse
    {
        TimestampService::stop($project, $task);

        return back();
    }
}
