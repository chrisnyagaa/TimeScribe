<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Enums\HolidayRegionEnum;
use App\Events\LocaleChanged;
use App\Events\TimerDisplayChanged;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateGeneralSettingsRequest;
use App\Http\Requests\UpdateLocaleRequest;
use App\Jobs\CalculateWeekBalance;
use App\Jobs\MenubarRefresh;
use App\Services\LocaleService;
use App\Settings\GeneralSettings;
use App\Settings\ProjectSettings;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Redirector;
use Inertia\Inertia;
use Native\Desktop\Enums\SystemThemesEnum;
use Native\Desktop\Facades\App;
use Native\Desktop\Facades\System;

class GeneralController extends Controller
{
    /**
     * Show the form for editing the specified resource.
     */
    public function edit(GeneralSettings $settings)
    {
        return Inertia::render('Settings/General/Edit', [
            'openAtLogin' => App::openAtLogin(),
            'theme' => $settings->theme ?? SystemThemesEnum::SYSTEM->value,
            'showTimerOnUnlock' => $settings->showTimerOnUnlock,
            'holidayRegion' => $settings->holidayRegion,
            'holidayRegions' => HolidayRegionEnum::toArray(),
            'locale' => $settings->locale,
            'appActivityTracking' => $settings->appActivityTracking,
            'timezones' => DateTimeZone::listIdentifiers(),
            'timezone' => $settings->timezone,
            'defaultOverview' => $settings->default_overview,
            'timelineDisplay' => $settings->timeline_display,
            'timerDisplay' => $settings->timer_display,
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateGeneralSettingsRequest $request, GeneralSettings $settings): Redirector|RedirectResponse
    {
        $data = $request->validated();
        $data['locale'] = LocaleService::normalizeLocale($data['locale']);

        $settings->showTimerOnUnlock = $data['showTimerOnUnlock'];
        $settings->holidayRegion = $data['holidayRegion'];
        $settings->appActivityTracking = $data['appActivityTracking'];
        $settings->timezone = $data['timezone'];
        $settings->default_overview = $data['default_overview'] ?? 'week';
        $settings->timeline_display = $data['timeline_display'];
        $timerDisplay = $data['timer_display'] ?? $settings->timer_display;
        $timerDisplayChanged = $timerDisplay !== $settings->timer_display;
        $settings->timer_display = $timerDisplay;

        if ($data['theme'] !== $settings->theme ?? SystemThemesEnum::SYSTEM->value) {
            $settings->theme = $data['theme'];
            System::theme(SystemThemesEnum::tryFrom($data['theme']));
        }

        $localeChanged = $data['locale'] !== $settings->locale;
        if ($localeChanged) {
            $settings->locale = $data['locale'];
        }

        if ($data['openAtLogin'] !== App::openAtLogin()) {
            App::openAtLogin($data['openAtLogin']);
        }

        $settings->save();

        if ($localeChanged) {
            broadcast(new LocaleChanged);
        }
        if ($timerDisplayChanged) {
            broadcast(new TimerDisplayChanged);
            dispatch_sync(new MenubarRefresh);
        }

        dispatch(new CalculateWeekBalance);

        return to_route('settings.general.edit');
    }

    public function updateLocale(UpdateLocaleRequest $request, GeneralSettings $settings, ProjectSettings $projectSettings): RedirectResponse
    {
        $data = $request->validated();
        $data['locale'] = LocaleService::normalizeLocale($data['locale']);

        if ($data['locale'] !== $settings->locale) {

            $settings->locale = $data['locale'];
            $settings->save();
            $projectSettings->defaultCurrency = null;
            $projectSettings->save();
            broadcast(new LocaleChanged);
        }

        return back();
    }
}
