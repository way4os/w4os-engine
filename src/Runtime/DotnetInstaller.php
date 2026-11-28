<?php

declare(strict_types=1);

namespace W4OS\Engine\Runtime;

use W4OS\Engine\Provisioning\UiInterface;

/**
 * Installs what OpenSimulator needs to run on this machine, when it is missing: the native library libgdiplus, which the regions
 * draw their dynamic textures with and stop at once without, and the .NET runtime of the major a core targets (Core::dotnetMajor(),
 * never a newer one: .NET 9 removed what its asset cache writes with), from the system packages when they have it, from a runtime
 * installed elsewhere, or with the install script of Microsoft, beside the runtimes already there.
 *
 * As root the runtime is installed for every user, the service account included; otherwise in ~/.dotnet. The questions go through
 * the interface it is given, which answers them its own way (a person, or the defaults).
 */
final class DotnetInstaller
{
    private const SCRIPT = 'https://builds.dotnet.microsoft.com/dotnet/scripts/v1/dotnet-install.sh';

    /** The config of curl the script of Microsoft downloads with: a download that brings nothing for a minute is stopped, not waited on. */
    public const CURLRC = "speed-limit = 1024\nspeed-time = 60\nretry-max-time = 300\n";

    /** @var \Closure(string):string */
    private \Closure $capture;

    /** @var \Closure(string):int */
    private \Closure $run;

    /**
     * @param ?\Closure(string):string $capture the output of a command, empty when it fails (default: the shell)
     * @param ?\Closure(string):int $run runs a command, its output shown, gives its status (default: the shell)
     * @param ?bool $root whether this process is root (default: it is told)
     * @param string $linkDirectory where `dotnet` is linked for every user, when root
     */
    public function __construct(
        private readonly UiInterface $ui,
        ?\Closure $capture = null,
        ?\Closure $run = null,
        private readonly ?bool $root = null,
        private readonly string $os = PHP_OS_FAMILY,
        private readonly string $home = '',
        private readonly string $linkDirectory = '/usr/local/bin',
    ) {
        $this->capture = $capture ?? static fn(string $command): string => ShellService::capture($command)[1];
        $this->run = $run ?? static fn(string $command): int => ShellService::run($command);
    }

    /**
     * Make the .NET runtime of this major version available (a core targets it: Core::dotnetMajor()).
     *
     * @return bool whether it is there at the end
     */
    public function install(int $major): bool
    {
        $this->gdiplus();

        if ($this->suitable('dotnet', $major)) {
            $this->ui->note(sprintf(_('.NET %d found (%s), it can run OpenSim.'), $major, $this->path('dotnet')));

            return true;
        }
        $this->ui->note(sprintf(_('OpenSim needs the .NET %d runtime, not found on the PATH.'), $major));

        // The system packages: Ubuntu, or Debian with the repository of Microsoft
        $package = $this->systemRuntimePackage($major);
        if ($package !== null) {
            if (!$this->isRoot()) {
                $this->ui->error(sprintf(_('Install it as root: sudo apt install %s'), $package));

                return false;
            }
            if ($this->ui->confirm(sprintf(_('Install %s from the system packages?'), $package), true)) {
                if (($this->run)("apt-get install -y $package") !== 0) {
                    $this->ui->error(sprintf(_('Could not install %s'), $package));

                    return false;
                }

                return true;
            }
        }

        // A runtime installed elsewhere, not on the PATH
        $existing = trim($this->ui->text(_('Path of an installed dotnet executable (empty to install one)'), ''));
        if ($existing !== '') {
            is_dir($existing) && ($existing = rtrim($existing, '/') . '/dotnet');
            if (!is_executable($existing)) {
                $this->ui->error(sprintf(_('%s is not an executable'), $existing));

                return false;
            }
            if (!$this->suitable($existing, $major)) {
                $this->ui->error(sprintf(_('%s has no .NET %d runtime'), $existing, $major));

                return false;
            }
            $this->link((string) (realpath($existing) ?: $existing));

            return true;
        }

        return $this->fromScript($major);
    }

    /** The native library of the regions: installed from the system packages when this process may, else said. */
    private function gdiplus(): void
    {
        if ($this->os !== 'Linux' || $this->hasLibrary('gdiplus')) {
            return;
        }
        if ($this->isRoot() && $this->candidate('libgdiplus')) {
            if (
                $this->ui->confirm(_('Install libgdiplus, needed by the regions?'), true) &&
                ($this->run)('apt-get install -y libgdiplus') !== 0
            ) {
                $this->ui->error(_('Could not install libgdiplus'));
            }

            return;
        }
        $this->ui->warn(
            _(
                'OpenSim regions also need libgdiplus: install it with your package manager (e.g. sudo apt install libgdiplus).',
            ),
        );
    }

    /** The install script of Microsoft, into a folder for every user as root, in the home of the person otherwise. */
    private function fromScript(int $major): bool
    {
        $home = $this->home !== '' ? $this->home : (string) getenv('HOME');
        $default = $this->isRoot() ? '/usr/local/share/dotnet' : "$home/.dotnet";
        $dir = trim($this->ui->text(_('Install directory'), $default)) ?: $default;
        if (
            !$this->ui->confirm(
                sprintf(_("Install the .NET %d runtime in %s with Microsoft's install script?"), $major, $dir),
                true,
            )
        ) {
            $this->ui->error(sprintf(_('OpenSim cannot run without the .NET %d runtime'), $major));

            return false;
        }

        // The runtime needs ICU, which a minimal system may lack
        if (
            $this->isRoot() &&
            $this->exists('apt-get') &&
            !str_contains(($this->capture)('ldconfig -p'), 'libicuuc.so')
        ) {
            $names = array_filter(
                explode("\n", ($this->capture)('apt-cache pkgnames libicu')),
                static fn(string $name): bool => preg_match('/^libicu\d+$/', $name) === 1,
            );
            usort($names, 'strnatcmp');
            if ($names !== [] && ($this->run)('apt-get install -y ' . escapeshellarg((string) end($names))) !== 0) {
                $this->ui->error(sprintf(_('Could not install %s'), (string) end($names)));

                return false;
            }
        }

        if (!$this->exists('curl')) {
            $this->ui->error(_('curl is needed to download the install script'));

            return false;
        }
        $script = sys_get_temp_dir() . '/dotnet-install-' . bin2hex(random_bytes(4)) . '.sh';
        $curl = "$script.curl";
        try {
            if (($this->run)('curl -fsSL --connect-timeout 20 --max-time 120 ' . self::SCRIPT . ' -o ' . escapeshellarg($script)) !== 0) {
                $this->ui->error(_('Could not download dotnet-install.sh'));

                return false;
            }
            @mkdir($curl) && file_put_contents("$curl/.curlrc", self::CURLRC);
            $status = ($this->run)(
                'CURL_HOME=' . escapeshellarg($curl) . ' bash ' .
                    escapeshellarg($script) .
                    ' --runtime dotnet --channel ' .
                    escapeshellarg("$major.0") .
                    ' --install-dir ' .
                    escapeshellarg($dir),
            );
        } finally {
            is_file($script) && unlink($script);
            is_file("$curl/.curlrc") && unlink("$curl/.curlrc");
            is_dir($curl) && rmdir($curl);
        }
        if ($status !== 0) {
            $this->ui->error(sprintf(_('The .NET %d runtime was not installed: its download from Microsoft failed, or stalled and was stopped after a minute without data.'), $major));

            return false;
        }
        $this->link("$dir/dotnet");

        return true;
    }

    /** Make a dotnet reachable by every user (root), or tell how. */
    private function link(string $dotnet): void
    {
        if ($this->isRoot()) {
            $link = rtrim($this->linkDirectory, '/') . '/dotnet';
            (is_link($link) || is_file($link)) && unlink($link);
            if (!symlink($dotnet, $link)) {
                $this->ui->error(sprintf(_('Could not link %s into %s'), $dotnet, $this->linkDirectory));

                return;
            }
            $this->ui->note(sprintf(_('Linked %s to %s'), $link, $dotnet));

            return;
        }
        $this->ui->note(
            sprintf(
                _("Add %s to your PATH, e.g. in ~/.profile:\n  export PATH=\"%s:\$PATH\""),
                dirname($dotnet),
                dirname($dotnet),
            ),
        );
    }

    /** Whether a dotnet has a runtime of this major. */
    private function suitable(string $dotnet, int $major): bool
    {
        preg_match_all(
            '/Microsoft\.NETCore\.App (\d+)\./',
            ($this->capture)(escapeshellarg($dotnet) . ' --list-runtimes 2>/dev/null'),
            $m,
        );

        return in_array($major, array_map('intval', $m[1]), true);
    }

    private function path(string $command): string
    {
        return trim(($this->capture)('command -v ' . escapeshellarg($command)));
    }

    private function exists(string $command): bool
    {
        return $this->path($command) !== '';
    }

    private function hasLibrary(string $name): bool
    {
        return str_contains(
            ($this->capture)('ldconfig -p 2>/dev/null || /sbin/ldconfig -p 2>/dev/null'),
            "lib$name.so",
        );
    }

    /** Whether the package manager has a package to install. */
    private function candidate(string $package): bool
    {
        if (!$this->exists('apt-cache')) {
            return false;
        }
        foreach (explode("\n", ($this->capture)('apt-cache policy ' . escapeshellarg($package))) as $line) {
            if (preg_match('/^\s*Candidate:\s*(\S+)/', $line, $m) === 1) {
                return $m[1] !== '(none)';
            }
        }

        return false;
    }

    /** The system package of the runtime of this major, null when the package manager has none. */
    private function systemRuntimePackage(int $major): ?string
    {
        return $this->candidate("dotnet-runtime-$major.0") ? "dotnet-runtime-$major.0" : null;
    }

    private function isRoot(): bool
    {
        return $this->root ??
            (function_exists('posix_geteuid') ? posix_geteuid() === 0 : trim(($this->capture)('id -u')) === '0');
    }
}
