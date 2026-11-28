<?php

declare(strict_types=1);

/**
 * Where an instance writes (InstanceWrites): the folders its config names, and the ones the account it runs as cannot write.
 */

use W4OS\Engine\Runtime\InstanceWrites;

describe('Where an instance writes', function () {
    test('the folders its config names, a relative one in the bin folder of its core', function () {
        $folders = InstanceWrites::folders(
            ['Startup' => ['PIDFile' => '"/run/opensim/sim.pid"'], 'AssetCache' => ['CacheDirectory' => './assetcache']],
            '/opt/core/bin',
        );

        expect($folders)->toBe(['/run/opensim', '/opt/core/bin/./assetcache']);
    });

    test('what it cannot write is the folder, or the first of its parents there when it is not made yet, with its owner', function () {
        $dir = test_tmp() . '/writes-' . bin2hex(random_bytes(4));
        mkdir("$dir/closed", 0o755, true);
        mkdir("$dir/open", 0o755, true);
        chmod("$dir/closed", 0o555);
        $refused = InstanceWrites::unwritable(["$dir/closed/maptiles", "$dir/open/maptiles", "$dir/open"]);
        chmod("$dir/closed", 0o755);

        expect(array_keys($refused))->toBe(["$dir/closed"])
            ->and($refused["$dir/closed"])->toBe(posix_getpwuid(posix_geteuid())['name']);
    })->skip(fn() => posix_geteuid() === 0, 'root writes everywhere');

    test('by the account named: root writes everywhere, another one by the mode of the folder', function () {
        $dir = test_tmp() . '/writes-' . bin2hex(random_bytes(4));
        mkdir($dir, 0o755, true);
        $other = posix_getpwuid(0)['name'] === 'root' ? 'nobody' : '';

        expect(InstanceWrites::unwritable([$dir], 'root'))->toBe([])
            ->and(array_keys(InstanceWrites::unwritable([$dir], $other)))->toBe([$dir]);
    })->skip(fn() => posix_geteuid() === 0 || posix_getpwnam('nobody') === false, 'needs an account of its own and nobody');

    test('what root made for an instance is given to its account; nothing by another account, nor to root', function () {
        $dir = test_tmp() . '/handover-' . bin2hex(random_bytes(4));
        mkdir("$dir/native", 0o755, true);
        touch("$dir/sim.LogConfig");
        $paths = ["$dir/native", "$dir/sim.LogConfig", "$dir/absent"];

        expect(InstanceWrites::handOver($paths, 'opensim', 0))->toBe(["chown -Rh 'opensim': '$dir/native' '$dir/sim.LogConfig'"])
            ->and(InstanceWrites::handOver($paths, 'opensim', 1000))->toBe([])
            ->and(InstanceWrites::handOver($paths, 'root', 0))->toBe([])
            ->and(InstanceWrites::handOver($paths, '', 0))->toBe([])
            ->and(InstanceWrites::handOver(["$dir/absent"], 'opensim', 0))->toBe([]);
    });

    test('the link that enables an instance, made by root, is given itself to the account: never the config it leads to', function () {
        $machine = new W4OS\Engine\Testing\Machine();
        $grid = W4OS\Engine\Models\Grid::find($machine->environment, 'demo');
        $grid->simulator('beta')->disable();
        // As its config now, its link gone
        $simulator = W4OS\Engine\Models\Grid::find($machine->environment, 'demo')->simulator('beta');
        $link = $simulator->link();
        $enabled = $simulator->enable();

        expect($enabled)->toBeTrue()
            ->and(is_link($link))->toBeTrue()
            // -h: the link, not what it leads to; the command of a run by root, none by another account
            ->and(InstanceWrites::handOver([$link], 'opensim', 0))->toBe(["chown -Rh 'opensim': '$link'"])
            ->and(W4OS\Engine\Controllers\AbstractController::given($link, 'opensim', 0))->toBe(["chown -Rh 'opensim': '$link'"])
            ->and(W4OS\Engine\Controllers\AbstractController::given($link, 'opensim', 1000))->toBe([]);
    });
});
