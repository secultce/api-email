<?php

namespace App\Providers;

use App\Events\EmailSentEvent;
use App\Events\OpinionManagementEvent;
use App\Listeners\OpinionManagementListener;
use App\Listeners\RecordEmailDispatch;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;

class EventServiceProvider extends ServiceProvider
{
    protected $listen = [
        OpinionManagementEvent::class => [
            OpinionManagementListener::class,
        ],
        EmailSentEvent::class => [
            RecordEmailDispatch::class,
        ],
    ];
    /**
     * Register services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        //
    }
}
