<?php

namespace Tests;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

class FacadeSpy
{
    public function spied(): void
    {
        Log::shouldHaveReceived('info');
        Queue::pushed('job');
    }
}
