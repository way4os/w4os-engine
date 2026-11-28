<?php

declare(strict_types=1);

/**
 * The files another system leaves beside the real ones (the ._<name> of macOS in an archive or on a shared disk, .DS_Store): never
 * taken for a config, a template or a region.
 */

use W4OS\Engine\Config\ForeignFiles;
use W4OS\Engine\Config\GridFileService;
use W4OS\Engine\Provisioning\OptionTemplate;

/** A folder with a file, its ._ twin and a .DS_Store, in itself and in a folder of its own. */
function foreign_folder(array $files): string
{
    $dir = sys_get_temp_dir() . '/foreign-' . bin2hex(random_bytes(4));
    foreach ($files as $file => $text) {
        is_dir(dirname("$dir/$file")) || mkdir(dirname("$dir/$file"), 0o755, true);
        file_put_contents("$dir/$file", $text);
        file_put_contents(dirname("$dir/$file") . '/._' . basename($file), "Mac OS X        \x00\x02ATTR");
        file_put_contents(dirname("$dir/$file") . '/.DS_Store', "\x00\x00\x00\x01Bud1");
    }

    return $dir;
}

describe('The files another system leaves', function () {
    test('are known by their names: the ._ twin of a file, .DS_Store', function () {
        expect(array_map(ForeignFiles::is(...), ['._OpenSim.ini', '/etc/grids/demo/._option.conf', '.DS_Store', 'sims/.DS_Store']))->toBe([true, true, true, true])
            ->and(array_map(ForeignFiles::is(...), ['OpenSim.ini', '.htaccess', 'a._b.ini', '_.ini', '.env']))->toBe([false, false, false, false, false]);
    });

    test('are no file of an option: its manifest and its templates alone', function () {
        $dir = foreign_folder(['option.conf' => "[Option]\n", 'OpenSim.ini' => "[Startup]\n", 'config-include/GridCommon.ini' => "[Const]\n"]);
        $files = (new OptionTemplate($dir))->files();
        exec('rm -rf ' . escapeshellarg($dir));

        expect($files)->toBe(['OpenSim.ini', 'config-include/GridCommon.ini']);
    });

    test('are not copied with the files of a folder', function () {
        $from = foreign_folder(['Regions.ini.example' => "x\n", 'addon/Module.xml' => "<x/>\n"]);
        $to = sys_get_temp_dir() . '/foreign-to-' . bin2hex(random_bytes(4));
        mkdir($to);
        GridFileService::copyTree($from, $to, true);
        $copied = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($to, FilesystemIterator::SKIP_DOTS)) as $file) {
            $copied[] = substr($file->getPathname(), strlen($to) + 1);
        }
        sort($copied);
        exec('rm -rf ' . escapeshellarg($from) . ' ' . escapeshellarg($to));

        expect($copied)->toBe(['Regions.ini.example', 'addon/Module.xml']);
    });
});
