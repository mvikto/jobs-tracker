<?php

namespace App\Jobs;

use App\Assessment\AiPaused;
use App\Assessment\ClaudeCodeCli;
use App\Enums\AssessmentStatus;
use App\Enums\MailStatus;
use App\Mcp\Prompts\CheckJobs;
use App\Models\JobAssessment;
use App\Models\MailMessage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Claude Code mode: runs Claude Code on this machine to check waiting jobs, as if the owner had typed the command. */
class RunClaudeCodeCheck implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = ClaudeCodeCli::TIMEOUT + 60;

    /** @param  list<int>  $assessmentIds  the checks to run; empty for every waiting job */
    public function __construct(public array $assessmentIds = [], public ?string $model = null) {}

    public function handle(ClaudeCodeCli $cli): void
    {
        $ids = array_values(JobAssessment::where('status', AssessmentStatus::Waiting)->whereNotNull('run_requested_at')
            ->when($this->assessmentIds, fn ($q, array $ids) => $q->whereIn('id', $ids))
            ->pluck('id')->map(intval(...))->all());
        if ($ids === []) {
            return; // an earlier run already checked them, or tried and said why it could not
        }
        self::keepWaiting();

        try {
            $error = $cli->run(CheckJobs::text($this->assessmentIds ? $ids : null), $this->model);
        } catch (AiPaused) {
            return; // what is left stays marked; AiUse::resume() starts a new run for it
        }

        // What is still waiting was not checked: say why on the job page, and let the owner try again.
        JobAssessment::whereIn('id', $ids)->where('status', AssessmentStatus::Waiting)->update([
            'run_requested_at' => null,
            'error' => $error ?? 'Claude Code finished without saving a verdict for this job.',
        ]);
    }

    /** One run at a time, 20 minutes each: what stands in line behind this one must not look given up meanwhile. */
    public static function keepWaiting(): void
    {
        JobAssessment::where('status', AssessmentStatus::Waiting)->whereNotNull('run_requested_at')->touch();
        MailMessage::where('status', MailStatus::Waiting)->whereNotNull('run_requested_at')->touch();
    }

    public function failed(): void
    {
        JobAssessment::where('status', AssessmentStatus::Waiting)->whereNotNull('run_requested_at')
            ->when($this->assessmentIds, fn ($q, array $ids) => $q->whereIn('id', $ids))
            ->update(['run_requested_at' => null, 'error' => 'The Claude Code run stopped before it finished.']);
    }
}
