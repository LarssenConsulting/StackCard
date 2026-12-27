<?php

namespace App\Support\ApacheReview;

use App\Models\Server;

/**
 * What the model is given: the server, its modules, then every config file Apache loads, in load order, from the
 * latest valid `apache` section (agent ≥ 0.11). Files too large to send are named, so the model knows they exist.
 */
final class ReviewInput
{
    /** @param  list<string>  $paths  the files sent, the only paths a proposed file may carry */
    private function __construct(public readonly string $text, public readonly array $paths, public readonly string $sha256) {}

    /** Null when no file is known (agent before 0.11, or its last apache section had none). */
    public static function for(Server $server): ?self
    {
        $data = $server->latestValidSection('apache')?->data;
        $files = is_array($data['files'] ?? null) ? $data['files'] : [];
        $sent = array_values(array_filter($files, fn ($f) => is_array($f) && is_string($f['path'] ?? null) && is_string($f['content'] ?? null)));
        if ($sent === []) {
            return null;
        }
        $skipped = array_filter($files, fn ($f) => is_array($f) && is_string($f['path'] ?? null) && ($f['too_large'] ?? false) === true);
        $php = $server->phpVersions()->orderBy('id')->pluck('php_version')->filter()->implode(', ');

        $lines = [
            "Serveur : {$server->name}".($server->os ? " ({$server->os})" : '')
                .', '.($server->apache_version ?: 'Apache')
                .($server->apache_package_version ? " (paquet {$server->apache_package_version})" : '')
                .($php !== '' ? ", PHP {$php}" : '').'.',
        ];
        if (is_array($data['modules'] ?? null) && $data['modules'] !== []) {
            $lines[] = 'Modules chargés : '.implode(' ', array_filter($data['modules'], 'is_string')).'.';
        }
        foreach ($skipped as $file) {
            $lines[] = "Fichier chargé mais non envoyé : {$file['path']} (".((int) ($file['size'] ?? 0)).' octets) : trop volumineux, non envoyé.';
        }
        foreach ($sent as $file) {
            $lines[] = '';
            $lines[] = "===== {$file['path']} =====";
            $lines[] = rtrim($file['content'], "\n");
        }
        $text = implode("\n", $lines)."\n";

        return new self($text, array_column($sent, 'path'), hash('sha256', $text));
    }
}
