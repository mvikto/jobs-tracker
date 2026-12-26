<?php

use App\Assessment\AiUse;
use App\Assessment\ClaudeGateway;
use App\Clippy\Clippy;
use App\Enums\AssessmentMode;
use App\Jobs\AnswerClippy;
use App\Models\AppSetting;
use App\Models\ClippyMessage;
use App\Models\Company;
use App\Models\JobPosting;
use App\Models\User;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Queue::fake();
    AppSetting::current()->update([
        'claude_api_key' => 'sk-ant-test',
        'assessment_mode' => AssessmentMode::Api,
        'default_model' => 'claude-haiku-5-5',
    ]);
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    $this->answer = fn () => app()->call([new AnswerClippy(ClippyMessage::latest('id')->first()->id), 'handle']);
});

it('is for signed-in owners only', function () {
    auth()->logout();

    $this->getJson('/clippy')->assertUnauthorized();
    $this->postJson('/clippy', ['text' => 'hi'])->assertUnauthorized();
});

it('asks Claude nothing until the owner writes', function () {
    $this->mock(ClaudeGateway::class)->shouldReceive('chat')->never();

    $this->get('/cv')->assertInertia(fn (Assert $page) => $page->where('clippy', true));
    $this->getJson('/clippy')->assertOk()->assertExactJson(['messages' => [], 'unavailable' => null]);

    Queue::assertNothingPushed();
});

it('answers on its own queue, with the board and the conversation so far', function () {
    $company = Company::findOrCreateByName('Acme');
    JobPosting::create(['description' => 'long text', 'title' => 'Senior PHP Engineer', 'company_id' => $company->id]);
    $seen = [];
    $this->mock(ClaudeGateway::class)->shouldReceive('chat')->twice()
        ->andReturnUsing(function (string $key, string $model, string $system, array $messages) use (&$seen) {
            $seen = compact('key', 'model', 'system', 'messages');

            return ['stop_reason' => 'end_turn', 'text' => ' Hello! '];
        });

    $this->postJson('/clippy', ['text' => 'Hi'])->assertOk()
        ->assertJsonPath('messages.0.text', 'Hi')->assertJsonPath('messages.1.status', 'pending');
    Queue::assertPushedOn('chat', AnswerClippy::class);
    ($this->answer)();
    $this->getJson('/clippy')->assertJsonPath('messages.1.text', 'Hello!')->assertJsonPath('messages.1.status', 'done');

    $this->postJson('/clippy', ['text' => 'Which job first?'])->assertOk();
    ($this->answer)();

    expect($seen['key'])->toBe('sk-ant-test')->and($seen['model'])->toBe('claude-haiku-5-5')
        ->and($seen['system'])->toContain('Senior PHP Engineer | Acme')->not->toContain('long text')
        ->and($seen['messages'])->toBe([
            ['role' => 'user', 'content' => 'Hi'],
            ['role' => 'assistant', 'content' => 'Hello!'],
            ['role' => 'user', 'content' => 'Which job first?'],
        ]);
});

it('says so when Claude declines or sends nothing', function (string $stop, ?string $text, string $shown) {
    $this->mock(ClaudeGateway::class)->shouldReceive('chat')->andReturn(['stop_reason' => $stop, 'text' => $text]);
    $this->postJson('/clippy', ['text' => 'Hi']);

    ($this->answer)();

    $this->getJson('/clippy')->assertJsonPath('messages.1.status', 'failed')->assertJsonPath('messages.1.text', $shown);
    expect(Clippy::conversation($this->user, PHP_INT_MAX))->toBe([['role' => 'user', 'content' => 'Hi']]);
})->with([
    ['refusal', null, 'Claude declined to answer that.'],
    ['max_tokens', null, 'Claude sent an empty answer.'],
]);

it('stays quiet while AI use is paused', function () {
    AiUse::pause();

    $this->postJson('/clippy', ['text' => 'Hi'])->assertJsonValidationErrors(['text' => AiUse::PAUSED_MESSAGE]);

    expect(ClippyMessage::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('asks for a key when there is none', function () {
    AppSetting::current()->update(['claude_api_key' => null]);

    $this->postJson('/clippy', ['text' => 'Hi'])->assertJsonValidationErrors('text');
    $this->getJson('/clippy')->assertJsonPath('unavailable', Clippy::unavailable());
});

it('answers one message at a time', function () {
    $this->postJson('/clippy', ['text' => 'Hi'])->assertOk();
    $this->postJson('/clippy', ['text' => 'Hello?'])->assertJsonValidationErrors('text');

    $this->travel(16)->minutes(); // its worker is gone: the owner may ask again
    $this->getJson('/clippy')->assertJsonPath('messages.1.status', 'failed');
    $this->postJson('/clippy', ['text' => 'Hello?'])->assertOk();
});

it('uses Claude Code without any tools in Claude Code mode', function () {
    AppSetting::current()->update(['assessment_mode' => AssessmentMode::ClaudeCode, 'claude_cli_path' => PHP_BINARY]);
    Process::fake(['*' => Process::result('{"result":"Hello from Claude Code"}')]);
    $this->postJson('/clippy', ['text' => 'Hi']);

    ($this->answer)();

    expect(ClippyMessage::latest('id')->first()->text)->toBe('Hello from Claude Code');
    Process::assertRan(fn ($p) => in_array('--system-prompt', $p->command, true)
        && ! in_array('--allowedTools', $p->command, true)
        && in_array('{"mcpServers":{}}', $p->command, true));
});

it('keeps each chat to its owner and clears it', function () {
    $other = User::factory()->create();
    ClippyMessage::create(['user_id' => $other->id, 'role' => 'user', 'status' => 'done', 'text' => 'private']);
    $this->postJson('/clippy', ['text' => 'mine'])->assertDontSee('private');

    $this->deleteJson('/clippy')->assertOk()->assertJsonPath('messages', []);

    expect(ClippyMessage::sole()->text)->toBe('private');
});

it('can be hidden and shown', function () {
    $this->patch('/clippy', ['enabled' => false])->assertRedirect();
    expect(AppSetting::current()->clippy_enabled)->toBeFalse();
    $this->get('/cv')->assertInertia(fn (Assert $page) => $page->where('clippy', false));

    $this->patch('/clippy', ['enabled' => true]);
    expect(AppSetting::current()->clippy_enabled)->toBeTrue();
});
