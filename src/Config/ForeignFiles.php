<?php

declare(strict_types=1);

namespace W4OS\Engine\Config;

/**
 * The files another system leaves beside the real ones: the `._<name>` twin macOS gives a file in an archive or on a disk that
 * keeps no attributes, and `.DS_Store`. They have the name of a config and none of its text: whatever lists the files of a folder
 * to read, lay or copy them leaves these out.
 *
 *     ForeignFiles::is('share/presets/simulator/._option.conf');   // true
 */
final class ForeignFiles
{
    /** Whether a file is one of them, by its name. */
    public static function is(string $path): bool
    {
        $name = basename($path);

        return str_starts_with($name, '._') || $name === '.DS_Store';
    }
}
