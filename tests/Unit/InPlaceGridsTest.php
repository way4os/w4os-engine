<?php

declare(strict_types=1);

/**
 * A grid of an existing install the suite runs where it is: its [Grid <nick>] section in the config of the suite says where its
 * files are, and is the only thing written; the install stays as it was.
 */

use W4OS\Engine\Config\InPlaceGrids;
use W4OS\Engine\Config\Layout;
use W4OS\Engine\Models\Grid;
use W4OS\Engine\OpenSim;
use W4OS\Engine\Testing\Machine;

/** A machine with an existing install beside it, registered in place: its Robust and one simulator, where they are. */
function in_place_machine(bool $enabled = false): array
{
    $machine = new Machine();
    $old = $machine->root . '/old';
    mkdir("$old/bin/Regions", 0o755, true);
    file_put_contents("$old/bin/Robust.HG.ini", "[Const]\n    BaseHostname = \"old.example.org\"\n    PublicPort = \"8102\"\n    PrivatePort = \"8103\"\n[GridInfoService]\n    gridname = \"Old Grid\"\n    gridnick = \"oldgrid\"\n[DatabaseService]\n    ConnectionString = \"Data Source=localhost;Database=oldgrid;User ID=old;Password=oldpass;\"\n");
    file_put_contents("$old/bin/OpenSim.ini", "[Startup]\n    regionload_regionsdir = \"$old/bin/Regions\"\n[Network]\n    http_listener_port = 9100\n");
    file_put_contents("$old/bin/Regions/Welcome.ini", "[Welcome]\nRegionUUID = 22222222-2222-4222-8222-222222222222\nLocation = 1000,1000\nInternalPort = 9101\n");
    $conf = $machine->etc . '/' . Layout::FILE;
    file_put_contents($conf, "[Defaults]\nEtcRoot = {$machine->etc}\n\n[Grid oldgrid]\nRobustIni = $old/bin/Robust.HG.ini\nCoreDirectory = $old\nSimulators = welcome:$old/bin/OpenSim.ini\n" . ($enabled ? "Enabled = yes\nEnabledSimulators = welcome\n" : ''));
    $environment = $machine->environment->withLayout(Layout::load($conf, $machine->environment->layout->all()));

    return [$machine, $environment, $old, $conf];
}

describe('A grid in place', function () {
    test('is a grid of the suite, read where its files are, nothing written in the install', function () {
        [$machine, $environment, $old] = in_place_machine();
        $before = [file_get_contents("$old/bin/Robust.HG.ini"), file_get_contents("$old/bin/OpenSim.ini")];

        $grid = Grid::find($environment, 'oldgrid');

        expect($grid)
            ->not->toBeNull()
            ->and($grid->name())
            ->toBe('Old Grid')
            ->and($grid->robustIni())
            ->toBe("$old/bin/Robust.HG.ini")
            ->and($grid->publicPort())
            ->toBe(8102)
            ->and($grid->databaseName())
            ->toBe('oldgrid')
            ->and(array_map(static fn($simulator): string => $simulator->name(), $grid->simulators()))
            ->toBe(['oldgrid.welcome'])
            ->and($grid->simulators()[0]->httpPort())
            ->toBe(9100)
            ->and(array_map(static fn(Grid $g): string => $g->nick(), Grid::all($environment)->items()))
            ->toContain('demo', 'oldgrid')
            ->and([file_get_contents("$old/bin/Robust.HG.ini"), file_get_contents("$old/bin/OpenSim.ini")])
            ->toBe($before);
    });

    test('is enabled in its section only, and started from its own files', function () {
        [$machine, $environment, $old, $conf] = in_place_machine();
        $grid = Grid::find($environment, 'oldgrid');

        expect($grid->isEnabled())->toBeFalse();
        $grid->enable();
        $grid->simulators()[0]->enable();
        $environment = $environment->withLayout(Layout::load($conf, $machine->environment->layout->all()));
        $enabled = array_map(static fn($instance): string => $instance->name() . ' ' . $instance->ini(), OpenSim::enabled($environment));

        $placed = array_filter(OpenSim::enabled($environment), static fn($instance): bool => str_starts_with($instance->name(), 'oldgrid'));
        expect(array_values(array_map(static fn($instance): string => $instance->core()?->directory() ?? '', $placed)))
            ->toBe([$old, $old])
            ->and(InPlaceGrids::section($conf, 'oldgrid'))
            ->toMatchArray(['Enabled' => 'yes', 'EnabledSimulators' => 'welcome'])
            ->and($enabled)
            ->toContain("oldgrid $old/bin/Robust.HG.ini", "oldgrid.welcome $old/bin/OpenSim.ini")
            ->and(glob($machine->etc . '/robust.d/oldgrid*'))
            ->toBe([])
            ->and(Grid::find($environment, 'oldgrid')->isEnabled())
            ->toBeTrue();
    });
});

describe('A grid in place enabled', function () {
    test('is its Robust and the simulators imported with it', function () {
        [$machine, $environment, , $conf] = in_place_machine();

        Grid::find($environment, 'oldgrid')->enable();

        expect(InPlaceGrids::section($conf, 'oldgrid'))->toMatchArray(['Enabled' => 'yes', 'EnabledSimulators' => 'welcome'])
            ->and(file_get_contents($conf))->toEndWith("\n");
    });
});

describe('The settings of the helpers of a grid in place', function () {
    test('go to its section of the config of the suite, never in a file of the install', function () {
        [$machine, $environment, $old, $conf] = in_place_machine();
        $router = new \W4OS\Engine\Api\Router(new \W4OS\Engine\Api\Api($environment));

        $changed = $router->patch('/grids/oldgrid/settings/guide', ['data' => ['type' => 'settings', 'id' => 'guide', 'attributes' => ['guideSource' => 'https://guide.example.org/list.txt']]]);
        $read = $router->get('/grids/oldgrid/settings/guide');

        expect($changed->status)
            ->toBe(200)
            ->and(InPlaceGrids::section($conf, 'oldgrid')['Helpers.GuideSource'] ?? null)
            ->toBe('https://guide.example.org/list.txt')
            ->and($read->document['data']['attributes']['guideSource'] ?? null)
            ->toBe('https://guide.example.org/list.txt')
            ->and(glob("$old/bin/*elpers*"))
            ->toBe([]);
    });
});

describe('A grid of an existing install, through the API', function () {
    test('is registered in place (planned first), then forgotten: only its section is written, the install as it was', function () {
        [$machine, , $old] = in_place_machine();
        $conf = $machine->etc . '/' . Layout::FILE;
        file_put_contents($conf, "[Defaults]\nEtcRoot = {$machine->etc}\n");
        $environment = $machine->environment->withLayout(Layout::load($conf, $machine->environment->layout->all()));
        $router = new \W4OS\Engine\Api\Router(new \W4OS\Engine\Api\Api($environment));
        $ask = static fn(array $more) => $router->post('/setups/imports', ['data' => ['type' => 'imports', 'attributes' => $more + ['kind' => 'robust', 'file' => "$old/bin/Robust.HG.ini", 'inPlace' => true, 'simulators' => [['file' => "$old/bin/OpenSim.ini", 'name' => 'welcome']]]]]);
        $before = file_get_contents("$old/bin/Robust.HG.ini");

        $plan = $ask([]);
        $planned = InPlaceGrids::section($conf, 'oldgrid');
        $applied = $ask(['mode' => 'apply']);
        $section = InPlaceGrids::section($conf, 'oldgrid');
        $forgotten = $ask(['mode' => 'apply', 'forget' => true]);

        expect($plan->status)
            ->toBe(200)
            ->and($plan->document['data']['attributes']['section'])
            ->toMatchArray(['RobustIni' => "$old/bin/Robust.HG.ini", 'CoreDirectory' => $old, 'Simulators' => "welcome:$old/bin/OpenSim.ini"])
            ->and($planned)
            ->toBe([])
            ->and($applied->document['data']['attributes']['applied'])
            ->toBeTrue()
            ->and($section['RobustIni'] ?? null)
            ->toBe("$old/bin/Robust.HG.ini")
            ->and($forgotten->status)
            ->toBe(200)
            ->and(InPlaceGrids::section($conf, 'oldgrid'))
            ->toBe([])
            ->and(file_get_contents("$old/bin/Robust.HG.ini"))
            ->toBe($before);
    });
});

describe('A grid of an existing install registered in place', function () {
    /** The install of Way: its gridnick in capitals, its config apart from its core, which [Launch] BinDir names. */
    $way = static function (): array {
        [$machine, , $old] = in_place_machine();
        mkdir("$old/etc", 0o755, true);
        mkdir("$old/core/opensim-0.9.2.2/bin", 0o755, true);
        file_put_contents("$old/etc/OldGrid.ini", "[Launch]\n    BinDir = \"$old/core/opensim-0.9.2.2/bin\"\n[Startup]\n    PIDFile = \"$old/var/run/OldGrid.pid\"\n[GridInfoService]\n    gridname = \"Old Grid\"\n    gridnick = \"OldGrid\"\n");
        $conf = $machine->etc . '/' . Layout::FILE;
        file_put_contents($conf, "[Defaults]\nEtcRoot = {$machine->etc}\n");
        $environment = $machine->environment->withLayout(Layout::load($conf, $machine->environment->layout->all()));
        $router = new \W4OS\Engine\Api\Router(new \W4OS\Engine\Api\Api($environment));

        return [$router, $old];
    };

    test('makes its grid info ASCII where it is written, said in the plan, nothing else of the install changed', function () use ($way) {
        [$router, $old] = $way();
        $ini = "$old/etc/OldGrid.ini";
        file_put_contents($ini, str_replace('gridname = "Old Grid"', 'gridname = "${Const|GridName}"', file_get_contents($ini)) . "[Const]\n    GridName = \"Kimbé Rèd, pa moli\"\n    Owner = \"Noël\"\n");
        $before = file_get_contents($ini);
        $ask = static fn(string $mode) => $router->post('/setups/imports', ['data' => ['type' => 'imports', 'attributes' => ['kind' => 'robust', 'file' => $ini, 'inPlace' => true, 'mode' => $mode]]])->document['data']['attributes'];

        $planned = $ask('plan');
        $unchanged = file_get_contents($ini);
        $applied = $ask('apply');

        expect($planned['gridInfo'])->toBe(["$ini: [Const] GridName 'Kimbé Rèd, pa moli' -> 'Kimbe Red, pa moli': OpenSim's grid info cannot send non-ASCII characters"])
            ->and($unchanged)->toBe($before)
            ->and($applied['gridInfo'])->toBe($planned['gridInfo'])
            // That line only: the constant its grid info does not send keeps its accent
            ->and(file_get_contents($ini))->toBe(str_replace('GridName = "Kimbé Rèd, pa moli"', 'GridName = "Kimbe Red, pa moli"', $before));
    });

    test('takes the nick of its config made a nick of this install, and the core its config runs from, or the one asked', function () use ($way) {
        [$router, $old] = $way();
        $ask = static fn(array $more) => $router->post('/setups/imports', ['data' => ['type' => 'imports', 'attributes' => $more + ['kind' => 'robust', 'file' => "$old/etc/OldGrid.ini", 'inPlace' => true]]]);

        $named = $ask([])->document['data'];
        $asked = $ask(['core' => "$old/bin"])->document['data']['attributes']['section'];

        expect($named['id'])->toBe('oldgrid')
            ->and($named['attributes']['section']['CoreDirectory'])->toBe("$old/core/opensim-0.9.2.2")
            ->and($asked['CoreDirectory'])->toBe($old)
            ->and($ask(['nick' => 'Not A Nick'])->document['detail'] ?? '')->toContain("\nGive one with --nick");
    });

    test('runs as the owner of the install, its account taken by the suite once applied, the service told how', function () use ($way) {
        [$router, $old] = $way();
        $ask = static fn(string $mode) => $router->post('/setups/imports', ['data' => ['type' => 'imports', 'attributes' => ['kind' => 'robust', 'file' => "$old/etc/OldGrid.ini", 'inPlace' => true, 'mode' => $mode]]])->document['data']['attributes'];
        $owner = posix_getpwuid(fileowner("$old/etc/OldGrid.ini"))['name'];
        $conf = dirname($old) . '/etc/' . Layout::FILE;

        $planned = $ask('plan');
        $written = file_get_contents($conf);
        $applied = $ask('apply');

        expect($planned['accounts']['SystemUser'])->toBe(['from' => '', 'to' => $owner])
            ->and($planned['reminders'][0]['code'])->toBe('install-account')
            ->and($planned['reminders'][0]['params']['command'])->toContain('opensim-layout.php')
            ->and($written)->not->toContain('SystemUser')
            ->and($applied['accounts']['SystemUser']['to'])->toBe($owner)
            ->and(file_get_contents($conf))->toContain("SystemUser = $owner")
            // Taken once, it is not a change any more
            ->and($ask('plan')['accounts'])->toBe([]);
    });

    test('says which folders its instances could not write, run by the owner of the install, and changes nothing', function () use ($way) {
        [$router, $old] = $way();
        mkdir("$old/var/run", 0o755, true);
        chmod("$old/var/run", 0o555);

        $reminders = $router->post('/setups/imports', ['data' => ['type' => 'imports', 'attributes' => ['kind' => 'robust', 'file' => "$old/etc/OldGrid.ini", 'inPlace' => true]]])
            ->document['data']['attributes']['reminders'];
        chmod("$old/var/run", 0o755);

        expect(array_column($reminders, 'code'))->toBe(['install-account', 'in-place-unwritable', 'in-place-enable'])
            ->and($reminders[1]['params']['folders'])->toBe("$old/var/run")
            ->and($reminders[1]['params'])->not->toHaveKey('command');
    })->skip(fn() => posix_geteuid() === 0, 'root writes everywhere');
});

describe('A simulator of an install in place', function () {
    test('is named by its file without the nick of its grid, by its first region for an OpenSim.ini, else by its folder', function () {
        $dir = test_tmp() . '/in-place-names-' . bin2hex(random_bytes(4));
        mkdir("$dir/sims", 0o755, true);
        mkdir("$dir/old/bin/Regions", 0o755, true);
        mkdir("$dir/bare/bin", 0o755, true);
        file_put_contents("$dir/sims/w4osdemogrid_welcome.ini", "[Network]\nhttp_listener_port = 3410\n");
        file_put_contents("$dir/old/bin/OpenSim.ini", "[Startup]\nregionload_regionsdir = \"Regions\"\n");
        file_put_contents("$dir/old/bin/Regions/Plaza.ini", "[Grand Plaza]\nLocation = 1000,1000\n");
        file_put_contents("$dir/bare/bin/OpenSim.ini", "[Network]\nhttp_listener_port = 9000\n");

        expect(InPlaceGrids::simulatorName("$dir/sims/w4osdemogrid_welcome.ini", 'w4osdemogrid'))->toBe('welcome')
            ->and(InPlaceGrids::simulatorName("$dir/sims/w4osdemogrid_welcome.ini", 'W4osDemoGrid'))->toBe('welcome')
            ->and(InPlaceGrids::simulatorName("$dir/sims/w4osdemogrid_welcome.ini"))->toBe('w4osdemogrid_welcome')
            ->and(InPlaceGrids::simulatorName("$dir/old/bin/OpenSim.ini", 'oldgrid'))->toBe('Grand Plaza')
            ->and(InPlaceGrids::simulatorName("$dir/bare/bin/OpenSim.ini"))->toBe('bare')
            ->and(InPlaceGrids::sectionFor("$dir/old/bin/OpenSim.ini", [['file' => "$dir/sims/w4osdemogrid_welcome.ini"]], null, 'w4osdemogrid')['Simulators'])
            ->toBe("welcome:$dir/sims/w4osdemogrid_welcome.ini");
    });
});
