<?php

namespace App\Support\ApacheReview;

use RuntimeException;

/**
 * The model's answer is checked before it is stored or offered for download: known severities and categories only,
 * bounded text, and a proposed file may only replace a file that was sent (never a path the model made up, such as a
 * cron file), so what an admin downloads is always a replacement for a file they have.
 */
final class ReviewValidator
{
    private const MAX_FINDINGS = 200;

    private const MAX_FILE_BYTES = 512 * 1024;

    /**
     * @param  list<string>  $sentPaths
     * @return array{summary: string, findings: list<array<string, mixed>>, proposed_files: list<array<string, mixed>>}
     */
    public static function clean(array $data, array $sentPaths): array
    {
        if (! is_string($data['summary'] ?? null) || trim($data['summary']) === '') {
            throw new RuntimeException('Réponse du modèle illisible : pas de résumé');
        }
        $text = fn (mixed $value, int $max) => is_string($value) ? mb_substr(trim($value), 0, $max) : null;

        $findings = [];
        foreach (is_array($data['findings'] ?? null) ? $data['findings'] : [] as $finding) {
            $row = is_array($finding) ? [
                'severity' => in_array($finding['severity'] ?? null, ReviewPrompt::SEVERITIES, true) ? $finding['severity'] : null,
                'category' => in_array($finding['category'] ?? null, ReviewPrompt::CATEGORIES, true) ? $finding['category'] : null,
                'file' => $text($finding['file'] ?? null, 1024),
                'line' => is_int($finding['line'] ?? null) && $finding['line'] > 0 ? $finding['line'] : null,
                'title' => $text($finding['title'] ?? null, 300),
                'explanation' => $text($finding['explanation'] ?? null, 4000),
                'recommendation' => $text($finding['recommendation'] ?? null, 4000),
            ] : [];
            if ($row !== [] && ! in_array(null, array_diff_key($row, ['line' => true]), true)) {
                $findings[] = $row;
            }
        }
        usort($findings, fn ($a, $b) => array_search($a['severity'], ReviewPrompt::SEVERITIES, true) <=> array_search($b['severity'], ReviewPrompt::SEVERITIES, true));

        $files = [];
        foreach (is_array($data['proposed_files'] ?? null) ? $data['proposed_files'] : [] as $file) {
            if (! is_array($file) || ! in_array($file['path'] ?? null, $sentPaths, true) || ! is_string($file['content'] ?? null)
                || strlen($file['content']) > self::MAX_FILE_BYTES || isset($files[$file['path']])) {
                continue;
            }
            $changes = array_values(array_filter(array_map(fn ($c) => $text($c, 500), is_array($file['changes'] ?? null) ? $file['changes'] : [])));
            $files[$file['path']] = ['path' => $file['path'], 'content' => $file['content'], 'changes' => array_slice($changes, 0, 100)];
        }

        return ['summary' => $text($data['summary'], 4000), 'findings' => array_slice($findings, 0, self::MAX_FINDINGS), 'proposed_files' => array_values($files)];
    }
}
