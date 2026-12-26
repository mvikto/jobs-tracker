<?php

namespace App\Http\Controllers;

use App\Assessment\AiUse;
use App\Assessment\Rechecks;
use App\Board\StageRules;
use App\Enums\ClosedReason;
use App\Enums\Eligibility;
use App\Enums\MailStatus;
use App\Enums\Stage;
use App\Models\JobPosting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

class BoardController extends Controller
{
    /** How long a card shows that a rule moved it, with Undo. */
    private const AUTO_MARK_HOURS = 24;

    private StageRules $rules;

    private bool $paused = false;

    public function index(Request $request): Response
    {
        $this->rules = StageRules::load();
        $this->paused = AiUse::paused();
        // Without the posting's text: it is long, and the cards do not show it.
        $columns = ['id', 'title', 'company_id', 'location_text', 'source', 'stage', 'stage_changed_at', 'step',
            'closed_reason', 'posting_closed_at', 'skip_reason', 'created_at', 'stage_set_by', 'stage_before',
            'suggested_stage', 'suggested_closed_reason', 'suggested_rule'];
        $query = JobPosting::select($columns)->with([
            'company', 'latestVerdict',
            'latestAssessment' => fn (Relation $q) => $q->select([
                'job_assessments.id', 'job_assessments.job_posting_id', 'status', 'run_requested_at',
                'job_assessments.updated_at',
            ]),
        ])->withCount([
            'mailMessages as replies_waiting' => fn (Builder $q) => $q->whereIn('status', [MailStatus::Waiting, MailStatus::Queued]),
            'mailMessages as replies_to_review' => fn (Builder $q) => $q->whereNotNull('suggested_stage')->whereNull('suggestion_handled_at'),
        ]);

        if ($request->query('view') === 'skipped') {
            return Inertia::render('Board', [
                'view' => 'skipped',
                'skipped' => $this->finished($query->whereNotNull('skip_reason')->latest()->get()->toBase()
                    ->map($this->card(...))),
                'closedReasons' => array_column(ClosedReason::cases(), 'value'),
            ]);
        }

        $jobs = $query->whereNull('skip_reason')->latest('stage_changed_at')->get()->groupBy(fn (JobPosting $j) => $j->stage->value);
        $lanes = [];
        foreach (Stage::cases() as $stage) {
            $cards = ($jobs->get($stage->value)?->toBase() ?? new Collection)->map($this->card(...));
            // Jobs with working hours outside the owner's window go to the bottom of the Inbox.
            $lanes[$stage->value] = $this->finished($stage === Stage::Inbox
                ? $cards->sortBy(fn (array $c) => [$c['outside_hours'], $this->rank($c), -$this->sortScore($c)])
                : $cards);
        }

        return Inertia::render('Board', [
            'view' => 'board',
            'lanes' => $lanes,
            'skipped_count' => JobPosting::whereNotNull('skip_reason')->count(),
            'recheck' => Rechecks::summary(),
            'closedReasons' => array_column(ClosedReason::cases(), 'value'),
        ]);
    }

    /**
     * Inertia looks through every value of an array for props of its own kinds, which for a full board takes longer
     * than making the cards. It leaves objects alone.
     *
     * @param  Collection<int, array<string, mixed>>  $cards
     * @return list<object>
     */
    private function finished(Collection $cards): array
    {
        return array_values($cards->map(fn (array $card) => (object) $card)->all());
    }

    /** Points a priority country adds when ranking, as if the fit were that much higher. */
    private const PRIORITY_POINTS = 10;

    /** @param  array<string, mixed>  $card */
    private function sortScore(array $card): int
    {
        return ($card['fit_score'] ?? -1) + ($card['priority'] ? self::PRIORITY_POINTS : 0);
    }

    /**
     * Assessed jobs by eligibility; not yet assessed ones last.
     *
     * @param  array<string, mixed>  $card
     */
    private function rank(array $card): int
    {
        return Eligibility::tryFrom((string) $card['eligibility'])?->rank() ?? PHP_INT_MAX;
    }

    /** @return array{rule: string, from: string}|null */
    private function autoMove(JobPosting $job): ?array
    {
        $rule = $job->movedByRule();
        $old = $job->stage_changed_at->lt(now()->subHours(self::AUTO_MARK_HOURS));
        if ($rule === null || $job->stage_before === null || $old) {
            return null;
        }

        return ['rule' => $this->rules->label($rule), 'from' => $job->stage_before->value];
    }

    /** @return array<string, mixed> */
    private function card(JobPosting $job): array
    {
        $a = $job->latestVerdict; // stays on the card while a new check is under way
        $data = $a?->data; // once: every look at it reads the whole JSON again

        return [
            'id' => $job->id,
            'title' => $job->title,
            'company' => $job->company?->name,
            'location' => $job->location_text,
            'source' => $job->source,
            'eligibility' => $a?->eligibility?->value,
            'fit_score' => $a?->fit_score,
            'fit' => $data['fit'] ?? null,
            'remote_policy_type' => $data['remote_policy']['type'] ?? null,
            'assessment_status' => $job->latestAssessment?->status->value,
            'running' => (bool) $job->latestAssessment?->isRunning($this->paused),
            'days_in_stage' => (int) $job->stage_changed_at->diffInDays(now()),
            'step' => $job->step?->value,
            'closed_reason' => $job->closed_reason?->value,
            'posting_closed' => $job->posting_closed_at !== null,
            'skip_reason' => $job->skip_reason?->value,
            'eligibility_reason' => $data['location']['reason'] ?? $data['eligibility']['reason'] ?? null,
            'priority' => (bool) ($data['location']['priority'] ?? false),
            'outside_hours' => (bool) ($data['location']['timezone_mismatch'] ?? false),
            'distance_km' => $data['location']['distance_km'] ?? null,
            'quote' => $data['eligibility']['quote'] ?? null,
            'auto_move' => $this->autoMove($job),
            'suggestion' => $job->suggested_stage === null || $job->suggested_rule === null ? null : [
                'stage' => $job->suggested_stage->value,
                'closed_reason' => $job->suggested_closed_reason?->value,
                'rule' => $this->rules->label($job->suggested_rule),
            ],
            'reminder' => $this->rules->needsReminder($job),
            'reply' => match (true) {
                $job->replies_to_review > 0 => 'review',
                $job->replies_waiting > 0 => 'waiting',
                default => null,
            },
        ];
    }
}
