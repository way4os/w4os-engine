<?php

declare(strict_types=1);

/**
 * What a grid is known by (its login URI, its name, its nickname) locked once it is in service: an avatar has logged in to it.
 * Changed only by a request that unlocks it; the old login URI kept as an alias, said to the manager.
 */

use W4OS\Engine\Config\ConfigReader;
use W4OS\Engine\Data\Connections;
use W4OS\Engine\Data\OSPDO;

/** The grid of provided_grid(), its login URI set, a database of logins: one avatar logged in once (in service), else none. */
function locked_grid(bool $inService): array
{
    [$machine, $router] = provided_grid();
    $robust = $machine->grid . '/Robust.HG.ini';
    $machine->write($robust, file_get_contents($robust) . "\n[GridInfoService]\n    login = \"http://play.example.org:8002/\"\n    gridname = \"Play Grid\"\n    gridnick = \"play\"\n[Hypergrid]\n    GatekeeperURIAlias = \"old.example.org:8002\"\n");
    $pdo = new OSPDO(['driver' => 'sqlite', 'name' => ':memory:']);
    $pdo->exec('CREATE TABLE GridUser (UserID VARCHAR(255), Login CHAR(16))');
    $pdo->exec("INSERT INTO GridUser VALUES ('u1', '" . ($inService ? '1764460800' : '0') . "')");
    Connections::using(static fn() => $pdo);

    return [$machine, $router, $robust];
}

function locked_patch($router, array $attributes)
{
    return $router->patch('/grids/demo/settings/gridinfo', ['data' => ['type' => 'settings', 'id' => 'gridinfo', 'attributes' => $attributes]]);
}

afterEach(fn() => Connections::using(null));

describe('A setting the grid is known by', function () {
    test('is free while nobody has logged in to the grid', function () {
        [, $router, $robust] = locked_grid(false);
        $read = $router->get('/grids/demo/settings/gridinfo');
        $changed = locked_patch($router, ['gridName' => 'Other Grid']);

        expect($read->document['meta']['locked'] ?? [])->toBe([])
            ->and($changed->status)->toBe(200)
            ->and(ConfigReader::load($robust)['GridInfoService']['gridname'] ?? null)->toBe('Other Grid');
    });

    test('is locked once an avatar has logged in, with its reason said once', function () {
        [, $router] = locked_grid(true);
        $locked = $router->get('/grids/demo/settings/gridinfo')->document['meta']['locked'] ?? [];

        expect(array_keys($locked))->toBe(['loginUri', 'gridName', 'gridNick'])
            ->and(array_unique(array_column(array_column($locked, 'reason'), 'code')))->toBe(['locked-in-service'])
            ->and($locked['gridName']['reason']['detail'])->toContain('in service');
    });

    test('is refused changed without its unlock, taken sent back as it is or unlocked', function () {
        [, $router, $robust] = locked_grid(true);
        $refused = locked_patch($router, ['gridName' => 'Other Grid']);
        $same = locked_patch($router, ['gridName' => 'Play Grid', 'loginUri' => 'play.example.org:8002', 'welcomeMessage' => 'Hello']);
        $kept = ConfigReader::load($robust)['GridInfoService']['gridname'] ?? null;
        $unlocked = locked_patch($router, ['gridName' => 'Other Grid', 'unlock' => ['gridName']]);

        expect($refused->status)->toBe(400)
            ->and($refused->document['detail'] ?? '')->toContain("'gridName' is locked")
            ->and($same->status)->toBe(200)
            ->and($kept)->toBe('Play Grid')
            ->and($unlocked->status)->toBe(200)
            ->and(ConfigReader::load($robust)['GridInfoService']['gridname'] ?? null)->toBe('Other Grid');
    });

    test('a login URI changed: the lines that keep the old one as an alias, with the aliases already kept', function () {
        [, $router] = locked_grid(true);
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
