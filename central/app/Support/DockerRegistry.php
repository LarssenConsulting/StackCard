<?php

namespace App\Support;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Reads the digest a registry gives for a tag (Registry API v2, `HEAD /v2/<repository>/manifests/<tag>`), as
 * Portainer or Watchtower do: anonymously, with the pull token the registry hands out when it asks for one.
 * A HEAD request does not count against Docker Hub's pull limit.
 */
class DockerRegistry
{
    private const ACCEPT = 'application/vnd.oci.image.index.v1+json, application/vnd.docker.distribution.manifest.list.v2+json, '
        .'application/vnd.docker.distribution.manifest.v2+json, application/vnd.oci.image.manifest.v1+json';

    private const TIMEOUT = 10;

    /** @var \Closure(string): list<string> */
    private \Closure $resolve;

    /** @param  (\Closure(string): list<string>)|null  $resolve  host → its addresses (tests pass a fake) */
    public function __construct(?\Closure $resolve = null)
    {
        $this->resolve = $resolve ?? fn (string $host) => array_values(array_unique([
            ...(gethostbynamel($host) ?: []),
            ...array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'),
        ]));
    }

    public function digest(DockerImageReference $image): string
    {
        $url = "https://{$image->apiHost()}/v2/{$image->repository}/manifests/{$image->tag}";
        $response = $this->head($url, null);
        if ($response->status() === 401) {
            $response = $this->head($url, $this->token($response, $image));
        }
        if (! $response->successful()) {
            throw new RuntimeException("Registre : HTTP {$response->status()}");
        }
        $digest = DockerImageReference::digest($response->header('Docker-Content-Digest'));
        if ($digest === null) {
            throw new RuntimeException('Registre : pas d’empreinte dans la réponse');
        }

        return $digest;
    }

    private function head(string $url, ?string $token): Response
    {
        $request = Http::timeout(self::TIMEOUT)->withoutRedirecting()->withHeaders(['Accept' => self::ACCEPT]);

        return ($token === null ? $request : $request->withToken($token))->head($url);
    }

    /**
     * The realm comes from the registry's answer: HTTPS on port 443, no credentials in it, and a host whose every
     * address is public, so not even a registry can make the central call a private, loopback or link-local one.
     */
    private function isPublicHttps(string $url): bool
    {
        $parts = parse_url($url);
        if (($parts['scheme'] ?? null) !== 'https' || ! isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && $parts['port'] !== 443)) {
            return false;
        }
        $host = trim($parts['host'], '[]');
        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : ($this->resolve)($host);

        return $addresses !== [] && collect($addresses)->every(fn ($ip) => filter_var(
            $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) !== false);
    }

    /** Anonymous pull token from the realm the registry names (isPublicHttps). */
    private function token(Response $challenge, DockerImageReference $image): string
    {
        $header = $challenge->header('WWW-Authenticate');
        if (! preg_match('/\ABearer\s+(.*)\z/i', $header, $m)) {
            throw new RuntimeException('Registre : authentification non prise en charge');
        }
        preg_match_all('/(\w+)="([^"]*)"/', $m[1], $pairs, PREG_SET_ORDER);
        $params = [];
        foreach ($pairs as [, $key, $value]) {
            $params[strtolower($key)] = $value;
        }
        $realm = $params['realm'] ?? '';
        if (! $this->isPublicHttps($realm)) {
            throw new RuntimeException('Registre : adresse du jeton refusée');
        }
        $response = Http::timeout(self::TIMEOUT)->withoutRedirecting()->get($realm, array_filter([
            'service' => $params['service'] ?? null,
            'scope' => $params['scope'] ?? "repository:{$image->repository}:pull",
        ]));
        $token = $response->json('token') ?? $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new RuntimeException("Registre : jeton refusé (HTTP {$response->status()})");
        }

        return $token;
    }
}
