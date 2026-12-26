<?php

namespace App\Models;

use App\Assessment\AiUse;
use App\Enums\AssessmentStatus;
use App\Enums\Eligibility;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JobAssessment extends Model
{
    /** A run without a sign of life (updated_at) for longer than this has ended or crashed. */
    public const RUN_MINUTES = 30;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => AssessmentStatus::class,
            'eligibility' => Eligibility::class,
            'data' => 'array',
            'called_at' => 'datetime',
            'run_requested_at' => 'datetime',
        ];
    }

    /**
     * A Claude Code run was asked for this check and may still be going (runs time out well within this window).
     *
     * @param  bool|null  $paused  whether AI use is paused, for a caller that asks about many checks
     */
    public function isRunning(?bool $paused = null): bool
    {
        return $this->status === AssessmentStatus::Waiting
            && $this->run_requested_at !== null
            && (bool) $this->updated_at?->gt(now()->subMinutes(self::RUN_MINUTES))
            && ! ($paused ?? AiUse::paused());
    }

    /** @return BelongsTo<JobPosting, $this> */
    public function jobPosting(): BelongsTo
    {
        return $this->belongsTo(JobPosting::class);
    }
}
