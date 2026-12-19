<?php

namespace App\Filament\Resources\Servers\Schemas;

use App\Filament\Resources\Servers\Actions\PackageHistoryAction;
use App\Models\Server;
use App\Models\ServerPhpVersion;
use App\Models\ServerUpdate;
use App\Support\AgentRelease;
use App\Support\DisplaySettings;
use App\Support\FirewallStatus;
use App\Support\PhpVersions;
use App\Support\SshStatus;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ServerInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(3)
            ->components([
                Section::make('Identité')
                    ->schema([
                        TextEntry::make('name')->label('Nom'),
                        TextEntry::make('slug')->label('Slug')->copyable()->placeholder('—'),
                        TextEntry::make('slug_state')
                            ->label('État du slug')
                            ->badge()
                            ->color('warning')
                            ->state('non figé')
                            ->visible(fn (Server $record) => ! $record->isSlugLocked()),
                        TextEntry::make('tags.name')
                            ->label('Tags')
                            ->badge()
                            ->color(fn (Server $record, string $state) => $record->tags->firstWhere('name', $state)?->color ?? 'gray')
                            ->placeholder('—'),
                        TextEntry::make('connect_address')->label('Adresse de connexion')->placeholder('—')->copyable(),
                        TextEntry::make('connect_port')->label('Port SSH')->placeholder('—'),
                        TextEntry::make('ansible_state')
                            ->label('Inventaire Ansible')
                            ->badge()
                            ->color('gray')
                            ->state('exclu')
                            ->visible(fn (Server $record) => $record->ansible_excluded),
                        TextEntry::make('hostname')->label('Hostname')->placeholder('—'),
                        TextEntry::make('fqdn')->label('FQDN')->placeholder('—')->copyable(),
                        TextEntry::make('primary_ip')->label('IP principale')->placeholder('—')->copyable(),
                        TextEntry::make('primary_ipv6')
                            ->label('IPv6 principale')
                            ->placeholder('—')
                            ->helperText(fn (Server $record) => $record->primary_ipv6 === null ? 'Aucune route IPv6, ou agent antérieur à 0.10' : null)
                            ->copyable(),
                        TextEntry::make('approved_ip')
                            ->label('IP validée pour Ansible')
                            ->placeholder('—')
                            ->color(fn (Server $record) => $record->ipChangePending() ? 'warning' : null)
                            ->helperText(fn (Server $record) => $record->ipChangePending()
                                ? 'L’agent signale une autre IP : Ansible ignore ce serveur (sauf adresse de connexion manuelle) tant qu’un admin ne l’a pas validée.'
                                : null),
                        TextEntry::make('ips.address')->label('Toutes les IP')->listWithLineBreaks()->placeholder('—'),
                    ]),
                Section::make('Système')
                    ->schema([
                        TextEntry::make('os')->label('Système')->placeholder('—'),
                        TextEntry::make('kernel')
                            ->hintAction(PackageHistoryAction::make('kernel')->iconButton())->label('Noyau')->placeholder('—'),
                        TextEntry::make('virtualization')->label('Virtualisation')->placeholder('—'),
                        TextEntry::make('apache_version')
                            ->hintAction(PackageHistoryAction::make('apache')->iconButton())
                            ->label('Apache')
                            ->placeholder('—')
                            // The Debian revision tells whether Ubuntu's patches are applied; 2.4.58 alone does not.
                            ->state(fn (Server $record) => match (true) {
                                blank($record->apache_package_version) => $record->apache_version,
                                blank($record->apache_version) => "paquet {$record->apache_package_version}",
                                default => "{$record->apache_version} (paquet {$record->apache_package_version})",
                            })
                            ->helperText(fn (Server $record) => self::apacheUpdateHelp($record)),
                        TextEntry::make('mysql_version')
                            ->hintAction(PackageHistoryAction::make('mysql')->iconButton())->label('MySQL / MariaDB')->placeholder('—'),
                        TextEntry::make('docker_version')
                            ->hintAction(PackageHistoryAction::make('docker')->iconButton())->label('Docker')->placeholder('—')
                            ->helperText(fn (Server $record) => self::dockerImagesHelp($record)),
                        TextEntry::make('ssh_version')
                            ->hintAction(PackageHistoryAction::make('openssh')->iconButton())
                            ->label('OpenSSH')
                            ->badge()
                            ->color(fn (Server $record) => SshStatus::pqBadge($record->ssh_pq_kex)['color'])
                            ->placeholder('—')
                            ->helperText(fn (Server $record) => self::sshHelp($record)),
                        TextEntry::make('php')
                            ->hintAction(PackageHistoryAction::make('php')->iconButton())
                            ->label('PHP')
                            ->badge()
                            ->listWithLineBreaks()
                            ->state(fn (Server $record) => $record->phpVersions->sortBy('id')->map(self::phpLabel(...))->values()->all())
                            ->color(fn (string $state, Server $record) => PhpVersions::STATUSES[
                                $record->phpVersions->first(fn (ServerPhpVersion $row) => self::phpLabel($row) === $state)
                                    ?->supportStatus() ?? 'unknown']['color'])
                            ->placeholder('—')
                            ->helperText(fn (Server $record) => self::phpHelp($record)),
                        TextEntry::make('firewall_engines')
                            ->hintAction(PackageHistoryAction::make('firewall')->iconButton())
                            ->label('Pare-feu')
                            ->badge()
                            ->state(fn (Server $record) => FirewallStatus::badge($record->firewall_engines)['label'])
                            ->color(fn (Server $record) => FirewallStatus::badge($record->firewall_engines)['color'])
                            ->helperText(fn (Server $record) => self::firewallHelp($record)),
                    ]),
                Section::make('Agent')
                    ->schema([
                        TextEntry::make('status')
                            ->label('État')
                            ->badge()
                            ->state(fn (Server $record) => ServerStatus::label($record))
                            ->color(fn (Server $record) => ServerStatus::color($record)),
                        TextEntry::make('last_seen_at')->label('Dernier envoi')->since()->placeholder('jamais'),
                        TextEntry::make('last_source_ip')->label('IP source du dernier envoi')->placeholder('—'),
                        TextEntry::make('agent_version')
                            ->label('Version de l’agent')
                            ->formatStateUsing(fn (string $state) => AgentRelease::describe($state))
                            ->color(fn (?string $state) => AgentRelease::isOutdated($state) ? 'warning' : null)
                            ->placeholder('—'),
                        TextEntry::make('enrollment')
                            ->label('Jeton d’enrôlement')
                            ->state(fn (Server $record) => ($token = $record->pendingEnrollmentToken())
                                ? 'En attente, expire le '.DisplaySettings::formatDateTime($token->expires_at, ' à ')
                                : null)
                            ->placeholder(fn (Server $record) => $record->status === Server::STATUS_ACTIVE
                                ? 'Utilisé, agent enrôlé'
                                : 'Aucun jeton valide'),
                        TextEntry::make('machine_id')->label('machine-id')->placeholder('—'),
                    ]),
                TextEntry::make('notes')->label('Notes')->placeholder('—')->columnSpanFull(),
            ]);
    }

    /** « 8.3.6 (paquet 8.3.6-0ubuntu0.24.04.2) », as for Apache; the short version or the branch when that is all we know. */
    private static function phpLabel(ServerPhpVersion $php): string
    {
        return match (true) {
            blank($php->package_version) => $php->displayVersion(),
            blank($php->php_version) => "{$php->branch} (paquet {$php->package_version})",
            default => "{$php->php_version} (paquet {$php->package_version})",
        };
    }

    /** Pending upgrades, then the worst support state of the installed branches, detailed in the « PHP » tab. */
    private static function phpHelp(Server $record): ?string
    {
        $statuses = $record->phpVersions->map->supportStatus();
        if ($statuses->isEmpty()) {
            return null;
        }
        $summary = match (true) {
            $statuses->contains('eol') => 'Une branche n’est plus corrigée',
            $statuses->contains('ending') => 'Fin de support dans moins de '.PhpVersions::warningMonths().' mois',
            $statuses->contains('unknown') => 'Fin de support inconnue pour une branche',
            default => 'Toutes les branches sont corrigées',
        };

        $updates = $record->phpVersions->sortBy('id')
            ->map(fn (ServerPhpVersion $row) => $record->phpUpdateFor($row))
            ->filter()
            ->map(fn (ServerUpdate $update) => "Mise à jour disponible : {$update->candidate_version}".($update->security ? ' (sécurité)' : ''));

        return $updates->push($summary, 'Détail dans l’onglet « PHP »')->implode(' · ');
    }

    /**
     * « Mise à jour disponible : 2.4.58-1ubuntu8.6 (sécurité) » from the last known APT data, else nothing.
     * The APT rows can be older than the packages section (apt_updates in error): an upgrade already
     * installed is not offered again.
     */
    private static function apacheUpdateHelp(Server $record): ?string
    {
        $update = $record->updates()->where('package', 'apache2')->first();
        if ($update === null || $update->candidate_version === $record->apache_package_version) {
            return null;
        }

        return "Mise à jour disponible : {$update->candidate_version}".($update->security ? ' (sécurité)' : '');
    }

    /** Containers whose image is behind its tag on the registry, detailed in the « Conteneurs Docker » tab. */
    private static function dockerImagesHelp(Server $record): ?string
    {
        $behind = $record->dockerContainers()->imageBehind()->count();

        return $behind === 0 ? null
            : $behind.' conteneur'.($behind > 1 ? 's' : '').' sur une image dépassée · Détail dans l’onglet « Conteneurs Docker »';
    }

    /** Post-quantum key exchange, detailed (with RSA use) in the « SSH » tab. */
    private static function sshHelp(Server $record): string
    {
        if ($record->ssh_pq_kex === null) {
            return 'Non déterminé : il faut un inventaire avec la section ssh (agent 0.8 ou plus récent)';
        }

        return implode(' · ', [
            SshStatus::pqBadge($record->ssh_pq_kex)['label'],
            'Détail dans l’onglet « SSH »',
        ]);
    }

    /** UFW state and policies, and what the badge does not show. */
    private static function firewallHelp(Server $record): ?string
    {
        $parts = [];
        $parts[] = match ($record->ufw_status) {
            'active' => "UFW actif · entrant {$record->ufw_default_incoming}, sortant {$record->ufw_default_outgoing}, routé {$record->ufw_default_routed} · journalisation {$record->ufw_logging}",
            'inactive' => 'UFW inactif',
            null => null,
            default => "UFW : {$record->ufw_status}",
        };
        $protects = FirewallStatus::protects($record->firewall_engines);
        if ($protects === null) {
            $parts[] = 'Moteurs non déterminés : il faut un inventaire avec la section réseau (agent 0.5 ou plus récent)';
        } elseif ($protects === false) {
            $parts[] = 'Rien ne filtre le trafic entrant vers la machine';
            $parts[] = FirewallStatus::dockerNote($record->docker_version);
        }
        $parts[] = 'Détail dans l’onglet « Pare-feu »';

        return implode(' · ', array_filter($parts));
    }
}
