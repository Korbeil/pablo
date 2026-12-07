<?php

declare(strict_types=1);

defined('CASTOR_USE_CHDIR') || define('CASTOR_USE_CHDIR', false);

use Castor\Attribute\AsOption;
use Castor\Attribute\AsTask;
use Symfony\Component\Finder\Finder;

use function Castor\context;
use function Castor\finder;
use function Castor\fs;
use function Castor\io;
use function Castor\PHPQa\create_tools;
use function Castor\PHPQa\phpstan;
use function Castor\PHPQa\twig_cs_fixer;
use function Castor\run;
use function Castor\run_php;

/**
 * PABLO QA tasks, powered by the remote `castor-php/php-qa` package
 * (see castor.composer.json). Runs against the Symfony Console app in app/.
 */

#[AsTask(name: 'cs-fixer', namespace: 'qa', description: 'Fix coding standards in app/{src,tests,config,public} and the site builder')]
function qa_cs_fixer(): void
{
    cs_fixer([]);
}

#[AsTask(name: 'cs:check', namespace: 'qa', description: 'Check coding standards without modifying files (CI)')]
function qa_cs_check(): void
{
    cs_fixer(['--dry-run', '--diff']);
}

/**
 * php-cs-fixer over the files the Finder in app/.php-cs-fixer.php lists — the
 * one place the covered paths are declared (no path arguments here). It runs
 * from app/ so it reads app/composer.json (the project's minimum PHP version);
 * the tool itself stays installed under the repo root's .castor/.
 *
 * @param list<string> $options
 */
function cs_fixer(array $options): void
{
    // Same as php_cs_fixer(), but with its own working directory: php_cs_fixer()
    // would also move the tool sandbox, which create_tools() roots at the
    // context's working directory.
    $tool = create_tools('php-cs-fixer', ['friendsofphp/php-cs-fixer' => '*']);
    run_php(
        $tool . '/vendor/bin/php-cs-fixer',
        ['fix', '--config', '.php-cs-fixer.php', ...$options],
        context()->withWorkingDirectory(__DIR__ . '/app'),
    );
}

#[AsTask(name: 'twig-cs-fixer', namespace: 'qa', description: 'Lint and fix Twig templates in app/templates')]
function qa_twig_cs_fixer(): void
{
    twig_cs_fixer(['lint', '--fix', __DIR__ . '/app/templates']);
}

#[AsTask(name: 'twig-cs:check', namespace: 'qa', description: 'Lint Twig templates in app/templates without modifying them (CI)')]
function qa_twig_cs_check(): void
{
    twig_cs_fixer(['lint', __DIR__ . '/app/templates']);
}

#[AsTask(name: 'phpstan', namespace: 'qa', description: 'Run PHPStan static analysis on app/src and app/tests', aliases: ['phpstan'])]
function qa_phpstan(bool $generateBaseline = false): void
{
    $args = ['analyse', '--configuration', __DIR__ . '/app/phpstan.neon', '--memory-limit=-1', '-v'];
    if ($generateBaseline) {
        $args[] = '--generate-baseline';
        $args[] = __DIR__ . '/app/phpstan-baseline.neon';
    }

    // Prefer phpstan installed as an app dev dependency: it runs in CI from the
    // normal `composer install` (see .github/workflows/ci.yml) and avoids the
    // fragile in-process Composer tool sandbox. The sandbox below stays as the
    // fallback for checkouts that never ran `composer install` in app/.
    $appBinary = __DIR__ . '/app/vendor/bin/phpstan';
    if (is_file($appBinary) && is_file(__DIR__ . '/app/vendor/autoload.php')) {
        run(['php', $appBinary, ...$args]);

        return;
    }

    // The static castor runtime ships without ext-simplexml, which
    // phpstan/phpstan-symfony requires at install time; skip that one platform
    // check so the tool sandbox installs on any castor build (CI included).
    putenv('COMPOSER_IGNORE_PLATFORM_REQS=ext-simplexml');

    // The Symfony extension is installed into the phpstan tool sandbox, not
    // app/composer.json — that is not where this phpstan runs from.
    // containerXmlPath is deliberately NOT configured: it would require a
    // warmed debug cache and break analysis on a clean checkout.
    phpstan($args, extraDependencies: [
        'phpstan/extension-installer' => '^1.4',
        'phpstan/phpstan-symfony' => '^2.0',
    ]);
}

/**
 * In parallel by default (paratest: one worker per CPU core, each with its own
 * test container cache, see Pablo\App\Kernel::testWorkerSuffix()); --serial
 * runs plain phpunit in one process.
 */
#[AsTask(name: 'test', namespace: 'qa', description: 'Run the PHPUnit suite (in parallel; --serial for one process)', aliases: ['test'])]
function qa_test(
    #[AsOption(description: 'Run plain phpunit in a single process')]
    bool $serial = false,
): void {
    run(
        ['composer', $serial ? 'test:serial' : 'test'],
        context()->withWorkingDirectory(__DIR__ . '/app'),
    );
}

#[AsTask(name: 'build', namespace: 'site', description: 'Build the website (site/) into _site/')]
function site_build(string $base = '/'): void
{
    if (!is_file(__DIR__ . '/site/build/vendor/autoload.php')) {
        run(['composer', 'install', '--no-interaction'], context()->withWorkingDirectory(__DIR__ . '/site/build'));
    }
    run(['php', __DIR__ . '/site/build/build.php', '--base=' . $base]);
}

#[AsTask(name: 'serve', namespace: 'site', description: 'Build the website and preview it on http://127.0.0.1:8000')]
function site_serve(int $port = 8000): void
{
    site_build();
    io()->success("Serving _site/ on http://127.0.0.1:{$port} — Ctrl+C to stop");
    run(['php', '-S', "127.0.0.1:{$port}", '-t', __DIR__ . '/_site'], context()->withTimeout(null));
}

#[AsTask(name: 'install', namespace: '', description: 'Install from this checkout: app dependencies, then pablo system:install (shim, agents/commands, scheduler)')]
function install(): void
{
    // App dependencies (incl. dev tools such as PHPUnit), then the qa tools
    // (phpstan / php-cs-fixer) are fetched on first use by the qa:* tasks.
    run(
        ['composer', 'install'],
        context()->withWorkingDirectory(__DIR__ . '/app'),
    );
    // From a checkout, system:install writes a ~/.local/bin/pablo shim that
    // runs `php app/bin/pablo` (the binary is what end users install).
    run(['php', __DIR__ . '/app/bin/pablo', 'system:install']);
}

/** Extensions compiled into the static PHP (static-php-cli); keep in step with .github/workflows/binary.yml. */
const BINARY_EXTENSIONS = 'phar,ctype,iconv,mbstring,tokenizer,filter,posix,pcntl,dom,xml,zlib,openssl';

/**
 * ini baked into the binary by `spc micro:combine`; keep in step with
 * .github/workflows/binary.yml. No opcache.enable_cli=1: with PHP 8.5 micro
 * (static-php-cli 2.8.6) it segfaults at startup, even on a one-line script.
 */
const BINARY_INI = ['memory_limit=512M'];

#[AsTask(name: 'binary', namespace: 'build', description: 'Build the standalone binary: Box phar (dist/pablo.phar), then micro.sfx + phar (dist/pablo)')]
function build_binary(
    #[AsOption(description: 'micro.sfx built by static-php-cli (spc build ... --build-micro); without it only the phar is built')]
    string $micro = '',
    #[AsOption(description: 'static PHP CLI built alongside micro.sfx (spc build ... --build-cli): embedded so `pablo web` can run php -S')]
    string $phpCli = '',
    #[AsOption(description: 'static-php-cli binary used for micro:combine')]
    string $spc = 'spc',
    #[AsOption(description: 'Box binary (default: box on the PATH, else a box.phar downloaded into dist/tools)')]
    string $box = '',
): void {
    $dist = __DIR__ . '/dist';
    $stage = $dist . '/stage';

    // Build from a copy: `composer install --no-dev` and asset-map:compile must
    // not touch the checkout (its vendor/ has the dev tools, and compiled
    // assets in app/public/assets would shadow the dev AssetMapper).
    io()->section('Staging the sources in dist/stage');
    fs()->remove($stage);
    $copy = static function (string $from, ?Finder $finder = null) use ($stage): void {
        $finder ??= finder()->in(__DIR__ . '/' . $from)->ignoreDotFiles(false);
        fs()->mirror(__DIR__ . '/' . $from, $stage . '/' . $from, $finder);
    };
    // Anchored notPath(), not exclude(): exclude('vendor') would also drop
    // assets/vendor (the dashboard's vendored JS).
    $copy('app', finder()->in(__DIR__ . '/app')->ignoreDotFiles(false)
        ->notPath(['#^vendor(/|$)#', '#^var(/|$)#', '#^tests(/|$)#', '#^public/assets(/|$)#', '#^config/reference\.php$#']));
    foreach (['opencode', 'systemd', 'launchd'] as $directory) {
        $copy($directory);
    }
    fs()->copy(__DIR__ . '/examples/config.yaml', $stage . '/examples/config.yaml');

    io()->section('composer install --no-dev');
    run(
        ['composer', 'install', '--no-dev', '--no-interaction', '--prefer-dist', '--classmap-authoritative', '--no-progress'],
        context()->withWorkingDirectory($stage . '/app'),
    );

    io()->section('asset-map:compile');
    run(['php', 'bin/console', 'asset-map:compile', '--env=prod', '--no-debug'], context()->withWorkingDirectory($stage . '/app'));

    // A local build is no release: its version is the first 7 characters of
    // the commit SHA, as a pull-request build of .github/workflows/binary.yml
    // (never `git describe`, which would report <last release>-N-g<hash>).
    $version = short_sha('HEAD');
    $config = json_decode((string) file_get_contents(__DIR__ . '/app/box.json'), true, flags: \JSON_THROW_ON_ERROR);
    $config['replacements'] = ['package_version' => $version];
    file_put_contents($stage . '/app/box.json', json_encode($config, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES));

    io()->section("box compile (version {$version})");
    $box = '' !== $box ? $box : box_binary($dist . '/tools');
    run(['php', '-d', 'phar.readonly=0', $box, 'compile', '--no-interaction', '--config', $stage . '/app/box.json'], context()->withWorkingDirectory($stage . '/app'));
    if ('' !== $phpCli) {
        io()->section('Embedding the PHP CLI (bin/php)');
        embed_php_cli($stage . '/dist/pablo.phar', $phpCli);
    }
    fs()->copy($stage . '/dist/pablo.phar', $dist . '/pablo.phar', true);
    io()->success('dist/pablo.phar');

    if ('' === $micro) {
        io()->note([
            'No --micro given: only the phar was built (it needs a PHP to run).',
            'Build a micro.sfx with static-php-cli, then pass it with --micro:',
            '  spc download --for-extensions=' . BINARY_EXTENSIONS . ' --with-php=8.5 --prefer-pre-built',
            '  spc build ' . BINARY_EXTENSIONS . ' --build-micro --build-cli   # -> buildroot/bin/micro.sfx, buildroot/bin/php',
            'then: castor build:binary --micro=buildroot/bin/micro.sfx --php-cli=buildroot/bin/php --spc=spc',
        ]);

        return;
    }

    if ('' === $phpCli) {
        io()->warning('No --php-cli: `pablo web` will need a php on the PATH (micro has no php -S).');
    }

    io()->section('spc micro:combine');
    $combine = [$spc, 'micro:combine', $dist . '/pablo.phar', '--with-micro=' . $micro, '--output=' . $dist . '/pablo'];
    foreach (BINARY_INI as $ini) {
        $combine[] = '-I';
        $combine[] = $ini;
    }
    // spc writes its log/ into the working directory: keep it out of the checkout.
    run($combine, context()->withWorkingDirectory($dist));
    run([$dist . '/pablo', '--version']);
    io()->success('dist/pablo');
}

#[AsTask(name: 'create', namespace: 'release', description: 'Publish a release of the last main commit (named YYYYMMDD after the UTC date, YYYYMMDD.1, .2… for the same day\'s next ones) through the Binary workflow')]
function release_create(
    #[AsOption(description: 'do not flag the release as the latest one (the installer and pablo update keep installing the current latest)')]
    bool $noLatest = false,
): int {
    // The release is made by .github/workflows/binary.yml, not here: it only
    // creates it once the four binaries are built, so `releases/latest`
    // (what the installer and `pablo update` read) never points at a release
    // without binaries. It also names it (its version job), so two runs can
    // never pick the same name.
    run(['git', 'fetch', '--quiet', 'origin', 'main']);
    $sha = trim(run(['git', 'rev-parse', 'origin/main'], context()->withQuiet())->getOutput());

    // Fail early on what the workflow would refuse anyway: one release per commit.
    $tags = run(['gh', 'api', 'repos/{owner}/{repo}/tags', '--paginate', '--jq', '.[] | select(.commit.sha == "'.$sha.'") | .name'], context()->withQuiet());
    $existing = trim($tags->getOutput());
    if ('' !== $existing) {
        io()->error("main's last commit already has a release: {$existing} (main has not moved since).");

        return 1;
    }

    run([
        'gh', 'workflow', 'run', 'binary.yml', '--ref', 'main',
        '-f', 'release=true',
        '-f', 'latest='.($noLatest ? 'false' : 'true'),
    ]);

    io()->success([
        "Binary workflow started on main ({$sha}).",
        'Release '.gmdate('Ymd').' (or '.gmdate('Ymd').'.<n> if one was already made today) is published once the four builds pass'.($noLatest ? ', without the latest flag.' : ', flagged latest.'),
        'Follow it with: gh run list --workflow binary.yml   (then gh run watch <id>)',
    ]);

    return 0;
}

/**
 * Downloads the release workflow makes of each of its own assets: it fetches
 * every asset once after publishing, so a fresh release shows 1 everywhere.
 */
const CI_DOWNLOADS_PER_ASSET = 1;

#[AsTask(name: 'list', namespace: 'release', description: 'List the last releases with their downloads (the "Latest" one is what the installer and pablo update install)')]
function release_list(
    #[AsOption(description: 'how many releases to show')]
    int $limit = 10,
): int {
    if ($limit < 1) {
        io()->error('--limit must be at least 1.');

        return 1;
    }

    $quiet = context()->withQuiet();
    $releases = [];
    $page = 1;
    while (\count($releases) < $limit) {
        $perPage = min(100, $limit);
        $batch = json_decode(
            run(['gh', 'api', "repos/{owner}/{repo}/releases?per_page={$perPage}&page={$page}"], $quiet)->getOutput(),
            true,
            flags: \JSON_THROW_ON_ERROR,
        );
        if (!\is_array($batch) || [] === $batch) {
            break;
        }
        array_push($releases, ...$batch);
        if (\count($batch) < $perPage) {
            break;
        }
        ++$page;
    }
    $releases = \array_slice($releases, 0, $limit);

    if ([] === $releases) {
        io()->writeln('No release yet.');

        return 0;
    }

    // No latest release answers 404: then no row is flagged.
    $latest = run(['gh', 'api', 'repos/{owner}/{repo}/releases/latest', '--jq', '.tag_name'], $quiet->withAllowFailure());
    $latestTag = $latest->isSuccessful() ? trim($latest->getOutput()) : '';

    // Only the binaries (pablo-<os>-<arch>) count, summed per OS whatever
    // the arch; the checksums are left out.
    $osOf = static function (string $asset): ?string {
        if (!preg_match('/^pablo-([^-]+)-/', $asset, $m)) {
            return null;
        }

        return match ($m[1]) {
            'linux' => 'Linux',
            'macos' => 'macOS',
            default => $m[1],
        };
    };

    // One column per OS seen.
    $columns = [];
    foreach ($releases as $release) {
        foreach ($release['assets'] ?? [] as $asset) {
            if (null !== $os = $osOf($asset['name'])) {
                $columns[$os] = true;
            }
        }
    }
    ksort($columns);
    $columns = array_keys($columns);

    $rows = [];
    foreach ($releases as $release) {
        $counts = [];
        foreach ($release['assets'] ?? [] as $asset) {
            if (null !== $os = $osOf($asset['name'])) {
                $counts[$os] = ($counts[$os] ?? 0) + max(0, (int) $asset['download_count'] - CI_DOWNLOADS_PER_ASSET);
            }
        }
        $status = match (true) {
            (bool) ($release['draft'] ?? false) => 'Draft',
            (bool) ($release['prerelease'] ?? false) => 'Pre-release',
            $release['tag_name'] === $latestTag => 'Latest',
            default => '',
        };
        $row = [$release['tag_name'], $status, substr((string) ($release['published_at'] ?? ''), 0, 10)];
        foreach ($columns as $os) {
            $row[] = isset($counts[$os]) ? (string) $counts[$os] : '-';
        }
        $row[] = (string) array_sum($counts);
        $rows[] = $row;
    }

    $headers = ['Release', '', 'Published', ...$columns, 'Total'];

    io()->table($headers, $rows);
    io()->writeln(\sprintf('<comment>Downloads exclude the %d per asset the release workflow makes itself.</comment>', CI_DOWNLOADS_PER_ASSET));

    return 0;
}

/**
 * Add the static PHP CLI to the phar as bin/php: `pablo web` extracts it to
 * run php -S, which the micro SAPI does not have (see Pablo\Web\PhpServer).
 * The CLI does it itself: phar.readonly can only be lifted at startup, and the
 * PHP running castor may be a static binary too. Keep in step with
 * .github/workflows/binary.yml.
 */
function embed_php_cli(string $phar, string $phpCli): void
{
    run([
        $phpCli, '-n', '-d', 'phar.readonly=0', '-r',
        '$p = new Phar($argv[1]); $p->addFile($argv[2], "bin/php"); $p["bin/php"]->compress(Phar::GZ);',
        '--', $phar, $phpCli,
    ]);
}

/**
 * The version of a binary that is no release: the first 7 characters of the
 * commit SHA. A fixed length, unlike `%h`, whose length depends on the clone —
 * the workflow computes the same with ${GITHUB_SHA::7}.
 */
function short_sha(string $ref): string
{
    return substr(trim(run(['git', 'rev-parse', $ref], context()->withQuiet())->getOutput()), 0, 7);
}

/** `box` from the PATH, else the latest box.phar, downloaded once into $tools. */
function box_binary(string $tools): string
{
    $onPath = trim(run(['sh', '-c', 'command -v box || true'], context()->withQuiet())->getOutput());
    if ('' !== $onPath) {
        return $onPath;
    }
    $phar = $tools . '/box.phar';
    if (!is_file($phar)) {
        fs()->mkdir($tools);
        run(['curl', '-fsSL', '-o', $phar, 'https://github.com/box-project/box/releases/latest/download/box.phar']);
    }

    return $phar;
}

/**
 * Root twg commands PABLO's read-only agents keep: Jira and Confluence (whose
 * own write commands are denied one by one) and twg's help.
 */
const TWG_KEPT_ROOTS = ['jira', 'confluence', 'help', 'help-map', 'whoami'];

/**
 * Free commands twg doesn't label as writes that agents still may not run:
 * they bill Rovo credits ("Enriched" in twg's catalog).
 */
const TWG_PAID_READS = ['jira workitem similar'];

#[AsTask(name: 'deny-list', namespace: 'twg', description: 'Regenerate opencode/agents/shared/twg-deny.txt (the twg commands PABLO agents may not run) from the installed twg')]
function twg_deny_list(): int
{
    $quiet = context()->withQuiet();
    $version = trim(run(['twg', '--version'], $quiet)->getOutput());

    // Every root command but the kept ones (aliases included), from twg's own help.
    $denied = ['-']; // a flag before the command would slip past every prefix below
    foreach (explode("\n", run(['twg', '--help'], $quiet)->getOutput()) as $line) {
        // `  name|alias [options] <arg>   Description`: a command line, not prose.
        if (1 !== preg_match('/^  ([a-z][a-z-]*(?:\|[a-z][a-z-]*)*)(?: [\[<][^\]>]*[\]>])*\s{2,}\S/', $line, $m)) {
            continue;
        }
        foreach (explode('|', $m[1]) as $name) {
            if (!\in_array($name, TWG_KEPT_ROOTS, true)) {
                $denied[] = $name;
            }
        }
    }

    // Jira's and Confluence's writes, as twg labels them (`access: mutation`).
    $access = [];
    foreach (['jira', 'confluence'] as $namespace) {
        $commands = twg_leaves(run(['twg', 'help', 'describe', $namespace, '--depth', 'all'], $quiet)->getOutput(), $namespace);
        foreach (array_chunk($commands, 10) as $batch) {
            $described = json_decode(run(['twg', 'help', 'describe', ...$batch], $quiet)->getOutput(), true, flags: \JSON_THROW_ON_ERROR);
            foreach ($described['results'] as $result) {
                $access[$result['target']] = 'mutation' === ($result['record']['access'] ?? null);
            }
        }
    }
    foreach ($access as $command => $writes) {
        if (!$writes) {
            continue;
        }
        // The shortest prefix (below the namespace) whose commands all write.
        $words = explode(' ', $command);
        for ($n = 2; $n <= \count($words); ++$n) {
            $prefix = implode(' ', \array_slice($words, 0, $n));
            $under = array_filter($access, static fn (string $c): bool => $c === $prefix || str_starts_with($c, $prefix.' '), \ARRAY_FILTER_USE_KEY);
            if (!\in_array(false, $under, true)) {
                $denied[] = $prefix;

                break;
            }
        }
    }
    $denied = array_values(array_unique([...$denied, ...TWG_PAID_READS]));
    sort($denied);

    $header = <<<TXT
        # Generated by `castor twg:deny-list` from twg {$version}: do not edit by hand.
        # The twg commands PABLO's read-only agents may not run, one command prefix
        # per line, each rendered by AgentTemplates as a `*twg <prefix>*` shell deny
        # rule (`-` stands for any flag put before the command). Kept: Jira and
        # Confluence reads, help, whoami.

        TXT;
    fs()->dumpFile(__DIR__.'/opencode/agents/shared/twg-deny.txt', $header.implode("\n", $denied)."\n");
    io()->success(\sprintf('%d twg command prefixes denied (twg %s).', \count($denied), $version));

    return 0;
}

/**
 * The executable commands under a namespace, out of `twg help describe
 * <namespace> --depth all`'s YAML tree (`name:` nests, `$: [a, b]` lists
 * the commands at that level).
 *
 * @return list<string> e.g. "jira workitem get"
 */
function twg_leaves(string $yaml, string $namespace): array
{
    $commands = [];
    $path = [];
    $inTree = false;
    foreach (explode("\n", $yaml) as $line) {
        if ('tree:' === $line) {
            $inTree = true;

            continue;
        }
        if (!$inTree || 1 !== preg_match('/^( +)(\$|[a-z][a-z-]*): ?(.*)$/', $line, $m)) {
            continue;
        }
        $depth = intdiv(\strlen($m[1]), 2) - 1;
        $path = \array_slice($path, 0, $depth);
        if ('$' === $m[2]) {
            foreach (array_map('trim', explode(',', trim($m[3], '[] '))) as $leaf) {
                $commands[] = implode(' ', [$namespace, ...$path, $leaf]);
            }
        } else {
            $path[] = $m[2];
        }
    }

    return $commands;
}
