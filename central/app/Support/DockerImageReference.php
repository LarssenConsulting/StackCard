<?php

namespace App\Support;

/**
 * An image reference as Docker reads it (`nginx` = docker.io/library/nginx:latest), split into registry,
 * repository and tag. The text comes from an agent: anything Docker would not accept is refused (null),
 * so no path, query or other host can be slipped into a registry request. A reference pinned by digest
 * (`nginx@sha256:…`) or an image id has no tag to compare: null as well.
 */
final class DockerImageReference
{
    private const HOST = '/\A(?:localhost|[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+)(?::\d{1,5})?\z|\Alocalhost:\d{1,5}\z/';

    private const COMPONENT = '/\A[a-z0-9]+(?:(?:[._]|__|-+)[a-z0-9]+)*\z/';

    private const TAG = '/\A[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}\z/';

    public const DIGEST = '/\Asha256:[0-9a-f]{64}\z/';

    private function __construct(public readonly string $registry, public readonly string $repository, public readonly string $tag) {}

    public static function parse(?string $image): ?self
    {
        if ($image === null || $image === '' || strlen($image) > 400 || str_contains($image, '@') || str_starts_with($image, 'sha256:')) {
            return null;
        }
        $name = $image;
        $tag = 'latest';
        $colon = strrpos($image, ':');
        if ($colon !== false && ! str_contains(substr($image, $colon + 1), '/')) {
            [$name, $tag] = [substr($image, 0, $colon), substr($image, $colon + 1)];
        }
        $parts = explode('/', $name);
        $registry = 'docker.io';
        if (count($parts) > 1 && (str_contains($parts[0], '.') || str_contains($parts[0], ':') || $parts[0] === 'localhost')) {
            $registry = array_shift($parts);
        }
        if (in_array($registry, ['index.docker.io', 'registry-1.docker.io'], true)) {
            $registry = 'docker.io';
        }
        if ($registry === 'docker.io' && count($parts) === 1) {
            array_unshift($parts, 'library');
        }
        if (! preg_match(self::HOST, $registry) || ! preg_match(self::TAG, $tag)) {
            return null;
        }
        foreach ($parts as $part) {
            if (! preg_match(self::COMPONENT, $part)) {
                return null;
            }
        }

        return new self($registry, implode('/', $parts), $tag);
    }

    /** docker.io/library/nginx:1.27 */
    public function reference(): string
    {
        return "{$this->registry}/{$this->repository}:{$this->tag}";
    }

    /** The host that answers the registry API (Docker Hub's is not docker.io). */
    public function apiHost(): string
    {
        return $this->registry === 'docker.io' ? 'registry-1.docker.io' : $this->registry;
    }

    /** Only the public registries of config('discover.image_registries') are ever contacted. */
    public function isCheckable(): bool
    {
        return in_array($this->registry, (array) config('discover.image_registries'), true);
    }

    public static function digest(mixed $value): ?string
    {
        return is_string($value) && preg_match(self::DIGEST, $value) ? $value : null;
    }
}
