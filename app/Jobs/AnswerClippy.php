<?php

namespace App\Jobs;

use Anthropic\Core\Exceptions\AnthropicException;
use App\Assessment\AiPaused;
use App\Assessment\ClaudeCodeCli;
use App\Assessment\ClaudeGateway;
use App\Clippy\Clippy;
use App\Clippy\PageCoder;
use App\Enums\AssessmentMode;
use App\Models\AppSetting;
use App\Models\ClippyMessage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Writes one answer of Clippy. On its own queue, so a chat never waits behind a long run of job checks. */
class AnswerClippy implements ShouldQueue
{
    use Queueable;

    public const QUEUE = 'chat';

    public int $tries = 1;

    /** A short call and a long one, which for a big change to a page takes minutes. */
    public int $timeout = 840;

    private const DECLINED = 'Claude declined to answer that.';

    private const NOT_HERE = 'I leave this page alone, so that you can always switch my changes off here. '
        .'Open the page you want changed and ask me there.';

    private const UNFINISHED = 'That change did not come out whole, so I left the page as it is. '
        .'Ask me again, maybe for less at once.';

    private const TOO_LONG = 'That change got too long to finish, so I left the page as it is. '
        .'Ask me for a simpler version.';

    public function __construct(public int $messageId)
    {
        $this->onQueue(self::QUEUE);
    }

    public function handle(ClaudeGateway $gateway, ClaudeCodeCli $cli): void
    {
        $answer = ClippyMessage::with('user')->find($this->messageId);
        if ($answer === null || $answer->user === null || $answer->status !== ClippyMessage::PENDING) {
            return; // the chat was cleared meanwhile
        }
        if ($why = Clippy::unavailable()) {
            $this->finish($answer, null, $why);

            return;
        }
        $answer->update(['status' => ClippyMessage::ANSWERING]);

        try {
            [$text, $error] = $this->talk($answer, $gateway, $cli);
            $reply = Clippy::reply((string) $text);
            if ($error === null && $reply['wants_change']) {
                if ($answer->page === null) {
                    $this->finish($answer, self::NOT_HERE, null);

                    return;
                }
                $answer->update(['text' => $reply['say']]); // shown while the change is being written
                [$text, $error] = $this->change($answer, $gateway, $cli);
                $this->finish($answer, $text, $error);

                return;
            }
            $this->finish($answer, $reply['say'], $error);
        } catch (AiPaused|AnthropicException $e) {
            $this->finish($answer, null, $e->getMessage());
        }
    }

    /**
     * What Clippy says, knowing the board.
     *
     * @return array{string|null, string|null} the answer, and what went wrong
     */
    private function talk(ClippyMessage $answer, ClaudeGateway $gateway, ClaudeCodeCli $cli): array
    {
        $settings = AppSetting::current();
        if ($settings->assessment_mode === AssessmentMode::ClaudeCode) {
            $asked = Clippy::transcript($answer->user, $answer->id);
            $result = $cli->ask($asked, Clippy::system(), $settings->default_model);

            return [$result['text'], $result['error']];
        }
        $result = $gateway->chat((string) $settings->claude_api_key, $settings->default_model,
            Clippy::system(), Clippy::conversation($answer->user, $answer->id), Clippy::schema());

        return [$result['text'], $result['stop_reason'] === 'refusal' ? self::DECLINED : null];
    }

    /**
     * What Clippy writes for the page. A call of its own: it must not see the board, see PageCoder.
     *
     * @return array{string|null, string|null} the line for the owner, and what went wrong
     */
    private function change(ClippyMessage $answer, ClaudeGateway $gateway, ClaudeCodeCli $cli): array
    {
        $settings = AppSetting::current();
        $input = PageCoder::input($answer);
        if ($settings->assessment_mode === AssessmentMode::ClaudeCode) {
            $system = PageCoder::SYSTEM."\n\nAnswer only with a JSON object that matches this JSON schema:\n"
                .json_encode(PageCoder::schema(), JSON_THROW_ON_ERROR);
            $result = $cli->ask($input, $system, $settings->default_model, 600);
            if ($result['error'] !== null) {
                return [null, $result['error']];
            }
            $data = Clippy::json((string) $result['text']);
        } else {
            $result = $gateway->structured((string) $settings->claude_api_key, $settings->default_model, 'medium',
                PageCoder::SYSTEM, $input, PageCoder::schema(), PageCoder::MAX_TOKENS);
            // Cut off half-way, code would do something else than was meant.
            if (in_array($result['stop_reason'], ['refusal', 'max_tokens'], true)) {
                return [null, $result['stop_reason'] === 'refusal' ? self::DECLINED : self::TOO_LONG];
            }
            $data = $result['stop_reason'] === 'end_turn' ? $result['data'] : null;
        }
        $said = PageCoder::save($answer, $data);

        return $said === null ? [null, self::UNFINISHED] : [$said, null];
    }

    public function failed(?Throwable $e): void
    {
        $answer = ClippyMessage::find($this->messageId);
        if ($answer?->isOpen()) {
            $this->finish($answer, null, $e?->getMessage() ?: 'The answer stopped.');
        }
    }

    private function finish(ClippyMessage $answer, ?string $text, ?string $error): void
    {
        $ok = $error === null && filled($text);
        $answer->update([
            'status' => $ok ? ClippyMessage::DONE : ClippyMessage::FAILED,
            'text' => $ok ? trim((string) $text) : mb_substr($error ?? 'Claude sent an empty answer.', 0, 500),
            'outline' => null, // only needed for writing the answer
        ]);
    }
}
