<?php

namespace App\Filament\Resources\Servers\Tables;

use App\Filament\Resources\Servers\Actions\ApproveIpAction;
use App\Filament\Resources\Servers\Actions\GenerateEnrollmentTokenAction;
use App\Filament\Resources\Servers\Actions\PackageHistoryAction;
use App\Filament\Resources\Servers\Actions\TagServersBulkAction;
use App\Filament\Resources\Servers\Actions\UpgradeAgentAction;
use App\Filament\Resources\Servers\RelationManagers\PhpRelationManager;
use App\Filament\Resources\Servers\Schemas\ServerStatus;
use App\Models\Client;
use App\Models\Server;
use App\Models\ServerPhpVersion;
use App\Models\ServerUpdate;
use App\Models\Tag;
use App\Support\AgentRelease;
use App\Support\DisplaySettings;
use App\Support\FirewallStatus;
use App\Support\PhpVersions;
use App\Support\SshStatus;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Support\Enums\IconPosition;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ServersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['phpVersions', 'phpUpdates', 'tags', 'apacheUpdate', 'client']))
            // The manual order (admins, the same for everyone); a header sort is only temporary.
            ->defaultSort('sort_order')
            ->reorderable('sort_order', fn () => auth()->user()?->isAdmin() === true)
            ->columns([
                TextColumn::make('name')
                    ->label('Nom')
                    ->description(fn (Server $record) => $record->fqdn ?? $record->hostname)
                    ->searchable(['name', 'hostname', 'fqdn'])
                    ->sortable(),
                TextColumn::make('slug')
                    ->label('Slug')
                    ->searchable()
                    ->sortable()
                    ->copyable()
                    ->description(fn (Server $record) => $record->isSlugLocked() ? null : 'non figé')
                    ->placeholder('—'),
                TextColumn::make('client.name')
                    ->label('Client')
                    ->searchable()
                    ->sortable()
                    ->toggleable()
                    ->placeholder('—'),
                TextColumn::make('tags.name')
                    ->label('Tags')
                    ->badge()
                    ->color(fn (Server $record, string $state) => $record->tags->firstWhere('name', $state)?->color ?? 'gray')
                    ->placeholder('—'),
                TextColumn::make('primary_ip')
                    ->label('Adresse')
                    ->sortable(['primary_ip'])
                    // IPv4 (or the manual address), then the primary IPv6 an agent 0.10 reports.
                    ->state(fn (Server $record) => array_values(array_filter([$record->effectiveAddress(), $record->primary_ipv6])))
                    ->listWithLineBreaks()
                    ->description(fn (Server $record) => match (true) {
                        filled($record->connect_address) => 'manuelle',
                        $record->ipChangePending() => "IP changée, à valider (validée : {$record->approved_ip})",
                        default => null,
                    })
                    ->color(fn (Server $record) => blank($record->connect_address) && $record->ipChangePending() ? 'warning' : null)
                    ->searchable(['primary_ip', 'primary_ipv6', 'connect_address'])
                    ->copyable()
                    ->placeholder('—'),
                TextColumn::make('ansible')
                    ->label('Ansible')
                    ->badge()
                    ->state(fn (Server $record) => Server::ANSIBLE_STATES[$record->ansibleState()])
                    ->color(fn (Server $record) => match ($record->ansibleState()) {
                        'included' => 'success',
                        'ip_pending' => 'warning',
                        'no_address' => 'danger',
                        default => 'gray',
                    })
                    ->tooltip(fn (Server $record) => match ($record->ansibleState()) {
                        'included' => 'Dans l’inventaire Ansible, joint à '.$record->trustedAddress()
                            .($record->connect_port ? ':'.$record->connect_port : ''),
                        'excluded' => 'Exclu par un admin (fiche du serveur > Modifier)',
                        'ip_pending' => 'L’agent signale une nouvelle IP : à valider avant qu’Ansible s’y connecte',
                        'no_address' => 'Aucune adresse connue : saisir une adresse de connexion',
                        default => 'Serveur en attente ou révoqué',
                    }),
                TextColumn::make('updates')
                    ->label('Mises à jour')
                    ->sortable(query: fn (Builder $query, string $direction) => $query->orderBy('updates_count', $direction))
                    ->badge()
                    ->state(fn (Server $record) => self::updatesLabel($record))
                    ->description(fn (Server $record) => $record->reboot_required ? 'redémarrage requis' : null)
                    ->color(fn (Server $record) => self::updatesColor($record))
                    ->tooltip(fn (Server $record) => self::updatesTooltip($record)),
                TextColumn::make('firewall')
                    ->label('Pare-feu')
                    ->badge()
                    ->state(fn (Server $record) => FirewallStatus::badge($record->firewall_engines)['label'])
                    ->color(fn (Server $record) => FirewallStatus::badge($record->firewall_engines)['color'])
                    ->tooltip(fn (Server $record) => match (FirewallStatus::protects($record->firewall_engines)) {
                        null => 'Pas encore déterminé : il faut un inventaire avec la section réseau (agent 0.5 ou plus récent)',
                        false => 'Aucune règle ne filtre le trafic entrant (UFW, nftables, iptables). '
                            .(($note = FirewallStatus::dockerNote($record->docker_version)) ? $note.'. ' : '')
                            .'Le pare-feu de l’hébergeur n’est pas visible d’ici.',
                        true => 'Filtre le trafic entrant',
                    }),
                TextColumn::make('ssh_version')
                    ->action(PackageHistoryAction::make('openssh'))
                    ->icon('heroicon-m-clock')
                    ->iconPosition(IconPosition::After)
                    ->label('OpenSSH')
                    ->badge()
                    ->placeholder('—')
                    ->color(fn (Server $record) => SshStatus::pqBadge($record->ssh_pq_kex)['color'])
                    ->description(fn (Server $record) => match ($record->ssh_pq_kex) {
                        true => 'post-quantique',
                        false => 'pas post-quantique',
                        null => null,
                    })
                    ->tooltip(fn (Server $record) => match ($record->ssh_pq_kex) {
                        null => 'Pas encore déterminé : il faut un inventaire avec la section ssh (agent 0.8 ou plus récent)',
                        false => 'N’offre pas d’échange de clés hybride post-quantique (mlkem768x25519 ou sntrup761x25519)',
                        true => 'Offre un échange de clés hybride post-quantique',
                    }),
                TextColumn::make('php')
                    ->action(PackageHistoryAction::make('php'))
                    ->icon('heroicon-m-clock')
                    ->iconPosition(IconPosition::After)
                    ->label('PHP')
                    // By the oldest installed branch (8.1 before 8.3): the one that ends its support first.
                    ->sortable(query: fn (Builder $query, string $direction) => $query->orderBy(
                        ServerPhpVersion::query()->selectRaw('min(branch)')->whereColumn('server_php_versions.server_id', 'servers.id'),
                        $direction,
                    ))
                    ->badge()
                    ->listWithLineBreaks()
                    // The package version, as for Apache.
                    ->state(fn (Server $record) => $record->phpVersions->sortBy('id')->map->displayVersion()->values()->all())
                    ->color(fn (string $state, Server $record) => self::phpColor($record,
                        $record->phpVersions->first(fn (ServerPhpVersion $row) => $row->displayVersion() === $state)))
                    ->tooltip(fn (Server $record) => self::phpTooltip($record))
                    ->placeholder('—'),
                TextColumn::make('os')->label('Système')->toggleable()->sortable()->placeholder('—'),
                TextColumn::make('apache')
                    ->action(PackageHistoryAction::make('apache'))
                    ->icon('heroicon-m-clock')
                    ->iconPosition(IconPosition::After)
                    ->label('Apache')
                    // The package version tells whether Ubuntu's patches are in; `apache2 -v` alone does not.
                    ->state(fn (Server $record) => $record->apache_package_version ?: $record->apache_version)
                    ->color(fn (Server $record) => self::apacheColor($record))
                    ->tooltip(fn (Server $record) => self::apacheTooltip($record))
                    ->sortable(query: fn (Builder $query, string $direction) => $query
                        ->orderBy('apache_package_version', $direction)->orderBy('apache_version', $direction))
                    ->toggleable()
                    ->placeholder('—'),
                TextColumn::make('sites_count')->label('Sites')->counts('sites')->sortable(),
                TextColumn::make('databases_count')->label('Bases')->counts('databases')->sortable(),
                TextColumn::make('agent_version')
                    ->label('Agent')
                    // As numbers (agent_version_rank): 0.10.0 after 0.9.1.
                    ->sortable(query: fn (Builder $query, string $direction) => $query->orderBy('agent_version_rank', $direction))
                    ->formatStateUsing(fn (string $state) => AgentRelease::describe($state))
                    ->color(fn (?string $state) => AgentRelease::isOutdated($state) ? 'warning' : null)
                    ->tooltip(fn (?string $state) => AgentRelease::isOutdated($state) ? 'Voir comment mettre à jour' : null)
                    ->action(UpgradeAgentAction::make())
                    ->disabledClick(fn (?string $state) => ! AgentRelease::isOutdated($state))
                    ->placeholder('—'),
                TextColumn::make('last_seen_at')->label('Dernier envoi')->since()->sortable()->placeholder('jamais'),
                TextColumn::make('status')
                    ->label('État')
                    ->sortable()
                    ->badge()
                    ->state(fn (Server $record) => ServerStatus::label($record))
                    ->color(fn (Server $record) => ServerStatus::color($record)),
            ])
            ->filters([
                SelectFilter::make('status')->label('État')->options([
                    Server::STATUS_ACTIVE => 'Actif',
                    Server::STATUS_PENDING => 'En attente',
                    Server::STATUS_REVOKED => 'Révoqué',
                ]),
                SelectFilter::make('client')
                    ->label('Client')
                    ->relationship('client', 'name')
                    ->preload()
                    ->visible(fn () => Client::query()->exists()),
                SelectFilter::make('tags')
                    ->label('Tag')
                    ->relationship('tags', 'name')
                    ->multiple()
                    ->preload()
                    ->visible(fn () => Tag::query()->exists()),
                Filter::make('security_updates')
                    ->label('Mises à jour de sécurité')
                    ->toggle()
                    ->query(fn (Builder $query) => $query->where('security_updates_count', '>', 0)),
                Filter::make('no_firewall')
                    ->label('Sans pare-feu')
                    ->toggle()
                    ->query(function (Builder $query) {
                        $query->whereNotNull('firewall_engines');
                        foreach (['ufw', 'nftables', 'iptables', 'iptables_legacy'] as $engine) {
                            $query->whereJsonDoesntContain('firewall_engines', $engine);
                        }
                    }),
                Filter::make('ssh_without_pq_kex')
                    ->label('SSH sans KEX post-quantique')
                    ->toggle()
                    ->query(fn (Builder $query) => $query->where('ssh_pq_kex', false)),
                Filter::make('php_eol')
                    ->label('PHP obsolète')
                    ->toggle()
                    ->query(fn (Builder $query) => $query->whereHas('phpVersions',
                        fn (Builder $q) => $q->where('supported_until', '<', PhpVersions::eolBefore()))),
                Filter::make('php_ending')
                    ->label('PHP : fin de support < '.PhpVersions::warningMonths().' mois')
                    ->toggle()
                    ->query(fn (Builder $query) => $query->whereHas('phpVersions', fn (Builder $q) => $q
                        ->where('supported_until', '>=', PhpVersions::eolBefore())
                        ->where('supported_until', '<', PhpVersions::endingBefore()))),
                Filter::make('docker_images_behind')
                    ->label('Conteneurs Docker pas à jour')
                    ->toggle()
                    ->query(fn (Builder $query) => $query->whereHas('dockerContainers', fn (Builder $q) => $q->imageBehind())),
                Filter::make('reboot_required')
                    ->label('Redémarrage requis')
                    ->toggle()
                    ->query(fn (Builder $query) => $query->where('reboot_required', true)),
            ])
            // First: the table is wider than most screens, actions after the columns end up out of sight.
            ->recordActionsPosition(RecordActionsPosition::BeforeColumns)
            ->recordActions([
                PackageHistoryAction::make()->iconButton()->tooltip('Historique des paquets'),
                // Icons with a tooltip: in front of the name, labels would push the columns away.
                ViewAction::make()->iconButton()->tooltip('Afficher'),
                EditAction::make()->iconButton()->tooltip('Modifier'),
                GenerateEnrollmentTokenAction::make()->iconButton()->tooltip('Jeton d’enrôlement'),
                ApproveIpAction::make()->iconButton()->tooltip('Valider la nouvelle IP'),
            ])
            ->toolbarActions([
                TagServersBulkAction::attach(),
                TagServersBulkAction::detach(),
            ]);
    }

    /** The pending apache2 upgrade, unless the agent already reports its candidate as installed. */
    private static function pendingApache(Server $server): ?ServerUpdate
    {
        $update = $server->apacheUpdate;

        return $update !== null && $update->candidate_version !== $server->apache_package_version ? $update : null;
    }

    /** Red for a security upgrade of apache2, orange for any other one, nothing when up to date. */
    public static function apacheColor(Server $server): ?string
    {
        $update = self::pendingApache($server);

        return $update === null ? null : ($update->security ? 'danger' : 'warning');
    }

    public static function apacheTooltip(Server $server): ?string
    {
        $update = self::pendingApache($server);

        return $update === null ? null
            : "Mise à jour disponible : {$update->candidate_version}".($update->security ? ' (sécurité)' : '');
    }

    /**
     * The worst of the branch's support (red once over, orange when near) and of its pending upgrade (red for a
     * security one, orange for any other); the tooltip tells which.
     */
    public static function phpColor(Server $server, ?ServerPhpVersion $php): string
    {
        $support = PhpVersions::STATUSES[$php?->supportStatus() ?? 'unknown']['color'];
        $update = $php === null ? null : $server->phpUpdateFor($php);

        return match (true) {
            $support === 'danger', $update?->security === true => 'danger',
            $update !== null => 'warning',
            default => $support,
        };
    }

    /** « 8.1 : obsolète, terminé le … · 8.3 : supportée, …, mise à jour disponible : … », one part per branch. */
    public static function phpTooltip(Server $server): ?string
    {
        if ($server->phpVersions->isEmpty()) {
            return 'Aucune version de PHP connue (pas de paquet PHP, ou agent antérieur à 0.5)';
        }

        return $server->phpVersions->sortBy('id')->map(function (ServerPhpVersion $row) use ($server) {
            $update = $server->phpUpdateFor($row);

            return $row->branch.' : '
                .PhpVersions::STATUSES[$row->supportStatus()]['label'].', '
                .PhpRelationManager::supportText($row)
                .($update === null ? '' : ", mise à jour disponible : {$update->candidate_version}".($update->security ? ' (sécurité)' : ''));
        })->implode(' · ');
    }

    /**
     * « inconnu », « à jour », « N » or « N dont M sécu »; a stale figure carries the cache date; upgrades held
     * back by Ubuntu's phased rollout follow as « + P progressive(s) » (not pending, so the colour ignores them).
     */
    public static function updatesLabel(Server $server): string
    {
        $state = $server->updatesState();
        if ($state === 'unknown') {
            return 'inconnu';
        }
        $total = (int) $server->updates_count;
        $security = (int) $server->security_updates_count;
        $text = match (true) {
            $total === 0 => 'à jour',
            $security > 0 => "{$total} dont {$security} sécu",
            default => (string) $total,
        };
        if ($state === 'stale' && $total === 0 && filled($server->updates_error)) {
            return 'inconnu (erreur)';
        }
        if ($state === 'stale') {
            $text .= $server->apt_cache_updated_at
                ? ' (au '.$server->apt_cache_updated_at->copy()->timezone(DisplaySettings::timezone())->format('d/m').')'
                : ' (date inconnue)';
        }
        $phased = (int) $server->phased_updates_count;
        if ($phased > 0) {
            $text .= " + {$phased} ".($phased === 1 ? 'progressive' : 'progressives');
        }

        return $text;
    }

    public static function updatesColor(Server $server): string
    {
        $state = $server->updatesState();
        $total = (int) $server->updates_count;

        return match (true) {
            $state === 'unknown' => 'gray',
            $total === 0 => $state === 'ok' ? 'success' : 'gray',
            (int) $server->security_updates_count > 0 => 'danger',
            default => 'warning',
        };
    }

    public static function updatesTooltip(Server $server): string
    {
        $parts = [];
        $parts[] = match (true) {
            $server->updatesState() === 'unknown' => 'Aucun relevé valide reçu',
            $server->apt_cache_updated_at === null => 'Cache APT : date inconnue',
            default => 'Cache APT mis à jour '.$server->apt_cache_updated_at->diffForHumans(),
        };
        if (filled($server->updates_error)) {
            $parts[] = 'Erreur : '.$server->updates_error;
        }
        if (($phased = (int) $server->phased_updates_count) > 0 && $server->updatesState() !== 'unknown') {
            $parts[] = $phased === 1
                ? '1 mise à jour en diffusion progressive Ubuntu : APT l’installera plus tard'
                : "{$phased} mises à jour en diffusion progressive Ubuntu : APT les installera plus tard";
        }
        if ($server->updatesState() === 'stale') {
            $parts[] = 'Chiffres peut-être périmés';
        }
        if ($server->reboot_required) {
            $parts[] = 'Redémarrage requis';
        }

        return implode(' · ', $parts);
    }
}
