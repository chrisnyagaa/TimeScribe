<?php

declare(strict_types=1);

use App\Enums\TimestampTypeEnum;
use App\Events\ProjectChanged;
use App\Events\TimerDisplayChanged;
use App\Events\TimerStarted;
use App\Events\TimerStopped;
use App\Jobs\MenubarRefresh;
use App\Models\Project;
use App\Models\Task;
use App\Models\Timestamp;
use App\Services\TimerDisplayService;
use App\Services\TimestampService;
use App\Settings\GeneralSettings;
use App\Settings\ProjectSettings;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;
use Native\Desktop\Facades\App;
use Native\Desktop\Facades\MenuBar;

beforeEach(function (): void {
    $this->travelTo(Date::parse('2026-11-12 10:00:00', 'UTC'));
    $settings = resolve(GeneralSettings::class);
    $settings->timezone = 'UTC';
    $settings->stopWorkTimeReset = null;
    $settings->stopBreakTimeReset = null;
    $settings->save();
    Event::fake([ProjectChanged::class, TimerStarted::class, TimerStopped::class, TimerDisplayChanged::class]);
});

it('starts and resumes a task as separate runs and tracks directly against its project', function (): void {
    $project = Project::create(['name' => 'Studio']);
    $details = route('project.show', $project);
    $this->post(route('project.tasks.store', $project), ['name' => 'Draft', 'description' => 'First pass'])
        ->assertRedirect($details);
    $task = $project->tasks()->sole();
    $parameters = ['project' => $project, 'task' => $task];
    $this->patch(route('project.tasks.update', $parameters), ['name' => 'Outline', 'description' => 'Revised scope'])
        ->assertRedirect($details);
    expect($task->refresh()->name)->toBe('Outline')->and($task->description)->toBe('Revised scope');

    $this->from($details)->post(route('project.tasks.start', $parameters))->assertRedirect($details);
    $first = TimestampService::getCurrentTimestamp();
    $this->post(route('project.tasks.start', $parameters))->assertRedirect();
    $this->assertDatabaseCount('timestamps', 1);
    $this->travel(3)->minutes();
    $this->post(route('project.tasks.stop', $parameters))->assertRedirect();
    $this->assertDatabaseHas('timestamps', ['id' => $first->id, 'task_id' => $task->id, 'ended_at' => '2026-11-12 10:03:00']);

    $this->post(route('fly-timer.storeWork'))->assertRedirect();
    $resumed = TimestampService::getCurrentTimestamp();
    expect($resumed->task_id)->toBe($task->id)->and($resumed->run_id)->not->toBe($first->run_id);
    $this->travel(2)->minutes();
    $this->post(route('project.start', $project))->assertRedirect();
    $this->assertDatabaseHas('timestamps', ['id' => $resumed->id, 'ended_at' => '2026-11-12 10:05:00']);
    $direct = TimestampService::getCurrentTimestamp();
    expect($direct->project_id)->toBe($project->id)->and($direct->task_id)->toBeNull();
    expect(resolve(ProjectSettings::class)->refresh()->currentTask)->toBeNull();
});

it('scopes tasks to their project for editing and tracking', function (): void {
    $task = Task::factory()->create();
    $other = Project::create(['name' => 'Another project']);
    $parameters = ['project' => $other, 'task' => $task];

    $this->patch(route('project.tasks.update', $parameters), ['name' => 'Wrong project'])->assertNotFound();
    $this->post(route('project.tasks.start', $parameters))->assertNotFound();
    $this->delete(route('project.tasks.destroy', $parameters))->assertNotFound();

    $this->assertModelExists($task);
    $this->assertDatabaseEmpty('timestamps');
});

it('keeps a running task in history when it is archived', function (): void {
    $task = Task::factory()->create();
    TimestampService::startWork($task->project, $task);
    $this->travel(6)->minutes();

    $this->delete(route('project.tasks.destroy', ['project' => $task->project_id, 'task' => $task]))
        ->assertRedirect(route('project.show', $task->project_id));

    $this->assertSoftDeleted($task);
    $entry = Timestamp::sole();
    expect($entry->task->is($task))->toBeTrue()->and($entry->duration)->toBe(360.0);
    expect(TimestampService::getCurrentTimestamp())->toBeNull();
    expect(resolve(ProjectSettings::class)->refresh()->currentTask)->toBeNull();
});

it('preserves task attribution and duration when work crosses midnight', function (): void {
    $task = Task::factory()->create();
    $this->travelTo(Date::parse('2026-11-12 23:58:00', 'UTC'));
    TimestampService::startWork($task->project, $task);
    $first = TimestampService::getCurrentTimestamp();
    $this->travel(3)->minutes();

    TimestampService::ping();

    $this->assertDatabaseHas('timestamps', ['id' => $first->id, 'ended_at' => '2026-11-13 00:00:00']);
    $next = TimestampService::getCurrentTimestamp();
    expect($next->id)->not->toBe($first->id)
        ->and($next->run_id)->toBe($first->run_id)
        ->and($next->project_id)->toBe($task->project_id)
        ->and($next->task_id)->toBe($task->id);
    expect($first->refresh()->duration + $next->duration)->toBe(180.0);
});

it('closes an expired run at the last heartbeat and resumes it as a new run', function (): void {
    $task = Task::factory()->create();
    TimestampService::startWork($task->project, $task);
    $first = TimestampService::getCurrentTimestamp();
    $this->travel(5)->minutes();
    TimestampService::ping();
    $this->travel(9)->hours();

    TimestampService::checkStopTimeReset();
    TimestampService::startWork();

    $this->assertDatabaseHas('timestamps', ['id' => $first->id, 'ended_at' => '2026-11-12 10:05:00']);
    $resumed = TimestampService::getCurrentTimestamp();
    expect($resumed->task_id)->toBe($task->id)->and($resumed->run_id)->not->toBe($first->run_id);
    Event::assertDispatched(TimerStopped::class);
});

it('keeps the run and midnight boundary when editing a short interval', function (): void {
    $task = Task::factory()->create();
    $this->travelTo(Date::parse('2026-11-12 23:59:30', 'UTC'));
    TimestampService::startWork($task->project, $task);
    $first = TimestampService::getCurrentTimestamp();
    $this->travel(2)->minutes();
    TimestampService::ping();

    $this->patch(route('timestamp.update', $first), [
        'type' => 'work', 'project_id' => $task->project_id, 'description' => 'Updated notes',
        'started_at' => '23:59', 'ended_at' => '23:59',
    ])->assertSessionHasNoErrors()->assertRedirect();

    $this->assertDatabaseHas('timestamps', [
        'id' => $first->id, 'task_id' => $task->id, 'run_id' => $first->run_id,
        'started_at' => '2026-11-12 23:59:30', 'ended_at' => '2026-11-13 00:00:00', 'description' => 'Updated notes',
    ]);
});

it('uses the same timer reading in the popup and floating timer', function (string $mode, int $seconds): void {
    $task = Task::factory()->create();
    Timestamp::create([
        'type' => TimestampTypeEnum::WORK, 'project_id' => $task->project_id, 'task_id' => $task->id,
        'started_at' => '2026-11-10 10:00:00', 'ended_at' => '2026-11-10 11:00:00',
    ]);
    Timestamp::create([
        'type' => TimestampTypeEnum::WORK, 'project_id' => $task->project_id,
        'started_at' => '2026-11-11 10:00:00', 'ended_at' => '2026-11-11 12:00:00',
    ]);
    Timestamp::create([
        'type' => TimestampTypeEnum::WORK,
        'started_at' => '2026-11-12 09:00:00', 'ended_at' => '2026-11-12 09:30:00',
    ]);
    TimestampService::startWork($task->project, $task);
    $this->travel(10)->minutes();
    $settings = resolve(GeneralSettings::class);
    $settings->timer_display = $mode;
    $settings->save();

    foreach (['menubar.index' => 'MenuBar', 'fly-timer.index' => 'FlyTimer/Index'] as $route => $component) {
        $this->get(route($route))->assertInertia(fn (Assert $page): Assert => $page
            ->component($component)->where('timer.mode', $mode)->where('timer.seconds', $seconds)
            ->where('timer.ticking', true)->where('currentTask.id', $task->id));
    }
})->with([
    'session elapsed' => ['session', 600],
    'task lifetime' => ['task', 4200],
    'project lifetime' => ['project', 11400],
    'daily work' => ['daily', 2400],
]);

it('shows project totals above 24 hours in the native tray label', function (): void {
    $project = Project::create(['name' => 'Long project']);
    foreach (['2026-11-09', '2026-11-10', '2026-11-11'] as $day) {
        $project->timestampItems()->create([
            'type' => TimestampTypeEnum::WORK,
            'started_at' => "$day 08:00:00",
            'ended_at' => "$day 17:00:00",
        ]);
    }
    TimestampService::startWork($project);
    $settings = resolve(GeneralSettings::class);
    $settings->timer_display = 'project';
    $settings->save();
    MenuBar::shouldReceive('icon')->once();
    MenuBar::shouldReceive('tooltip')->with('27:00:00')->once();
    MenuBar::shouldReceive('label')->with('27:00:00')->once();

    new MenubarRefresh()->handle();
});

it('persists a validated timer display preference in General settings', function (): void {
    App::shouldReceive('openAtLogin')->andReturn(false);
    $settings = resolve(GeneralSettings::class);
    $payload = [
        'openAtLogin' => false, 'theme' => $settings->theme, 'showTimerOnUnlock' => false,
        'holidayRegion' => null, 'locale' => 'en_US', 'appActivityTracking' => false,
        'timezone' => 'UTC', 'default_overview' => 'week', 'timeline_display' => 'detailed',
    ];

    $this->patch(route('settings.general.update'), [...$payload, 'timer_display' => 'invalid'])->assertSessionHasErrors('timer_display');
    $this->patch(route('settings.general.update'), [...$payload, 'timer_display' => 'task'])->assertRedirect(route('settings.general.edit'));

    expect(resolve(GeneralSettings::class)->refresh()->timer_display)->toBe('task');
    expect(resolve(TimerDisplayService::class)->reading())->toMatchArray(['seconds' => null, 'ticking' => false]);
});

it('does not merge separate runs for the same task', function (): void {
    $task = Task::factory()->create();
    TimestampService::startWork($task->project, $task);
    $first = TimestampService::getCurrentTimestamp();
    $this->travel(1)->minutes();
    TimestampService::stop();
    TimestampService::startWork();
    $second = TimestampService::getCurrentTimestamp();

    $this->patch(route('timestamp.merge'), ['timestamp' => $second->id, 'timestamp_before' => $first->id])
        ->assertSessionHasErrors('timestamp_before');

    $this->assertDatabaseCount('timestamps', 2);
});
