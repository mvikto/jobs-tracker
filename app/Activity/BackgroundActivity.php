<?php

namespace App\Activity;

use App\Assessment\AiUse;
use App\Discovery\Boards;
use App\Enums\AssessmentStatus;
use App\Enums\MailStatus;
use App\Jobs\AssessJobPosting;
use App\Jobs\SuggestKeywords;
use App\Models\CvVersion;
use App\Models\JobAssessment;
use App\Models\JobBoard;
use App\Models\JobPosting;
use App\Models\MailMessage;
use App\Models\Profile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * What the app is doing in the background right now, for the bar at the top of every page. Pages ask this one small
 * question instead of reloading themselves, and reload only when `version` says that something they show has changed.
 *
 * @phpstan-type Task array{key: string, label: string, percent: int|null}
 */
final class BackgroundActivity
{
    /** A run that was asked for longer ago than this has ended or crashed (as JobAssessment::isRunning). */
    private const RUN_MINUTES = 30;

    /** Reading a CV and picking keywords from it take less than this; after that, the attempt has failed. */
    private const CV_MINUTES = 5;

    /** @return array{paused: bool, tasks: list<Task>, version: string} */
    public static function current(): array
    {
        $paused = AiUse::paused();

        return [
            'paused' => $paused,
            'tasks' => [...self::boards(), ...($paused ? [] : [...self::cv(), ...self::checks(), ...self::replies()])],
            'version' => self::version(),
        ];
    }

    /** @return list<Task> */
    private static function boards(): array
    {
        $names = Boards::all();
        $tasks = [];
        foreach (JobBoard::where('status', '!=', JobBoard::IDLE)->get() as $state) {
            if (! $state->isActive() || ! isset($names[$state->key])) {
                continue;
            }
            $tasks[] = [
                'key' => "board:{$state->key}",
                'label' => $names[$state->key]->name().': '.($state->progress['step'] ?? 'fetching'),
                'percent' => $state->status === JobBoard::RUNNING ? (int) ($state->progress['percent'] ?? 0) : null,
            ];
        }

        return $tasks;
    }

    /** @return list<Task> */
    private static function cv(): array
    {
        $cv = Profile::current()->activeCv;
        if ($cv === null || ! SuggestKeywords::apiAvailable()
            || $cv->updated_at?->lt(now()->subMinutes(self::CV_MINUTES))) {
            return [];
        }

        return match (true) {
            $cv->details === null => [['key' => 'cv', 'label' => 'Claude is reading your CV', 'percent' => null]],
            $cv->keyword_suggestions === null => [
                ['key' => 'keywords', 'label' => 'Claude is picking keywords from your CV', 'percent' => null],
            ],
            default => [],
        };
    }

    /** @return list<Task> */
    private static function checks(): array
    {
        $open = JobAssessment::where(fn (Builder $q) => $q
            // Held until tomorrow by the daily limit: nothing happens to those now.
            ->where(fn (Builder $q) => $q->where('status', AssessmentStatus::Queued)
                ->where(fn (Builder $q) => $q->whereNull('error')
                    ->orWhere('error', '!=', AssessJobPosting::DAILY_LIMIT)))
            ->orWhere(fn (Builder $q) => $q->where('status', AssessmentStatus::Waiting)
                ->where('run_requested_at', '>', now()->subMinutes(self::RUN_MINUTES))));
        $count = $open->count();
        if ($count === 0) {
            return [];
        }
        $done = JobAssessment::whereIn('status', [AssessmentStatus::Done, AssessmentStatus::Failed])
            ->where('updated_at', '>=', $open->min('created_at'))->count();

        return [[
            'key' => 'checks',
            'label' => "Claude is checking {$count} ".Str::plural('job', $count),
            'percent' => $done > 0 ? (int) floor(100 * $done / ($done + $count)) : null,
        ]];
    }

    /** @return list<Task> */
    private static function replies(): array
    {
        $count = MailMessage::where('status', MailStatus::Queued)
            ->orWhere(fn (Builder $q) => $q->where('status', MailStatus::Waiting)
                ->where('run_requested_at', '>', now()->subMinutes(self::RUN_MINUTES)))->count();

        return $count === 0 ? [] : [[
            'key' => 'replies',
            'label' => "Claude is reading {$count} ".Str::plural('reply', $count),
            'percent' => null,
        ]];
    }

    /** Changes whenever a page could show something new: a verdict, a new job, a sorted reply, a finished fetch. */
    private static function version(): string
    {
        $last = fn (Model $model) => $model->newQuery()->toBase()
            ->selectRaw('count(*) as n, max(updated_at) as at')->first();
        $statuses = fn (Model $model) => $model->newQuery()->toBase()->selectRaw('status, count(*) as n')
            ->groupBy('status')->orderBy('status')->pluck('n', 'status');

        return md5((string) json_encode([
            $last(new JobAssessment), $statuses(new JobAssessment),
            $last(new JobPosting), $last(new MailMessage), $statuses(new MailMessage), $last(new CvVersion),
            JobBoard::orderBy('key')->toBase()->get(['key', 'status', 'last_run_at', 'enabled']),
        ]));
    }
}
