<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\TimestampTypeEnum;
use App\Http\Resources\ActivityHistoryResource;
use App\Http\Resources\ProjectResource;
use App\Jobs\MenubarRefresh;
use App\Models\ActivityHistory;
use App\Models\Project;
use App\Services\TimerDisplayService;
use App\Services\TimestampService;
use App\Settings\AutoUpdaterSettings;
use App\Settings\GeneralSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Inertia\Inertia;
use Inertia\Response;

class MenubarController extends Controller
{
    public function index(Request $request, GeneralSettings $settings, AutoUpdaterSettings $autoUpdaterSettings): Response
    {
        $currentAppActivity = null;
        $fullVisit = ! $request->header('x-inertia-partial-data');
        if ($fullVisit) {
            TimestampService::ping();
            dispatch_sync(new MenubarRefresh);
        }

        $display = resolve(TimerDisplayService::class);
        if ($settings->appActivityTracking && $display->active?->type === TimestampTypeEnum::WORK) {
            if ($fullVisit) {
                Artisan::call('app:active-app');
            }
            $currentAppActivity = ActivityHistory::active()->latest()->first();
        }

        return Inertia::render('MenuBar', [
            ...$display->windowProps(),
            'currentProjectTime' => fn (): float => $display->project ? (float) TimestampService::getWorkTime(project: $display->project) : 0.0,
            'currentAppActivity' => fn () => $currentAppActivity ? ActivityHistoryResource::make($currentAppActivity) : null,
            'activeAppActivity' => $settings->appActivityTracking,
            'updateAvailable' => $autoUpdaterSettings->isDownloaded,
            'projects' => Inertia::optional(fn () => ProjectResource::collection(
                Project::with(['tasks' => fn ($query) => $query->orderBy('name')])->scopes('sortedByLatestTimestamp')->get()
            )),
        ]);
    }

    public function storeBreak(): RedirectResponse
    {
        TimestampService::startBreak();

        return to_route('menubar.index');
    }

    public function storeWork(): RedirectResponse
    {
        TimestampService::startWork();

        return to_route('menubar.index');
    }

    public function storeStop(): RedirectResponse
    {
        TimestampService::stop();

        return to_route('menubar.index');
    }

    public function setProject(Project $project): RedirectResponse
    {
        TimestampService::startWork($project);

        return to_route('menubar.index');
    }

    public function removeProject(): RedirectResponse
    {
        TimestampService::clearTrackingTarget();

        return to_route('menubar.index');
    }
}
