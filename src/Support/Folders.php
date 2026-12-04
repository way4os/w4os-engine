<?php

declare(strict_types=1);

namespace W4OS\Engine\Support;

/**
 * Folders the engine makes for its grids and instances: every level it makes is the account's that runs the instances, the parents
 * included, never root's when it runs as root.
 */
final class Folders
{
    /**
     * Make a folder and the parents it lacks; run as root, each level made is given to the account (and its group).
     *
     * @return list<string>|null the folders made, from the deepest; null when it could not be made
     */
    public static function make(string $dir, string $user = '', int $mode = 0o755): ?array
    {
        $made = [];
        for ($level = rtrim($dir, '/'); $level !== '' && $level !== '.' && $level !== '/' && !is_dir($level); $level = dirname($level)) {
            $made[] = $level;
        }
        if ($made === []) {
            return [];
        }
        if (!@mkdir($dir, $mode, true) && !is_dir($dir)) {
            return null;
        }
        $account = $user !== '' && function_exists('posix_geteuid') && posix_geteuid() === 0 ? posix_getpwnam($user) : false;
        if ($account !== false) {
            foreach ($made as $level) {
                @chown($level, $account['uid']);
                @chgrp($level, $account['gid']);
            }
        }

        return $made;
    }
}
