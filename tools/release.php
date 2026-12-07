<?php
declare(strict_types=1);

namespace Raxos\Release;

use Closure;
use RuntimeException;
use Throwable;
use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

const ROOT_REPOSITORY = 'RaxosPHP/workspace';
const ASSET_NAME = 'raxos-libraries.json';
const HEADINGS = ['⚠️ Breaking changes', '✨ New modules', '🚀 Features', '♿ Accessibility', '🐛 Fixes', '⚡ Performance', '🎨 Styles', '🧹 Chores'];
const JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

final class ReleaseException extends RuntimeException {}

interface GitHubApi
{

    public function request(string $method, string $path, ?array $payload = null, bool $optional = false): ?array;

    public function releases(string $repository): array;

    public function tagCommit(string $repository, string $tag): ?string;

}

final readonly class GitHub implements GitHubApi
{

    public function __construct(
        private string $token
    ) {}

    public function request(string $method, string $path, ?array $payload = null, bool $optional = false): ?array
    {
        for ($attempt = 0; ; $attempt++) {
            $headers = [];
            $curl = curl_init("https://api.github.com/{$path}");
            curl_setopt_array($curl, [
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_HTTPHEADER => [
                    'Accept: application/vnd.github+json',
                    "Authorization: Bearer {$this->token}",
                    'Content-Type: application/json',
                    'User-Agent: raxos-release',
                    'X-GitHub-Api-Version: 2026-03-10'
                ],
                CURLOPT_HEADERFUNCTION => static function ($curl, string $header) use (&$headers): int {
                    $parts = explode(':', $header, 2);

                    if (count($parts) === 2) {
                        $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                    }

                    return strlen($header);
                }
            ]);

            if ($payload !== null) {
                curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
            }

            $body = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

            if ($body === false) {
                throw new ReleaseException("GitHub {$method} {$path}: " . curl_error($curl));
            }

            if ($status < 300) {
                return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            }

            if ($optional && $status === 404) {
                return null;
            }

            if ($attempt < 2 && in_array($status, [403, 429, 500, 502, 503, 504], true)) {
                $delay = $headers['retry-after'] ?? '';
                sleep(min(60, ctype_digit($delay) ? (int)$delay : 5 * ($attempt + 1)));
                continue;
            }

            throw new ReleaseException("GitHub {$method} {$path}: HTTP {$status}");
        }
    }

    public function releases(string $repository): array
    {
        $releases = [];

        for ($page = 1; ; $page++) {
            $batch = $this->request('GET', "repos/{$repository}/releases?per_page=100&page={$page}");
            array_push($releases, ...$batch);

            if (count($batch) < 100) {
                return $releases;
            }
        }
    }

    public function tagCommit(string $repository, string $tag): ?string
    {
        $object = $this->request('GET', "repos/{$repository}/git/ref/tags/" . rawurlencode($tag), optional: true)['object'] ?? null;

        while ($object !== null && $object['type'] === 'tag') {
            $object = $this->request('GET', "repos/{$repository}/git/tags/{$object['sha']}")['object'];
        }

        if ($object !== null && $object['type'] !== 'commit') {
            throw new ReleaseException("{$repository}: tag {$tag} does not resolve to a commit.");
        }

        return $object['sha'] ?? null;
    }

}

function version(string $tag): bool
{
    if (!preg_match('/^v?(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-((?:0|[1-9]\d*|\d*[A-Za-z-][0-9A-Za-z-]*)(?:\.(?:0|[1-9]\d*|\d*[A-Za-z-][0-9A-Za-z-]*))*))?(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?$/', $tag, $match)) {
        throw new ReleaseException("Invalid semantic version: {$tag}");
    }

    return ($match[4] ?? '') !== '';
}

function git(string $directory, string ...$arguments): string
{
    $process = proc_open(['git', '-C', $directory, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    if (proc_close($process) !== 0) {
        throw new ReleaseException('Git failed: ' . implode(' ', $arguments) . "\n" . trim($error));
    }

    return trim($output);
}

function libraries(string $root, string $ref): array
{
    $config = parse_ini_string(git($root, 'show', "{$ref}:.gitmodules"), true, INI_SCANNER_RAW) ?: [];
    $modules = [];

    foreach ($config as $section => $module) {
        $path = $module['path'] ?? '';
        $repository = "RaxosPHP/{$path}";
        $urls = ["https://github.com/{$repository}", "https://github.com/{$repository}.git", "git@github.com:{$repository}", "git@github.com:{$repository}.git"];

        if (!preg_match('/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/', $path) || !in_array($module['url'] ?? '', $urls, true) || isset($modules[$path])) {
            throw new ReleaseException("Unexpected submodule configuration: {$section}");
        }

        $modules[$path] = $repository;
    }

    $pins = [];

    foreach (explode("\n", git($root, 'ls-tree', $ref)) as $line) {
        [$metadata, $path] = explode("\t", $line, 2) + [1 => ''];
        [$mode, $type, $commit] = explode(' ', $metadata) + [1 => '', 2 => ''];

        if ($mode === '160000' && $type === 'commit') {
            $pins[$path] = $commit;
        }
    }

    ksort($pins);
    ksort($modules);

    if ($pins === [] || array_keys($pins) !== array_keys($modules)) {
        throw new ReleaseException("Submodule declarations do not match the release's gitlinks.");
    }

    return array_map(static fn(string $path): array => ['repository' => $modules[$path], 'commit' => $pins[$path]], array_combine(array_keys($pins), array_keys($pins)));
}

function checkNotes(mixed $notes, string $label): void
{
    preg_match_all('/^## (.+)$/m', is_string($notes) ? $notes : '', $headings);

    if (!is_string($notes) || trim($notes) === '' || $headings[1] === [] || array_diff($headings[1], HEADINGS) !== []) {
        throw new ReleaseException("{$label}: use the release skill's English emoji sections.");
    }

    if (str_contains($notes, 'TODO') || str_contains($notes, 'DRAFT') || str_contains($notes, '—') || str_contains($notes, '–')) {
        throw new ReleaseException("{$label}: release notes still contain draft text or unsupported dashes.");
    }
}

function validatePlan(string $root, array $plan, string $tag, string $ref): array
{
    if (($plan['schema'] ?? null) !== 1 || ($plan['tag'] ?? null) !== $tag || ($plan['prerelease'] ?? null) !== version($tag)) {
        throw new ReleaseException('Release data version or prerelease flag is inconsistent.');
    }

    if (($plan['root_commit'] ?? null) !== git($root, 'rev-parse', "{$ref}^{commit}")) {
        throw new ReleaseException('Release data does not match the selected root commit.');
    }

    $expected = libraries($root, $ref);
    $entries = $plan['libraries'] ?? [];

    if (!is_array($entries) || count($entries) !== count($expected) || array_diff_key($entries, $expected) !== []) {
        throw new ReleaseException('The release must include every submodule exactly once.');
    }

    checkNotes($plan['notes'] ?? null, 'raxos');

    foreach ($entries as $path => $entry) {
        if (($entry['repository'] ?? null) !== $expected[$path]['repository'] || ($entry['commit'] ?? null) !== $expected[$path]['commit']) {
            throw new ReleaseException("{$path}: release data does not match the pinned commit.");
        }

        if (!preg_match('/^[0-9a-f]{40}$/', (string)($entry['base_commit'] ?? ''))) {
            throw new ReleaseException("{$path}: invalid changelog base commit.");
        }

        if (($entry['base'] ?? null) !== null) {
            version($entry['base']);
        }

        checkNotes($entry['notes'] ?? null, $path);
    }

    return $plan;
}

function loadPlan(string $root, string $bundle, string $tag, string $ref): array
{
    return validatePlan($root, json_decode(file_get_contents($bundle), true, flags: JSON_THROW_ON_ERROR), $tag, $ref);
}

function previousRelease(array $releases, string $tag, bool $prerelease): ?array
{
    $eligible = array_filter($releases, static fn(array $release): bool => $release['tag_name'] !== $tag && !$release['draft'] && ($prerelease || !$release['prerelease']));
    usort($eligible, static fn(array $a, array $b): int => strcmp($b['published_at'], $a['published_at']));

    return $eligible[0] ?? null;
}

function renderNotes(string $tag, array $entry): string
{
    $notes = trim($entry['notes']);

    if (version($tag)) {
        $notes = "🧪 This is a pre-release.\n\n{$notes}";
    }

    if (str_contains($notes, '## ⚠️ Breaking changes')) {
        $notes = "⚠️ This release contains breaking changes.\n\n{$notes}";
    }

    $base = $entry['base'] ?? $entry['base_commit'];

    return "{$notes}\n\n**Full Changelog**: https://github.com/{$entry['repository']}/compare/{$base}...{$tag}\n\nPart of [Raxos {$tag}](https://github.com/" . ROOT_REPOSITORY . "/releases/tag/{$tag}).\n";
}

function requireAncestor(GitHubApi $api, string $repository, string $base, string $head): void
{
    $status = $api->request('GET', "repos/{$repository}/compare/" . rawurlencode($base) . '...' . rawurlencode($head))['status'];

    if ($status !== 'ahead' && $status !== 'identical') {
        throw new ReleaseException("{$repository}: {$base} is not an ancestor of {$head}.");
    }
}

function verifyExisting(GitHubApi $api, string $repository, string $tag, string $commit, array $payload): array
{
    $actual = $api->tagCommit($repository, $tag);

    if ($actual !== null && $actual !== $commit) {
        throw new ReleaseException("{$repository}: existing {$tag} points at a different commit; it will not be moved.");
    }

    $release = $api->request('GET', "repos/{$repository}/releases/tags/" . rawurlencode($tag), optional: true);

    if ($release !== null && ($actual !== $commit || $release['draft'] || $release['name'] !== $payload['name'] || $release['prerelease'] !== $payload['prerelease'] || trim($release['body'] ?? '') !== trim($payload['body']))) {
        throw new ReleaseException("{$repository}: existing release differs from the prepared release.");
    }

    return [$actual, $release];
}

function preflight(string $root, string $bundle, string $tag, GitHubApi $api, GitHubApi $rootApi): array
{
    $release = $rootApi->request('GET', 'repos/' . ROOT_REPOSITORY . '/releases/tags/' . rawurlencode($tag));

    if ($release['draft'] || $release['prerelease'] !== version($tag)) {
        throw new ReleaseException('The root release must be published with the matching prerelease flag.');
    }

    $commit = git($root, 'rev-parse', 'HEAD');

    if ($rootApi->tagCommit(ROOT_REPOSITORY, $tag) !== $commit) {
        throw new ReleaseException("Checkout does not match the published root release's tag.");
    }

    requireAncestor($rootApi, ROOT_REPOSITORY, $commit, 'main');

    $runs = $rootApi->request('GET', 'repos/' . ROOT_REPOSITORY . "/actions/workflows/tests.yml/runs?head_sha={$commit}&branch=main&event=push&per_page=100")['workflow_runs'];
    $runs = array_filter($runs, static fn(array $run): bool => $run['head_sha'] === $commit && $run['head_branch'] === 'main' && $run['event'] === 'push');
    usort($runs, static fn(array $a, array $b): int => $b['id'] <=> $a['id']);

    if (($runs[0]['status'] ?? null) !== 'completed' || $runs[0]['conclusion'] !== 'success') {
        throw new ReleaseException('The latest main Tests workflow for this exact root commit must have succeeded.');
    }

    $assets = array_values(array_filter($release['assets'] ?? [], static fn(array $asset): bool => $asset['name'] === ASSET_NAME && $asset['state'] === 'uploaded'));

    if (count($assets) !== 1) {
        throw new ReleaseException('Attach exactly one uploaded ' . ASSET_NAME . ' asset before publishing the root release.');
    }

    if (isset($assets[0]['digest']) && $assets[0]['digest'] !== 'sha256:' . hash_file('sha256', $bundle)) {
        throw new ReleaseException("Downloaded release data does not match the root release asset's digest.");
    }

    $plan = loadPlan($root, $bundle, $tag, $commit);

    if (trim($release['body'] ?? '') !== trim($plan['notes'])) {
        throw new ReleaseException('Root release notes differ from the reviewed release data.');
    }

    $prepared = [];

    foreach ($plan['libraries'] as $path => $entry) {
        $repository = $entry['repository'];
        requireAncestor($api, $repository, $entry['commit'], 'main');
        requireAncestor($api, $repository, $entry['base_commit'], $entry['commit']);

        if ($entry['base'] !== null && $api->tagCommit($repository, $entry['base']) !== $entry['base_commit']) {
            throw new ReleaseException("{$repository}: changelog base tag changed.");
        }

        $previous = previousRelease($api->releases($repository), $tag, $plan['prerelease']);

        if ($previous !== null && $previous['tag_name'] !== $entry['base']) {
            throw new ReleaseException("{$repository}: prepare notes against the latest published release, {$previous['tag_name']}.");
        }

        $payload = [
            'tag_name' => $tag,
            'target_commitish' => $entry['commit'],
            'name' => "Release {$tag}",
            'body' => renderNotes($tag, $entry),
            'draft' => false,
            'prerelease' => $plan['prerelease'],
            'make_latest' => $plan['prerelease'] ? 'false' : 'true'
        ];

        [, $existing] = verifyExisting($api, $repository, $tag, $entry['commit'], $payload);
        $prepared[] = ['library' => $path, 'repository' => $repository, 'commit' => $entry['commit'], 'payload' => $payload, 'status' => $existing ? 'existing' : 'pending'];
    }

    return $prepared;
}

function createdTagCommit(GitHubApi $api, string $repository, string $tag, Closure $pause): ?string
{
    // GitHub can answer 404 for a tag it created moments ago.
    for ($attempt = 1; ; $attempt++) {
        $commit = $api->tagCommit($repository, $tag);

        if ($commit !== null || $attempt === 5) {
            return $commit;
        }

        $pause();
    }
}

function publish(array &$prepared, GitHubApi $api, bool $dryRun, ?Closure $progress = null, ?Closure $pause = null): void
{
    $pause ??= static fn() => sleep(2);

    foreach ($prepared as &$item) {
        ['repository' => $repository, 'payload' => $payload, 'commit' => $commit] = $item;
        $tag = $payload['tag_name'];
        [$tagCommit, $existing] = verifyExisting($api, $repository, $tag, $commit, $payload);

        if ($existing !== null) {
            $item['status'] = 'existing';
        } elseif ($dryRun) {
            $item['status'] = 'dry-run';
        } else {
            if ($tagCommit === null) {
                try {
                    $api->request('POST', "repos/{$repository}/git/refs", ['ref' => "refs/tags/{$tag}", 'sha' => $commit]);
                } catch (ReleaseException $exception) {
                    // A retry can find a tag created before an interrupted API response.
                    if (createdTagCommit($api, $repository, $tag, $pause) !== $commit) {
                        throw $exception;
                    }
                }
            }

            if (createdTagCommit($api, $repository, $tag, $pause) !== $commit) {
                throw new ReleaseException("{$repository}: tag changed before release publication.");
            }

            $api->request('POST', "repos/{$repository}/releases", $payload);
            $item['status'] = 'published';
            $pause();
        }

        if ($progress !== null) {
            $progress($prepared);
        }

        echo "{$repository}: {$item['status']}\n";
    }

    unset($item);
}

function record(array $prepared, ?string $output): void
{
    if ($output !== null) {
        if (!is_dir(dirname($output))) {
            mkdir(dirname($output), recursive: true);
        }

        file_put_contents($output, json_encode($prepared, JSON_FLAGS) . "\n");
    }

    $summary = getenv('GITHUB_STEP_SUMMARY');

    if ($summary) {
        $rows = array_map(static fn(array $item): string => "| {$item['library']} | `{$item['commit']}` | {$item['status']} |\n", $prepared);
        file_put_contents($summary, "| Library | Commit | Result |\n| --- | --- | --- |\n" . implode('', $rows));
    }
}

function requireScratch(string $root, string $directory): void
{
    $directory = (realpath(dirname($directory)) ?: dirname($directory)) . '/' . basename($directory);

    if (str_starts_with($directory . '/', realpath($root) . '/')) {
        throw new ReleaseException('Release drafts must be stored outside the repository.');
    }
}

function prepare(string $root, string $directory, string $tag, string $ref, GitHubApi $api, ?string $base): void
{
    $prerelease = version($tag);
    requireScratch($root, $directory);

    if (file_exists($directory)) {
        throw new ReleaseException("{$directory} already exists; edit its notes rather than overwriting them.");
    }

    $entries = [];
    $drafts = [];

    foreach (libraries($root, $ref) as $path => $pin) {
        $libraryBase = $base ?? previousRelease($api->releases($pin['repository']), $tag, $prerelease)['tag_name'] ?? null;
        $local = "{$root}/{$path}";
        $baseCommit = $libraryBase !== null ? git($local, 'rev-parse', "refs/tags/{$libraryBase}^{commit}") : explode("\n", git($local, 'rev-list', '--max-parents=0', $pin['commit']))[0];
        git($local, 'merge-base', '--is-ancestor', $baseCommit, $pin['commit']);

        $entries[$path] = [...$pin, 'base' => $libraryBase, 'base_commit' => $baseCommit];
        $changes = git($local, 'log', '--format=%h %s', "{$baseCommit}..{$pin['commit']}");
        $diff = git($local, 'diff', '--stat', $baseCommit, $pin['commit']);
        $drafts[$path] = "DRAFT: review the actual diff and replace this evidence with English release notes.\n\n## 🧹 Chores\n\n```text\n{$changes}\n\n{$diff}\n```\n";
    }

    mkdir($directory, recursive: true);
    $manifest = ['schema' => 1, 'tag' => $tag, 'prerelease' => $prerelease, 'root_commit' => git($root, 'rev-parse', "{$ref}^{commit}"), 'libraries' => $entries];
    file_put_contents("{$directory}/manifest.json", json_encode($manifest, JSON_FLAGS) . "\n");
    file_put_contents("{$directory}/raxos.md", "DRAFT: write the root release notes after reviewing all library changes.\n\n## 🚀 Features\n");

    foreach ($drafts as $path => $draft) {
        file_put_contents("{$directory}/{$path}.md", $draft);
    }

    echo 'Prepared ' . count($entries) . " library changelog drafts in {$directory}.\n";
}

function buildBundle(string $root, string $directory, string $tag, string $ref): string
{
    requireScratch($root, $directory);
    $plan = json_decode(file_get_contents("{$directory}/manifest.json"), true, flags: JSON_THROW_ON_ERROR);
    $plan['notes'] = file_get_contents("{$directory}/raxos.md");

    foreach ($plan['libraries'] as $path => &$entry) {
        if (!preg_match('/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/', (string)$path)) {
            throw new ReleaseException("Unexpected library name: {$path}");
        }

        $entry['notes'] = file_get_contents("{$directory}/{$path}.md");
    }

    unset($entry);
    validatePlan($root, $plan, $tag, $ref);
    $output = "{$directory}/" . ASSET_NAME;
    file_put_contents($output, json_encode($plan, JSON_FLAGS) . "\n");
    echo "Validated library release data: {$output}\n";

    return $output;
}

function token(): string
{
    $token = getenv('GH_TOKEN') ?: null;

    if ($token === null && getenv('GITHUB_ACTIONS') !== 'true') {
        $token = trim((string)shell_exec('gh auth token 2>/dev/null')) ?: null;
    }

    return $token ?? throw new ReleaseException('Set RAXOS_RELEASE_TOKEN as a repository secret (GH_TOKEN locally).');
}

function main(array $argv): int
{
    $command = $argv[1] ?? '';
    $options = ['ref' => 'origin/main'];

    for ($index = 2; $index < count($argv); $index++) {
        $name = substr($argv[$index], 2);
        $options[$name] = $name === 'dry-run' ? true : ($argv[++$index] ?? '');
    }

    $required = static fn(string $name): string => $options[$name] ?? throw new ReleaseException("--{$name} is required for {$command}.");
    $root = dirname(__DIR__);
    version($required('tag'));

    switch ($command) {
        case 'validate':
            loadPlan($root, $required('bundle'), $options['tag'], $options['ref']);
            echo "Validated release data and all library notes.\n";

            return 0;

        case 'bundle':
            buildBundle($root, $required('directory'), $options['tag'], $options['ref']);

            return 0;

        case 'prepare':
            if (isset($options['base'])) {
                version($options['base']);
            }

            prepare($root, $required('directory'), $options['tag'], $options['ref'], new GitHub(token()), $options['base'] ?? null);

            return 0;

        case 'publish':
            $api = new GitHub(token());
            $rootApi = new GitHub(getenv('RAXOS_ROOT_TOKEN') ?: token());
            $output = $options['output'] ?? null;
            $prepared = preflight($root, $required('bundle'), $options['tag'], $api, $rootApi);
            record($prepared, $output);

            try {
                publish($prepared, $api, isset($options['dry-run']) || getenv('RAXOS_RELEASE_DRY_RUN') === 'true', static fn(array $items) => record($items, $output));
            } finally {
                record($prepared, $output);
            }

            return 0;

        default:
            throw new ReleaseException('Usage: php tools/release.php prepare|bundle|validate|publish --tag <version> [--ref <ref>] [--base <tag>] [--directory <path>] [--bundle <file>] [--output <file>] [--dry-run]');
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        exit(main($argv));
    } catch (Throwable $exception) {
        fwrite(STDERR, "Release failed: {$exception->getMessage()}\n");
        exit(1);
    }
}
