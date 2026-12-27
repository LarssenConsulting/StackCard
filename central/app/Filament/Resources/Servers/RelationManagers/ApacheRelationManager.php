<?php

namespace App\Filament\Resources\Servers\RelationManagers;

use App\Filament\Resources\Servers\Tables\ServersTable;
use App\Jobs\RunApacheConfigReview;
use App\Models\ApacheConfigReview;
use App\Models\Server;
use App\Support\ApacheReview\ReviewInput;
use App\Support\DisplaySettings;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

/**
 * « Apache » tab: version, modules and the config files Apache loads (latest `apache` section, agent 0.11), then the
 * AI reviews of that configuration. Admins alone start one: it costs and sends the configuration to the AI provider.
 */
class ApacheRelationManager extends RelationManager
{
    protected static string $relationship = 'apacheConfigReviews';

    protected static ?string $title = 'Apache';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        $server = $this->getOwnerRecord();

        return $table
            ->heading('Analyses IA de la configuration')
            ->description(fn () => new HtmlString(view('filament.server-apache.summary', self::summaryData($server))->render()))
            ->defaultSort('created_at', 'desc')
            ->poll(fn () => $server->apacheConfigReviews()->active()->exists() ? '5s' : null)
            ->emptyStateHeading('Aucune analyse')
            ->emptyStateDescription('« Check configuration » fait relire cette configuration par une IA : constats, corrections et fichiers corrigés à télécharger.')
            ->emptyStateIcon('heroicon-o-sparkles')
            ->recordAction('view')
            ->columns([
                TextColumn::make('created_at')
                    ->label('Lancée le')
                    ->dateTime()
                    ->description(fn (ApacheConfigReview $record) => $record->user?->name),
                TextColumn::make('status')
                    ->label('État')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => ApacheConfigReview::STATUSES[$state]['label'] ?? $state)
                    ->color(fn (string $state) => ApacheConfigReview::STATUSES[$state]['color'] ?? 'gray')
                    ->description(fn (ApacheConfigReview $record) => $record->status === 'failed' ? mb_strimwidth((string) $record->error, 0, 90, '…') : null),
                TextColumn::make('findings')
                    ->label('Constats')
                    ->state(fn (ApacheConfigReview $record) => $record->findingsSummary())
                    ->placeholder('—'),
                TextColumn::make('proposed_files')
                    ->label('Fichiers proposés')
                    ->state(fn (ApacheConfigReview $record) => $record->status === 'done' ? count($record->proposed_files ?? []) : null)
                    ->placeholder('—'),
                TextColumn::make('model')
                    ->label('Modèle')
                    ->description(fn (ApacheConfigReview $record) => isset($record->usage['cost_usd'])
                        ? number_format($record->usage['cost_usd'], 3, ',', ' ').' $'
                        : null),
            ])
            ->headerActions([
                Action::make('checkConfiguration')
                    ->label('Check configuration')
                    ->icon('heroicon-o-sparkles')
                    ->visible(fn () => auth()->user()?->isAdmin() === true)
                    ->disabled(fn () => self::unavailableReason($server) !== null)
                    ->tooltip(fn () => self::unavailableReason($server))
                    ->requiresConfirmation()
                    ->modalHeading('Analyser la configuration Apache')
                    ->modalDescription(fn () => 'Les fichiers de configuration de '.$server->name.' (valeurs sensibles masquées) sont envoyés à '
                        .config('discover.ai.model').' pour analyse. Une à deux minutes ; le résultat apparaît dans ce tableau.')
                    ->modalSubmitActionLabel('Lancer l’analyse')
                    ->action(function () use ($server) {
                        abort_unless(auth()->user()?->isAdmin() === true && self::unavailableReason($server) === null, 403);
                        $review = $server->apacheConfigReviews()->create([
                            'user_id' => auth()->id(), 'status' => 'pending',
                            'driver' => (string) config('discover.ai.driver'), 'model' => (string) config('discover.ai.model'),
                        ]);
                        RunApacheConfigReview::dispatch($review->id);
                        Notification::make()->title('Analyse lancée')->body('Le résultat s’affiche ici dans une à deux minutes.')->success()->send();
                    }),
            ])
            ->recordActions([
                Action::make('view')
                    ->label('Voir')
                    ->icon('heroicon-o-eye')
                    ->color('gray')
                    ->modalHeading(fn (ApacheConfigReview $record) => 'Analyse du '.DisplaySettings::formatDateTime($record->created_at, ' à '))
                    ->modalContent(fn (ApacheConfigReview $record) => view('filament.server-apache.review', [
                        'review' => $record, 'severities' => ApacheConfigReview::SEVERITIES,
                    ]))
                    ->modalWidth(Width::FiveExtraLarge)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Fermer'),
                Action::make('download')
                    ->label('Télécharger')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('gray')
                    // The whole configuration, like the file contents: admins only.
                    ->visible(fn (ApacheConfigReview $record) => auth()->user()?->isAdmin() === true
                        && $record->status === 'done' && ! empty($record->proposed_files))
                    ->modalHeading('Télécharger un fichier corrigé')
                    ->modalDescription('Remettez les valeurs masquées (***) avant de remplacer le fichier, et gardez une copie de l’original.')
                    ->schema(fn (ApacheConfigReview $record) => [
                        Select::make('path')
                            ->label('Fichier')
                            ->options(collect($record->proposed_files)->pluck('path', 'path')->all())
                            ->default($record->proposed_files[0]['path'] ?? null)
                            ->required(),
                    ])
                    ->modalSubmitActionLabel('Télécharger')
                    ->action(function (ApacheConfigReview $record, array $data) {
                        abort_unless(auth()->user()?->isAdmin() === true, 403);
                        $file = collect($record->proposed_files)->firstWhere('path', $data['path']);
                        abort_if($file === null, 404);

                        return response()->streamDownload(fn () => print ($file['content']), basename($file['path']),
                            ['Content-Type' => 'text/plain; charset=UTF-8']);
                    }),
            ]);
    }

    /** Why « Check configuration » is greyed out, or null when it can run. */
    public static function unavailableReason(Server $server): ?string
    {
        return match (true) {
            ! in_array(config('discover.ai.driver'), ['cli', 'api'], true) => 'Analyse IA désactivée sur ce central (DISCOVER_AI_DRIVER)',
            ReviewInput::for($server) === null => 'Aucun fichier de configuration connu : il faut l’agent 0.11 ou plus récent',
            $server->apacheConfigReviews()->active()->exists() => 'Une analyse est déjà en cours',
            default => null,
        };
    }

    /**
     * What the tab header shows; the view escapes every string. File contents go to admins only: the masking on the
     * server is best effort, so a value it misses is not shown to every account.
     */
    public static function summaryData(Server $server): array
    {
        $admin = auth()->user()?->isAdmin() === true;
        $data = $server->latestValidSection('apache')?->data ?? [];
        $files = is_array($data['files'] ?? null) ? $data['files'] : null;
        $size = fn ($bytes) => $bytes === null ? '' : ($bytes < 1024 ? $bytes.' o' : number_format($bytes / 1024, 1, ',', ' ').' Kio');

        return [
            'version' => $server->apache_version,
            'package' => $server->apache_package_version,
            'update' => ServersTable::apacheTooltip($server),
            'modules' => array_values(array_filter(is_array($data['modules'] ?? null) ? $data['modules'] : [], 'is_string')),
            'admin' => $admin,
            'files' => $files === null ? null : array_map(fn ($f) => [
                'path' => (string) ($f['path'] ?? '?'),
                'content' => $admin && is_string($f['content'] ?? null) ? $f['content'] : null,
                'hidden' => ! $admin && is_string($f['content'] ?? null),
                'too_large' => ($f['too_large'] ?? false) === true,
                'size_label' => $size(is_int($f['size'] ?? null) ? $f['size'] : null),
            ], array_values(array_filter($files, 'is_array'))),
        ];
    }
}
