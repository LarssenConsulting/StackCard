<?php

namespace App\Filament\Resources\Servers\Actions;

use App\Models\Server;
use App\Models\Tag;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;

/** Add or remove tags on the checked servers (admins only: a tag decides where a playbook runs). */
class TagServersBulkAction
{
    public static function attach(): BulkAction
    {
        return self::make('attachTags', 'Ajouter des tags', 'heroicon-o-tag', function (Server $server, array $ids) {
            $server->tags()->syncWithoutDetaching($ids);
        }, 'Tags ajoutés');
    }

    public static function detach(): BulkAction
    {
        return self::make('detachTags', 'Retirer des tags', 'heroicon-o-x-mark', function (Server $server, array $ids) {
            $server->tags()->detach($ids);
        }, 'Tags retirés');
    }

    private static function make(string $name, string $label, string $icon, \Closure $apply, string $done): BulkAction
    {
        return BulkAction::make($name)
            ->label($label)
            ->icon($icon)
            ->visible(fn () => auth()->user()?->isAdmin() === true)
            ->schema([
                Select::make('tags')
                    ->label('Tags')
                    ->options(fn () => Tag::query()->orderBy('name')->pluck('name', 'id'))
                    ->multiple()
                    ->required(),
            ])
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records, array $data) use ($apply, $done) {
                if (auth()->user()?->isAdmin() !== true) {
                    return;
                }
                $ids = Tag::query()->whereKey($data['tags'] ?? [])->pluck('id')->all();
                $records->each(fn (Server $server) => $apply($server, $ids));
                Notification::make()->title($done)->success()->send();
            });
    }
}
