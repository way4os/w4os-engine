<?php

declare(strict_types=1);

namespace W4OS\Engine\Support;

use W4OS\Engine\Runtime\Core;
use W4OS\Engine\Runtime\Environment;

/**
 * The versions of what matters on a machine, for `--version`: the projects of the family (the version of the package that installed
 * them, else their git version in a clone, else the version being worked on), the cores of OpenSimulator, the runtimes.
 *
 *     Versions::engine();                                      // "3.0.0~beta.14+12.g1a2b3c4"
 *     Versions::all($environment, ['w4os-cli' => $cli]);    // name => version, what was given first
 *
 * The version of the engine is read at every answer of its API (Router::VERSION_HEADER): from the file its build wrote in the
 * package, from git once for a commit in a clone, never from the system each time.
 */
final class Versions
{
    /** A tag that is a version (1.2.3, v1.2.3, 3.0.0-beta.4), not the tag of a step. */
    private const TAG = '/^v?[0-9]+(\.[0-9]+)+([-+~][0-9A-Za-z.+~-]*)?$/';

    /** The version of the engine, read once. */
    private static ?string $engine = null;

    /**
     * The version of a project from its folder, `unknown` when nothing tells it.
     *
     * @param bool $stamped whether the build of its package writes its version in the `.version` it ships (the engine's does)
     * @param ?string $packaged the folder its package installs it in, /usr/share/<package> when not given
     */
    public static function of(string $root, string $package, bool $stamped = false, ?string $packaged = null): string
    {
        $root = rtrim((string) (realpath($root) ?: $root), '/');
        $packaged ??= "/usr/share/$package";
        $packaged = rtrim((string) (realpath($packaged) ?: $packaged), '/');
        $said = is_file("$root/.version") ? trim((string) file_get_contents("$root/.version")) : '';
        // Installed by a package: its folder is the package's. The version its build wrote there, else the one dpkg has
        if (str_starts_with($root, $packaged)) {
            if ($stamped && $said !== '') {
                return $said;
            }
            if (($version = self::package($package)) !== null) {
                return $version;
            }
        }
        if (file_exists("$root/.git") && ($described = self::described($root, $said)) !== null) {
            return $described;
        }

        return $said !== '' ? "$said (development)" : 'unknown';
    }

    /** The version of the engine. */
    public static function engine(): string
    {
        return self::$engine ??= self::of(dirname(__DIR__, 2), 'w4os-engine', true);
    }

    /**
     * The version of a clone, as a build of its commit has it (build-tools): its tag, else the last version tag with the commits
     * since and the hash (3.0.0-beta.15+53.g0f8693d), else the version being worked on with all the commits. Asked to git once for
     * a state of the clone (its commit, its tags), then kept. Null when git does not tell.
     */
    private static function described(string $root, string $base): ?string
    {
        $git = "$root/.git";
        // A worktree: its own folder of git, the tags in the one it shares
        if (is_file($git) && preg_match('/^gitdir:\s*(.+)$/m', (string) file_get_contents($git), $m) === 1) {
            $git = str_starts_with(trim($m[1]), '/') ? trim($m[1]) : "$root/" . trim($m[1]);
        }
        $common = is_file("$git/commondir") ? trim((string) file_get_contents("$git/commondir")) : '';
        $common = $common === '' ? $git : (str_starts_with($common, '/') ? $common : "$git/$common");
        $moved = static fn(string $path): int => file_exists($path) ? (int) filemtime($path) : 0;
        $log = "$git/logs/HEAD";
        $key = is_file($log) ? implode('|', [$root, $moved($log), filesize($log), $moved("$common/refs/tags"), $moved("$common/packed-refs")]) : null;
        $kept = sys_get_temp_dir() . '/w4os-version-' . md5($root) . (function_exists('posix_geteuid') ? '-' . posix_geteuid() : '');
        if ($key !== null && is_file($kept)) {
            [$was, $version] = explode("\n", (string) file_get_contents($kept)) + [1 => ''];
            if ($was === $key && $version !== '') {
                return $version;
            }
        }
        $version = self::describe($root, $base);
        $key !== null && $version !== null && @file_put_contents($kept, "$key\n$version", LOCK_EX);

        return $version;
    }

    /** The version git tells for a clone (described()), asked now. */
    private static function describe(string $root, string $base): ?string
    {
        $git = 'git -C ' . escapeshellarg($root);
        $long = trim((string) @shell_exec("$git describe --tags --long --match '[0-9]*' --match 'v[0-9]*' 2>/dev/null"));
        if (preg_match('/^(.+)-([0-9]+)-g([0-9a-f]+)$/', $long, $m) === 1 && preg_match(self::TAG, $m[1]) === 1) {
            $tag = preg_replace('/^v/', '', $m[1]);

            return $m[2] === '0' ? $tag : "$tag+$m[2].g$m[3]";
        }
        [$count, $hash] = array_pad(preg_split('/\s+/', trim((string) @shell_exec("$git rev-list --count HEAD 2>/dev/null; $git rev-parse --short HEAD 2>/dev/null")), -1, PREG_SPLIT_NO_EMPTY) ?: [], 2, '');
        if ($hash === '') {
            return null;
        }
        if ($base === '') {
            return $hash;
        }

        return (str_contains($base, '-') ? $base : "$base-dev") . "+$count.g$hash";
    }

    /**
     * Everything that matters: what is given first (the command line that asks), the engine, rest-php, the helpers, the site and the
     * kit when they are here, each core of the install, .NET and PHP.
     *
     * @param array<string,string> $first
     * @return array<string,string> name => version
     */
    public static function all(Environment $environment, array $first = []): array
    {
        $versions = $first + ['w4os-engine' => self::engine()];
        if (class_exists(\OpenSim_Rest::class)) {
            $versions['opensim-rest-php'] = self::of(dirname((string) (new \ReflectionClass(\OpenSim_Rest::class))->getFileName()), 'opensim-rest-php');
        }
        ($helpers = \W4OS\Engine\Config\Components::root($environment->layout, 'helpers')) !== '' && ($versions['w4os-helpers'] = self::of($helpers, 'w4os-helpers'));
        foreach (['w4os-site', 'opensim-kit'] as $package) {
            ($version = self::package($package)) !== null && ($versions[$package] = $version);
        }
        foreach (Core::all($environment->layout->coreRoot()) as $core) {
            $versions['OpenSimulator ' . $core->name()] = self::package('opensim-' . $core->name()) ?? ($core->version() !== '' ? $core->version() : $core->name());
        }
        $runtimes = (string) @shell_exec('dotnet --list-runtimes 2>/dev/null');
        if (preg_match_all('/^Microsoft\.NETCore\.App (\S+)/m', $runtimes, $m) > 0) {
            $versions['.NET'] = implode(', ', $m[1]);
        }
        $versions['PHP'] = PHP_VERSION;

        return $versions;
    }

    /** The version of an installed package, null when dpkg does not have it installed. */
    private static function package(string $package): ?string
    {
        if (!is_dir('/var/lib/dpkg')) {
            return null;
        }
        $version = trim((string) @shell_exec('dpkg-query -W -f=\'${db:Status-Abbrev} ${Version}\' ' . escapeshellarg($package) . ' 2>/dev/null'));

        return preg_match('/^ii\s+(\S+)$/', $version, $m) === 1 ? $m[1] : null;
    }
}
