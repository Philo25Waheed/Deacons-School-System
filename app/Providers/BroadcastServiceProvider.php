<?php

namespace App\Providers;

use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\ServiceProvider;

class BroadcastServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any broadcasting authentication routes and private channels.
     */
    public function boot(): void
    {
        Broadcast::routes(['middleware' => ['auth.hybrid']]);

        require base_path('routes/channels.php');
    }
}
