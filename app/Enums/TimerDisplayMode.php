<?php

declare(strict_types=1);

namespace App\Enums;

enum TimerDisplayMode: string
{
    case SESSION = 'session';
    case TASK = 'task';
    case PROJECT = 'project';
    case DAILY = 'daily';
}
