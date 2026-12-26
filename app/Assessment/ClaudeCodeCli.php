<?php

namespace App\Assessment;

use App\Models\AppSetting;
use Carbon\CarbonInterval;
use Closure;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

/**
 * Runs the Claude Code command-line program on this machine, signed in with the owner's subscription (no API key).
 * It runs headless with only this app's MCP tools: no shell, files or web, since posting text is untrusted.
 */
class ClaudeCodeCli
{
    /** Seconds one run may take before it is stopped. */
    public const TIMEOUT = 1200;

    /** The program to run: the path from the settings, else `claude` on the PATH, else the usual install places. */
    public function binary(): ?string
    {
        $configured = AppSetting::current()->claude_cli_path;
        if (filled($configured)) {
            return $this->runs($configured) ? $configured : null;
        }

        $onPath = (new ExecutableFinder)->find('claude');
        if ($onPath !== null) {
            return $onPath;
        }

        $home = getenv('HOME') ?: ($_SERVER['HOME'] ?? null) ?: getenv('USERPROFILE');
        if (! $home) {
            return null;
        }
        $claude = windows_os() ? 'claude.exe' : 'claude';
        foreach (["{$home}/.local/bin/{$claude}", "{$home}/.claude/local/{$claude}"] as $path) {
            if ($this->runs($path)) {
                return $path;
            }
        }

        // The copy inside an editor extension (VS Code, Cursor...): the newest version wins.
        $bundled = [];
        foreach (['.vscode', '.vscode-server', '.cursor', '.windsurf'] as $editor) {
            $extension = "{$home}/{$editor}/extensions/anthropic.claude-code-*";
            $bundled = [...$bundled, ...(glob("{$extension}/resources/native-binary/{$claude}") ?: [])];
        }
        $bundled = array_values(array_filter($bundled, $this->runs(...)));
        usort($bundled, fn (string $a, string $b) => strnatcmp($b, $a));

        return $bundled[0] ?? null;
    }

    /** Windows has no such mark on a file, and PHP then says no to claude.cmd, which is what npm installs. */
    private function runs(string $path): bool
    {
        return is_file($path) && (windows_os() || is_executable($path));
    }

    /**
     * Runs one prompt with this app's tools to the end. Returns null on success, otherwise what went wrong, in a line
     * the owner can act on.
     *
     * @throws AiPaused
     */
    public function run(string $prompt, ?string $model = null): ?string
    {
        return $this->execute($prompt, $model, ['--allowedTools', 'mcp__jobs-tracker'], self::TIMEOUT)['error'];
    }

    /**
     * Asks one question without any tools.
     *
     * @param  Closure|null  $eachSecond  called while Claude Code works; it ends the work by throwing something
     * @return array{error: string|null, text: string|null}
     *
     * @throws AiPaused
     */
    public function ask(string $prompt, string $system, ?string $model = null, int $timeout = 120,
        ?Closure $eachSecond = null): array
    {
        // Through a file, as the prompt goes through the input: Windows cuts a long command line off without a word.
        $file = $this->folder().'/system-'.Str::ulid().'.md';
        File::put($file, $system);
        try {
            return $this->execute($prompt, $model, ['--system-prompt-file', $file], $timeout, $eachSecond);
        } finally {
            File::delete($file);
        }
    }

    /** An empty folder of its own to run in, so no project's CLAUDE.md or settings are picked up. */
    private function folder(): string
    {
        $dir = storage_path('app/claude-code');
        File::ensureDirectoryExists($dir);

        return $dir;
    }

    /**
     * @param  list<string>  $options
     * @return array{error: string|null, text: string|null}
     *
     * @throws AiPaused
     */
    private function execute(string $prompt, ?string $model, array $options, int $timeout,
        ?Closure $eachSecond = null): array
    {
        AiUse::ensureNotPaused();
        $binary = $this->binary();
        if ($binary === null) {
            return ['text' => null, 'error' => filled(AppSetting::current()->claude_cli_path)
                ? 'The Claude Code path in Claude settings does not point to a program.'
                : 'Claude Code was not found on this computer. Install it, or set its path in Claude settings.'];
        }

        $servers = in_array('--allowedTools', $options, true)
            ? ['jobs-tracker' => [
                'command' => PHP_BINARY,
                'args' => [base_path('artisan'), 'mcp:start', 'jobs-tracker'],
            ]]
            : (object) [];
        $command = [
            $binary, '-p',
            '--mcp-config', json_encode(['mcpServers' => $servers], JSON_THROW_ON_ERROR),
            '--strict-mcp-config',
            '--tools', '',
            ...$options,
            '--setting-sources', 'project',
            '--no-session-persistence',
            '--output-format', 'json',
        ];
        if (filled($model)) {
            array_push($command, '--model', $model);
        }

        try {
            $process = Process::path($this->folder())->timeout($timeout)->input($prompt)->start($command);
            while ($process->running()) {
                try {
                    AiUse::ensureNotPaused();
                    $eachSecond && $eachSecond();
                } catch (Throwable $e) {
                    $process->stop(5); // the owner paused AI use, say: end the run now, not in 20 minutes
                    throw $e;
                }
                $process->ensureNotTimedOut();
                Sleep::for(1)->second();
            }
            $result = $process->wait();
        } catch (ProcessTimedOutException) {
            $limit = CarbonInterval::seconds($timeout)->cascade()->forHumans();

            return ['error' => "Claude Code took longer than {$limit} and was stopped.", 'text' => null];
        }
        $out = json_decode($result->output(), true);

        if (is_array($out) && ! ($out['is_error'] ?? false) && $result->successful()) {
            return ['error' => null, 'text' => is_string($out['result'] ?? null) ? $out['result'] : null];
        }
        $reason = is_array($out) && filled($out['result'] ?? null)
            ? $out['result']
            : (trim($result->errorOutput()) ?: trim($result->output()));

        return [
            'error' => 'Claude Code stopped: '.str($reason ?: 'exit code '.$result->exitCode())->squish()->limit(300),
            'text' => null,
        ];
    }
}
