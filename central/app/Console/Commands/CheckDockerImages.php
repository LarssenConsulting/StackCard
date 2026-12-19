<?php

namespace App\Console\Commands;

use App\Models\DockerContainer;
use App\Models\DockerImageCheck;
use App\Models\Server;
use App\Support\DockerImageReference;
use App\Support\DockerRegistry;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

class CheckDockerImages extends Command
{
    protected $signature = 'discover:check-docker-images {--force : vérifier même les images vérifiées récemment}';

    protected $description = 'Demande aux registres publics l’empreinte actuelle des images utilisées par les conteneurs (images obsolètes)';

    public function handle(DockerRegistry $registry): int
    {
        $hours = (int) config('discover.image_check_hours');
        if ($hours < 1) {
            $this->info('Vérification des images désactivée (DISCOVER_IMAGE_CHECK_HOURS).');

            return self::SUCCESS;
        }

        $references = DockerContainer::query()
            ->whereNotNull('image_reference')
            ->whereHas('server', fn (Builder $query) => $query->where('status', '!=', Server::STATUS_REVOKED))
            ->distinct()->orderBy('image_reference')->pluck('image_reference')->all();
        DockerImageCheck::query()->whereNotIn('reference', $references)->delete();

        $checked = 0;
        foreach ($references as $reference) {
            $image = DockerImageReference::parse($reference);
            if ($image === null || ! $image->isCheckable()) {
                continue;
            }
            $check = DockerImageCheck::firstOrNew(['reference' => $reference]);
            if (! $this->option('force') && $check->checked_at?->gt(now()->subHours($hours))) {
                continue;
            }
            try {
                $check->fill(['remote_digest' => $registry->digest($image), 'error' => null]);
            } catch (Throwable $e) {
                // The last known digest stays: the image is judged on it, with the error shown beside.
                $check->error = mb_substr($e->getMessage(), 0, 255);
            }
            $check->checked_at = now();
            $check->save();
            $checked++;
        }
        $this->info("{$checked} image(s) vérifiée(s).");

        return self::SUCCESS;
    }
}
