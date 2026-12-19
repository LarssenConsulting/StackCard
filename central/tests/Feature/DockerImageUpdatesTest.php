<?php

use App\Filament\Resources\Servers\Pages\ListServers;
use App\Filament\Resources\Servers\Pages\ViewServer;
use App\Filament\Resources\Servers\RelationManagers\DockerContainersRelationManager;
use App\Models\DockerContainer;
use App\Models\DockerImageCheck;
use App\Support\DockerImageReference;
use App\Support\DockerRegistry;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Psr\Http\Message\StreamInterface;

const OLD_DIGEST = 'sha256:1111111111111111111111111111111111111111111111111111111111111111';
const NEW_DIGEST = 'sha256:2222222222222222222222222222222222222222222222222222222222222222';

// No real DNS in tests: token hosts resolve to a public address unless a test says otherwise.
beforeEach(fn () => app()->instance(DockerRegistry::class, new DockerRegistry(fn (string $host) => ['203.0.113.10'])));

it('normalises image references as Docker does', function (string $image, ?string $reference) {
    expect(DockerImageReference::parse($image)?->reference())->toBe($reference);
})->with([
    ['nginx', 'docker.io/library/nginx:latest'],
    ['nginx:1.27', 'docker.io/library/nginx:1.27'],
    ['froooodle/s-pdf:latest', 'docker.io/froooodle/s-pdf:latest'],
    ['docker.io/louislam/uptime-kuma:1', 'docker.io/louislam/uptime-kuma:1'],
    ['index.docker.io/library/redis:7', 'docker.io/library/redis:7'],
    ['ghcr.io/home-assistant/home-assistant:stable', 'ghcr.io/home-assistant/home-assistant:stable'],
    ['localhost:5000/team/app:v2', 'localhost:5000/team/app:v2'],
    ['nginx@sha256:'.str_repeat('a', 64), null],          // pinned by digest: nothing to compare
    ['sha256:'.str_repeat('b', 64), null],                // an image id
    ['Bad/Name:tag', null],
    ['nginx:../../etc', null],
]);

/** The fixture with one container `app` running $image, whose image has $digest, $pulled tagged locally. */
function dockerSnapshot(string $image, ?string $digest, ?string $pulled = null): array
{
    return snapshotFixture(function (array $s) use ($image, $digest, $pulled) {
        $s['docker']['containers'] = [[
            'id' => 'a1b2c3d4e5f6', 'name' => 'app', 'image' => $image, 'image_version' => null, 'state' => 'running',
            'ports' => [], 'compose_project' => null, 'compose_service' => null, 'compose_dir' => null,
            'restart_policy' => 'unless-stopped', 'started_at' => '2026-12-01T08:00:00Z',
        ]];
        [$repository, $tag] = str_contains($image, ':') ? explode(':', $image, 2) : [$image, 'latest'];
        $s['sections']['docker']['data'] = [
            'version' => '27.3.1',
            'images' => array_values(array_filter([
                ['repository' => $repository, 'tag' => $pulled ? null : $tag, 'digest' => $digest, 'created' => null],
                $pulled ? ['repository' => $repository, 'tag' => $tag, 'digest' => $pulled, 'created' => null] : null,
            ])),
            'containers' => [['name' => 'app', 'image' => $image, 'image_id' => 'sha256:'.str_repeat('c', 64),
                'image_digest' => $digest, 'state' => 'running', 'ports' => []]],
        ];
        $s['sections']['docker']['sha256'] = hash('sha256', json_encode($s['sections']['docker']['data']));

        return $s;
    });
}

function postDocker($test, string $token, array $snapshot): void
{
    app('auth')->forgetGuards();
    $test->withToken($token)->postJson('/api/v1/inventory', $snapshot)->assertOk();
}

it('stores the normalised reference, the digest the container runs and the one pulled since', function () {
    [$server, $token] = enrolledServer();
    postDocker($this, $token, dockerSnapshot('froooodle/s-pdf:latest', OLD_DIGEST, NEW_DIGEST));

    $container = DockerContainer::sole();
    expect($container->only('image_reference', 'image_digest', 'image_pulled_digest'))->toBe([
        'image_reference' => 'docker.io/froooodle/s-pdf:latest',
        'image_digest' => OLD_DIGEST,
        'image_pulled_digest' => NEW_DIGEST,
    ]);
});

it('keeps the digests of the last valid docker section when this one is not valid, and drops malformed ones', function () {
    [$server, $token] = enrolledServer();
    postDocker($this, $token, dockerSnapshot('nginx:1.27', OLD_DIGEST));
    postDocker($this, $token, snapshotFixture(function (array $s) {
        $s['docker']['containers'] = [[
            'id' => 'a1b2c3d4e5f6', 'name' => 'app', 'image' => 'nginx:1.27', 'image_version' => null, 'state' => 'running',
            'ports' => [], 'compose_project' => null, 'compose_service' => null, 'compose_dir' => null,
            'restart_policy' => null, 'started_at' => null,
        ]];
        $s['sections']['docker'] = ['collected_at' => null, 'sha256' => null, 'error' => 'timeout', 'source_errors' => [], 'data' => null];

        return $s;
    }));
    expect(DockerContainer::sole()->image_digest)->toBe(OLD_DIGEST);

    postDocker($this, $token, dockerSnapshot('nginx:1.27', 'sha256:not-a-digest'));
    expect(DockerContainer::sole()->image_digest)->toBeNull();
});

it('reads the digest of a tag from Docker Hub with an anonymous token', function () {
    Http::fake([
        'registry-1.docker.io/v2/froooodle/s-pdf/manifests/latest' => Http::sequence()
            ->push('', 401, ['WWW-Authenticate' => 'Bearer realm="https://auth.docker.io/token",service="registry.docker.io",scope="repository:froooodle/s-pdf:pull"'])
            ->push('', 200, ['Docker-Content-Digest' => NEW_DIGEST]),
        'auth.docker.io/token*' => Http::response(['token' => 'anon-token']),
    ]);

    expect(app(DockerRegistry::class)->digest(DockerImageReference::parse('froooodle/s-pdf:latest')))->toBe(NEW_DIGEST);

    Http::assertSent(fn (Request $request) => $request->method() === 'HEAD'
        && $request->hasHeader('Authorization', 'Bearer anon-token')
        && str_contains($request->header('Accept')[0] ?? '', 'application/vnd.oci.image.index.v1+json'));
    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://auth.docker.io/token')
        && str_contains($request->url(), 'scope=repository%3Afroooodle%2Fs-pdf%3Apull'));
});

it('refuses a token realm that is not HTTPS', function () {
    Http::fake([
        'ghcr.io/v2/org/app/manifests/1' => Http::response('', 401, ['WWW-Authenticate' => 'Bearer realm="http://10.0.0.1/token",service="ghcr.io"']),
    ]);

    expect(fn () => app(DockerRegistry::class)->digest(DockerImageReference::parse('ghcr.io/org/app:1')))
        ->toThrow(RuntimeException::class);
    Http::assertSentCount(1);
});

it('checks every referenced image of a public registry once, and never contacts another host', function () {
    $this->travelTo(Carbon::parse('2026-12-19 10:00:00', 'UTC'));
    [$server, $token] = enrolledServer();
    postDocker($this, $token, dockerSnapshot('nginx:1.27', OLD_DIGEST));
    [$private, $token2] = enrolledServer('build01', 'm2');
    postDocker($this, $token2, dockerSnapshot('registry.internal:5000/team/app:v2', OLD_DIGEST));
    Http::fake([
        'registry-1.docker.io/*' => Http::response('', 200, ['Docker-Content-Digest' => NEW_DIGEST]),
        '*' => Http::response('', 500),
    ]);

    $this->artisan('discover:check-docker-images')->assertSuccessful();
    $this->artisan('discover:check-docker-images')->assertSuccessful(); // fresh: not asked again

    Http::assertSentCount(2); // the HEAD, then one try at the details of the newer image (nginx is behind)
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'registry.internal'));
    expect(DockerImageCheck::query()->pluck('remote_digest', 'reference')->all())
        ->toBe(['docker.io/library/nginx:1.27' => NEW_DIGEST]);

    $this->travel(7)->hours();
    $this->artisan('discover:check-docker-images')->assertSuccessful();
    Http::assertSentCount(3); // the HEAD only: the details of this digest were already asked for
});

it('records a registry error, keeps the last digest, and forgets images no container uses', function () {
    [$server, $token] = enrolledServer();
    postDocker($this, $token, dockerSnapshot('nginx:1.27', OLD_DIGEST));
    DockerImageCheck::create(['reference' => 'docker.io/library/nginx:1.27', 'remote_digest' => NEW_DIGEST, 'checked_at' => now()->subDay()]);
    DockerImageCheck::create(['reference' => 'docker.io/library/gone:1', 'remote_digest' => NEW_DIGEST, 'checked_at' => now()->subDay()]);
    Http::fake(['*' => Http::response('', 404)]);

    $this->artisan('discover:check-docker-images')->assertSuccessful();

    $check = DockerImageCheck::sole();
    expect($check->reference)->toBe('docker.io/library/nginx:1.27')
        ->and($check->remote_digest)->toBe(NEW_DIGEST)
        ->and($check->error)->toContain('404');
});

it('says whether the container runs the latest image of its tag', function () {
    [$server] = enrolledServer();
    $make = fn (string $name, ?string $digest, ?string $pulled = null, string $image = 'nginx:1.27') => $server->dockerContainers()->create([
        'container_id' => substr(md5($name), 0, 12), 'name' => $name, 'image' => $image, 'state' => 'running', 'ports' => [],
        'image_reference' => DockerImageReference::parse($image)?->reference(), 'image_digest' => $digest, 'image_pulled_digest' => $pulled,
    ]);
    DockerImageCheck::create(['reference' => 'docker.io/library/nginx:1.27', 'remote_digest' => NEW_DIGEST, 'checked_at' => now()]);

    $status = fn (DockerContainer $c) => $c->fresh()->imageStatus()['status'];
    expect($status($make('fresh', NEW_DIGEST)))->toBe('up_to_date')
        ->and($status($make('old', OLD_DIGEST)))->toBe('outdated')
        ->and($status($make('pulled', OLD_DIGEST, NEW_DIGEST)))->toBe('recreate')
        ->and($status($make('nodigest', null)))->toBe('unknown')
        ->and($status($make('private', OLD_DIGEST, image: 'registry.internal:5000/app:1')))->toBe('unknown')
        ->and($make('private2', OLD_DIGEST, image: 'registry.internal:5000/app:2')->fresh()->imageStatus()['detail'])
        ->toContain('registry.internal:5000');
});

it('shows the image status on the Docker tab and filters the servers whose containers are behind', function () {
    [$behind, $token] = enrolledServer('behind', 'm1');
    postDocker($this, $token, dockerSnapshot('froooodle/s-pdf:latest', OLD_DIGEST));
    [$fine, $token2] = enrolledServer('fine', 'm2');
    postDocker($this, $token2, dockerSnapshot('nginx:1.27', NEW_DIGEST));
    DockerImageCheck::create(['reference' => 'docker.io/froooodle/s-pdf:latest', 'remote_digest' => NEW_DIGEST, 'checked_at' => now()]);
    DockerImageCheck::create(['reference' => 'docker.io/library/nginx:1.27', 'remote_digest' => NEW_DIGEST, 'checked_at' => now()]);
    app('auth')->forgetGuards();
    $this->actingAs(plainUser(), 'web');

    Livewire::test(DockerContainersRelationManager::class, ['ownerRecord' => $behind, 'pageClass' => ViewServer::class])
        ->assertSee('sha256:22222222');
    Livewire::test(DockerContainersRelationManager::class, ['ownerRecord' => $fine, 'pageClass' => ViewServer::class])
        ->assertSee('À jour');
    Livewire::test(ViewServer::class, ['record' => $behind->getRouteKey()])
        ->assertSee('1 conteneur sur une image dépassée');

    Livewire::test(ListServers::class)
        ->filterTable('docker_images_behind')
        ->assertCanSeeTableRecords([$behind])
        ->assertCanNotSeeTableRecords([$fine]);
});

it('refuses a token realm with credentials, another port, or a host that resolves to a private address', function (string $realm, array $addresses) {
    app()->instance(DockerRegistry::class, new DockerRegistry(fn (string $host) => $addresses));
    Http::fake([
        'ghcr.io/v2/org/app/manifests/1' => Http::response('', 401, ['WWW-Authenticate' => "Bearer realm=\"{$realm}\",service=\"ghcr.io\""]),
    ]);

    expect(fn () => app(DockerRegistry::class)->digest(DockerImageReference::parse('ghcr.io/org/app:1')))
        ->toThrow(RuntimeException::class, 'adresse du jeton refusée');
    Http::assertSentCount(1);
})->with([
    'credentials' => ['https://user:pass@ghcr.io/token', ['203.0.113.10']],
    'other port' => ['https://ghcr.io:8443/token', ['203.0.113.10']],
    'private address' => ['https://token.example.com/token', ['10.0.0.5']],
    'loopback' => ['https://token.example.com/token', ['127.0.0.1']],
    'link-local' => ['https://token.example.com/token', ['169.254.169.254']],
    'IPv6 loopback' => ['https://token.example.com/token', ['::1']],
    'one private among public' => ['https://token.example.com/token', ['203.0.113.10', '192.168.1.2']],
    'does not resolve' => ['https://token.example.com/token', []],
    'IP literal' => ['https://10.0.0.1/token', ['10.0.0.1']],
]);

it('gives a short reason for an unknown status, and tells a container waiting for its next inventory apart', function () {
    [$server] = enrolledServer();
    $make = fn (string $name, array $fields) => $server->dockerContainers()->create([
        'container_id' => substr(md5($name), 0, 12), 'name' => $name, 'state' => 'running', 'ports' => [], ...$fields,
    ]);
    $short = fn (DockerContainer $c) => $c->fresh()->imageStatus()['short'];

    expect($short($make('waiting', ['image' => 'nginx:1.27'])))->toBe('en attente du prochain inventaire')
        ->and($short($make('pinned', ['image' => 'nginx@sha256:'.str_repeat('a', 64)])))->toBe('épinglée par empreinte')
        ->and($short($make('local', ['image' => 'myapp:dev', 'image_reference' => 'docker.io/library/myapp:dev'])))->toBe('image sans empreinte de registre')
        ->and($short($make('private', ['image' => 'registry.internal:5000/app:1', 'image_reference' => 'registry.internal:5000/app:1', 'image_digest' => OLD_DIGEST])))->toBe('registre non interrogé')
        ->and($short($make('unchecked', ['image' => 'nginx:1.28', 'image_reference' => 'docker.io/library/nginx:1.28', 'image_digest' => OLD_DIGEST])))->toBe('pas encore vérifiée');

    app('auth')->forgetGuards();
    $this->actingAs(plainUser(), 'web');
    Livewire::test(DockerContainersRelationManager::class, ['ownerRecord' => $server, 'pageClass' => ViewServer::class])
        ->assertSee('en attente du prochain inventaire');
});

const AMD64_DIGEST = 'sha256:3333333333333333333333333333333333333333333333333333333333333333';
const CONFIG_DIGEST = 'sha256:4444444444444444444444444444444444444444444444444444444444444444';

/** Registry answers for the new image of ghcr.io/org/app:latest: an index, the amd64 manifest, its config. */
function fakeNewImage(array $configResponse = []): void
{
    Http::fake([
        'ghcr.io/v2/org/app/manifests/latest' => Http::response('', 200, ['Docker-Content-Digest' => NEW_DIGEST]),
        'ghcr.io/v2/org/app/manifests/'.NEW_DIGEST => Http::response([
            'mediaType' => 'application/vnd.oci.image.index.v1+json',
            'manifests' => [
                ['digest' => 'sha256:'.str_repeat('9', 64), 'platform' => ['os' => 'linux', 'architecture' => 'arm64']],
                ['digest' => AMD64_DIGEST, 'platform' => ['os' => 'linux', 'architecture' => 'amd64']],
            ],
        ]),
        'ghcr.io/v2/org/app/manifests/'.AMD64_DIGEST => Http::response([
            'mediaType' => 'application/vnd.oci.image.manifest.v1+json',
            'config' => ['digest' => CONFIG_DIGEST],
        ]),
        'ghcr.io/v2/org/app/blobs/'.CONFIG_DIGEST => $configResponse
            ? Http::response(...$configResponse)
            : Http::response(['created' => '2026-12-15T09:30:00Z', 'config' => ['Labels' => ['org.opencontainers.image.version' => '1.6.0']]]),
        'cdn.example.com/*' => Http::response(['created' => '2026-12-15T09:30:00Z', 'config' => ['Labels' => ['org.opencontainers.image.version' => '1.6.0']]]),
    ]);
}

it('reads the version and creation date of an image on the registry, following the blob redirect', function () {
    fakeNewImage(['', 307, ['Location' => 'https://cdn.example.com/blob/config']]);

    expect(app(DockerRegistry::class)->details(DockerImageReference::parse('ghcr.io/org/app:latest'), NEW_DIGEST))
        ->toBe(['version' => '1.6.0', 'created_at' => '2026-12-15T09:30:00Z']);
});

it('refuses a blob redirect to a private address', function () {
    app()->instance(DockerRegistry::class, new DockerRegistry(fn (string $host) => $host === 'cdn.example.com' ? ['10.1.2.3'] : ['203.0.113.10']));
    fakeNewImage(['', 307, ['Location' => 'https://cdn.example.com/blob/config']]);

    expect(fn () => app(DockerRegistry::class)->details(DockerImageReference::parse('ghcr.io/org/app:latest'), NEW_DIGEST))
        ->toThrow(RuntimeException::class);
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'cdn.example.com'));
});

it('fetches the details of a newer image once, only for an image a container is behind on', function () {
    [$server, $token] = enrolledServer();
    postDocker($this, $token, dockerSnapshot('ghcr.io/org/app:latest', OLD_DIGEST));
    fakeNewImage();

    $this->artisan('discover:check-docker-images')->assertSuccessful();
    $this->artisan('discover:check-docker-images', ['--force' => true])->assertSuccessful();

    $check = DockerImageCheck::sole();
    expect($check->remote_version)->toBe('1.6.0')
        ->and($check->remote_created_at->toIso8601String())->toBe('2026-12-15T09:30:00+00:00')
        ->and($check->details_digest)->toBe(NEW_DIGEST);
    Http::assertSentCount(5); // 2 HEAD, then index, manifest and config once
});

it('does not fetch details when the container already runs the latest image', function () {
    [$server, $token] = enrolledServer();
    postDocker($this, $token, dockerSnapshot('ghcr.io/org/app:latest', NEW_DIGEST));
    fakeNewImage();

    $this->artisan('discover:check-docker-images')->assertSuccessful();

    Http::assertSentCount(1);
    expect(DockerImageCheck::sole()->remote_version)->toBeNull();
});

it('stores when the running image was created, from the images of the docker section', function () {
    [$server, $token] = enrolledServer();
    $snapshot = dockerSnapshot('ghcr.io/org/app:latest', OLD_DIGEST);
    $snapshot['sections']['docker']['data']['images'][0]['created'] = '2026-11-02T08:00:00Z';
    postDocker($this, $token, $snapshot);

    expect(DockerContainer::sole()->image_created_at->toIso8601String())->toBe('2026-11-02T08:00:00+00:00');
});

it('shows the running image and the one available side by side on the Docker tab', function () {
    [$server, $token] = enrolledServer();
    $snapshot = dockerSnapshot('ghcr.io/org/app:latest', OLD_DIGEST);
    $snapshot['docker']['containers'][0]['image_version'] = '1.5.9';
    postDocker($this, $token, $snapshot);
    DockerImageCheck::create(['reference' => 'ghcr.io/org/app:latest', 'remote_digest' => NEW_DIGEST, 'checked_at' => now(),
        'remote_version' => '1.6.0', 'remote_created_at' => '2026-12-15 09:30:00', 'details_digest' => NEW_DIGEST]);
    app('auth')->forgetGuards();
    $this->actingAs(plainUser(), 'web');

    Livewire::test(DockerContainersRelationManager::class, ['ownerRecord' => $server, 'pageClass' => ViewServer::class])
        ->assertSee(['En cours', 'Disponible', '1.5.9', '1.6.0', 'Image du 15/12/2026'])
        ->assertDontSee(['Obsolète', 'créée le']);
});

it('labels a newer image without a version by its date, else by the start of its digest, and says when it only needs recreating', function () {
    [$server] = enrolledServer();
    $container = fn (string $name, ?string $pulled = null) => $server->dockerContainers()->create([
        'container_id' => substr(md5($name), 0, 12), 'name' => $name, 'image' => "ghcr.io/org/{$name}:latest", 'state' => 'running', 'ports' => [],
        'image_reference' => "ghcr.io/org/{$name}:latest", 'image_digest' => OLD_DIGEST, 'image_pulled_digest' => $pulled,
    ]);
    $check = fn (string $name, array $details) => DockerImageCheck::create(['reference' => "ghcr.io/org/{$name}:latest",
        'remote_digest' => NEW_DIGEST, 'checked_at' => now(), ...$details]);

    $dated = $container('dated');
    $check('dated', ['remote_created_at' => '2026-12-06 10:00:00', 'details_digest' => NEW_DIGEST]);
    $bare = $container('bare');
    $check('bare', ['details_digest' => NEW_DIGEST]);
    $pulled = $container('pulled', NEW_DIGEST);
    $check('pulled', ['remote_version' => '2.0', 'details_digest' => NEW_DIGEST]);

    expect($dated->fresh()->availableImage())->toBe(['label' => 'Image du 06/12/2026', 'description' => null])
        ->and($bare->fresh()->availableImage())->toBe(['label' => 'sha256:22222222', 'description' => null])
        ->and($pulled->fresh()->availableImage())->toBe(['label' => '2.0', 'description' => 'déjà téléchargée, conteneur à recréer']);
});

it('ignores an image date a TIMESTAMP column cannot hold, from the agent or from the registry', function (string $date) {
    [$server, $token] = enrolledServer();
    $snapshot = dockerSnapshot('ghcr.io/org/app:latest', OLD_DIGEST);
    $snapshot['sections']['docker']['data']['images'][0]['created'] = $date;
    postDocker($this, $token, $snapshot);
    expect(DockerContainer::sole()->image_created_at)->toBeNull();

    fakeNewImage([['created' => $date, 'config' => ['Labels' => ['org.opencontainers.image.version' => '1.6.0']]]]);
    expect(app(DockerRegistry::class)->details(DockerImageReference::parse('ghcr.io/org/app:latest'), NEW_DIGEST)['created_at'])->toBeNull();
})->with(['9999-12-31T00:00:00Z', '1901-01-01T00:00:00Z', '0001-01-01T00:00:00Z']);

it('refuses a registry answer larger than 4 MiB', function () {
    fakeNewImage([str_repeat('x', 4 * 1024 * 1024 + 1), 200]);

    expect(fn () => app(DockerRegistry::class)->details(DockerImageReference::parse('ghcr.io/org/app:latest'), NEW_DIGEST))
        ->toThrow(RuntimeException::class, 'trop volumineuse');
});

it('goes on with the other images when one of them fails unexpectedly', function () {
    [$server, $token] = enrolledServer();
    postDocker($this, $token, dockerSnapshot('nginx:1.27', NEW_DIGEST));
    [$other, $token2] = enrolledServer('web02', 'm2');
    postDocker($this, $token2, dockerSnapshot('redis:7', NEW_DIGEST));
    app()->instance(DockerRegistry::class, new class extends DockerRegistry
    {
        public function digest(DockerImageReference $image): string
        {
            return $image->repository === 'library/nginx' ? throw new Error('boom') : NEW_DIGEST;
        }
    });

    $this->artisan('discover:check-docker-images')->assertSuccessful();

    expect(DockerImageCheck::query()->orderBy('reference')->pluck('remote_digest', 'reference')->all())
        ->toBe(['docker.io/library/nginx:1.27' => null, 'docker.io/library/redis:7' => NEW_DIGEST]);
});

it('gives up on a registry answer that trickles in longer than the timeout', function () {
    // A body that never ends, each read moving the clock 3 s forward.
    $endless = new class implements StreamInterface
    {
        use StreamDecoratorTrait;

        public function __construct()
        {
            $this->stream = Utils::streamFor('');
        }

        public function eof(): bool
        {
            return false;
        }

        public function read($length): string
        {
            Carbon::setTestNow(now()->addSeconds(3));

            return '{';
        }
    };
    Http::fake([
        'ghcr.io/v2/org/app/blobs/*' => fn () => new FulfilledPromise(new Response(200, [], $endless)),
    ]);
    fakeNewImage(); // registered after: the endless blob above wins

    expect(fn () => app(DockerRegistry::class)->details(DockerImageReference::parse('ghcr.io/org/app:latest'), NEW_DIGEST))
        ->toThrow(RuntimeException::class, 'délai dépassé');
});
