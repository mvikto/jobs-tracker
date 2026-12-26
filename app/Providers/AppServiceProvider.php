<?php

namespace App\Providers;

use App\Jobs\AnswerClippy;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\DevCommands;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        // One worker that stays up, instead of the default "queue:listen", which starts PHP again every few seconds
        // even when there is nothing to do. After changing a job's code, start `composer dev` again: a worker that
        // `queue:restart` stops does not come back by itself.
        DevCommands::artisan('queue:work --tries=1 --timeout=0 --sleep=2', 'queue');
        // Clippy has a worker of its own: a chat must not wait behind a long run of job checks.
        DevCommands::artisan('queue:work --queue='.AnswerClippy::QUEUE.' --tries=1 --timeout=0 --sleep=1', 'chat');

        // `composer dev` also runs the scheduler, which fetches the job boards every 6 hours.
        DevCommands::artisan('schedule:work', 'scheduler');
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
