<?php

declare(strict_types=1);

/**
 * The settings of a grid joined by a preset: the preset is read, never changed. A setting of the simulators is written in the
 * config of each simulator of the grid, the file it starts with, and read as they run with it: their own value, else what the
 * preset gives them through the master of the grid.
 */

use W4OS\Engine\Api\Api;
use W4OS\Engine\Api\Router;
use W4OS\Engine\Config\ConfigReader;
use W4OS\Engine\Config\GridConfig;
use W4OS\Engine\Provisioning\SimulatorMaster;
use W4OS\Engine\Testing\Machine;

/** The demo grid of a machine joined by the preset `demo-preset`, its core able to draw the 3D map, its bin read-only. */
function preset_grid_machine(): array
{
    $machine = new Machine();
    $preset = $machine->etc . '/presets/demo-preset';
    $machine->write($machine->grid . '/demo.conf', "[Grid]\nGridName = Demo\nPreset = demo-preset\nCoreDirectory = {$machine->core}\n");
    $machine->write("$preset/OpenSim.ini", "[Map]\n    MapImageModule = \"MapImageModule\"\n    DrawPrimOnMapTile = false\n");
    $bin = $machine->core . '/bin';
    $machine->write("$bin/OpenSimDefaults.ini", "[Map]\n    MapImageModule = \"MapImageModule\"\n");
    $machine->write("$bin/OpenSim.ini.example", "[Map]\n    ;MapImageModule = \"MapImageModule\"\n");
    $machine->write("$bin/OpenSim.Region.CoreModules.dll", 'MZ assembly' . implode('', array_map(static fn(string $c): string => "$c\0", str_split('MapTilesDirectory'))));
    chmod($bin, 0o555);
    (new SimulatorMaster($machine->environment))->ensure($machine->grid, $bin);

    return [$machine, $preset, $bin];
}

describe('A setting of the simulators of a grid joined by a preset', function () {
    test('is written in the config of each of its simulators, never in the preset nor in an OpenSim.ini of the grid', function () {
        [$machine, $preset, $bin] = preset_grid_machine();
        $router = new Router(new Api($machine->environment));
        $before = (string) file_get_contents("$preset/OpenSim.ini");

        $response = $router->patch('/grids/demo/settings/map', ['data' => ['type' => 'settings', 'id' => 'map', 'attributes' => ['mapImageModule' => 'Warp3DImageModule', 'renderMeshes' => true]]]);
        chmod($bin, 0o755);
        $simulators = glob(GridConfig::simulatorsDirectory($machine->grid) . '/*.ini');
        $maps = array_map(static fn(string $file): array => array_map(static fn(string $v): string => trim($v, '"'), ConfigReader::file($file)['Map'] ?? []), $simulators);

        expect($response->document['data']['attributes'] ?? [])->toMatchArray(['mapImageModule' => 'Warp3DImageModule', 'renderMeshes' => true])
            ->and($simulators)->toHaveCount(2)
            ->and($maps)->each->toMatchArray(['MapImageModule' => 'Warp3DImageModule', 'RenderMeshes' => 'true'])
            // The folder of the tiles: their own, else the one the master gives them
            ->and(trim((string) W4OS\Engine\Models\Grid::find($machine->environment, 'demo')->config()?->find('Map', 'MapTilesDirectory'), '"'))->toBe('${Const|CacheDirectory}/maptiles')
            ->and((string) file_get_contents("$preset/OpenSim.ini"))->toBe($before)
            ->and(is_file($machine->grid . '/OpenSim.ini'))->toBeFalse()
            ->and(array_column($response->document['meta']['reminders'] ?? [], 'code'))->toContain('restart-simulators');
    })->skip(fn() => function_exists('posix_geteuid') && posix_geteuid() === 0, 'root writes everywhere');

    test('of Gloebit is written in the Gloebit.ini of the grid on this machine, which each simulator includes, never in the preset', function () {
        [$machine, $preset, $bin] = preset_grid_machine();
        chmod($bin, 0o755);
        // Robust runs on another machine: only the simulators are here
        unlink($machine->etc . '/robust.d/demo.ini');
        unlink($machine->grid . '/Robust.HG.ini');
        $machine->write($machine->grid . '/demo.conf', "[Grid]\nRemote = true\nGridName = Demo\nBaseHostname = demo.example\nPublicPort = 8002\nPrivatePort = 8003\nPreset = demo-preset\nCoreDirectory = {$machine->core}\n");
        $router = new Router(new Api($machine->environment));
        $before = (string) file_get_contents("$preset/OpenSim.ini");

        $response = $router->patch('/grids/demo/settings/economy', ['data' => ['type' => 'settings', 'id' => 'economy', 'attributes' => ['economyModule' => 'Gloebit', 'gloebitEnvironment' => 'production', 'gloebitKey' => 'demo-key']]]);
        $gloebit = ConfigReader::file($machine->grid . '/Gloebit.ini');
        $simulators = array_map(static fn(string $file): array => ConfigReader::file($file), glob(GridConfig::simulatorsDirectory($machine->grid) . '/*.ini'));

        expect($response->status)->toBe(200)
            // Read back as the simulators run with it, through the file they include
            ->and($response->document['data']['attributes'] ?? [])->toMatchArray(['economyModule' => 'Gloebit', 'gloebitEnvironment' => 'production'])
            ->and(array_map(static fn(string $v): string => trim($v, '"'), $gloebit['Gloebit'] ?? []))->toMatchArray(['Enabled' => 'true', 'GLBEnvironment' => 'production', 'GLBKey' => 'demo-key'])
            ->and(trim($gloebit['Economy']['economymodule'] ?? '', '"'))->toBe('Gloebit')
            // The currency of Gloebit is the one of the module in each region: Robust, on its machine, is left as it is
            ->and($simulators)->toHaveCount(2)
            ->and(array_map(static fn(array $ini): string => trim($ini['Gloebit']['Include-Gloebit'] ?? '', '"'), $simulators))->each->toBe('${Const|EtcDirectory}/Gloebit.ini')
            ->and(array_map(static fn(array $ini): bool => isset($ini['Gloebit']['GLBKey']) || isset($ini['Economy']), $simulators))->each->toBeFalse()
            ->and((string) file_get_contents("$preset/OpenSim.ini"))->toBe($before);
    })->skip(fn() => function_exists('posix_geteuid') && posix_geteuid() === 0, 'root writes everywhere');

    test('is read as the simulators run with it: their own value, else the one of the preset, never a stray OpenSim.ini of the grid', function () {
        [$machine, , $bin] = preset_grid_machine();
        chmod($bin, 0o755);
        $machine->write($machine->grid . '/OpenSim.ini', "[Map]\n    TextureOnMapTile = false\n");
        $router = new Router(new Api($machine->environment));

        $values = $router->get('/grids/demo/settings/map')->document['data']['attributes'] ?? [];

        expect($values)->toMatchArray(['mapImageModule' => 'MapImageModule', 'drawPrimOnMapTile' => false, 'textureOnMapTile' => true]);
    });
});

describe('The preset of Speculoos', function () {
    test('draws the map in 3D where the core can write the tiles, keeps the simple map where it cannot', function () {
        $machine = new Machine();
        $machine->write($machine->grid . '/demo.conf', "[Grid]\nGridName = Speculoos\nPreset = speculoos\nCoreDirectory = {$machine->core}\n");
        // The preset as the kit ships it, installed on the machine
        $shipped = dirname(__DIR__, 2) . '/share/presets/speculoos/OpenSim.ini';
        $machine->write($machine->etc . '/presets/speculoos/OpenSim.ini', (string) file_get_contents($shipped));
        $bin = $machine->core . '/bin';
        $machine->write("$bin/OpenSimDefaults.ini", "[Map]\n    MapImageModule = \"MapImageModule\"\n");
        $machine->write("$bin/OpenSim.ini.example", "[Map]\n    ;MapImageModule = \"MapImageModule\"\n");
        $map = static function (bool $folderSetting) use ($machine, $bin): array {
            @chmod($bin, 0o755);
            $machine->write("$bin/OpenSim.Region.CoreModules.dll", 'MZ assembly' . ($folderSetting ? implode('', array_map(static fn(string $c): string => "$c\0", str_split('MapTilesDirectory'))) : ''));
            chmod($bin, 0o555);
            $text = (new SimulatorMaster($machine->environment))->render($machine->grid, $bin);
            chmod($bin, 0o755);

            return array_map(static fn(string $v): string => trim($v, '"'), ConfigReader::parse($text)['Map'] ?? []);
        };
        $preset = array_map(static fn(string $v): string => trim($v, '"'), ConfigReader::file($shipped)['Map'] ?? []);

        expect($preset)->toMatchArray(['MapImageModule' => 'Warp3DImageModule', 'MapTilesDirectory' => '${Const|CacheDirectory}/maptiles', 'RenderMeshes' => 'true'])
            ->and($map(true))->toMatchArray(['MapImageModule' => 'Warp3DImageModule', 'MapTilesDirectory' => '${Const|CacheDirectory}/maptiles', 'RenderMeshes' => 'true'])
            // The official 0.9.3.0, without its package opensim-0.9.3.0-maptiles: the 3D map would stop its simulators
            ->and($map(false)['MapImageModule'] ?? null)->toBe('MapImageModule');
    })->skip(fn() => function_exists('posix_geteuid') && posix_geteuid() === 0, 'root writes everywhere');
});
