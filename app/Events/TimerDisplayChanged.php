<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

class TimerDisplayChanged implements ShouldBroadcastNow
{
    /** @return array<int, Channel> */
    public function broadcastOn(): array
    {
        return [new Channel('nativephp')];
    }
}
