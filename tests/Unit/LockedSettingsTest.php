<?php

declare(strict_types=1);

/**
 * What a grid is known by (its login URI, its name, its nickname) locked as soon as it has a value, changed only by a request that
 * unlocks it; empty, a plain field. The old login URI kept as an alias, said to the manager.
 */

use W4OS\Engine\Config\ConfigReader;

/** The grid of provided_grid(), its grid info as given (its login URI, its name, its nickname), an alias kept already. */
function locked_grid(string $info): array
{
    [$machine, $router] = provided_grid();
    $robust = $machine->grid . '/Robust.HG.ini';
    $machine->write($robust, file_get_contents($robust) . "\n[GridInfoService]\n$info\n[Hypergrid]\n    GatekeeperURIAlias = \"old.example.org:8002\"\n");

    return [$machine, $router, $robust];
}

function locked_patch($router, array $attributes)
{
    return $router->patch('/grids/demo/settings/gridinfo', ['data' => ['type' => 'settings', 'id' => 'gridinfo', 'attributes' => $attributes]]);
}

const LOCKED_INFO = "    login = \"http://play.example.org:8002/\"\n    gridname = \"Play Grid\"\n    gridnick = \"play\"";

describe('A setting the grid is known by', function () {
    test('empty, is a plain field', function () {
        [, $router, $robust] = locked_grid("    login = \"http://play.example.org:8002/\"\n    gridname = \"\"");
        $locked = $router->get('/grids/demo/settings/gridinfo')->document['meta']['locked'] ?? [];
        $changed = locked_patch($router, ['gridName' => 'Play Grid']);

        expect(array_keys($locked))->toBe(['loginUri'])
            ->and($changed->status)->toBe(200)
            ->and(ConfigReader::load($robust)['GridInfoService']['gridname'] ?? null)->toBe('Play Grid');
    });

    test('is locked as soon as it has a value, with its reason said once', function () {
        [, $router] = locked_grid(LOCKED_INFO);
        $locked = $router->get('/grids/demo/settings/gridinfo')->document['meta']['locked'] ?? [];

        expect(array_keys($locked))->toBe(['loginUri', 'gridName', 'gridNick'])
            ->and(array_unique(array_column(array_column($locked, 'reason'), 'code')))->toBe(['locked-setting'])
            ->and($locked['gridName']['reason']['detail'])->toContain('know the grid by this');
    });

    test('is refused changed without its unlock, taken sent back as it is or unlocked', function () {
        [, $router, $robust] = locked_grid(LOCKED_INFO);
        $refused = locked_patch($router, ['gridName' => 'Other Grid']);
        $emptied = locked_patch($router, ['gridNick' => '']);
        $same = locked_patch($router, ['gridName' => 'Play Grid', 'loginUri' => 'play.example.org:8002', 'welcomeMessage' => 'Hello']);
        $kept = [ConfigReader::load($robust)['GridInfoService']['gridname'] ?? null, ConfigReader::load($robust)['GridInfoService']['gridnick'] ?? null];
        $unlocked = locked_patch($router, ['gridName' => 'Other Grid', 'unlock' => ['gridName']]);

        expect($refused->status)->toBe(400)
            ->and($refused->document['detail'] ?? '')->toContain("'gridName' is locked")
            ->and($emptied->status)->toBe(400)
            ->and($same->status)->toBe(200)
            ->and($kept)->toBe(['Play Grid', 'play'])
            ->and($unlocked->status)->toBe(200)
            ->and(ConfigReader::load($robust)['GridInfoService']['gridname'] ?? null)->toBe('Other Grid');
    });

    test('a login URI changed: the lines that keep the old one as an alias, with the aliases already kept', function () {
        [, $router] = locked_grid(LOCKED_INFO);
        $changed = locked_patch($router, ['loginUri' => 'new.example.org:8002', 'unlock' => ['loginUri']]);
        $alias = array_column($changed->document['meta']['reminders'] ?? [], null, 'code')['login-uri-alias'] ?? [];

        expect($changed->status)->toBe(200)
            ->and($alias['params'] ?? [])->toMatchArray([
                'old' => 'play.example.org:8002',
                'file' => 'Robust.HG.ini',
                'line' => "GatekeeperURIAlias = old.example.org:8002, play.example.org:8002\nHomeURIAlias = play.example.org:8002",
                'restart' => 'opensim restart demo --full',
            ]);
    });
});
