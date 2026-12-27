<?php

namespace App\Support\ApacheReview;

use Closure;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * `claude -p` (development, staging): the machine's own Claude login, no tool, no MCP server, no saved session, a
 * spending cap per run, the review's system prompt and JSON schema. Run from an empty folder, so no project file or
 * CLAUDE.md is read. The account the queue worker runs as must be logged in to Claude Code.
 */
class ClaudeCliReviewer implements Reviewer
{
    /** @var Closure(list<string>, string): array{0: int, 1: string, 2: string} */
    private Closure $run;

    /** @param  (Closure(list<string>, string): array{0: int, 1: string, 2: string})|null  $run  command, stdin → [exit, stdout, stderr] */
    public function __construct(?Closure $run = null)
    {
        $this->run = $run ?? function (array $command, string $stdin): array {
            $cwd = storage_path('app/ai');
            if (! is_dir($cwd)) {
                mkdir($cwd, 0700, true);
            }
            $process = new Process($command, $cwd, null, $stdin, (float) config('discover.ai.timeout'));
            $process->run();

            return [$process->getExitCode() ?? 1, $process->getOutput(), $process->getErrorOutput()];
        };
    }

    public function review(string $system, array $schema, string $input): ReviewResult
    {
        [$exit, $stdout, $stderr] = ($this->run)([
            (string) config('discover.ai.claude_bin'), '-p',
            '--model', (string) config('discover.ai.model'),
            '--effort', (string) config('discover.ai.effort'),
            '--output-format', 'json',
            '--json-schema', json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            '--system-prompt', $system,
            '--tools', '',
            '--strict-mcp-config',
            '--no-session-persistence',
            '--setting-sources', '',
            '--max-budget-usd', (string) config('discover.ai.max_budget_usd'),
        ], $input);

        $out = json_decode($stdout, true);
        if ($exit !== 0 || ! is_array($out) || ($out['is_error'] ?? false) === true) {
            $why = is_array($out) && is_string($out['result'] ?? null) ? $out['result'] : trim($stderr ?: $stdout);
            throw new RuntimeException('claude -p : '.mb_substr($why ?: "code de sortie {$exit}", 0, 500));
        }
        $data = $out['structured_output'] ?? (is_string($out['result'] ?? null) ? json_decode($out['result'], true) : null);
        if (! is_array($data)) {
            throw new RuntimeException('claude -p : réponse sans JSON structuré');
        }
        $usage = is_array($out['usage'] ?? null) ? $out['usage'] : [];
        $models = is_array($out['modelUsage'] ?? null) ? array_keys($out['modelUsage']) : [];

        return new ReviewResult($data, (string) ($models[0] ?? config('discover.ai.model')), [
            'input_tokens' => (int) ($usage['input_tokens'] ?? 0) + (int) ($usage['cache_creation_input_tokens'] ?? 0) + (int) ($usage['cache_read_input_tokens'] ?? 0),
            'output_tokens' => (int) ($usage['output_tokens'] ?? 0),
            'cost_usd' => is_numeric($out['total_cost_usd'] ?? null) ? round((float) $out['total_cost_usd'], 6) : null,
        ]);
    }
}
