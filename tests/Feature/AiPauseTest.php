<?php

use App\Assessment\AiPaused;
use App\Assessment\AiUse;
use App\Assessment\Assessments;
use App\Assessment\ClaudeCodeCli;
use App\Assessment\ClaudeGateway;
use App\Enums\AssessmentMode;
use App\Enums\AssessmentStatus;
use App\Enums\MailStatus;
use App\Jobs\AssessJobPosting;
use App\Jobs\ClassifyReply;
use App\Jobs\ExtractCv;
use App\Jobs\RunClaudeCodeCheck;
use App\Jobs\RunClaudeCodeReplies;
use App\Jobs\SuggestKeywords;
use App\Mail\Replies;
use App\Mcp\Servers\JobsTrackerServer;
use App\Mcp\Tools\ListWaitingJobs;
use App\Models\AppSetting;
use App\Models\CvVersion;
use App\Models\JobAssessment;
use App\Models\JobPosting;
use App\Models\MailMessage;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Process\FakeInvokedProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Profile::current()->update(['residence_country' => 'RS', 'citizenships' => ['RS'], 'cv_text' => 'PHP developer']);
    AppSetting::current()->update(['claude_api_key' => 'sk-ant-test', 'assessment_mode' => AssessmentMode::Api]);
    $this->actingAs(User::factory()->create());
});

$verdict = ['stop_reason' => 'end_turn', 'data' => null];

it('is for signed-in owners only', function () {
    auth()->logout();

    $this->put('/ai-use', ['paused' => true])->assertRedirect('/login');
    expect(AiUse::paused())->toBeFalse();
});

it('pauses and resumes from the button, and tells every page', function () {
    $this->put('/ai-use', ['paused' => true])->assertRedirect();
    expect(AppSetting::current()->ai_paused_at)->not->toBeNull();
    $this->get('/cv')->assertInertia(fn (Assert $page) => $page->where('activity.paused', true));

    $this->put('/ai-use', ['paused' => false])->assertRedirect();
    expect(AppSetting::current()->ai_paused_at)->toBeNull();
    $this->get('/cv')->assertInertia(fn (Assert $page) => $page->where('activity.paused', false));
});

it('holds a queued check while paused and runs it once after the resume', function () use ($verdict) {
    config(['queue.default' => 'database']);
    $gateway = $this->mock(ClaudeGateway::class);
    $gateway->shouldReceive('structured')->never();
    $work = fn () => $this->artisan('queue:work', ['--stop-when-empty' => true]);

    $a = Assessments::queue(JobPosting::create(['description' => 'Senior PHP']));
    AiUse::pause();
    $work();
    expect($a->fresh()->status)->toBe(AssessmentStatus::Queued)
        ->and($a->fresh()->error)->toBeNull()
        ->and($a->fresh()->called_at)->toBeNull();

    $this->mock(ClaudeGateway::class)->shouldReceive('structured')->once()->andReturn($verdict);
    expect(AiUse::resume())->toBe(1);
    $work();
    expect($a->fresh()->status)->toBe(AssessmentStatus::Done);
});

it('pays once for a check that is on the queue twice', function () use ($verdict) {
    config(['queue.default' => 'database']);
    $this->mock(ClaudeGateway::class)->shouldReceive('structured')->once()->andReturn($verdict);

    $a = Assessments::queue(JobPosting::create(['description' => 'Senior PHP']));
    AiUse::pause();
    AiUse::resume(); // before the worker got to it: queued a second time
    $this->artisan('queue:work', ['--stop-when-empty' => true]);

    expect($a->fresh()->status)->toBe(AssessmentStatus::Done);
});

it('leaves a check queued when the pause comes just before the call', function () {
    $this->mock(ClaudeGateway::class)->shouldReceive('structured')->once()->andThrow(new AiPaused);
    Queue::fake();
    $a = Assessments::queue(JobPosting::create(['description' => 'Senior PHP']));

    app()->call([new AssessJobPosting($a->id), 'handle']);

    expect($a->fresh()->status)->toBe(AssessmentStatus::Queued)->and($a->fresh()->called_at)->toBeNull();
});

it('refuses every call that spends tokens at the gateway itself', function () {
    Process::fake();
    AiUse::pause();

    expect(fn () => (new ClaudeGateway)->structured('sk', 'claude-haiku-5-5', 'low', 's', 'u', []))
        ->toThrow(AiPaused::class)
        ->and(fn () => (new ClaudeGateway)->chat('sk', 'claude-haiku-5-5', 's', []))->toThrow(AiPaused::class)
        ->and(fn () => (new ClaudeCodeCli)->run('check'))->toThrow(AiPaused::class);
    Process::assertNothingRan();
});

it('holds replies, the unread CV and its keywords, and starts them again on resume', function () {
    Queue::fake();
    $this->mock(ClaudeGateway::class)->shouldReceive('structured')->andThrow(new AiPaused);
    $reply = MailMessage::factory()->create(['status' => MailStatus::Queued]);
    $unread = CvVersion::create(['number' => 1, 'label' => 'EN', 'text' => 'PHP']);
    $unread->activate();
    $this->travel(-1)->days();
    CvVersion::create(['number' => 2, 'label' => 'old, never read', 'text' => 'PHP']);
    $this->travelBack();
    AiUse::pause();

    app()->call([new ClassifyReply($reply->id), 'handle']);
    app()->call([new ExtractCv($unread->id), 'handle']);
    expect($reply->fresh()->status)->toBe(MailStatus::Queued)->and($unread->fresh()->details)->toBeNull();

    expect(AiUse::resume())->toBe(2);
    Queue::assertPushed(ClassifyReply::class, fn ($job) => $job->mailMessageId === $reply->id);
    Queue::assertPushed(ExtractCv::class, 1);
    Queue::assertPushed(ExtractCv::class, fn ($job) => $job->cvVersionId === $unread->id && $job->onlyIfUnread);
    Queue::assertNotPushed(SuggestKeywords::class);
});

it('adds new jobs while paused without checking them', function () {
    $this->mock(ClaudeGateway::class)->shouldReceive('structured')->never();
    AiUse::pause();

    $this->post('/jobs', ['text' => 'Senior PHP developer, remote.'])->assertRedirect();

    expect(JobAssessment::sole()->status)->toBe(AssessmentStatus::Queued);
});

it('starts nothing the owner asks for while paused, and says why', function (string $url, array $data) {
    Queue::fake();
    $job = JobPosting::create(['description' => 'Senior PHP']);
    $cv = CvVersion::create(['number' => 1, 'label' => 'EN', 'text' => 'PHP', 'details' => ['skills' => []]]);
    $cv->activate();
    AiUse::pause();

    $this->from('/board')->post(str_replace('{job}', (string) $job->id, $url), $data)->assertRedirect()
        ->assertInertiaFlash('toast.message', AiUse::PAUSED_MESSAGE);

    Queue::assertNothingPushed();
    expect(JobAssessment::count())->toBe(0);
})->with([
    'check again' => ['/jobs/{job}/recheck', ['model' => 'recheck']],
    'check now' => ['/jobs/{job}/check-now', []],
    'all waiting jobs' => ['/settings/claude/check-waiting', []],
    'sort replies' => ['/replies/sort', []],
    'keywords' => ['/job-profile/keyword-suggestions', []],
]);

it('starts again what was held for a CV that is not the active one', function () {
    Queue::fake();
    $this->mock(ClaudeGateway::class)->shouldReceive('structured')->andThrow(new AiPaused);
    CvVersion::create([
        'number' => 1, 'label' => 'active', 'text' => 'PHP', 'details' => ['skills' => []], 'keyword_suggestions' => [],
    ])->activate();
    $other = CvVersion::create(['number' => 2, 'label' => 'saved before the pause', 'text' => 'PHP']);
    $this->travel(1)->minutes();
    AiUse::pause();
    $this->travel(1)->minutes();

    app()->call([new ExtractCv($other->id), 'handle']);
    AiUse::resume();

    Queue::assertPushed(ExtractCv::class, fn ($job) => $job->cvVersionId === $other->id);
});

it('picks keywords once for a CV that is on the queue twice', function () {
    $this->mock(ClaudeGateway::class)->shouldReceive('structured')->never();
    $cv = CvVersion::create(['number' => 1, 'label' => 'EN', 'text' => 'PHP', 'details' => ['skills' => []],
        'keyword_suggestions' => ['must_have' => []]]);

    app()->call([new SuggestKeywords($cv->id, true), 'handle']);
});

it('counts only what really starts when it resumes', function () {
    Queue::fake();
    Assessments::queue(JobPosting::create(['description' => 'over the limit']))
        ->update(['error' => AssessJobPosting::DAILY_LIMIT]);
    Assessments::queue(JobPosting::create(['description' => 'held']));
    AiUse::pause();

    expect(AiUse::resume())->toBe(1);
});

describe('in Claude Code mode', function () {
    beforeEach(function () {
        AppSetting::current()->update([
            'assessment_mode' => AssessmentMode::ClaudeCode, 'claude_cli_path' => PHP_BINARY,
        ]);
    });

    it('starts only the runs that were asked for, with their own model', function () {
        Queue::fake();
        $asked = Assessments::queue(JobPosting::create(['description' => 'asked for']));
        $idle = Assessments::queue(JobPosting::create(['description' => 'waits for Check now']));
        AiUse::pause();
        Assessments::runInClaudeCode([$asked->id], 'claude-opus-5-5');
        $reply = MailMessage::factory()->create(['status' => MailStatus::Waiting]);
        Replies::sortInClaudeCode();
        Queue::assertNothingPushed();
        expect($asked->fresh()->isRunning())->toBeFalse()->and($reply->fresh()->toRow(null)['running'])->toBeFalse();

        expect(AiUse::resume())->toBe(2);

        Queue::assertPushed(RunClaudeCodeCheck::class, 1);
        Queue::assertPushed(RunClaudeCodeCheck::class,
            fn ($job) => $job->assessmentIds === [$asked->id] && $job->model === 'claude-opus-5-5');
        Queue::assertPushed(RunClaudeCodeReplies::class, 1);
        expect($asked->fresh()->isRunning())->toBeTrue()->and($idle->fresh()->run_requested_at)->toBeNull();
    });

    it('stops a run that is under way, and keeps its jobs for the resume', function () {
        Sleep::fake();
        $run = Mockery::mock(FakeInvokedProcess::class)->makePartial();
        $run->shouldReceive('running')->andReturn(true);
        $run->shouldReceive('ensureNotTimedOut');
        $run->shouldReceive('stop')->once(); // the program itself, not only our waiting for it
        Process::shouldReceive('path->timeout->input->start')->once()->andReturn($run);
        Sleep::whenFakingSleep(fn () => AiUse::pause()); // the owner presses pause during the run
        $a = Assessments::queue(JobPosting::create(['description' => 'Laravel role']));
        $a->update(['run_requested_at' => now()]);

        app()->call([new RunClaudeCodeCheck([$a->id]), 'handle']);

        Sleep::assertSleptTimes(1);
        expect($a->fresh()->run_requested_at)->not->toBeNull()
            ->and($a->fresh()->error)->toBeNull()
            ->and($a->fresh()->status)->toBe(AssessmentStatus::Waiting);
    });

    it('lets a run that is not paused finish', function () {
        Sleep::fake();
        Process::fake(['*' => Process::describe()->output('{"result":"ok"}')->iterations(3)]);

        expect((new ClaudeCodeCli)->run('check'))->toBeNull();
        Sleep::assertSleptTimes(3);
    });

    it('tells a Claude Code session to stop', function () {
        Assessments::queue(JobPosting::create(['description' => 'Secret posting text']));
        AiUse::pause();

        JobsTrackerServer::tool(ListWaitingJobs::class)->assertHasErrors()
            ->assertSee('AI use is paused')->assertDontSee('Secret posting text');
    });
});
