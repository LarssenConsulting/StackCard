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
                try {
                    $check->fill(['remote_digest' => $registry->digest($image), 'error' => null]);
                } catch (Throwable $e) {
                    // The last known digest stays: the image is judged on it, with the error shown beside.
                    $check->error = mb_substr($e->getMessage(), 0, 255);
                }
                $check->checked_at = now();
                $this->readDetails($registry, $image, $check);
                $check->save();
                $checked++;
            } catch (Throwable $e) {
                // One image that cannot be stored never stops the others.
                report($e);
                $this->warn("{$reference} : {$e->getMessage()}");
            }
        }
        $this->info("{$checked} image(s) vérifiée(s).");

        return self::SUCCESS;
    }

    /**
     * Version and date of the newer image, once per new digest and only when a container is behind on it: these
     * GET requests count against Docker Hub's pull limit. A failure is not retried before the next new digest.
     */
    private function readDetails(DockerRegistry $registry, DockerImageReference $image, DockerImageCheck $check): void
    {
        if ($check->remote_digest === null || $check->details_digest === $check->remote_digest) {
            return;
        }
        $behind = DockerContainer::query()->where('image_reference', $check->reference)
            ->whereNotNull('image_digest')->where('image_digest', '!=', $check->remote_digest)
            ->whereHas('server', fn (Builder $query) => $query->where('status', '!=', Server::STATUS_REVOKED))
            ->exists();
        if (! $behind) {
            return;
        }
        try {
            $details = $registry->details($image, $check->remote_digest);
            $check->fill(['remote_version' => $details['version'], 'remote_created_at' => $details['created_at']]);
        } catch (Throwable $e) {
            $check->fill(['remote_version' => null, 'remote_created_at' => null]);
        }
        $check->details_digest = $check->remote_digest;
    }
}
