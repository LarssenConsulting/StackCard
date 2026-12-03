<?php

namespace App\Filament\Resources\Servers\RelationManagers;

use App\Models\Server;
use App\Models\ServerSection;
use App\Support\DisplaySettings;
use App\Support\SshStatus;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

/**
 * « SSH » tab: OpenSSH version, post-quantum key exchange, RSA use and the effective crypto settings from
 * the latest valid `ssh` section (agent 0.8), then the host keys. RSA user keys are counted from the
 * `persistence` section. The rows come from an agent, not the database.
 */
class SshRelationManager extends RelationManager
{
    protected static string $relationship = 'sections';

    protected static ?string $title = 'SSH';

    /** Algorithm lists shown in the header, in this order. */
    private const LISTS = [
        'kexalgorithms' => 'Échange de clés',
        'hostkeyalgorithms' => 'Clés hôte',
        'pubkeyacceptedalgorithms' => 'Clés utilisateur acceptées',
        'ciphers' => 'Chiffrements',
        'macs' => 'MAC',
    ];

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        $server = $this->getOwnerRecord();

        return $table
            ->heading('Clés hôte')
            ->description(fn () => new HtmlString(view('filament.server-ssh.summary', self::summaryData($server))->render()))
            ->emptyStateHeading(fn () => self::emptyLabel($server))
            ->emptyStateIcon('heroicon-o-key')
            ->paginated(false)
            // Array rows, not models: the relation manager's default row action expects a model.
            ->recordAction(null)
            ->recordUrl(null)
            ->records(fn () => self::keyed(self::hostKeyRows($server)))
            ->columns([
                TextColumn::make('path')->label('Fichier')->fontFamily('mono'),
                TextColumn::make('type')
                    ->label('Type')
                    ->badge()
                    ->color(fn (string $state) => match (true) {
                        SshStatus::isPqSignature($state) => 'success',
                        SshStatus::isRsa($state) => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('bits')->label('Taille')->placeholder('—')->suffix(' bits'),
                TextColumn::make('fingerprint')->label('Empreinte')->fontFamily('mono')->wrap(),
            ]);
    }

    /** What the tab header shows; the view escapes every string. */
    public static function summaryData(Server $server): array
    {
        $data = $server->latestValidSection('ssh')?->data;
        $config = is_array($data['config'] ?? null) ? $data['config'] : null;
        $latest = self::latestSsh($server);
        $summary = SshStatus::summary(is_array($data) ? $data : null);

        $lists = [];
        foreach (self::LISTS as $key => $label) {
            $values = SshStatus::strings($config[$key] ?? null);
            if ($values !== []) {
                $lists[] = ['label' => $label, 'values' => array_map(fn (string $value) => [
                    'name' => $value,
                    'tone' => match (true) {
                        SshStatus::isPq($value), SshStatus::isPqSignature($value) => 'pq',
                        SshStatus::isRsa($value) => 'rsa',
                        default => null,
                    },
                ], $values)];
            }
        }

        return [
            'version' => $summary['ssh_version'],
            'build' => is_string($data['build'] ?? null) ? $data['build'] : null,
            'openssl' => is_string($data['openssl'] ?? null) ? $data['openssl'] : null,
            'pq' => SshStatus::pqBadge($summary['ssh_pq_kex']),
            'pqOffered' => array_values(array_filter(SshStatus::strings($config['kexalgorithms'] ?? null), [SshStatus::class, 'isPq'])),
            'rsaHostKeys' => SshStatus::rsaHostKeys($data['host_keys'] ?? null),
            'pqHostKeys' => SshStatus::pqHostKeyTypes($data['host_keys'] ?? null),
            'rsaUserAccepted' => $config === null ? null
                : array_filter(SshStatus::strings($config['pubkeyacceptedalgorithms'] ?? null), [SshStatus::class, 'isRsa']) !== [],
            'rsaAuthorizedKeys' => self::rsaAuthorizedKeys($server),
            'rootLogin' => self::first($config, 'permitrootlogin'),
            'passwordAuth' => self::first($config, 'passwordauthentication'),
            'lists' => $lists,
            'collectedAt' => $latest?->collected_at ? DisplaySettings::formatDateTime($latest->collected_at) : null,
            'error' => self::errorOf($latest),
        ];
    }

    /**
     * Host keys of the latest valid `ssh` section, or null when none was received or the config was not read.
     *
     * @return list<array{path: string, type: string, bits: ?int, fingerprint: string}>|null
     */
    public static function hostKeyRows(Server $server): ?array
    {
        $keys = $server->latestValidSection('ssh')?->data['host_keys'] ?? null;
        if (! is_array($keys)) {
            return null;
        }

        $rows = [];
        foreach ($keys as $key) {
            if (! is_array($key) || ! is_string($key['type'] ?? null)) {
                continue; // malformed agent entry: skipped, never fatal
            }
            $rows[] = [
                'path' => is_string($key['path'] ?? null) ? $key['path'] : '',
                'type' => $key['type'],
                'bits' => is_int($key['bits'] ?? null) ? $key['bits'] : null,
                'fingerprint' => is_string($key['fingerprint'] ?? null) ? $key['fingerprint'] : '',
            ];
        }

        return $rows;
    }

    /** RSA keys in the authorized_keys files (persistence section), null when not known. */
    private static function rsaAuthorizedKeys(Server $server): ?int
    {
        $keys = $server->latestValidSection('persistence')?->data['authorized_keys'] ?? null;
        if (! is_array($keys)) {
            return null;
        }

        return count(array_filter($keys, fn ($key) => is_array($key) && is_string($key['type'] ?? null)
            && str_starts_with($key['type'], 'ssh-rsa')));
    }

    private static function first(?array $config, string $key): ?string
    {
        return SshStatus::strings($config[$key] ?? null)[0] ?? null;
    }

    private static function latestSsh(Server $server): ?ServerSection
    {
        return $server->sections()->where('section', 'ssh')->orderByDesc('id')->first();
    }

    private static function errorOf(?ServerSection $section): ?string
    {
        if ($section === null) {
            return null;
        }
        if (filled($section->error)) {
            return $section->error === 'not_installed' ? 'Pas de serveur OpenSSH (sshd) sur ce serveur' : (string) $section->error;
        }
        $messages = [];
        foreach ((array) $section->source_errors as $name => $message) {
            if (is_string($message) && $message !== '') {
                $messages[] = "{$name} : {$message}";
            }
        }

        return $messages === [] ? null : implode(' · ', $messages);
    }

    private static function emptyLabel(Server $server): string
    {
        $latest = self::latestSsh($server);

        return match (true) {
            $latest === null => 'Pas encore remonté par l’agent (agent 0.8 ou plus récent)',
            $latest->error === 'not_installed' => 'Pas de serveur OpenSSH sur ce serveur',
            self::hostKeyRows($server) === null => 'Configuration de sshd non lue à la dernière collecte',
            default => 'Aucune clé hôte lue',
        };
    }

    /** Each row with the unique `key` Filament asks of array records. */
    private static function keyed(?array $rows): array
    {
        $found = [];
        foreach ($rows ?? [] as $index => $row) {
            $found[$index] = ['key' => (string) $index, ...$row];
        }

        return $found;
    }
}
