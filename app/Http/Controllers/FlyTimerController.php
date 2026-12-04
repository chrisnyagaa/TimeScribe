<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\TimerDisplayService;
use App\Services\TimestampService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class FlyTimerController extends Controller
{
    public function index(TimerDisplayService $display): Response
    {
        return Inertia::render('FlyTimer/Index', $display->windowProps());
    }

    public function storeBreak(): RedirectResponse
    {
        TimestampService::startBreak();

        return to_route('fly-timer.index');
    }

    public function storeWork(): RedirectResponse
    {
        TimestampService::startWork();

        return to_route('fly-timer.index');
    }

    public function storeStop(): RedirectResponse
    {
        TimestampService::stop();

        return to_route('fly-timer.index');
    }
}
