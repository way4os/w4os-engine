<?php

declare(strict_types=1);

namespace W4OS\Engine\Provisioning;

use W4OS\Engine\Config\DirectoryLayout;
use W4OS\Engine\Config\Layout;
use W4OS\Engine\Runtime\Core;
use W4OS\Engine\Runtime\ShellService;

/**
 * The system layout of a machine that has none: the account the instances run as, the folders of the layout with their owner, and
 * `w4os.conf`. It needs root; a client that is not root runs it through sudo (`needed()` says whether to).
 */
final class SystemLayout
{
    /** The account the instances run as when the install does not name another. */
    public const USER = 'opensim';

    /** Where the packaged cores are, before the default root of the layout. */
    public const PACKAGED_CORES = '/usr/share/opensim';

    /** Whether a folder holds what another account owns (null: a walk of it). @var ?\Closure(string, string): bool */
    public static ?\Closure $holds = null;

    /**
     * @param ?\Closure(string):int $run runs a command, returns its status (default: the shell)
     * @param ?\Closure(string):bool $userExists whether an account exists (default: the system's)
     * @param ?bool $root whether this process is root (default: it is when its user id is 0)
     * @param ?\Closure(string):array|false $groupInfo the members of a system group (default: the system's)
     * @param ?string $conf the config file of the suite (default: the system one, Layout::systemFile())
     * @param ?ServiceUnits $units the units made to run as the account (default: the system's, when this process is root)
     * @param ?\Closure():bool $canMake whether an account can be made here (default: adduser or useradd is there)
     */
    public function __construct(
        private readonly UiInterface $ui,
        private readonly ?\Closure $run = null,
        private readonly ?\Closure $userExists = null,
        private readonly ?bool $root = null,
        private readonly ?\Closure $groupInfo = null,
        private readonly ?string $conf = null,
        private readonly ?ServiceUnits $units = null,
        private readonly ?\Closure $canMake = null,
    ) {}

    /** Whether the place of the grids cannot be written by whoever calls: the layout has to be made. */
    public static function needed(Layout $layout): bool
    {
        $existing = $layout->etcRoot();
        while ($existing !== dirname($existing) && !file_exists($existing)) {
            $existing = dirname($existing);
        }

        return !is_dir($existing) || !is_writable($existing);
    }

    /**
     * Make the account, the folders and `w4os.conf` (left as it is when it exists; the `opensim.conf` of before w4os, in the
     * folder of the grids, moved to its place as it is), the folders given to the account it names, and the units of the suite run
     * as that account. Run again when the account changes. A folder its account owns already is not gone through (an upgrade),
     * unless asked to ($follow): who moved files of another account in (a migration) has them given to the account.
     *
     * @return bool whether the layout is there at the end
     */
    public function prepare(Layout $layout, bool $follow = false): bool
    {
        $root = $this->root ?? (function_exists('posix_geteuid') && posix_geteuid() === 0);
        if (!$root) {
            $this->ui->error(_('Making the system layout needs root.'));

            return false;
        }
        $conf = $this->conf ?? Layout::systemFile();
        // The config of before w4os, in the folder of the grids, moved to its place first: its settings are the ones of the install
        $legacy = rtrim($layout->etcRoot(), '/') . '/' . Layout::LEGACY_FILE;
        if (!is_file($conf) && is_file($legacy)) {
            if ((!is_dir(dirname($conf)) && !@mkdir(dirname($conf), 0o755, true)) || !@rename($legacy, $conf)) {
                $this->ui->error(sprintf(_('Could not move %s to %s.'), $legacy, $conf));

                return false;
            }
            $this->ui->note(sprintf(_('Moved %s to %s.'), $legacy, $conf));
            $layout = Layout::load($conf, $layout->all());
        }
        $user = $layout->systemUser() !== '' ? $layout->systemUser() : self::USER;
        $home = $layout->varRoot();
        // Where no account can be made (no adduser nor useradd: macOS), the folders are the caller's, who runs the instances
        if (!$this->account($user) && !($this->canMake ?? static fn(): bool => ShellService::commandExists('adduser') || ShellService::commandExists('useradd'))()) {
            $caller = (string) (getenv('SUDO_USER') ?: (function_exists('posix_getpwuid') ? (posix_getpwuid(posix_getuid())['name'] ?? '') : get_current_user()));
            if ($caller === '' || $caller === 'root' || !$this->account($caller)) {
                $this->ui->error(sprintf(_("No account %s here, and none can be made.\nRun it with sudo from the account that runs the grids"), $user));

                return false;
            }
            $this->ui->note(sprintf(_('No account can be made here: the folders are given to %s, who runs the instances.'), $caller));
            $user = $caller;
        }
        if (!$this->account($user)) {
            $this->ui->note(sprintf(_('Creating the account %s.'), $user));
            $made = $this->execute(
                ShellService::commandExists('adduser')
                    ? sprintf('adduser --system --group --home %s --shell /bin/bash %s', ShellService::arg($home), ShellService::arg($user))
                    : sprintf('useradd --system --user-group --home-dir %s --shell /bin/bash %s', ShellService::arg($home), ShellService::arg($user)),
            );
            if ($made !== 0) {
                $this->ui->error(sprintf(_('Could not create the account %s.'), $user));

                return false;
            }
        }
        $etc = $layout->etcRoot();
        $group = ServiceUnits::groupOf($user);
        $web = $layout->webUser();
        $webGroup = $layout->webGroup();
        $accounts = [self::SYSTEM => [$user, $group], self::WEB => [$web, $webGroup]];
        $seen = [];
        foreach (self::folders($layout, $conf) as $dir => [$owner, $made]) {
            [$account, $accountGroup] = $accounts[$owner];
            // Its owner before; a folder its account owns may still hold what another one owns (moved in by a migration)
            $before = is_dir($dir) && function_exists('posix_getpwuid') ? (string) (posix_getpwuid((int) fileowner($dir))['name'] ?? '') : '';
            // The folders of the site are made by its package: given to their account when they are there
            if (!$made) {
                is_dir($dir) && $this->execute(sprintf('chown %s:%s %s', ShellService::arg($account), ShellService::arg($accountGroup), ShellService::arg($dir)));
            } else {
                if (!is_dir($dir) && !@mkdir($dir, 0o755, true)) {
                    $this->ui->error(sprintf(_('Could not create %s.'), $dir));

                    return false;
                }
                $this->execute(sprintf('chown %s:%s %s', ShellService::arg($account), ShellService::arg($accountGroup), ShellService::arg($dir)));
                @chmod($dir, 0o755);
                // On a system with dpkg the owner survives the upgrades of the packages: an administrator's own override stays, the
                // one made for the default account follows the account of the install
                $this->execute(sprintf(
                    'command -v dpkg-statoverride >/dev/null 2>&1 && { o=$(dpkg-statoverride --list %1$s); [ -z "$o" ] || [ "${o%%%% *}" != %4$s ] || [ %4$s = %2$s ] || { dpkg-statoverride --remove %1$s; o=; }; [ -n "$o" ] || dpkg-statoverride --update --add %2$s %3$s 755 %1$s; } || true',
                    ShellService::arg($dir),
                    ShellService::arg($account),
                    ShellService::arg($accountGroup),
                    ShellService::arg(self::USER),
                ));
            }
            // What it holds follows its account when that changes: what another account owns is given to it, the group with it when it
            // was that account's own (the group of the web server on the files of a grid stays); an install that exists is never here
            if (!$made && !is_dir($dir)) {
                continue;
            }
            // Asked to follow: looked into once, a folder inside one gone through for the same account is not again
            $look = $follow && array_filter($seen[$account] ?? [], static fn(string $parent): bool => str_starts_with($dir, "$parent/")) === [];
            if ($before !== $account || ($look && self::foreign($dir, $account))) {
                $this->ui->note(sprintf(_('Giving %s to %s…'), $dir, $account));
                $this->execute(self::follow($dir, $account, $accountGroup));
            }
            ($before !== $account || $look) && ($seen[$account][] = rtrim($dir, '/'));
        }
        // The files of the grids the web server reads (the helpers): its group, whichever it is now
        foreach (glob("$etc/grids/*", GLOB_ONLYDIR) ?: [] as $grid) {
            \W4OS\Engine\Config\GridFileService::protect($grid);
        }
        $this->ui->note(sprintf(_('Folders ready in %s, %s, %s.'), $etc, $layout->varRoot(), $layout->logsRoot()));
        // The setup process needs this group to protect files for the web server; an account that is the web server's has it
        $members = ($this->groupInfo ?? static fn(string $name): array|false => function_exists('posix_getgrnam') ? posix_getgrnam($name) : false)($webGroup);
        if ($members !== false && $webGroup !== $group && !in_array($user, $members['members'], true)) {
            $this->execute(sprintf('/usr/sbin/usermod -aG %s %s', ShellService::arg($webGroup), ShellService::arg($user)));
        }

        if (!is_file($conf)) {
            file_put_contents($conf, $this->conf($layout, $user));
            $this->ui->note(sprintf(_('Wrote %s.'), $conf));
        }
        // The config of the suite is its account's, which enables and changes its grids
        $this->execute(sprintf('chown %s:%s %s', ShellService::arg($user), ShellService::arg($group), ShellService::arg($conf)));
        // The units run as the account it names, never only as the one they name
        $units = $this->units ?? (PHP_OS_FAMILY === 'Linux' && function_exists('posix_geteuid') && posix_geteuid() === 0 ? new ServiceUnits(run: $this->run) : null);
        try {
            foreach ($units?->apply($user, $group) ?? [] as $file) {
                $this->ui->note(sprintf(_('The units run as %s: %s.'), $user, $file));
            }
        } catch (\RuntimeException $e) {
            $this->ui->error($e->getMessage());

            return false;
        }

        return true;
    }

    /** The folders of the install a person may place: their settings of w4os.conf. */
    public const ROOTS = ['EtcRoot', 'VarRoot', 'DataRoot', 'LogsRoot', 'CacheRoot', 'BackupRoot', 'CoreRoot'];

    /**
     * The folders of the install written in w4os.conf: in [Defaults], and in the profile in use where it says them too; the others
     * as they are. A file that is not there yet is written by prepare(), from the layout it is given.
     *
     * @param array<string,string> $roots setting => full path
     * @throws \InvalidArgumentException a setting that is not a folder of the install, a path that is not a full one
     */
    public static function setRoots(string $conf, array $roots): void
    {
        foreach ($roots as $key => $path) {
            if (!in_array($key, self::ROOTS, true) || preg_match('#^/[^/\s][^\s]*$#', (string) $path) !== 1 || str_contains("$path/", '/../')) {
                throw new \InvalidArgumentException("not a folder of the install: $key = $path");
            }
        }
        if ($roots === [] || !is_file($conf)) {
            return;
        }
        $ini = \W4OS\Engine\Config\IniEditor::load($conf);
        $profile = trim((string) $ini->get('Defaults', 'DefaultProfile'), '" ');
        foreach ($roots as $key => $path) {
            $ini->set('Defaults', $key, rtrim((string) $path, '/'));
            $profile !== '' && $ini->get($profile, $key) !== null && $ini->set($profile, $key, rtrim((string) $path, '/'));
        }
        $ini->save($conf);
    }

    /** The folders of the account of the instances and the engine (SystemUser): the grids, their state, logs, caches, backups. */
    public const SYSTEM = 'system';

    /** The folders of the account of the web server (WebUser, WebGroup): the site. */
    public const WEB = 'web';

    /** Where the site of the suite is (w4os-site), when the install names no other place (SiteRoot). */
    public const SITE_ROOT = '/var/lib/w4os';

    /**
     * The folders of the suite, each with the account that owns it (SYSTEM or WEB) and whether the layout makes it: the one list the
     * layout gives to their accounts, and makes what they hold follow when an account changes. What the other account needs there is
     * given by groups and modes: the files of the grids are readable by the group of the web server (GridFileService::protect()).
     *
     * @return array<string,array{0:string,1:bool}> folder => [its account, made by the layout]
     */
    public static function folders(Layout $layout, string $conf): array
    {
        $etc = $layout->etcRoot();
        $folders = [];
        foreach ([dirname($conf), $etc, "$etc/grids", "$etc/presets", "$etc/opensim.d", "$etc/robust.d", $layout->varRoot(), $layout->dataRoot(), $layout->logsRoot(), $layout->cacheRoot(), $layout->tasksRoot()] as $dir) {
            $folders[$dir] = [self::SYSTEM, true];
        }
        // The folders of each grid the instances write in (caches, data, logs), made by whoever came first
        foreach ([$layout->dataRoot(), $layout->logsRoot(), $layout->cacheRoot()] as $root) {
            foreach ($root === '' ? [] : (glob(rtrim($root, '/') . '/*', GLOB_ONLYDIR) ?: []) as $dir) {
                $folders[$dir] ??= [self::SYSTEM, false];
            }
        }
        // Without the packages of the cores, their root is the account's: it unpacks the releases there
        $cores = $layout->coreRoot();
        $cores === '' || $cores === self::PACKAGED_CORES || $folders[$cores] = [self::SYSTEM, true];
        // The backup root is made when it is the default one; a chosen one (a mount) is the administrator's
        self::makesBackupRoot($layout) && $folders[$layout->backupRoot()] = [self::SYSTEM, true];
        $folders[$layout->get('SiteRoot') ?: self::SITE_ROOT] = [self::WEB, false];

        return $folders;
    }

    /**
     * The command that gives what a folder holds to an account, the group with it where it was the former owner's own; what the
     * account owns already is not looked at again. In batches (chown of many files at once): first, for each former owner, its files
     * in its own group, given to the account and its group; then the others, to the account alone.
     */
    /** Whether a folder holds something another account than $user owns: the walk stops at the first one, nothing changed. */
    public static function foreign(string $dir, string $user): bool
    {
        if (!is_dir($dir)) {
            return false;
        }
        if (self::$holds !== null) {
            return (self::$holds)($dir, $user);
        }
        $found = [];
        exec(sprintf('find %s -mindepth 1 ! -user %s -print -quit 2>/dev/null', ShellService::arg($dir), ShellService::arg($user)), $found);

        return $found !== [];
    }

    public static function follow(string $dir, string $user, string $group): string
    {
        $dir = ShellService::arg($dir);
        $owner = ShellService::arg($user);
        $both = ShellService::arg("$user:$group");

        return "find $dir -mindepth 1 ! -user $owner -printf '%u\\n' 2>/dev/null | sort -u | while IFS= read -r o; do"
            . " g=\$(id -gn \"\$o\" 2>/dev/null) && find $dir -mindepth 1 -user \"\$o\" -group \"\$g\" -exec chown -h $both {} + 2>/dev/null; done;"
            . " find $dir -mindepth 1 ! -user $owner -exec chown -h $owner {} + 2>/dev/null || true";
    }

    /** Whether the layout makes its backup root: the default one, named by w4os.conf (as a new one is written) or not. */
    public static function makesBackupRoot(Layout $layout): bool
    {
        return $layout->get('BackupRoot') === '' || $layout->get('BackupRoot') === DirectoryLayout::roots(DirectoryLayout::SYSTEM)['BackupRoot'];
    }

    /** The content of a new `w4os.conf`: the roots of the layout, the core of the packages when there is one, the account. */
    private function conf(Layout $layout, string $user): string
    {
        $roots = DirectoryLayout::roots(DirectoryLayout::SYSTEM);
        // The cores of the packages are in /usr/share/opensim (they may come after the engine), the others where the layout puts them
        // (after the engine: its package is then under /usr/share; an engine run from a clone has no package of a core coming)
        $packaged = Core::latest(self::PACKAGED_CORES) !== null || (PHP_OS_FAMILY === 'Linux' && ShellService::commandExists('dpkg') && str_starts_with(__DIR__, '/usr/share/'));
        $coreRoot = $packaged ? self::PACKAGED_CORES : $layout->coreRoot();
        $lines = ['[Defaults]', 'DirectoryLayout = ' . DirectoryLayout::SYSTEM, 'CoreRoot = ' . $coreRoot];
        foreach (['EtcRoot', 'VarRoot', 'LogsRoot', 'CacheRoot', 'DataRoot', 'BackupRoot'] as $key) {
            $lines[] = "$key = " . ($layout->get($key) !== '' ? $layout->get($key) : ($roots[$key] ?? ''));
        }
        $lines[] = "SystemUser = $user";
        $lines[] = 'WebUser = ' . $layout->webUser();
        $lines[] = 'WebGroup = ' . $layout->webGroup();

        return implode("\n", $lines) . "\n";
    }

    private function account(string $user): bool
    {
        return ($this->userExists ?? static fn(string $name): bool => function_exists('posix_getpwnam') && posix_getpwnam($name) !== false)($user);
    }

    private function execute(string $command): int
    {
        return ($this->run ?? static fn(string $c): int => ShellService::run($c))($command);
    }
}
