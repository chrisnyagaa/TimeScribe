<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\TimerDisplayMode;
use App\Enums\TimestampTypeEnum;
use App\Services\LocaleService;
use App\Services\TimerDisplayService;
use App\Services\TimestampService;
use App\Services\TrayIconService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Native\Desktop\Facades\MenuBar;

class MenubarRefresh implements ShouldQueue
{
    use Queueable;

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        try {
            new LocaleService;
            $display = resolve(TimerDisplayService::class);
            $currentType = $display->active?->type;

            if (! in_array($currentType, [TimestampTypeEnum::WORK, TimestampTypeEnum::BREAK], true)) {
                MenuBar::tooltip('');
                MenuBar::label('');
                MenuBar::icon(TrayIconService::getIcon());

                return;
            }

            MenuBar::icon(TrayIconService::getIcon($currentType->value));
            $time = $display->mode === TimerDisplayMode::DAILY && $currentType === TimestampTypeEnum::BREAK
                ? (int) TimestampService::getBreakTime()
                : $display->reading()['seconds'];
            $label = $time === null ? '—' : sprintf('%d:%02d', intdiv($time, 3600), intdiv($time % 3600, 60));
            if ($time !== null && $display->mode !== TimerDisplayMode::DAILY) {
                $label .= sprintf(':%02d', $time % 60);
            }

            MenuBar::tooltip($label);
            MenuBar::label($label);
        } catch (\Throwable) {
            return;
        }
    }
}
