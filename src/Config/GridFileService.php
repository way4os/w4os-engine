<?php

declare(strict_types=1);

namespace W4OS\Engine\Config;

use W4OS\Engine\Exceptions\SetupFailedException;

/**
 * The files of the folder of a grid. Every ini file may hold a password (OpenSimulator is made so: the connection strings,
 * the keys of the modules), and the web server reads them (w4os-helpers read the official settings): so all of them are
 * readable by the owner and the group of the web server, nobody else.
 */
final class GridFileService
{
    /** The group of the web server on this machine (WebGroup of the install, www-data by default), null when there is none. */
    public static function webGroup(): ?int
    {
        try {
            $name = Layout::resolve()->webGroup();
        } catch (\RuntimeException) {
            $name = Layout::WEB_ACCOUNT;
        }
        $group = function_exists('posix_getgrnam') ? posix_getgrnam($name) : false;

        return $group === false ? null : (int) $group['gid'];
    }

    /** Whether this process may give a file to the group of the web server: root, or a member of it (the account of the instances is). */
    public static function canGiveWebGroup(): bool
    {
        $gid = self::webGroup();

        return $gid !== null && function_exists('posix_geteuid') &&
            (posix_geteuid() === 0 || in_array($gid, posix_getgroups() ?: [], true));
    }

    /**
     * Mode 640 and the group of the web server for every ini file of a folder (the simulators', the includes, the regions').
     *
     * @param bool $group give them the group of the web server too (false: the mode only)
     * @return bool false when the machine has a group for the web server and the files could not be given to it (a machine with none has
     *              nothing to give them to: the mode is all that is done)
     */
    public static function protect(string $dir, bool $group = true): bool
    {
        $files = [];
        if (is_dir($dir)) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($iterator as $file) {
                if ($file->isFile() && !$file->isLink() && str_ends_with(strtolower($file->getFilename()), '.ini') && !ForeignFiles::is($file->getFilename())) {
                    $files[] = $file->getPathname();
                }
            }
        }
        $done = true;
        foreach ($files as $file) {
            $done = self::protectFile($file, $group) && $done;
        }

        return $done;
    }

    /**
     * Mode 640 and the group of the web server for one file.
     *
     * @param bool $group give it the group of the web server too (false: the mode only)
     * @return bool false when the machine has a group for the web server and the file could not be given to it
     */
    public static function protectFile(string $file, bool $group = true): bool
    {
        $gid = $group ? self::webGroup() : null;
        // Mode 640 in any case: nobody else reads what may hold a password
        $done = $gid === null || self::giveGroup($file, $gid) || self::chgrpAnew($file, $gid);
        @chmod($file, 0o640);

        return $done;
    }

    /**
     * A file given to a group, when this account may: it has it already, or root, or its owner and a member of the group (what
     * chgrp() allows); false without asking when it may not.
     */
    public static function giveGroup(string $file, int $gid): bool
    {
        $current = @filegroup($file);
        if ($current === $gid) {
            return true;
        }
        if ($current === false || !function_exists('posix_geteuid')) {
            return false;
        }
        $euid = posix_geteuid();
        $may = $euid === 0 || (@fileowner($file) === $euid && in_array($gid, [posix_getegid(), ...(posix_getgroups() ?: [])], true));

        $given = $may && @chgrp($file, $gid);
        // What is read of the file next is its new group, not the one read here
        clearstatcache(true, $file);

        return $given;
    }

    /**
     * A file given to a group this account was added to since its session began (the layout step adds it to the group of the web
     * server): by sg, which reads the groups of the account anew.
     */
    private static function chgrpAnew(string $file, int $gid): bool
    {
        $group = function_exists('posix_getgrgid') ? posix_getgrgid($gid) : false;
        $account = function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '') : '';
        if ($group === false || $account === '' || !in_array($account, $group['members'], true) || !\W4OS\Engine\Runtime\ShellService::commandExists('sg')) {
            return false;
        }
        $shell = \W4OS\Engine\Runtime\ShellService::class;

        return $shell::run('sg ' . $shell::arg($group['name']) . ' -c ' . $shell::arg('chgrp ' . $shell::arg($group['name']) . ' ' . $shell::arg($file)) . ' >/dev/null 2>&1') === 0;
    }

    /**
     * The text of a file of the grid. These files belong to the system user and are not readable by anybody else, while the
     * setup runs as the person who started it: when it cannot read a file, the system user reads it for it. A file that does
     * not exist is an empty text; one that exists and cannot be read is an error, never an empty text (the setup would take
     * the simulator for one that has no port).
     *
     * @param ?callable(string):?string $elevated reads a file as the system user, null when it cannot (the default: sudo cat)
     * @throws SetupFailedException when the file exists and nobody the setup can be reads it
     */
    public static function read(string $path, ?callable $elevated = null): string
    {
        if (is_readable($path) && ($text = file_get_contents($path)) !== false) {
            return $text;
        }
        if (!file_exists($path)) {
            return '';
        }
        $text = ($elevated ?? self::sudoRead(...))($path);
        if ($text === null) {
            // A command line is told how to read it; a page (PHP-FPM has no STDERR) says it in its error
            defined('STDERR') && fwrite(
                STDERR,
                sprintf(
                    _("opensim: cannot read %s: it is for the system user only.\nsudo opensim setup"),
                    $path,
                ) . "\n",
            );

            throw new SetupFailedException("cannot read $path");
        }

        return $text;
    }

    /** The content of a file read as the user who owns it, null when that is the caller or root, or when it cannot (no sudo). */
    private static function sudoRead(string $path): ?string
    {
        $owner = function_exists('posix_getpwuid') ? posix_getpwuid((int) @fileowner($path))['name'] ?? '' : '';
        $me = function_exists('posix_geteuid') ? posix_getpwuid(posix_geteuid())['name'] ?? '' : '';
        // A page never asks sudo (PHP-FPM has no STDIN), nor an owner that is the caller or root
        if ($owner === '' || $me === $owner || $me === 'root' || !defined('STDIN')) {
            return null;
        }
        // A password is asked on the terminal when there is one, else sudo must not need it
        $command = [
            'sudo',
            ...function_exists('posix_isatty') && posix_isatty(STDIN) ? [] : ['-n'],
            '-H',
            '-u',
            $owner,
            'cat',
            '--',
            $path,
        ];
        $process = @proc_open($command, [0 => STDIN, 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($process)) {
            return null;
        }
        $text = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return proc_close($process) === 0 ? $text : null;
    }

    /**
     * Copy the files of a folder that another does not have (an ini is merged apart, not copied).
     *
     * @param bool $skipIni leave the ini files, which the merge makes
     */
    public static function copyTree(string $from, string $to, bool $skipIni): void
    {
        foreach (
            new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS))
            as $file
        ) {
            $relative = substr($file->getPathname(), strlen($from) + 1);
            if (
                !$file->isFile() ||
                ForeignFiles::is($relative) ||
                is_file("$to/$relative") ||
                ($skipIni && preg_match('/\.ini$/i', $relative) === 1)
            ) {
                continue;
            }
            is_dir(dirname("$to/$relative")) || mkdir(dirname("$to/$relative"), 0o755, true);
            copy($file->getPathname(), "$to/$relative");
        }
    }
}
