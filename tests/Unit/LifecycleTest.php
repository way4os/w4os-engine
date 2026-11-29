<?php

declare(strict_types=1);

/**
 * Starting and stopping the instances of a machine: Robust, then the simulators, with processes, consoles and time that are
 * fakes of a machine that is a folder.
 */

use W4OS\Engine\Exceptions\InstanceFailed;
use W4OS\Engine\Models\Grid;
use W4OS\Engine\OpenSim;
use W4OS\Engine\Runtime\Environment;
use W4OS\Engine\Runtime\Outcome;
use W4OS\Engine\Runtime\RuntimeProbe;
use W4OS\Engine\Testing\Machine;

/** The lines a Robust of the machine writes when it loads its two services. */
function robust_ready(Machine $machine): void
{
    $machine->startLog(
        'demo',
        '[SERVER]: AssetServiceConnector loaded successfully',
        '[SERVER]: GridServiceConnector loaded successfully',
    );
}

describe('Starting Robust', function () {
    test('launches the assembly of the core of its grid and waits for every service it lists', function () {
        $machine = new Machine();
        robust_ready($machine);

        $result = Grid::find($machine->environment, 'demo')->robust()->start();

        expect($result)->toBe(Outcome::Started)->and($machine->launcher->launched)->toHaveCount(1);
        $spec = $machine->launcher->launched[0];
        expect($spec->name)
            ->toBe('demo')
            ->and($spec->directory)
            ->toBe($machine->core . '/bin')
            ->and($spec->screen)
            ->toBeFalse()
            ->and($spec->command)
            ->toContain('dotnet', $machine->core . '/bin/Robust.dll', '-console', 'rest')
            ->not->toContain('--roll-forward')
            ->and($spec->command)
            ->toContain('-inifile=' . $machine->etc . '/robust.d/demo.ini')
            ->and($spec->command)
            ->toContain('-prompt', 'Robust (demo) ')
            ->and($machine->reporter->info)
            ->toContain('starting demo', 'demo started')
            ->and($machine->reporter->steps)
            ->toContain('  AssetServiceConnector 1/2', '  GridServiceConnector 2/2');
    });

    test('says which services failed to load', function () {
        $machine = new Machine();
        $machine->startLog(
            'demo',
            '[SERVER]: AssetServiceConnector loaded successfully',
            'ERROR Failed to load OpenSim.Server.Handlers.dll:GridServiceConnector',
        );

        $robust = Grid::find($machine->environment, 'demo')->robust();

        expect(fn() => $robust->start())->toThrow(
            InstanceFailed::class,
            'demo is up but these services failed to load: GridServiceConnector',
        );
        expect($machine->reporter->errors)->toContain('  GridServiceConnector: failed to load (2/2)');
    });

    test('says the service a loaded connector could not start, as OpenSim logs it (Error loading plugin): never up', function () {
        $machine = new Machine();
        $machine->startLog(
            'demo',
            '[SERVER]: AssetServiceConnector loaded successfully',
            'ERROR (1) - OpenSim.Server.Base.ServerUtils [SERVER UTILS]: Error loading plugin OpenSim.Services.Interfaces.IGridService from OpenSim.Services.GridService.dll. Exception: GatekeeperURI configuration error',
            '[SERVER]: GridServiceConnector loaded successfully',
        );

        $robust = Grid::find($machine->environment, 'demo')->robust();

        expect(fn() => $robust->start())->toThrow(
            InstanceFailed::class,
            'demo is up but these services failed to load: OpenSim.Services.GridService.dll (GatekeeperURI configuration error)',
        );
    });

    test('is not done for an instance that runs already', function () {
        $machine = new Machine();
        $machine->processes->add('dotnet Robust.dll -inifile=' . $machine->etc . '/robust.d/demo.ini');

        expect(Grid::find($machine->environment, 'demo')->robust()->start())
            ->toBe(Outcome::Running)
            ->and($machine->launcher->launched)
            ->toBe([]);
    });

    test('fails when the process exits at once, with its output', function () {
        $machine = new Machine();
        $machine->launcher->exitsAtOnce = true;
        $machine->launcher->behavior = fn($spec) => file_put_contents($spec->output, "Unhandled exception: boom\n");

        $robust = Grid::find($machine->environment, 'demo')->robust();

        expect(fn() => $robust->start())->toThrow(InstanceFailed::class, 'demo failed to start: the process exited immediately');
        expect($machine->reporter->errors)->toContain('Unhandled exception: boom');
    });

    test('fails with a clear message when the core is not found', function () {
        $machine = new Machine();
        unlink($machine->core . '/bin/Robust.dll');

        $robust = Grid::find($machine->environment, 'demo')->robust();

        expect(fn() => $robust->start())->toThrow(InstanceFailed::class, 'Executable Robust.dll not found');
    });

    test('fails without launching when the runtime is not installed', function () {
        $machine = new Machine();
        $env = new Environment(
            $machine->environment->layout,
            $machine->processes,
            $machine->launcher,
            $machine->consoles,
            $machine->clock,
            $machine->reporter,
            null,
            new RuntimeProbe(static fn(string $command): string => ''),
        );

        $robust = Grid::find($env, 'demo')->robust();

        expect(fn() => $robust->start())->toThrow(InstanceFailed::class, '.NET 8 runtime is missing.');
        expect($machine->launcher->launched)->toBe([]);
    });
});

describe('Starting a simulator', function () {
    test('whose grid refused its regions fails and says so, never started', function () {
        $machine = new Machine();
        $machine->startLog(
            'alpha',
            '[REGION LOADER FILE SYSTEM]: Loaded config for region Plaza',
            'DEBUG [GRID SERVICE]: Region Plaza (607c44e9-3d01-45eb-a07e-937dc72dbadb, 256x256) registered at 1000,1000 with flags RegionOnline',
            'ERROR [GRID CONNECTOR]: Registration failed:  when contacting http://grid.example.org:8003/grid',
            '[RegionReady]: Region "Plaza" is ready',
        );

        expect(fn() => Grid::find($machine->environment, 'demo')->simulator('alpha')->start())->toThrow(
            InstanceFailed::class,
            'alpha runs, but its grid refused its regions: Registration failed when contacting http://grid.example.org:8003/grid.',
        );
        expect($machine->reporter->steps)->toContain('  Plaza: refused by the grid')->not->toContain('  Plaza: registered in the grid (1/1)');
    });

    test('with a remote console runs detached and waits for its region to be ready', function () {
        $machine = new Machine();
        $machine->startLog(
            'alpha',
            '[REGION LOADER FILE SYSTEM]: Loaded config for region Plaza',
            '[RegionReady]: Region "Plaza" is ready',
        );

        $result = Grid::find($machine->environment, 'demo')->simulator('alpha')->start();

        expect($result)
            ->toBe(Outcome::Started)
            ->and($machine->launcher->launched[0]->screen)
            ->toBeFalse()
            ->and($machine->launcher->launched[0]->bigStack)
            ->toBeTrue()
            ->and($machine->launcher->launched[0]->command)
            ->toContain($machine->core . '/bin/OpenSim.dll', '-console', 'rest')
            ->and($machine->reporter->steps)
            ->toContain('  Plaza: configured (1/1)');
    });

    test('whose estate owner is not an account of its grid is stopped at once and says why, its log left to grow no more', function () {
        $machine = new Machine();
        $machine->startLog(
            'alpha',
            '[REGION LOADER FILE SYSTEM]: Loaded config for region Plaza',
            // What it says before it makes the region, and of the region before its estate: never taken for a region that is up
            '[LOAD REGIONS PLUGIN]: Done.',
            '[RegionReady]: Enabled for region Plaza',
            '[OPENSIM]: Unable to store account. If this simulator is connected to a grid, you must create the estate owner account first at the grid',
        );
        $failed = null;
        try {
            Grid::find($machine->environment, 'demo')->simulator('alpha')->start();
        } catch (InstanceFailed $e) {
            $failed = $e;
        }

        expect($failed?->reason)->toBe('estate-owner-missing')
            ->and($failed?->getMessage())->toContain('alpha stopped: the owner of its estate', 'is not an account of its grid.', "\nCreate that account on the grid\nOr set DefaultEstateOwnerName in [Estates] of ", "\nopensim start alpha")
            ->and(Grid::find($machine->environment, 'demo')->simulator('alpha')->isRunning())->toBeFalse();
    });

    test('that gives up a region is stopped and says why, never taken for one that is up', function () {
        $machine = new Machine();
        $machine->startLog(
            'alpha',
            '[LOAD REGIONS PLUGIN]: Done.',
            '[RegionReady]: Enabled for region Plaza',
            '2026-11-21 23:54:13,515 ERROR [STARTUP]: Registration of region with grid failed, aborting startup due to A generic error occurred in GDI+.',
        );
        $failed = null;
        try {
            Grid::find($machine->environment, 'demo')->simulator('alpha')->start();
        } catch (InstanceFailed $e) {
            $failed = $e;
        }

        expect($failed?->reason)->toBe('region-failed')
            ->and($failed?->getMessage())->toContain('alpha stopped', 'Registration of region with grid failed')
            ->and(Grid::find($machine->environment, 'demo')->simulator('alpha')->isRunning())->toBeFalse();
    });

    test('whose regions never come up is not said started: its errors are told, or it is still starting', function () {
        $machine = new Machine();
        $machine->startLog('alpha', '[LOAD REGIONS PLUGIN]: Done.', '[RegionReady]: Enabled for region Plaza');
        $starting = Grid::find($machine->environment, 'demo')->simulator('alpha')->start();
        $machine->processes->processes = [];

        $machine->startLog('alpha', '[LOAD REGIONS PLUGIN]: Done.', '2026-11-23 10:00:00,000 ERROR [WORLD MAP]: Access to the path is denied.');
        $failed = null;
        try {
            Grid::find($machine->environment, 'demo')->simulator('alpha')->start();
        } catch (InstanceFailed $e) {
            $failed = $e;
        }

        expect($starting)->toBe(Outcome::Starting)
            ->and($machine->reporter->info)->toContain("alpha is still starting: its regions are not up yet.\nopensim status")
            ->and($failed?->reason)->toBe('regions-not-up')
            ->and($failed?->getMessage())->toContain('not up after', '[WORLD MAP]: Access to the path is denied.');
    });

    test('that cannot write where its config says it writes is not started, and is told what to give it', function () {
        $machine = new Machine();
        $tiles = $machine->root . '/var/maptiles';
        is_dir(dirname($tiles)) || mkdir(dirname($tiles), 0o755, true);
        mkdir($tiles, 0o555);
        $ini = $machine->grid . '/sims/alpha.ini';
        file_put_contents($ini, file_get_contents($ini) . "\n[Map]\n    MapTileDirectory = \"$tiles\"\n");
        $failed = null;
        try {
            Grid::find($machine->environment, 'demo')->simulator('alpha')->start();
        } catch (InstanceFailed $e) {
            $failed = $e;
        }
        chmod($tiles, 0o755);

        expect($failed?->reason)->toBe('unwritable')
            ->and($failed?->getMessage())->toContain($tiles, 'sudo chmod -R u+w')
            ->and($machine->launcher->launched)->toBe([]);
    })->skip(fn() => posix_geteuid() === 0, 'root writes everywhere');

    test('that cannot write in a folder of an install that exists is not started, and that folder is never given away', function () {
        $machine = new Machine();
        $tiles = $machine->root . '/old/maptiles';
        mkdir($tiles, 0o755, true);
        chmod($tiles, 0o555);
        $ini = $machine->grid . '/sims/alpha.ini';
        file_put_contents($ini, file_get_contents($ini) . "\n[Map]\n    MapTileDirectory = \"$tiles\"\n");
        $failed = null;
        try {
            Grid::find($machine->environment, 'demo')->simulator('alpha')->start();
        } catch (InstanceFailed $e) {
            $failed = $e;
        }
        chmod($tiles, 0o755);

        expect($failed?->reason)->toBe('unwritable')
            ->and($failed?->getMessage())->toContain($tiles)
            ->and($failed?->getMessage())->not->toContain('sudo');
    })->skip(fn() => posix_geteuid() === 0, 'root writes everywhere');

    test('keeps off a module its config does not set up, Gloebit without its key, and says how to set it when it uses it', function () {
        $layout = static fn(Machine $machine) => $machine->environment->withLayout(new \W4OS\Engine\Config\Layout(['EnabledModules' => 'gloebit'] + $machine->environment->layout->all()));
        $machine = new Machine();
        mkdir($machine->root . '/modules/0.9.3.0/gloebit', 0o755, true);
        touch($machine->root . '/modules/0.9.3.0/gloebit/Gloebit.dll');
        $machine->startLog('alpha', '[RegionReady]: Region "Plaza" is ready');
        $addins = $machine->root . '/data/alpha/addins';
        $ini = $machine->grid . '/sims/alpha.ini';
        // Installed, not used: off, nothing to say
        Grid::find($layout($machine), 'demo')->simulator('alpha')->start();
        $unused = [is_link("$addins/Gloebit.dll"), implode("\n", $machine->reporter->errors)];
        file_put_contents($ini, file_get_contents($ini) . "\n[Economy]\n    economymodule = Gloebit\n");
        $machine->processes->processes = [];
        Grid::find($layout($machine), 'demo')->simulator('alpha')->start();
        $off = is_link("$addins/Gloebit.dll");
        $said = implode("\n", $machine->reporter->errors);

        // Once its key and its secret are set, it is linked at the next start
        file_put_contents($ini, file_get_contents($ini) . "\n[Gloebit]\n    GLBKey = \"key\"\n    GLBSecret = \"secret\"\n");
        $machine->processes->processes = [];
        Grid::find($layout($machine), 'demo')->simulator('alpha')->start();

        expect($unused[0])->toBeFalse()
            ->and($unused[1])->not->toContain('gloebit')
            ->and($off)->toBeFalse()
            ->and($said)->toContain('the module gloebit is installed but not configured, it stays off. Missing: [Gloebit] GLBKey, [Gloebit] GLBSecret.', "\nopensim settings demo economy --set gloebitKey=KEY --set gloebitSecret=SECRET\nopensim restart alpha")
            ->and(is_link("$addins/Gloebit.dll"))->toBeTrue();
    });

    test('that waits at its console for an answer nothing gives is stopped and says why, never left waiting', function () {
        $machine = new Machine();
        $machine->launcher->behavior = function ($spec) use ($machine): void {
            file_put_contents($machine->root . '/logs/alpha.log', "2026-11-23 22:53:18,163 ERROR [SCENE]: Region Plaza failed to load estate settings. Using defaults\n[LOAD REGIONS PLUGIN]: Done.\n", FILE_APPEND);
            // What it prints on its console, the colors of the terminal in it
            file_put_contents($spec->output, "Estate My Estate has no owner set.\n\e[6nEstate owner first name [Test]: ");
        };
        $failed = null;
        try {
            Grid::find($machine->environment, 'demo')->simulator('alpha')->start();
        } catch (InstanceFailed $e) {
            $failed = $e;
        }

        // A new estate that says it has no owner, then takes the one its config names: no question, it runs on
        $named = new Machine();
        $named->launcher->behavior = function ($spec) use ($named): void {
            file_put_contents($spec->output, "Estate Test Two Estate has no owner set.\n17:56:28 - [ESTATE CONNECTOR]: PostRequest http://grid:8013/estates/estate returned True\nCurrently selected region is Welcome Region (Welcome) # ");
            file_put_contents($named->root . '/logs/alpha.log', "2026-11-26 17:56:28,519 DEBUG [RegionReady]: Region \"Plaza\" is ready: \"server_startup,0,\" on channel -800\n", FILE_APPEND);
        };
        $kept = null;
        try {
            Grid::find($named->environment, 'demo')->simulator('alpha')->start();
        } catch (InstanceFailed $e) {
            $kept = $e;
        }

        expect($kept?->reason)->not->toBe('console-prompt')
            ->and($failed?->reason)->toBe('console-prompt')
            ->and($failed?->getMessage())->toContain('Estate owner first name [Test]', 'DefaultEstateOwnerName', 'failed to load estate settings')
            ->and(Grid::find($machine->environment, 'demo')->simulator('alpha')->isRunning())->toBeFalse()
            // Its wait is the delay at most, not minutes more
            ->and($machine->clock->total())->toBeLessThan(10.0);
    });

    test('are started one after another, each ready before the next is launched, each result named', function () {
        $machine = new Machine();
        $launched = [];
        // The first is up; the second loads its regions and never comes up
        $machine->launcher->behavior = function ($spec) use ($machine, &$launched): void {
            $launched[$spec->name] = $machine->clock->time();
            $line = $spec->name === 'alpha' ? '[RegionReady]: Region "Plaza" is ready' : '[LOAD REGIONS PLUGIN]: Done.';
            file_put_contents($machine->root . "/logs/{$spec->name}.log", "$line\n", FILE_APPEND);
        };

        $results = OpenSim::start(['alpha', 'beta'], $machine->environment);

        expect(array_keys($results))->toBe(['alpha', 'beta'])
            ->and($results['alpha'])->toBe(Outcome::Started)
            ->and($results['beta'])->toBe(Outcome::Starting)
            // beta launched once alpha was started: after its wait (3 s once its regions are up)
            ->and($launched['beta'] - $launched['alpha'])->toBeGreaterThanOrEqual(3.0);
    });

    test('is not started when its http port is taken: another simulator, the one of an older install, listens on it', function () {
        $machine = new Machine();
        $simulator = Grid::find($machine->environment, 'demo')->simulator('alpha');
        $port = (int) $simulator->httpPort();
        $machine->processes->listening = [$port];
        $failed = null;
        try {
            $simulator->start();
        } catch (InstanceFailed $e) {
            $failed = $e;
        }

        expect($failed?->reason)
            ->toBe('port-taken')
            ->and($failed?->getMessage())
            ->toContain((string) $port, 'alpha')
            ->and($machine->launcher->launched)
            ->toBe([]);
    });

    test('has no region, it is not started: it would wait for questions nobody reads', function () {
        $machine = new Machine();
        unlink($machine->grid . '/sims/alpha/regions/Plaza.ini');

        $simulator = Grid::find($machine->environment, 'demo')->simulator('alpha');

        expect(fn() => $simulator->start())->toThrow(InstanceFailed::class, 'alpha has no region to load');
        expect($machine->launcher->launched)->toBe([]);
    });

    test(
        'runs in a screen session when its config gives no remote console, and answers the questions of a first start',
        function () {
            $machine = new Machine();
            file_put_contents(
                $machine->grid . '/sims/alpha.ini',
                str_replace(
                    'console_port',
                    ';console_port',
                    (string) file_get_contents($machine->grid . '/sims/alpha.ini'),
                ),
            );
            $console = $machine->consoles->console('alpha');
            $console->screens = [
                'Region (Plaza) RegionUUID [11111111]:',
                "Region (Plaza) RegionUUID [11111111]:\nExternal host name [SYSTEMIP]:",
                "[RegionReady]: Region \"Plaza\" is ready",
            ];
            $machine->launcher->behavior = function () use ($machine) {
                $machine->consoles->sessions['alpha'] = true;
            };

            $result = Grid::find($machine->environment, 'demo')->simulator('alpha')->start();

            expect($machine->launcher->launched[0]->screen)
                ->toBeTrue()
                ->and($machine->launcher->launched[0]->command)
                ->not->toContain('rest')
                ->and($console->sent)
                ->toBe(['', ''])
                ->and($result)
                ->toBe(Outcome::Started);
        },
    );
});

describe('Stopping a simulator', function () {
    test('without a user in its regions asks the console to shut down and waits for the process', function () {
        $machine = new Machine();
        $process = $machine->processes->add('dotnet OpenSim.dll -inifile=' . $machine->etc . '/opensim.d/alpha.ini');
        $machine->http['http://127.0.0.1:9000/monitorstats/11111111-1111-4111-8111-111111111111'] =
            '<AgentCountMonitor>0</AgentCountMonitor>';
        $machine->consoles->console('alpha')->onSend = function (string $line) use ($machine, $process) {
            $line === 'shutdown' && $machine->processes->remove($process->pid);
        };

        $result = Grid::find($machine->environment, 'demo')->simulator('alpha')->stop();

        expect($result)
            ->toBe(Outcome::Stopped)
            ->and($machine->consoles->console('alpha')->sent)
            ->toBe(['shutdown'])
            ->and($machine->reporter->info)
            ->toContain('alpha: no user in its regions, stopping now', 'stopping alpha', 'alpha stopped')
            ->and($machine->clock->total())
            ->toBeLessThan(5.0);
    });

    test('warns the users, counts down to the shutdown, then shuts down', function () {
        $machine = new Machine();
        $process = $machine->processes->add('dotnet OpenSim.dll -inifile=' . $machine->etc . '/opensim.d/alpha.ini');
        $machine->http['http://127.0.0.1:9000/monitorstats/11111111-1111-4111-8111-111111111111'] =
            '<AgentCountMonitor>1</AgentCountMonitor>';
        $console = $machine->consoles->console('alpha');
        $console->answers['show users'] = [
            'Root agents in region Plaza: 1 (root 1, child 0)',
            'Ann              Lee              11111111-2222-3333-4444-555555555555  Root        <1, 2, 3>',
        ];
        $console->onSend = function (string $line) use ($machine, $process) {
            $line === 'shutdown' && $machine->processes->remove($process->pid);
        };

        $result = Grid::find($machine->environment, 'demo')->simulator('alpha')->stop();

        $alerts = array_values(
            array_filter($console->sent, static fn(string $l): bool => str_starts_with($l, 'alert')),
        );
        expect($result)
            ->toBe(Outcome::Stopped)
            ->and($alerts)
            ->toHaveCount(4)
            ->and($alerts[0])
            ->toStartWith('alert Attention: this simulator will be stopped in 120 seconds')
            ->and($alerts[1])
            ->toStartWith('alert Attention: this simulator will be stopped in 80 seconds')
            ->and($alerts[3])
            ->toBe('alert Shutting down now.')
            ->and(end($console->sent))
            ->toBe('shutdown')
            ->and($machine->clock->total())
            ->toBeGreaterThanOrEqual(120.0);
    });

    test('stop now does not warn, it only says it shuts down', function () {
        $machine = new Machine();
        $process = $machine->processes->add('dotnet OpenSim.dll -inifile=' . $machine->etc . '/opensim.d/alpha.ini');
        $machine->consoles->console('alpha')->onSend = fn(string $l) => $l === 'shutdown' &&
            $machine->processes->remove($process->pid);

        Grid::find($machine->environment, 'demo')->simulator('alpha')->stop(true);

        expect($machine->consoles->console('alpha')->sent)->toBe(['alert Shutting down now.', 'shutdown']);
    });

    test('is forced when it does not stop in time', function () {
        $machine = new Machine();
        $machine->processes->add('dotnet OpenSim.dll -inifile=' . $machine->etc . '/opensim.d/alpha.ini');
        $machine->processes->obeys = ['KILL'];

        $result = Grid::find($machine->environment, 'demo')->simulator('alpha')->stop(true);

        expect($result)
            ->toBe(Outcome::Stopped)
            ->and($machine->processes->signals)
            ->toBe(['TERM 4000', 'KILL 4000'])
            ->and($machine->reporter->info)
            ->toContain('alpha still running after 120s, forcing it', 'alpha stopped (forced)');
    });

    test('is a result of its own when it does not run, said in a word, at once', function () {
        $machine = new Machine();

        expect(Grid::find($machine->environment, 'demo')->simulator('alpha')->stop(true))
            ->toBe(Outcome::NotRunning)
            ->and($machine->consoles->console('alpha')->sent)
            ->toBe([])
            ->and($machine->reporter->info)
            ->toContain('alpha not running')
            ->and($machine->clock->slept)
            ->toBe([]);
    });

    test('that runs already is said by its start, with the account it runs as when it is not the one of the instances', function () {
        $machine = new Machine();
        $machine->processes->add('dotnet OpenSim.dll -inifile=' . $machine->etc . '/opensim.d/alpha.ini', 'root');
        // The install's instances run as opensim (SystemUser): one root started is not the service's
        $environment = new W4OS\Engine\Runtime\Environment(
            new W4OS\Engine\Config\Layout(['EtcRoot' => $machine->etc, 'CoreRoot' => $machine->root . '/core', 'SystemUser' => 'opensim']),
            $machine->processes,
            $machine->launcher,
            $machine->consoles,
            $machine->clock,
            $machine->reporter,
        );

        expect(Grid::find($environment, 'demo')->simulator('alpha')->start())
            ->toBe(Outcome::Running)
            ->and($machine->reporter->info)
            ->toContain("alpha runs already as root, not as opensim: the service cannot stop it.\nsudo opensim stop alpha\nopensim start alpha");
    });

    test('run by an account this one cannot stop is said at once, never waited for nor forced', function () {
        $machine = new Machine();
        $machine->processes->foreign = [$machine->processes->add('dotnet OpenSim.dll -inifile=' . $machine->etc . '/opensim.d/alpha.ini')->pid];

        expect(fn() => Grid::find($machine->environment, 'demo')->simulator('alpha')->stop(true))
            ->toThrow(InstanceFailed::class, "an account this one cannot stop.\nsudo opensim stop alpha")
            ->and($machine->processes->signals)
            ->toBe([])
            ->and($machine->consoles->console('alpha')->sent)
            ->toBe([]);
    });
});

describe('Starting and stopping what a name means', function () {
    /** What a Robust and a region write in their log when they come up. */
    function demo_machine_ready(Machine $machine): void
    {
        $machine->launcher->behavior = function ($spec) use ($machine) {
            $lines = match ($spec->name) {
                'demo' => [
                    '[SERVER]: AssetServiceConnector loaded successfully',
                    '[SERVER]: GridServiceConnector loaded successfully',
                ],
                default => ['[RegionReady]: Region "Plaza" is ready'],
            };
            file_put_contents($machine->root . "/logs/{$spec->name}.log", implode("\n", $lines) . "\n", FILE_APPEND);
        };
    }

    test('a grid is its services: only its Robust starts', function () {
        $machine = new Machine();
        demo_machine_ready($machine);

        $results = OpenSim::start('demo', $machine->environment);

        expect(array_map(static fn($r, $name): string => "$name:{$r->value}", $results, array_keys($results)))->toBe([
            'demo:started',
        ]);
    });

    test('a grid starts its Robust first, then its simulators, when they are asked', function () {
        $machine = new Machine();
        demo_machine_ready($machine);

        $results = OpenSim::start('demo', $machine->environment, simulators: true);

        expect(array_map(static fn($r, $name): string => "$name:{$r->value}", $results, array_keys($results)))->toBe([
            'demo:started',
            'alpha:started',
            'beta:started',
        ]);
    });

    /** Every instance of the machine runs, and shuts down when its console is told so. */
    function demo_machine_running(Machine $machine): void
    {
        foreach (['robust.d/demo', 'opensim.d/alpha', 'opensim.d/beta'] as $link) {
            $machine->processes->add('dotnet X.dll -inifile=' . $machine->etc . "/$link.ini");
        }
        foreach (['demo', 'alpha', 'beta'] as $name) {
            $machine->consoles->console($name)->onSend = function (string $line) use ($machine, $name) {
                if ($line === 'shutdown') {
                    foreach ($machine->processes->all() as $p) {
                        str_contains($p->arguments, "/$name.ini") && $machine->processes->remove($p->pid);
                    }
                }
            };
        }
    }

    test('a grid stops its Robust alone, the simulators go on', function () {
        $machine = new Machine();
        demo_machine_running($machine);

        $results = OpenSim::stop('demo', true, $machine->environment);

        expect(array_keys($results))
            ->toBe(['demo'])
            ->and(count($machine->processes->all()))
            ->toBe(2);
    });

    test('a grid stops its simulators first, then its Robust, when they are asked', function () {
        $machine = new Machine();
        demo_machine_running($machine);

        $results = OpenSim::stop('demo', true, $machine->environment, simulators: true);

        expect(array_keys($results))->toBe(['alpha', 'beta', 'demo']);
    });

    test('a grid restarts its Robust alone, or with its simulators', function () {
        $machine = new Machine();
        demo_machine_running($machine);
        demo_machine_ready($machine);

        $alone = OpenSim::restart('demo', true, $machine->environment);
        expect(array_keys($alone))->toBe(['demo']);

        $all = OpenSim::restart('demo', true, $machine->environment, simulators: true);
        expect(array_keys($all))->toBe(['demo', 'alpha', 'beta']);
    });

    test('a grid restarts, stops and starts its simulators alone, its Robust left as it is', function () {
        $machine = new Machine();
        demo_machine_running($machine);
        demo_machine_ready($machine);

        expect(array_keys(OpenSim::restart('demo', true, $machine->environment, simulators: true, robust: false)))->toBe(['alpha', 'beta'])
            ->and(array_keys(OpenSim::stop('demo', true, $machine->environment, simulators: true, robust: false)))->toBe(['alpha', 'beta'])
            ->and(array_keys(OpenSim::start('demo', $machine->environment, simulators: true, robust: false)))->toBe(['alpha', 'beta'])
            // A simulator named is itself, whatever is asked of the grids
            ->and(array_keys(OpenSim::restart('alpha', true, $machine->environment, simulators: true, robust: false)))->toBe(['alpha']);
    });

    test('a config file names one instance', function () {
        $machine = new Machine();

        expect(OpenSim::instance($machine->environment, $machine->grid . '/Robust.HG.ini')?->type())
            ->toBe('robust')
            ->and(OpenSim::instance($machine->environment, $machine->grid . '/sims/alpha.ini')?->type())
            ->toBe('opensim');
    });

    test('a simulator is found by its name', function () {
        $machine = new Machine();

        expect(OpenSim::instance($machine->environment, 'beta')?->name())->toBe('beta');
    });

    test('an address (host:port) names the instance that answers there, a grid\'s Robust or a simulator', function () {
        $machine = new Machine();
        $machine->write(
            $machine->grid . '/Robust.HG.ini',
            str_replace('PublicPort = 8002', "BaseHostname = \"demo.example.org\"\n    PublicPort = 8002", file_get_contents($machine->grid . '/Robust.HG.ini')),
        );
        $region = $machine->grid . '/sims/alpha/regions/Plaza.ini';
        $machine->write($region, file_get_contents($region) . "ExternalHostName = alpha.example.org\n");

        expect(OpenSim::instance($machine->environment, 'demo.example.org:8002')?->name())
            ->toBe('demo')
            ->and(OpenSim::instance($machine->environment, 'Alpha.Example.org:9000')?->name())
            ->toBe('alpha')
            ->and(OpenSim::instance($machine->environment, 'nowhere.example.org:9000'))
            ->toBeNull();
    });

    test('a name that is nothing is a failed result, said', function () {
        $machine = new Machine();

        $results = OpenSim::start('nosuch', $machine->environment);

        expect($results['nosuch'])
            ->toBeInstanceOf(InstanceFailed::class)
            ->and($machine->reporter->errors)
            ->toContain('no ini file found for nosuch');
    });

    test('no name is every enabled instance, the Robusts first', function () {
        $machine = new Machine();

        expect(array_map(static fn($i): string => $i->name(), OpenSim::enabled($machine->environment)))->toBe([
            'demo',
            'alpha',
            'beta',
        ]);
    });
});

describe('status', function () {
    test('lists the enabled instances, running or not, with what the processes use', function () {
        $machine = new Machine();
        $machine->processes->add(
            'dotnet OpenSim.dll -inifile=' . $machine->etc . '/opensim.d/alpha.ini',
            'opensim',
            1.5,
            2.5,
            100000,
        );

        $status = OpenSim::status($machine->environment);

        expect(
            array_map(
                static fn($s): string => $s->name() . ':' . ($s->isRunning() ? 'up' : 'down'),
                $status->instances,
            ),
        )
            ->toBe(['demo:down', 'alpha:up', 'beta:down'])
            ->and($status->up())
            ->toBe(1)
            ->and($status->down())
            ->toBe(2)
            ->and($status->totals())
            ->toBe(['cpu' => 1.5, 'memory' => 2.5, 'rss' => 100000]);
    });

    test('says which running simulators do not answer, the ones that do not run asked nothing', function () {
        $machine = new Machine();
        foreach (['alpha', 'beta'] as $name) {
            $machine->processes->add('dotnet OpenSim.dll -inifile=' . $machine->etc . "/opensim.d/$name.ini", 'opensim', 1.0, 1.0, 1000);
        }
        $asked = [];
        $alpha = (int) OpenSim::instance($machine->environment, 'alpha')?->httpPort();
        $get = static function (string $url) use (&$asked, $alpha): ?string {
            $asked[] = $url;

            return str_contains($url, ":$alpha/") ? "OK\n" : null;
        };

        expect(OpenSim::status($machine->environment)->unresponsive($get))->toBe(['beta'])
            ->and($asked)->toHaveCount(2);
    });
});

describe('Enabling', function () {
    test('links the config where the launcher finds it, and unlinks it', function () {
        $machine = new Machine();
        $beta = Grid::find($machine->environment, 'demo')->simulator('beta');

        $beta->disable();
        expect($beta->isEnabled())->toBeFalse();
        expect(array_map(static fn($i): string => $i->name(), OpenSim::enabled($machine->environment)))->toBe([
            'demo',
            'alpha',
        ]);

        expect(Grid::find($machine->environment, 'demo')->simulator('beta')->enable())->toBeTrue();
        expect(readlink($machine->etc . '/opensim.d/beta.ini'))->toBe($machine->grid . '/sims/beta.ini');
    });
});
