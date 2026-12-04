<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\TimerDisplayMode;
use App\Enums\TimestampTypeEnum;
use App\Http\Resources\ProjectResource;
use App\Http\Resources\TaskResource;
use App\Models\Project;
use App\Models\Task;
use App\Models\Timestamp;
use App\Settings\GeneralSettings;
use App\Settings\ProjectSettings;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

class TimerDisplayService
{
    public readonly ?Timestamp $active;

    public readonly ?Project $project;

    public readonly ?Task $task;

    public readonly TimerDisplayMode $mode;

    private readonly Carbon $now;

    public function __construct(GeneralSettings $generalSettings, ProjectSettings $projectSettings)
    {
        $this->now = now();
        $this->active = TimestampService::getCurrentTimestamp();
        $isWorking = $this->active?->type === TimestampTypeEnum::WORK;
        $this->project = Project::find($isWorking ? $this->active->project_id : $projectSettings->currentProject);
        $this->task = $this->project?->tasks()->find($isWorking ? $this->active->task_id : $projectSettings->currentTask);
        $this->mode = TimerDisplayMode::tryFrom($generalSettings->timer_display) ?? TimerDisplayMode::DAILY;
    }

    /** @return array{mode:string, seconds:?int, ticking:bool, sampledAt:int} */
    public function reading(): array
    {
        $isWorking = $this->active?->type === TimestampTypeEnum::WORK;
        [$seconds, $ticking] = match ($this->mode) {
            TimerDisplayMode::SESSION => [$this->sessionSeconds(), $this->active !== null],
            TimerDisplayMode::TASK => [
                $this->task ? $this->workSeconds(Timestamp::where('task_id', $this->task->id)) : null,
                $isWorking && $this->task !== null,
            ],
            TimerDisplayMode::PROJECT => [
                $this->project ? $this->workSeconds(Timestamp::where('project_id', $this->project->id)) : null,
                $isWorking && $this->project !== null,
            ],
            TimerDisplayMode::DAILY => [(int) TimestampService::getWorkTime(date: $this->now->copy()), $isWorking],
        };

        return [
            'mode' => $this->mode->value,
            'seconds' => $seconds,
            'ticking' => $ticking,
            'sampledAt' => $this->now->getTimestampMs(),
        ];
    }

    /** @return array<string, mixed> */
    public function windowProps(): array
    {
        return [
            'currentType' => $this->active?->type,
            'timer' => fn (): array => $this->reading(),
            'breakTime' => fn (): int => (int) TimestampService::getBreakTime(date: $this->now->copy()),
            'currentProject' => fn () => $this->project ? ProjectResource::make($this->project) : null,
            'currentTask' => fn () => $this->task ? TaskResource::make($this->task) : null,
        ];
    }

    private function sessionSeconds(): int
    {
        if (! $this->active) {
            return 0;
        }

        $start = $this->active->started_at;
        if ($this->active->run_id !== null) {
            $start = Timestamp::where('run_id', $this->active->run_id)->oldest('started_at')->value('started_at') ?? $start;
        }

        return max(0, (int) $start->diffInSeconds($this->now));
    }

    /** @param Builder<Timestamp> $work */
    private function workSeconds(Builder $work): int
    {
        return (int) $work->where('type', TimestampTypeEnum::WORK)
            ->select(['id', 'started_at', 'ended_at', 'last_ping_at'])->cursor()
            ->sum(function (Timestamp $timestamp): int {
                $end = $timestamp->ended_at ?? ($timestamp->id === $this->active?->id ? $this->now : $timestamp->last_ping_at);

                return $end ? $timestamp->secondsUntil($end) : 0;
            });
    }
}
