<?php

namespace App\Support;

use Illuminate\Http\Client\PendingRequest;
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

    /** Largest manifest or config read: real ones weigh a few kilobytes. */
    private const MAX_BYTES = 4 * 1024 * 1024;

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

    /**
     * Version label and build date of the image $digest names (an index: its linux/amd64 manifest), read from its
     * config blob. Three GET requests, which Docker Hub counts as pulls: the caller asks once per new digest.
     *
     * @return array{version: ?string, created_at: ?string}
     */
    public function details(DockerImageReference $image, string $digest): array
    {
        $base = "https://{$image->apiHost()}/v2/{$image->repository}";
        $token = null;
        $manifest = $this->getJson("{$base}/manifests/{$digest}", $image, $token);
        if (is_array($manifest['manifests'] ?? null)) {
            $entries = array_values(array_filter($manifest['manifests'], 'is_array'));
            $chosen = collect($entries)->first(fn (array $m) => ($m['platform']['os'] ?? null) === 'linux'
                && ($m['platform']['architecture'] ?? null) === 'amd64') ?? ($entries[0] ?? []);
            $platformDigest = DockerImageReference::digest($chosen['digest'] ?? null)
                ?? throw new RuntimeException('Registre : index sans manifeste lisible');
            $manifest = $this->getJson("{$base}/manifests/{$platformDigest}", $image, $token);
        }
        $configDigest = DockerImageReference::digest($manifest['config']['digest'] ?? null)
            ?? throw new RuntimeException('Registre : manifeste sans configuration');
        $config = $this->getJson("{$base}/blobs/{$configDigest}", $image, $token);

        $version = $config['config']['Labels']['org.opencontainers.image.version'] ?? null;
        $created = StorableDate::parse($config['created'] ?? null)?->format('Y-m-d\TH:i:s\Z');

        return [
            'version' => is_string($version) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._+~-]{0,127}\z/', $version) ? $version : null,
            'created_at' => $created,
        ];
    }

    /**
     * Every GET: cURL's timeout bounds the whole transfer (10 s), and sizeGuard aborts it past MAX_BYTES, announced
     * or received, so neither a slow nor a huge answer can hold or fill the central. No streaming: a streamed body
     * escapes the transfer timeout. No decompression either: the guard counts bytes on the wire, and a 4 MiB gzip
     * could inflate to gigabytes; an answer compressed anyway fails as unreadable JSON.
     */
    private function client(): PendingRequest
    {
        return Http::timeout(self::TIMEOUT)->withoutRedirecting()
            ->withHeaders(['Accept-Encoding' => 'identity'])
            ->withOptions(['progress' => self::sizeGuard(), 'decode_content' => false]);
    }

    /** Guzzle `progress` callback: throwing aborts the transfer. */
    public static function sizeGuard(): \Closure
    {
        return function ($downloadTotal, $downloaded): void {
            if ($downloadTotal > self::MAX_BYTES || $downloaded > self::MAX_BYTES) {
                throw new RuntimeException('Registre : réponse trop volumineuse');
            }
        };
    }

    /**
     * GET with the registry's token (asked for on the first 401), following at most 3 redirects by hand: blobs
     * live on a CDN, and each hop must pass isPublicHttps. The token never leaves for another host.
     */
    private function getJson(string $url, DockerImageReference $image, ?string &$token): array
    {
        $request = function (string $to, ?string $bearer) {
            $client = $this->client()->withHeaders(['Accept' => self::ACCEPT]);

            return ($bearer === null ? $client : $client->withToken($bearer))->get($to);
        };
        $response = $request($url, $token);
        if ($response->status() === 401 && $token === null) {
            $token = $this->token($response, $image);
            $response = $request($url, $token);
        }
        for ($hop = 0; $response->redirect() && $hop < 3; $hop++) {
            $location = (string) $response->header('Location');
            if (str_starts_with($location, '/')) {
                $location = 'https://'.parse_url($url, PHP_URL_HOST).$location;
            }
            if (! $this->isPublicHttps($location)) {
                throw new RuntimeException('Registre : redirection refusée');
            }
            $response = $request($location, null);
        }
        if (! $response->successful()) {
            throw new RuntimeException("Registre : HTTP {$response->status()}");
        }
        $body = $response->body();
        if (strlen($body) > self::MAX_BYTES) { // already cut during the transfer by sizeGuard; kept for any other handler
            throw new RuntimeException('Registre : réponse trop volumineuse');
        }
        if (! is_array($json = json_decode($body, true))) {
            throw new RuntimeException('Registre : réponse illisible');
        }

        return $json;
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
        $response = $this->client()->get($realm, array_filter([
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
