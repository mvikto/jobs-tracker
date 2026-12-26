<?php

namespace App\Assessment;

use App\Enums\AssessmentMode;
use App\Enums\AssessmentStatus;
use App\Jobs\AssessJobPosting;
use App\Jobs\ExtractCv;
use App\Jobs\RunClaudeCodeCheck;
use App\Models\AppSetting;
use App\Models\JobAssessment;
use App\Models\JobPosting;
use App\Models\Profile;

class Assessments
{
    /** Model name stored on assessments that wait for Claude Code; replaced by the model that answered. */
    public const CLAUDE_CODE = 'claude-code';

    public static function queue(JobPosting $job, ?string $model = null): JobAssessment
    {
        $settings = AppSetting::current();
        if ($settings->assessment_mode === AssessmentMode::ClaudeCode) {
            return $job->assessments()->create(['model' => self::CLAUDE_CODE, 'status' => AssessmentStatus::Waiting]);
        }

        $assessment = $job->assessments()->create([
            'model' => $model ?? $settings->default_model,
            'status' => AssessmentStatus::Queued,
        ]);
        AssessJobPosting::dispatch($assessment->id);

        return $assessment;
    }

    /**
     * Claude Code mode: start Claude Code on this machine for these waiting checks now (all waiting ones when empty),
     * instead of waiting for the owner to run the command. While AI use is paused they are only marked: the run starts
     * when the owner resumes (AiUse::resume).
     *
     * @param  list<int>  $assessmentIds
     */
    public static function runInClaudeCode(array $assessmentIds = [], ?string $model = null): int
    {
        $model ??= AppSetting::current()->default_model;
        $marked = JobAssessment::where('status', AssessmentStatus::Waiting)
            ->when($assessmentIds, fn ($q, array $ids) => $q->whereIn('id', $ids))
            ->update(['run_requested_at' => now(), 'run_model' => $model, 'error' => null]);
        if ($marked > 0 && ! AiUse::paused()) {
            RunClaudeCodeCheck::dispatch($assessmentIds, $model);
        }

        return $marked;
    }

    /** After switching to the API: send the jobs still waiting for Claude Code to the worker. Returns how many. */
    public static function sendWaitingToApi(): int
    {
        $settings = AppSetting::current();
        $cv = Profile::current()->activeCv;
        if ($cv && $cv->details === null) {
            ExtractCv::queueIfApi($cv);
        }
        $waiting = JobAssessment::where('status', AssessmentStatus::Waiting)->get();
        foreach ($waiting as $assessment) {
            $assessment->update(['status' => AssessmentStatus::Queued, 'model' => $settings->default_model]);
            AssessJobPosting::dispatch($assessment->id);
        }

        return $waiting->count();
    }
}
