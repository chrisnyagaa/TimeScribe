<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\TimestampTypeEnum;
use App\Events\ProjectChanged;
use App\Events\TimerStarted;
use App\Events\TimerStopped;
use App\Jobs\CalculateWeekBalance;
use App\Models\Absence;
use App\Models\Project;
use App\Models\Task;
use App\Models\Timestamp;
use App\Models\WeekBalance;
use App\Models\WorkSchedule;
use App\Settings\GeneralSettings;
use App\Settings\ProjectSettings;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TimestampService
{
    private static function start(TimestampTypeEnum $type, Carbon $now, ?int $projectId = null, ?int $taskId = null): void
    {
        Timestamp::create([
            'type' => $type,
            'project_id' => $projectId,
            'task_id' => $taskId,
            'run_id' => (string) Str::uuid(),
            'started_at' => $now,
            'last_ping_at' => $now,
        ]);
    }

    private static function changeTimer(Closure $change): mixed
    {
        return Cache::store('file')->lock('timestamp-timer', 30)->block(5, fn () => DB::transaction($change));
    }

    public static function startWork(?Project $project = null, ?Task $task = null): void
    {
        $started = self::changeTimer(function () use ($project, $task): bool {
            $settings = resolve(ProjectSettings::class)->refresh();
            $targetProject = $project ? Project::findOrFail($project->id) : Project::find($settings->currentProject);
            $targetTask = $project && $task
                ? $targetProject->tasks()->findOrFail($task->id)
                : ($project ? null : $targetProject?->tasks()->find($settings->currentTask));

            $now = now();
            self::refreshOpenIntervals($now);
            $active = self::getCurrentTimestamp();
            if ($active?->type === TimestampTypeEnum::WORK && $active->project_id === $targetProject?->id && $active->task_id === $targetTask?->id) {
                return false;
            }

            Timestamp::whereNull('ended_at')->update(['ended_at' => $now]);
            self::start(TimestampTypeEnum::WORK, $now, $targetProject?->id, $targetTask?->id);
            self::saveTrackingTarget($settings, $targetProject?->id, $targetTask?->id);

            return true;
        });

        if ($started) {
            broadcast(new TimerStarted);
        }
    }

    public static function startBreak(): void
    {
        $started = self::changeTimer(function (): bool {
            $now = now();
            self::refreshOpenIntervals($now);
            if (self::getCurrentType() === TimestampTypeEnum::BREAK) {
                return false;
            }

            Timestamp::whereNull('ended_at')->update(['ended_at' => $now]);
            self::start(TimestampTypeEnum::BREAK, $now);

            return true;
        });

        if ($started) {
            broadcast(new TimerStopped);
        }
    }

    public static function stop(?Project $project = null, ?Task $task = null): void
    {
        $stopped = self::changeTimer(function () use ($project, $task): bool {
            $active = self::getCurrentTimestamp();
            if ($project && ($active?->type !== TimestampTypeEnum::WORK || $active->project_id !== $project->id || $active->task_id !== $task?->id)) {
                return false;
            }

            self::closeTimer(now());

            return true;
        });

        if ($stopped) {
            broadcast(new TimerStopped);
        }
    }

    public static function clearTrackingTarget(): void
    {
        $restarted = self::changeTimer(function (): bool {
            self::saveTrackingTarget(resolve(ProjectSettings::class)->refresh(), null, null);
            if (self::getCurrentType() !== TimestampTypeEnum::WORK) {
                return false;
            }

            $now = now();
            self::closeTimer($now);
            self::start(TimestampTypeEnum::WORK, $now);

            return true;
        });

        broadcast($restarted ? new TimerStarted : new ProjectChanged);
    }

    public static function archiveTrackingTarget(Project|Task $target): void
    {
        $stopped = self::changeTimer(function () use ($target): bool {
            $settings = resolve(ProjectSettings::class)->refresh();
            $active = self::getCurrentTimestamp();
            $matches = $target instanceof Project
                ? $active?->project_id === $target->id
                : $active?->task_id === $target->id;

            if ($matches) {
                self::closeTimer(now());
            }

            if ($target instanceof Project && $settings->currentProject === $target->id) {
                self::saveTrackingTarget($settings, null, null);
            } elseif ($target instanceof Task && $settings->currentTask === $target->id) {
                self::saveTrackingTarget($settings, $settings->currentProject, null);
            }

            $target->delete();

            return $matches;
        });

        broadcast($stopped ? new TimerStopped : new ProjectChanged);
    }

    private static function saveTrackingTarget(ProjectSettings $settings, ?int $projectId, ?int $taskId): void
    {
        if ($settings->currentProject !== $projectId || $settings->currentTask !== $taskId) {
            $settings->currentProject = $projectId;
            $settings->currentTask = $taskId;
            $settings->save();
        }
    }

    private static function closeTimer(Carbon $now): void
    {
        self::refreshOpenIntervals($now);
        Timestamp::whereNull('ended_at')->update(['ended_at' => $now]);
    }

    public static function ping(): void
    {
        self::reconcileTimer(updateHeartbeat: true);
    }

    public static function checkStopTimeReset(): void
    {
        self::reconcileTimer(updateHeartbeat: false);
    }

    private static function reconcileTimer(bool $updateHeartbeat): void
    {
        $stopped = self::changeTimer(fn (): bool => self::refreshOpenIntervals(now(), $updateHeartbeat) && ! self::getCurrentTimestamp());
        if ($stopped) {
            broadcast(new TimerStopped);
        }
    }

    public static function syncActiveTrackingTarget(Timestamp $timestamp): void
    {
        self::changeTimer(function () use ($timestamp): void {
            $active = self::getCurrentTimestamp();
            if ($active?->id === $timestamp->id && $active->type === TimestampTypeEnum::WORK) {
                self::saveTrackingTarget(resolve(ProjectSettings::class)->refresh(), $active->project_id, $active->task_id);
            }
        });
    }

    private static function refreshOpenIntervals(Carbon $now, bool $updateHeartbeat = true): bool
    {
        $settings = resolve(GeneralSettings::class);
        $stopped = false;

        foreach (Timestamp::whereNull('ended_at')->get() as $timestamp) {
            $heartbeat = $timestamp->last_ping_at ?? $timestamp->started_at;
            $reset = match ($timestamp->type) {
                TimestampTypeEnum::WORK => $settings->stopWorkTimeReset,
                TimestampTypeEnum::BREAK => $settings->stopBreakTimeReset,
                default => null,
            };
            if ($heartbeat->diffInMinutes($now) >= ($reset > 0 ? $reset : 8 * 60)) {
                $timestamp->update(['ended_at' => $heartbeat->max($timestamp->started_at)]);
                $stopped = true;

                continue;
            }

            if ($updateHeartbeat) {
                $current = self::rollOver($timestamp, $now);
                if ($current->id !== $timestamp->id) {
                    dispatch((new CalculateWeekBalance)->afterCommit());
                }
                $current->update(['last_ping_at' => $now]);
            }
        }

        return $stopped;
    }

    private static function rollOver(Timestamp $timestamp, Carbon $now): Timestamp
    {
        while ($timestamp->started_at->lt($now->copy()->startOfDay())) {
            $midnight = $timestamp->started_at->copy()->addDay()->startOfDay();
            $timestamp->update([
                'run_id' => $timestamp->run_id ?? (string) Str::uuid(),
                'ended_at' => $midnight,
                'last_ping_at' => $midnight,
            ]);
            $timestamp = Timestamp::create([
                ...$timestamp->only(['type', 'project_id', 'task_id', 'run_id', 'description', 'source', 'billable', 'paid']),
                'started_at' => $midnight,
                'last_ping_at' => $now,
            ]);
        }

        return $timestamp;
    }

    /**
     * Calculates the total time for a given type of timestamp between two dates.
     *
     * This method retrieves timestamp records based on the provided type, start date,
     * and end date. It also considers holidays and absences, adjusting the calculated
     * time accordingly. If no end date is provided, it defaults to the start date.
     * Additionally, the method includes an option to use the current time as a fallback
     * for ongoing timestamps.
     *
     * @param  TimestampTypeEnum  $type  The type of timestamp to calculate.
     * @param  Carbon|null  $date  The start date for the calculation. Defaults to the current date if null.
     * @param  Carbon|null  $endDate  The end date for the calculation. Defaults to the start date if null.
     * @param  bool|null  $fallbackNow  Whether to use the current time as a fallback for ongoing timestamps. Defaults to true.
     * @return array The total calculated time in seconds with project durations.
     */
    private static function getTime(TimestampTypeEnum $type, ?Carbon $date, ?Carbon $endDate = null, ?bool $fallbackNow = true, ?Project $project = null): array
    {
        if (! $date instanceof Carbon) {
            $date = Date::now();
        }
        if (! $endDate instanceof Carbon) {
            $endDate = $date->copy();
        }

        $timestamps = Timestamp::with('project')->whereDate('started_at', '>=', $date->startOfDay())
            ->whereDate('started_at', '<=', $endDate->endOfDay())
            ->when($project, fn ($query) => $query->where('project_id', $project->id))
            ->where('type', $type)
            ->get();

        $absenceTime = 0;

        if (! $project instanceof Project) {

            $holiday = HolidayService::getHoliday([$date->year, $endDate->year]);
            $absence = self::getAbsence($date, $endDate);

            $periode = CarbonPeriod::create($date, $endDate);

            if ($type === TimestampTypeEnum::WORK) {
                foreach ($periode as $rangeDate) {
                    if (
                        $holiday->filter(fn (Carbon $holiday) => $holiday->isSameDay($rangeDate))->isNotEmpty() ||
                        $absence->filter(fn (Absence $absence) => $absence->date->isSameDay($rangeDate))->isNotEmpty()
                    ) {
                        $absenceTime += (self::getPlan($rangeDate)) * 60 * 60;
                    }
                }
            }
        }

        return self::summarizeTimeResult($timestamps, $date, $endDate, $absenceTime, $fallbackNow, $project);
    }

    /**
     * @return array{sum:int|float,projects:array<int|string, array{sum:int|float,name:mixed,color:mixed,icon:mixed}>}
     */
    private static function summarizeTimeResult(
        Collection $timestamps,
        Carbon $date,
        Carbon $endDate,
        int|float $absenceTime = 0,
        ?bool $fallbackNow = true,
        ?Project $project = null
    ): array {
        $return = [
            'sum' => $absenceTime,
            'projects' => [],
        ];

        foreach ($timestamps as $timestamp) {
            $fallbackTime = ($date->isToday() || $project instanceof Project && $endDate->isToday()) && $fallbackNow ? now() : $timestamp->last_ping_at;
            $diffTime = $timestamp->ended_at ?? $fallbackTime ?? $timestamp->started_at;
            $duration = max(0.0, floor($timestamp->started_at->diffInSeconds($diffTime)));

            if ($timestamp->project_id) {
                $return['projects'][$timestamp->project_id] ??= [
                    'sum' => 0,
                    'name' => $timestamp->project->name,
                    'color' => $timestamp->project->color,
                    'icon' => $timestamp->project->icon,
                ];

                $return['projects'][$timestamp->project_id]['sum'] += $duration;
            }

            $return['sum'] += $duration;
        }

        return $return;
    }

    public static function getWorkTime(?Carbon $date = null, ?Carbon $endDate = null, ?Project $project = null, ?bool $withDetails = false): float|array
    {
        $getTime = self::getTime(
            type: TimestampTypeEnum::WORK,
            date: $date,
            endDate: $endDate,
            project: $project
        );

        return $withDetails ? $getTime : $getTime['sum'];
    }

    public static function getBreakTime(?Carbon $date = null, ?Carbon $endDate = null, ?bool $withDetails = false): float|array
    {
        $getTime = self::getTime(
            type: TimestampTypeEnum::BREAK,
            date: $date,
            endDate: $endDate
        );

        return $withDetails ? $getTime : $getTime['sum'];
    }

    public static function getNoWorkTime(?Carbon $date = null): float
    {
        $timestamps = self::getTimestamps($date);

        if ($timestamps->isEmpty()) {
            return 0;
        }

        $firstWorkTimestamp = $timestamps->firstWhere('type', TimestampTypeEnum::WORK);

        if (! $firstWorkTimestamp) {
            return 0;
        }

        $lastWorkTimestamp = $timestamps->last();

        $workTimeRange = $firstWorkTimestamp->started_at->diffInSeconds($lastWorkTimestamp->ended_at ?? $lastWorkTimestamp->last_ping_at);

        $workTime = self::getTime(TimestampTypeEnum::WORK, $date, null, false)['sum'];

        return max($workTimeRange - $workTime, 0);
    }

    public static function getCurrentType(): ?TimestampTypeEnum
    {
        return self::getCurrentTimestamp()?->type;
    }

    public static function getCurrentTimestamp(): ?Timestamp
    {
        return Timestamp::whereNull('ended_at')->latest('id')->first();
    }

    public static function getTimestamps(Carbon $date, ?Carbon $endDate = null, ?Project $project = null, array $with = [], array $append = []): Collection
    {
        if (! $endDate instanceof Carbon) {
            $endDate = $date->copy();
        }

        return Timestamp::with($with)
            ->whereDate('started_at', '>=', $date->startOfDay())
            ->whereDate('started_at', '<=', $endDate->endOfDay())
            ->when($project, fn ($query) => $query->where('project_id', $project->id))
            ->oldest('started_at')
            ->get()
            ->when($append, fn ($query) => $query->append($append));
    }

    public static function getAbsence(Carbon $date, ?Carbon $endDate = null): Collection
    {
        if (! $endDate instanceof Carbon) {
            $endDate = $date->copy();
        }

        return Absence::whereBetween('date', [$date->startOfDay(), $endDate->endOfDay()])
            ->orderBy('date')
            ->get();
    }

    public static function getWorkSchedule(?Carbon $date = null): array
    {
        if (! $date instanceof Carbon) {
            $date = Date::now();
        }

        return Cache::flexible($date->format('Y-m-d'), [10, 0], function () use ($date) {
            $workdays = [
                'sunday' => 0,
                'monday' => 0,
                'tuesday' => 0,
                'wednesday' => 0,
                'thursday' => 0,
                'friday' => 0,
                'saturday' => 0,
            ];

            $startOfWeek = $date->clone()->startOfWeek();
            $endOfWeek = $date->clone()->endOfWeek();

            $workSchedules = WorkSchedule::whereDate('valid_from', '<=', $endOfWeek)
                ->orderByDesc('valid_from')->get();

            $newWorkSchedules = collect();
            foreach ($workSchedules as $workSchedule) {
                $newWorkSchedules->push($workSchedule);
                if ($workSchedule->valid_from->isBefore($startOfWeek)) {
                    break;
                }
            }
            $workSchedules = $newWorkSchedules->sortByDesc('valid_from');

            if ($workSchedules->count() === 1) {
                $workdays = $workSchedules->first()->only([
                    'sunday',
                    'monday',
                    'tuesday',
                    'wednesday',
                    'thursday',
                    'friday',
                    'saturday',
                ]);
            } else {
                $datePeriod = CarbonPeriod::create($startOfWeek, $endOfWeek);
                foreach ($datePeriod as $date) {
                    $dayName = strtolower((string) $date->locale('en')->dayName);

                    $schedule = $workSchedules->firstWhere(fn (WorkSchedule $item): bool => $item->valid_from <= $date);
                    $workdays[$dayName] = $schedule ? $schedule->{$dayName} : 0;
                }
            }

            return $workdays;
        });
    }

    public static function getPlan(Carbon $date): ?float
    {
        $workdays = self::getWorkSchedule($date);

        return $workdays[strtolower($date->englishDayOfWeek)] ?? 0;
    }

    public static function getWeekPlan(?Carbon $date = null): ?float
    {
        $workdays = self::getWorkSchedule($date);

        return array_sum($workdays);
    }

    public static function getFallbackPlan(?Carbon $date = null, ?Carbon $endDate = null): ?float
    {
        $workTime = self::getWorkTime($date, $endDate) / 3600;

        $workdays = collect(self::getWorkSchedule($date))->values()->unique()->sort();

        return $workdays->filter(fn ($value): bool => $value >= $workTime)->first() ?? $workdays->last();
    }

    public static function getDatesWithTimestamps(?Carbon $date, ?Carbon $endDate = null, ?Project $project = null): Collection
    {
        if (! $date instanceof Carbon) {
            $date = Date::now();
        }
        if (! $endDate instanceof Carbon) {
            $endDate = $date->copy();
        }

        $timestampDates = self::getTimestamps($date, $endDate, $project)->map(fn (Timestamp $timestamp) => $timestamp->started_at->format('Y-m-d'));

        if (! $project instanceof Project) {
            $holiday = HolidayService::getHoliday(range($date->year, $endDate->year))->map(fn (Carbon $holiday): string => $holiday->format('Y-m-d'));

            $absence = self::getAbsence($date, $endDate)->map(fn (Absence $absence) => $absence->date->format('Y-m-d'));

            if ($timestampDates->isEmpty()) {
                return $holiday->unique()->sort()->values();
            }

            $timestampDates = $timestampDates->merge($holiday)->merge($absence);
        }

        return $timestampDates->unique()->sort()->values();
    }

    public static function getActiveWork(Carbon $date): bool
    {
        return $date->isToday() && self::getCurrentType() === TimestampTypeEnum::WORK;
    }

    public static function getBalance(Carbon $currentDate): float
    {
        $weekBalance = WeekBalance::whereDate('start_week_at', '<=', $currentDate)->latest('start_week_at')->first();

        return $weekBalance->start_balance ?? 0;
    }

    public static function create(Carbon $date, Carbon $endDate, TimestampTypeEnum $type, ?string $description = null, ?int $projectId = null, bool $billable = true): void
    {
        if ($endDate->lessThanOrEqualTo($date)) {
            return;
        }

        $start = $date->copy();
        $end = $endDate->copy();

        $overlappingTimestamps = Timestamp::where('started_at', '<', $end)
            ->where(function ($query) use ($start): void {
                $query->whereNull('ended_at')
                    ->orWhere('ended_at', '>', $start);
            })
            ->oldest('started_at')
            ->get();

        foreach ($overlappingTimestamps as $timestamp) {
            $timestampEnd = $timestamp->ended_at ?? $timestamp->last_ping_at ?? $timestamp->started_at;

            if ($timestampEnd->lessThanOrEqualTo($start) || $timestamp->started_at->greaterThanOrEqualTo($end)) {
                continue;
            }

            if ($timestamp->started_at->greaterThanOrEqualTo($start) && $timestampEnd->lessThanOrEqualTo($end)) {
                $timestamp->delete();

                continue;
            }

            if ($timestamp->started_at->lessThan($start) && $timestampEnd->greaterThan($end)) {
                $timestamp->update([
                    'ended_at' => $start->copy(),
                    'last_ping_at' => $start->copy(),
                ]);

                Timestamp::create([
                    'type' => $timestamp->type,
                    'project_id' => $timestamp->project_id,
                    'task_id' => $timestamp->task_id,
                    'run_id' => $timestamp->run_id,
                    'description' => $timestamp->description,
                    'source' => $timestamp->source,
                    'paid' => $timestamp->paid,
                    'billable' => $timestamp->billable,
                    'started_at' => $end->copy(),
                    'ended_at' => $timestampEnd->copy(),
                    'last_ping_at' => $timestampEnd->copy(),
                ]);

                continue;
            }

            if ($timestamp->started_at->lessThan($start) && $timestampEnd->greaterThan($start)) {
                $timestamp->update([
                    'ended_at' => $start->copy(),
                    'last_ping_at' => $start->copy(),
                ]);

                continue;
            }

            if ($timestamp->started_at->lessThan($end) && $timestampEnd->greaterThan($end)) {
                $updates = [
                    'started_at' => $end->copy(),
                ];

                if ($timestamp->last_ping_at instanceof Carbon && $timestamp->last_ping_at->lessThan($end)) {
                    $updates['last_ping_at'] = $end->copy();
                }

                $timestamp->update($updates);
            }
        }

        Timestamp::create([
            'type' => $type,
            'project_id' => $projectId,
            'started_at' => $start->copy(),
            'ended_at' => $end->copy(),
            'last_ping_at' => $end->copy(),
            'description' => $description,
            'billable' => $billable,
        ]);
    }

    public static function merge(Timestamp $timestamp, Timestamp $timestampBefore): ?Timestamp
    {
        if (! self::canMerge($timestamp, $timestampBefore)) {
            return null;
        }

        $description = self::mergeDescription($timestampBefore->description, $timestamp->description);

        $timestamp->started_at = $timestampBefore->started_at;
        $timestamp->description = $description;
        $timestamp->save();

        $timestampBefore->forceDelete();

        return $timestamp->refresh();
    }

    private static function canMerge(Timestamp $timestamp, Timestamp $timestampBefore): bool
    {
        $endedAt = $timestampBefore->ended_at;

        if (! $endedAt) {
            return false;
        }

        $windowStart = $timestamp->started_at->copy()->subSeconds(59);
        $windowEnd = $timestamp->started_at->copy()->endOfMinute();
        $withinWindow = $endedAt->greaterThanOrEqualTo($windowStart) && $endedAt->lessThanOrEqualTo($windowEnd);

        return $timestamp->id !== $timestampBefore->id
            && $withinWindow
            && $timestampBefore->type === $timestamp->type
            && $timestampBefore->project_id === $timestamp->project_id
            && $timestampBefore->task_id === $timestamp->task_id
            && $timestampBefore->run_id === $timestamp->run_id
            && ($timestamp->run_id === null || $timestampBefore->started_at->isSameDay($timestamp->started_at))
            && $timestampBefore->paid === $timestamp->paid
            && $timestampBefore->billable === $timestamp->billable;
    }

    private static function mergeDescription(?string $before, ?string $current): ?string
    {
        $beforeDescription = filled($before) ? $before : null;
        $currentDescription = filled($current) ? $current : null;

        if ($beforeDescription && $currentDescription) {
            return $beforeDescription."\n".$currentDescription;
        }

        return $beforeDescription ?? $currentDescription;
    }
}
