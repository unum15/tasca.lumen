<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use App\Console\Commands\PopulateDatabaseAdminCommand;
use App\Console\Commands\InitAdminCommand;
use App\Console\Commands\InitAllCommand;
use App\Console\Commands\InitIrrigationWaterTypesCommand;
use App\Console\Commands\InitRolesCommand;
use App\Console\Commands\InitSettingsCommand;
use App\Console\Commands\InitTypesCommand;
use App\Console\Commands\InitAssetTypesCommand;
use App\Console\Commands\InitBackflowTypesCommand;
use App\Console\Commands\InitOverheadCommand;
use App\Console\Commands\TruncateDatabaseCommand;
use App\Console\Commands\ResetHelpCommand;
use App\Console\Commands\AppointmentCreateCommand;
use App\Console\Commands\OrderCloseCommand;
use App\Console\Commands\OrderStatusCommand;
use App\Console\Commands\ReminderClockOutCommand;
use App\Console\Commands\SendPhreebooksEmailCommand;
use App\Console\Commands\PhreeBooksImportCommand;
use App\Console\Commands\PhreeBooksVerifyCommand;

class Kernel extends ConsoleKernel
{
    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [
        InitAdminCommand::class,
        InitAllCommand::class,
        InitIrrigationWaterTypesCommand::class,
        InitRolesCommand::class,
        InitSettingsCommand::class,
        InitTypesCommand::class,
        InitAssetTypesCommand::class,
        InitBackflowTypesCommand::class,
        InitOverheadCommand::class,
        AppointmentCreateCommand::class,
        OrderCloseCommand::class,
        OrderStatusCommand::class,
        ReminderClockOutCommand::class,
	SendPhreebooksEmailCommand::class,
        PhreeBooksImportCommand::class,
        PhreeBooksVerifyCommand::class,
    ];

    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
       $schedule->command('appointment:create')->timezone(env("TIMEZONE", 'America/Denver'));
       $schedule->command('order:status')->timezone(env("TIMEZONE", 'America/Denver'));
       $schedule->command('reminder:clockout')->timezone(env("TIMEZONE", 'America/Denver'))->hourly();
       $schedule->command('db:email')->timezone(env("TIMEZONE", 'America/Denver'))->withoutOverlapping();
       //$schedule->command('db:closeOrders')->timezone(env("TIMEZONE", 'America/Denver'));
       // Copy the PhreeBooks books every night until Tasca takes over (PHREEBOOKS_PLAN.md,
       // step 2). Off unless PHREEBOOKS_NIGHTLY_IMPORT=true; the import refuses to run once
       // anything has been entered in Tasca's accounting.
       if (env('PHREEBOOKS_NIGHTLY_IMPORT')) {
           $schedule->command('phreebooks:import')->timezone(env("TIMEZONE", 'America/Denver'))->dailyAt('02:30')
               ->withoutOverlapping()->appendOutputTo(storage_path('logs/phreebooks-import.log'))
               ->then(function () {
                   \Illuminate\Support\Facades\Artisan::call('phreebooks:verify');
                   file_put_contents(storage_path('logs/phreebooks-import.log'), \Illuminate\Support\Facades\Artisan::output(), FILE_APPEND);
               });
       }
    }
}
