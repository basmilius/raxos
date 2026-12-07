<?php
declare(strict_types=1);

use Raxos\Release\{GitHubApi, ReleaseException};
use function Raxos\Release\{buildBundle, git, preflight, publish};
use const Raxos\Release\{ASSET_NAME, ROOT_REPOSITORY};

require_once dirname(__DIR__, 2) . '/tools/release.php';

final class FakeGitHub implements GitHubApi
{

    public array $tags = [];
    public array $releases = [];
    public array $runs = [];
    public array $writes = [];
    public ?string $failure = null;
    public int $lagging = 0;
    public int $lagAfterTag = 0;

    public function request(string $method, string $path, ?array $payload = null, bool $optional = false): ?array
    {
        if ($method === 'POST') {
            $this->writes[] = $path;

            if ($path === $this->failure) {
                $this->failure = null;

                throw new ReleaseException('Temporary API failure');
            }

            $repository = implode('/', array_slice(explode('/', $path), 1, 2));

            if (str_ends_with($path, '/git/refs')) {
                $this->tags["{$repository}@" . substr($payload['ref'], 10)] = $payload['sha'];
                $this->lagging = $this->lagAfterTag;
            } else {
                $this->releases["{$repository}@{$payload['tag_name']}"] = $payload;
            }

            return ['id' => count($this->writes)];
        }

        if (str_contains($path, '/actions/workflows/')) {
            return ['workflow_runs' => $this->runs];
        }

        if (str_contains($path, '/compare/')) {
            return ['status' => 'ahead'];
        }

        [$repository, $tag] = explode('/releases/tags/', substr($path, 6));

        return $this->releases["{$repository}@{$tag}"] ?? null;
    }

    public function releases(string $repository): array
    {
        $releases = [];

        foreach ($this->releases as $key => $release) {
            if (str_starts_with($key, "{$repository}@")) {
                $releases[] = [...$release, 'published_at' => '2026-10-03T12:00:00Z'];
            }
        }

        return $releases;
    }

    public function tagCommit(string $repository, string $tag): ?string
    {
        if ($this->lagging > 0 && isset($this->tags["{$repository}@{$tag}"])) {
            $this->lagging--;

            return null;
        }

        return $this->tags["{$repository}@{$tag}"] ?? null;
    }

}

function quietly(Closure $callback): mixed
{
    ob_start();

    try {
        return $callback();
    } finally {
        ob_end_clean();
    }
}

beforeEach(function (): void {
    $this->temp = sys_get_temp_dir() . '/raxos-release-' . bin2hex(random_bytes(6));
    $this->root = "{$this->temp}/repository";
    $this->drafts = "{$this->temp}/drafts";
    mkdir($this->root, recursive: true);
    mkdir($this->drafts);

    $this->pins = ['cache' => str_repeat('a', 40), 'router' => str_repeat('b', 40)];
    $modules = '';

    foreach ($this->pins as $path => $commit) {
        $modules .= "[submodule \"{$path}\"]\n\tpath = {$path}\n\turl = git@github.com:RaxosPHP/{$path}.git\n";
    }

    file_put_contents("{$this->root}/.gitmodules", $modules);
    git($this->root, 'init', '-q', '-b', 'main');
    git($this->root, 'add', '.gitmodules');

    foreach ($this->pins as $path => $commit) {
        git($this->root, 'update-index', '--add', '--cacheinfo', "160000,{$commit},{$path}");
    }

    git($this->root, '-c', 'user.name=Release test', '-c', 'user.email=release@example.invalid', '-c', 'commit.gpgsign=false', 'commit', '-q', '-m', 'Release fixture');
    $this->commit = git($this->root, 'rev-parse', 'HEAD');

    $libraries = [];

    foreach ($this->pins as $path => $commit) {
        $libraries[$path] = ['repository' => "RaxosPHP/{$path}", 'commit' => $commit, 'base' => '3.1.0', 'base_commit' => str_repeat('1', 40)];
        file_put_contents("{$this->drafts}/{$path}.md", "## 🐛 Fixes\n\n- Fix {$path} behavior.\n");
    }

    file_put_contents("{$this->drafts}/raxos.md", "## 🐛 Fixes\n\n- Fix raxos behavior.\n");
    file_put_contents("{$this->drafts}/manifest.json", json_encode(['schema' => 1, 'tag' => '3.2.0', 'prerelease' => false, 'root_commit' => $this->commit, 'libraries' => $libraries]));
    $this->bundle = quietly(fn() => buildBundle($this->root, $this->drafts, '3.2.0', 'HEAD'));

    $this->api = new FakeGitHub();
    $this->api->tags[ROOT_REPOSITORY . '@3.2.0'] = $this->commit;
    $this->api->runs = [['id' => 1, 'head_sha' => $this->commit, 'head_branch' => 'main', 'event' => 'push', 'status' => 'completed', 'conclusion' => 'success']];
    $this->api->releases[ROOT_REPOSITORY . '@3.2.0'] = [
        'tag_name' => '3.2.0',
        'name' => 'Release 3.2.0',
        'draft' => false,
        'prerelease' => false,
        'body' => "## 🐛 Fixes\n\n- Fix raxos behavior.\n",
        'assets' => [['name' => ASSET_NAME, 'state' => 'uploaded', 'digest' => 'sha256:' . hash_file('sha256', $this->bundle)]]
    ];

    foreach (array_keys($this->pins) as $path) {
        $this->api->tags["RaxosPHP/{$path}@3.1.0"] = str_repeat('1', 40);
    }

    $this->prepare = fn(): array => preflight($this->root, $this->bundle, '3.2.0', $this->api, $this->api);
    $this->publish = function (array &$prepared): void {
        quietly(function () use (&$prepared): void {
            publish($prepared, $this->api, false, pause: static fn() => null);
        });
    };
});

afterEach(function (): void {
    exec('rm -rf ' . escapeshellarg($this->temp));
});

test('the bundle carries the pinned commits and rejects draft notes', function (): void {
    $plan = json_decode(file_get_contents($this->bundle), true);

    expect(array_column($plan['libraries'], 'commit', 'repository'))->toBe(['RaxosPHP/cache' => $this->pins['cache'], 'RaxosPHP/router' => $this->pins['router']]);

    file_put_contents("{$this->drafts}/router.md", "DRAFT\n\n## 🐛 Fixes\n");

    expect(fn() => quietly(fn() => buildBundle($this->root, $this->drafts, '3.2.0', 'HEAD')))->toThrow(ReleaseException::class, 'draft text');
});

test('publishing tags the pinned commits and creates each release once', function (): void {
    $prepared = ($this->prepare)();
    ($this->publish)($prepared);

    expect($this->api->tags['RaxosPHP/cache@3.2.0'])->toBe($this->pins['cache'])
        ->and($this->api->tags['RaxosPHP/router@3.2.0'])->toBe($this->pins['router'])
        ->and($this->api->writes)->toHaveCount(4);

    $again = ($this->prepare)();
    ($this->publish)($again);

    expect($this->api->writes)->toHaveCount(4)
        ->and(array_column($again, 'status'))->toBe(['existing', 'existing']);
});

test('a failed run resumes without publishing a library twice', function (): void {
    $this->api->failure = 'repos/RaxosPHP/router/releases';
    $prepared = ($this->prepare)();

    expect(fn() => ($this->publish)($prepared))->toThrow(ReleaseException::class, 'Temporary API failure');

    $retry = ($this->prepare)();
    ($this->publish)($retry);

    expect(array_count_values($this->api->writes))->toBe([
        'repos/RaxosPHP/cache/git/refs' => 1,
        'repos/RaxosPHP/cache/releases' => 1,
        'repos/RaxosPHP/router/git/refs' => 1,
        'repos/RaxosPHP/router/releases' => 2
    ]);
});

test('an existing tag on another commit is never moved', function (): void {
    $this->api->tags['RaxosPHP/cache@3.2.0'] = str_repeat('f', 40);

    expect(fn() => ($this->prepare)())->toThrow(ReleaseException::class, 'will not be moved')
        ->and($this->api->writes)->toBe([]);
});

test('a new tag that GitHub does not return yet is awaited', function (): void {
    $this->api->lagAfterTag = 2;
    $prepared = ($this->prepare)();
    ($this->publish)($prepared);

    expect(array_column($prepared, 'status'))->toBe(['published', 'published']);
});

test('a new tag that stays unreadable blocks its release', function (): void {
    $this->api->lagAfterTag = 5;
    $prepared = ($this->prepare)();

    expect(fn() => ($this->publish)($prepared))->toThrow(ReleaseException::class, 'tag changed')
        ->and(array_filter($this->api->writes, static fn(string $path): bool => str_ends_with($path, '/releases')))->toBe([]);
});

test('publishing requires a successful Tests run for the root commit', function (): void {
    $this->api->runs[0]['conclusion'] = 'failure';

    expect(fn() => ($this->prepare)())->toThrow(ReleaseException::class, 'Tests workflow');
});
