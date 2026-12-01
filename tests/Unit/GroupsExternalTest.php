<?php

declare(strict_types=1);

/**
 * The address a grid gives the other grids for its groups (`[Groups] GroupsExternalURI` of its simulators): OpenSimulator's default
 * is http://127.0.0.1, under which every other grid keeps its groups ("name ＠ 127.0.0.1", unreachable). The public address of its
 * Robust, where the connector of the hypergrid groups answers: laid by the options, a loopback one left out by a migration, said by
 * the health.
 */

use W4OS\Engine\Config\GridConfig;
use W4OS\Engine\Health\Health;
use W4OS\Engine\Provisioning\GridOptions;
use W4OS\Engine\Provisioning\RetiredSettings;
use W4OS\Engine\Testing\Machine;

describe('The address of the groups for the other grids', function () {
    test('is the public address of Robust in the options of the hypergrid groups', function () {
        $options = new GridOptions(W4OS\Engine\Models\Grid::find((new Machine())->environment, 'demo'));
        foreach (['groups-hypergrid', 'groups-local-hypergrid'] as $name) {
            $groups = W4OS\Engine\Config\ConfigReader::parse((string) file_get_contents($options->template($name)->directory() . '/OpenSim.ini'))['Groups'] ?? [];

            expect(trim((string) ($groups['GroupsExternalURI'] ?? ''), '"'))->toBe('${Const|BaseURL}:${Const|PublicPort}', $name);
        }
    });

    test('at a loopback or private address is left out by a migration, the public one of the options in its place', function () {
        expect(RetiredSettings::why('Groups', 'GroupsExternalURI', '"http://127.0.0.1"', '/nowhere/opensim-0.9.2.2'))->toContain('public address')
            ->and(RetiredSettings::why('Groups', 'GroupsExternalURI', 'http://192.168.1.5:8002', '/nowhere/opensim/0.9.3.0'))->toContain('public address')
            ->and(RetiredSettings::why('Groups', 'GroupsExternalURI', 'http://grid.example.org:8002', '/nowhere/opensim/0.9.3.0'))->toBeNull()
            ->and(RetiredSettings::why('Groups', 'GroupsExternalURI', '${Const|BaseURL}:${Const|PublicPort}', '/nowhere/opensim/0.9.3.0'))->toBeNull();
    });

    test('is said by the health of a hypergrid grid when it is missing or loopback, with what to set', function () {
        $row = static function (array $groups): ?array {
            $config = new GridConfig(['Robust' => ['Hypergrid' => ['GatekeeperURI' => 'http://grid.example.org:8002']], 'OpenSim' => ['Groups' => $groups]]);
            foreach (Health::grid(['live' => [], 'config' => $config]) as $group) {
                foreach ($group['rows'] as $line) {
                    if ($line['label'] === 'GroupsExternalURI') {
                        return $line;
                    }
                }
            }

            return null;
        };

        expect($row([])['level'] ?? null)->toBe('error')
            ->and($row([])['detail'] ?? '')->toContain('${Const|BaseURL}:${Const|PublicPort}')
            ->and($row(['GroupsExternalURI' => 'http://127.0.0.1'])['level'] ?? null)->toBe('error')
            ->and($row(['GroupsExternalURI' => 'http://grid.example.org:8002'])['level'] ?? null)->toBe('ok');
    });

    test('is read in the OpenSim.ini of the grid with the constants of its Robust, which has none', function () {
        $dir = test_tmp();
        file_put_contents("$dir/Robust.HG.ini", "[Const]\n    BaseURL = \"http://grid.example.org\"\n    PublicPort = \"9700\"\n[Hypergrid]\n    GatekeeperURI = \"\${Const|BaseURL}:\${Const|PublicPort}\"\n");
        file_put_contents("$dir/OpenSim.ini", "[Groups]\n    Enabled = true\n    GroupsExternalURI = \"\${Const|BaseURL}:\${Const|PublicPort}\"\n");
        $rows = array_merge(...array_column(Health::grid(['live' => [], 'config' => GridConfig::fromFolder($dir)]), 'rows'));
        $line = array_column($rows, null, 'label')['GroupsExternalURI'] ?? [];

        expect([$line['text'] ?? null, $line['level'] ?? null])->toBe(['http://grid.example.org:9700', 'ok']);
    });

    test('is read with the constants of the simulators, which replace the ones of the core template in OpenSim.ini, as OpenSim does', function () {
        $dir = test_tmp();
        file_put_contents("$dir/Robust.HG.ini", "[Const]\n    BaseURL = \"http://grid.example.org\"\n    PublicPort = \"9700\"\n[Hypergrid]\n    GatekeeperURI = \"\${Const|BaseURL}:\${Const|PublicPort}\"\n");
        file_put_contents("$dir/OpenSim.ini", "[Const]\n    BaseHostname = \"127.0.0.1\"\n    BaseURL = http://\${Const|BaseHostname}\n    PublicPort = \"9000\"\n[Groups]\n    Enabled = true\n    GroupsExternalURI = \"\${Const|BaseURL}:\${Const|PublicPort}\"\n");
        is_dir(GridConfig::simulatorsDirectory($dir)) || mkdir(GridConfig::simulatorsDirectory($dir), 0o755, true);
        file_put_contents(GridConfig::simulatorsDirectory($dir) . '/grid.welcome.ini', "[Const]\n    BaseHostname = \"grid.example.org\"\n    BaseURL = http://\${Const|BaseHostname}\n    PublicPort = \"9700\"\n");
        $rows = array_merge(...array_column(Health::grid(['live' => [], 'config' => GridConfig::fromFolder($dir)]), 'rows'));
        $line = array_column($rows, null, 'label')['GroupsExternalURI'] ?? [];

        expect([$line['text'] ?? null, $line['level'] ?? null])->toBe(['http://grid.example.org:9700', 'ok']);
    });
});

/** A grid folder with a Robust, a core template OpenSim.ini (127.0.0.1, 9000), a simulator whose file says only its own, and a core. */
function master_grid_folder(bool $master): string
{
    $dir = test_tmp() . '/grid-' . bin2hex(random_bytes(4));
    $bin = "$dir/core/bin";
    mkdir($bin, 0o755, true);
    $template = "[Const]\n    BaseHostname = \"127.0.0.1\"\n    BaseURL = http://\${Const|BaseHostname}\n    PublicPort = \"9000\"\n[Search]\n    SearchURL = \"\"\n";
    file_put_contents("$bin/OpenSim.ini.example", $template);
    file_put_contents("$dir/Robust.HG.ini", "[Const]\n    BaseURL = \"http://grid.example.org\"\n    PublicPort = \"8012\"\n[Hypergrid]\n    GatekeeperURI = \"\${Const|BaseURL}:\${Const|PublicPort}\"\n");
    file_put_contents("$dir/OpenSim.ini", $template . "[Groups]\n    Enabled = true\n");
    is_dir(GridConfig::simulatorsDirectory($dir)) || mkdir(GridConfig::simulatorsDirectory($dir), 0o755, true);
    file_put_contents(GridConfig::simulatorsDirectory($dir) . '/grid.welcome.ini', "[Const]\n    DataDirectory = \"/var/lib/demo/welcome\"\n");
    // The master the simulators start with: the constants of the grid, the options laid (SimulatorMaster)
    $master && file_put_contents("$dir/OpenSimGridDefaults.ini", "[Const]\n    BinDirectory = \"$bin\"\n    BaseHostname = \"grid.example.org\"\n    BaseURL = \"http://grid.example.org\"\n    PublicPort = 8012\n[Groups]\n    Enabled = true\n    GroupsExternalURI = \"\${Const|BaseURL}:\${Const|PublicPort}\"\n[Search]\n    SearchURL = \"https://grid.example.org/helpers/query.php\"\n");

    return $dir;
}

describe('A grid whose simulators have a master', function () {
    test('is read as they read it: the master, with the constants of the grid', function () {
        $config = GridConfig::fromFolder(master_grid_folder(true));
        $rows = array_merge(...array_column(Health::grid(['live' => [], 'config' => $config]), 'rows'));
        $line = array_column($rows, null, 'label')['GroupsExternalURI'] ?? [];

        expect($config->tree()['OpenSim']['Groups']['GroupsExternalURI'] ?? null)->toBe('http://grid.example.org:8012')
            ->and($config->tree()['OpenSim']['Search']['SearchURL'] ?? null)->toBe('https://grid.example.org/helpers/query.php')
            ->and([$line['text'] ?? null, $line['level'] ?? null])->toBe(['http://grid.example.org:8012', 'ok'])
            // Edits still go to the OpenSim.ini of the grid
            ->and($config->file('OpenSim'))->toEndWith('/OpenSim.ini');
    });

    test('shows an edit of its OpenSim.ini the master does not have yet', function () {
        $dir = master_grid_folder(true);
        file_put_contents("$dir/OpenSim.ini", str_replace('SearchURL = ""', 'SearchURL = "https://search.example.org/query.php"', (string) file_get_contents("$dir/OpenSim.ini")));

        expect(GridConfig::fromFolder($dir)->tree()['OpenSim']['Search']['SearchURL'] ?? null)->toBe('https://search.example.org/query.php')
            ->and(GridConfig::fromFolder($dir)->tree()['OpenSim']['Groups']['GroupsExternalURI'] ?? null)->toBe('http://grid.example.org:8012');
    });

    test('without a master is read as before: its OpenSim.ini, with the constants of the simulator over the template', function () {
        $tree = GridConfig::fromFolder(master_grid_folder(false))->tree()['OpenSim'];

        expect($tree['Const']['BaseURL'] ?? null)->toBe('http://127.0.0.1')
            ->and($tree['Groups']['GroupsExternalURI'] ?? null)->toBeNull()
            ->and($tree['Search']['SearchURL'] ?? null)->toBe('');
    });
});
