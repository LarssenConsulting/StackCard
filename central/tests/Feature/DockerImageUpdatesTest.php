<?php

use App\Filament\Resources\Servers\Pages\ListServers;
use App\Filament\Resources\Servers\Pages\ViewServer;
use App\Filament\Resources\Servers\RelationManagers\DockerContainersRelationManager;
use App\Models\DockerContainer;
use App\Models\DockerImageCheck;
use App\Support\DockerImageReference;
use App\Support\DockerRegistry;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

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

    Http::assertSentCount(1);
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'registry.internal'));
    expect(DockerImageCheck::query()->pluck('remote_digest', 'reference')->all())
        ->toBe(['docker.io/library/nginx:1.27' => NEW_DIGEST]);

    $this->travel(7)->hours();
    $this->artisan('discover:check-docker-images')->assertSuccessful();
    Http::assertSentCount(2);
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
        ->assertSee('Obsolète');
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
