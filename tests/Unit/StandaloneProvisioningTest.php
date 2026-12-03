<?php

declare(strict_types=1);

/**
 * A standalone is a grid whose only simulator serves the grid itself: no Robust, the database of the grid is the one of the simulator,
 * no other simulator can join it. What the setup plans and writes for it.
 */

use W4OS\Engine\Runtime\Outcome;
use W4OS\Engine\Exceptions\InstanceFailed;
use W4OS\Engine\Config\ConfigReader;
use W4OS\Engine\Forms\FieldSet;
use W4OS\Engine\Models\Grid;
use W4OS\Engine\Models\Simulator;
use W4OS\Engine\OpenSim;
use W4OS\Engine\Provisioning\GridOptions;
use W4OS\Engine\Provisioning\GridPlan;
use W4OS\Engine\Provisioning\GridPlanner;
use W4OS\Engine\Provisioning\GridShared;
use W4OS\Engine\Provisioning\DatabaseService;
use W4OS\Engine\Provisioning\NullUi;
use W4OS\Engine\Provisioning\SetupFile;
use W4OS\Engine\Provisioning\SimulatorConfig;
use W4OS\Engine\Provisioning\SimulatorMaster;
use W4OS\Engine\Provisioning\SimulatorPlan;
use W4OS\Engine\Provisioning\Web\HelpersConfig;
use W4OS\Engine\Provisioning\Web\Services;
use W4OS\Engine\Runtime\GridMonitor;
use W4OS\Engine\Testing\Machine;

/** The folder of a standalone grid beside a core that has the files of a standalone, and its description. */
function standalone_folder(bool $hypergrid = true): array
{
    $root = test_tmp() . '/standalone-' . bin2hex(random_bytes(4));
    $bin = "$root/core/bin";
    $dir = "$root/etc/grids/solo";
    mkdir("$bin/config-include", 0o755, true);
    mkdir($dir, 0o755, true);
    file_put_contents("$bin/OpenSimDefaults.ini", "[Startup]\n    Other = core\n");
    file_put_contents("$bin/OpenSim.ini.example", "[Startup]\n;Other = example\n");
    $architecture = $hypergrid ? 'StandaloneHypergrid.ini' : 'Standalone.ini';
    file_put_contents(
        "$bin/config-include/$architecture",
        "[Includes]\n    Include-Common = \"config-include/StandaloneCommon.ini\"\n",
    );
    file_put_contents(
        "$bin/config-include/StandaloneCommon.ini",
        <<<'INI'
        [DatabaseService]
            Include-Storage = "config-include/storage/SQLiteStandalone.ini";
        [Modules]
            Include-FlotsamCache = "config-include/FlotsamCache.ini"
        [Hypergrid]
            ; GatekeeperURI = "${Const|BaseURL}:${Const|PublicPort}"
        [LoginService]
            WelcomeMessage = "Welcome, Avatar!"
        [GridInfoService]
            gridname = "the lost continent of hippo"
            gridnick = "hippogrid"
        [UserProfilesService]
            Enabled = false
        INI
        . "\n",
    );
    file_put_contents("$bin/config-include/FlotsamCache.ini", "[AssetCache]\n    CacheDirectory = ./assetcache\n");
    file_put_contents("$bin/config-include/osslDefaultEnable.ini", "[OSSL]\n");
    file_put_contents("$bin/config-include/osslEnable.ini.example", "[OSSL]\n    AllowOSFunctions = false\n");
    file_put_contents(
        "$dir/solo.conf",
        "[Grid]\nGridName = Solo World\nGridNick = solo\nStandalone = true\nHypergrid = " .
            ($hypergrid ? 'true' : 'false') .
            "\nBaseHostname = solo.example.org\nWebUrl = https://www.example.org\nPublicPort = 9000\n",
    );

    return [$dir, $bin];
}

describe('The grid of a standalone', function () {
    test('is asked for, has no Robust, and answers on one port', function () {
        $v = planner()->resolve(['standalone' => true, 'public_port' => 9000]);
        $plan = planner()->plan(['standalone' => true, 'public_port' => 9000]);

        expect($v['standalone'])
            ->toBeTrue()
            ->and($plan->standalone)
            ->toBeTrue()
            ->and([$plan->publicPort, $plan->privatePort])
            ->toBe([9000, 9000])
            ->and(planner()->plan()->standalone)
            ->toBeFalse();
    });

    test('has its database named after its nick, not after a Robust it does not have', function () {
        expect(planner()->resolve(['standalone' => true])['database_name'])
            ->toBe('amy')
            ->and(planner()->resolve()['database_name'])
            ->toBe('amy_robust');
    });

    test('is described by its folder: its address, its port and its database', function () {
        $plan = planner()->plan([
            'standalone' => true,
            'public_port' => 9000,
            'database_name' => 'solo_db',
            'database_password' => 'secret',
        ]);
        $plan->etcDirectory = $plan->gridDir = test_tmp() . '/soloconf-' . bin2hex(random_bytes(4)) . '/amy';
        mkdir($plan->gridDir, 0o755, true);
        (new GridOptions(Grid::planned((new Machine())->environment, $plan), layered: true, extra: $plan->variables()))->enable(
            'grid',
        );

        $conf = ConfigReader::file($plan->gridDir . '/amy.conf')['Grid'];

        expect($conf)->toMatchArray([
            'Standalone' => 'true',
            'PublicPort' => '9000',
            'DatabaseName' => 'solo_db',
            'DatabaseUser' => 'opensim',
            'DatabasePassword' => 'secret',
        ]);
    });
});

describe('The shared files of a standalone', function () {
    test('are those of a standalone, from the architecture to its common settings', function () {
        expect(GridShared::files(true, true))
            ->toContain('config-include/StandaloneHypergrid.ini', 'config-include/StandaloneCommon.ini')
            ->not->toContain('config-include/GridCommon.ini')
            ->and(GridShared::files(false, true))
            ->toContain('config-include/Standalone.ini')
            ->and(GridShared::files(true))
            ->toContain('config-include/GridHypergrid.ini', 'config-include/GridCommon.ini');
    });

    test('give the grid its own database, and read their includes where they are', function () {
        [$dir, $bin] = standalone_folder();

        (new GridShared())->merge($dir, $bin, true, standalone: true);
        (new GridShared())->prepare($dir, $bin, true, true);
        $text = file_get_contents("$dir/config-include/StandaloneCommon.ini");

        expect($text)
            ->toMatch('/^\s*;Include-Storage = "config-include\/storage\/SQLiteStandalone\.ini"/m')
            ->toContain('Include-FlotsamCache = "' . $dir . '/config-include/FlotsamCache.ini"')
            ->and(file_get_contents("$dir/config-include/StandaloneHypergrid.ini"))
            ->toContain('Include-Common = "' . $dir . '/config-include/StandaloneCommon.ini"');
    });

    test('enable OpenSimulator SQLite storage for a standalone plan', function () {
        [$dir, $bin] = standalone_folder();
        mkdir("$bin/config-include/storage", 0o755, true);
        file_put_contents(
            "$bin/config-include/storage/SQLiteStandalone.ini",
            "[DatabaseService]\nStorageProvider = \\\"OpenSim.Data.SQLite.dll\\\"\n",
        );

        (new GridShared(databaseDriver: 'sqlite'))->merge($dir, $bin, true, standalone: true);
        $text = file_get_contents("$dir/config-include/StandaloneCommon.ini");

        expect($text)->toContain('Include-Storage = "' . $dir . '/config-include/storage/SQLiteStandalone.ini"')
            ->and(is_file("$dir/config-include/storage/SQLiteStandalone.ini"))->toBeTrue();
        expect(file_get_contents("$dir/config-include/storage/SQLiteStandalone.ini"))
            ->toContain('URI=file:${Const|DataDirectory}/OpenSim.db,version=3,UseUTF16Encoding=True')
            ->toContain('URI=file:${Const|DataDirectory}/Asset.db,version=3,UseUTF16Encoding=True');
    });

    test('writes SQLite provider and a data-directory connection for a standalone simulator', function () {
        [$dir, $bin] = standalone_folder();
        $plan = new SimulatorPlan();
        $plan->standalone = true;
        $plan->dbDriver = 'sqlite';
        $plan->gridDir = $dir;
        $plan->configDir = $dir;
        $plan->gridNick = 'solo';
        $plan->gridName = 'Solo World';
        $plan->simulatorName = 'Solo';
        $plan->slug = 'solo';
        $plan->dataDirectory = "$dir/data";
        $plan->coreDirectory = $bin;
        $config = (new SimulatorConfig())->render($plan);

        expect($config)
            ->toContain('StorageProvider = "OpenSim.Data.SQLite.dll"')
            ->toContain('ConnectionString = "URI=file:${Const|DataDirectory}/OpenSim.db,version=3,UseUTF16Encoding=True"');
    });

    test('writes SQLite storage for a simulator that joins a grid', function () {
        [$dir, $bin] = standalone_folder();
        $plan = new SimulatorPlan();
        $plan->dbDriver = 'sqlite';
        $plan->gridDir = $dir;
        $plan->configDir = $dir;
        $plan->gridNick = 'grid';
        $plan->gridName = 'Grid';
        $plan->simulatorName = 'Welcome';
        $plan->slug = 'grid.welcome';
        $plan->dataDirectory = "$dir/data";
        $plan->coreDirectory = $bin;
        $plan->standalone = false;
        $config = (new SimulatorConfig())->render($plan);

        expect($config)
            ->toContain('StorageProvider = "OpenSim.Data.SQLite.dll"')
            ->toContain('ConnectionString = "URI=file:${Const|DataDirectory}/OpenSim.db,version=3,UseUTF16Encoding=True"');
    });

    test('uses the reachable host for a region in a container', function () {
        [$dir, $bin] = standalone_folder();
        $plan = new SimulatorPlan();
        $plan->gridDir = $dir;
        $plan->configDir = $dir;
        $plan->gridNick = 'grid';
        $plan->gridName = 'Grid';
        $plan->simulatorName = 'Welcome';
        $plan->slug = 'grid.welcome';
        $plan->dataDirectory = "$dir/data";
        $plan->coreDirectory = $bin;
        $plan->externalHost = 'vonda.magiiic.com';

        expect((new SimulatorConfig())->renderRegion($plan))
            ->toContain('ResolveAddress = True')
            ->toContain('ExternalHostName = vonda.magiiic.com');
    });
});

/** The plan of the services of a standalone over a folder made by standalone_folder(). */
function standalone_services_plan(string $dir, string $bin, array $set = []): GridPlan
{
    $plan = planner()->plan(['standalone' => true, 'name' => 'Solo World', 'nick' => 'solo']);
    $plan->etcDirectory = $plan->gridDir = $dir;
    $plan->binDir = $bin;
    $plan->webUrl = 'https://www.example.org';
    $plan->helpers = false;
    foreach ($set as $name => $value) {
        $plan->$name = $value;
    }

    return $plan;
}

/** Lay the presets of a plan over the folder of a standalone, as the setup does. */
function standalone_made(GridPlan $plan): void
{
    $options = new GridOptions(Grid::planned((new Machine())->environment, $plan), layered: true, extra: $plan->variables());
    $plan->options = $options->selection([]);
    $options = new GridOptions(Grid::planned((new Machine())->environment, $plan), layered: true, extra: $plan->variables());
    foreach ($plan->options as $name) {
        $options->enable($name);
    }
}

describe('The services of a standalone', function () {
    test('tell the viewers its names, its helpers and its gatekeeper, in its own common settings', function () {
        [$dir, $bin] = standalone_folder();
        (new GridShared())->merge($dir, $bin, true, standalone: true);
        $plan = standalone_services_plan($dir, $bin, [
            'helpers' => true,
            'helpersPath' => '/helpers',
            'enableHypergrid' => true,
            'search' => 'internal',
            'webSearch' => 'internal',
        ]);

        standalone_made($plan);
        $ini = ConfigReader::load("$dir/config-include/StandaloneCommon.ini", expand: false);
        $pages = new Services('/helpers');

        expect($ini['GridInfoService'])
            ->toMatchArray([
                'gridname' => 'Solo World',
                'gridnick' => 'solo',
                'economy' => '${Const|WebURL}/helpers',
                'welcome' => '${Const|WebURL}' . $pages->path('welcome'),
                'search' => '${Const|WebURL}' . $pages->path('search'),
            ])
            ->and($ini['LoginService'])
            ->toMatchArray([
                'WelcomeMessage' => 'Welcome to Solo World, <USERNAME>!',
                'SearchURL' => '${Const|WebURL}' . $pages->path('search'),
            ])
            ->toHaveKeys(['DestinationGuide', 'MessageUrl'])
            ->and($ini['Hypergrid']['GatekeeperURI'])
            ->toBe('${Const|BaseURL}:${Const|PublicPort}')
            ->and($ini['UserProfilesService']['Enabled'])
            ->toBe('true');
    });

    test('say nothing of the helpers a grid without them has, nor of a hypergrid it is not', function () {
        [$dir, $bin] = standalone_folder(false);
        (new GridShared())->merge($dir, $bin, false, standalone: true);

        standalone_made(standalone_services_plan($dir, $bin, ['enableHypergrid' => false]));
        $ini = ConfigReader::load("$dir/config-include/StandaloneCommon.ini", expand: false);

        expect($ini['GridInfoService'])
            ->not->toHaveKeys(['economy', 'web_profile_url'])
            // The web search of a grid without its helpers is 2do.directory's
            ->and(trim((string) ($ini['GridInfoService']['search'] ?? ''), '"'))->toBe(W4OS\Engine\Models\Grid::SHARED_WEB_SEARCH)
            ->and($ini['Hypergrid'] ?? [])
            ->not->toHaveKey('GatekeeperURI')
            ->and($ini['LoginService'])
            ->not->toHaveKey('MessageUrl');
    });

    test('are found by the helpers where a standalone has them', function () {
        [$dir, $bin] = standalone_folder();
        (new GridShared())->merge($dir, $bin, true, standalone: true);
        standalone_made(standalone_services_plan($dir, $bin, ['helpers' => true, 'helpersPath' => '/helpers']));
        (new SimulatorMaster())->ensure($dir, $bin);

        expect(HelpersConfig::webUrl($dir))
            ->toBe('https://www.example.org')
            ->and(HelpersConfig::basePath($dir))
            ->toBe('/helpers');
    });
});

describe('The options of a standalone', function () {
    /** The standalone machine of StandaloneTest, with the common settings of its folder. */
    function standalone_features(): array
    {
        $machine = standalone_machine(true);
        $common = $machine->etc . '/grids/solo/config-include/StandaloneCommon.ini';
        $machine->write(
            $common,
            "[UserProfilesService]\n    Enabled = false\n[GridInfoService]\n    gridname = \"x\"\n",
        );

        return [$machine, new GridOptions(Grid::find($machine->environment, 'solo')), $common];
    }

    test('are set in its own common settings, where a grid sets them in Robust', function () {
        [, $options, $common] = standalone_features();

        $result = $options->enable('profiles');

        expect($result['error'])
            ->toBeNull()
            ->and($result['robust'])
            ->toBeTrue()
            ->and(ConfigReader::file($common)['UserProfilesService']['Enabled'])
            ->toBe('true')
            ->and($options->disable('profiles')['robust'])
            ->toBeTrue()
            ->and(ConfigReader::file($common)['UserProfilesService'] ?? [])
            ->not->toHaveKey('Enabled');
    });

    test('keep the offline messages in the simulator, with the module V2 and no address', function () {
        [$machine, $options] = standalone_features();
        $ini = $machine->etc . '/grids/solo/sims/solo.ini';
        $machine->write(
            $ini,
            file_get_contents($ini) . "[Messaging]\n    OfflineMessageURL = \"https://x.example.org/offline.php\"\n",
        );

        $result = $options->enable('offline-robust');
        $messaging = ConfigReader::file($ini)['Messaging'];

        expect($result['error'])
            ->toBeNull()
            ->and($messaging['OfflineMessageModule'])
            ->toBe('Offline Message Module V2')
            ->and($messaging)
            ->not->toHaveKey('OfflineMessageURL');
    });
});

describe('The layer of a standalone for its simulator', function () {
    /** The lines the grid decides for a planned standalone. */
    function standalone_layer(array $set = []): string
    {
        $machine = new Machine();
        $plan = planner()->plan(['standalone' => true, 'name' => 'Solo World', 'nick' => 'solo'] + $set);
        $plan->webUrl = 'https://www.example.org';

        $grid = Grid::planned($machine->environment, $plan);

        return (new GridOptions($grid))->layer();
    }

    test('has the offline module V2 with no address, and the groups served by the simulator', function () {
        $layer = standalone_layer(['offline' => 'robust', 'hypergrid' => true]);

        expect($layer)
            ->toContain('OfflineMessageModule = "Offline Message Module V2"')
            ->not->toContain('OfflineMessageURL')
            ->toContain('ServicesConnectorModule = "Groups HG Service Connector"')
            ->toContain('MessageOnlineUsersOnly = true')
            ->toContain('LocalService = local')
            ->not->toContain('GroupsServerURI')
            ->not->toContain('XBakes');
    });

    test('has the local connector of the groups when it is not a hypergrid', function () {
        expect(standalone_layer(['offline' => 'robust', 'hypergrid' => false, 'helpers' => true]))
            ->toContain('ServicesConnectorModule = "Groups Local Service Connector"')
            ->not->toContain('LocalService');
    });
});

describe('The questions about a standalone', function () {
    test('leave out what only a Robust has: a private port, a console of the grid', function () {
        $fields = new FieldSet(Grid::fields());

        expect($fields->visible('private_port', ['standalone' => false]))
            ->toBeTrue()
            ->and($fields->visible('private_port', ['standalone' => true]))
            ->toBeFalse()
            ->and($fields->visible('console', ['standalone' => true]))
            ->toBeFalse()
            ->and($fields->visible('console_port', ['standalone' => false, 'console' => 'rest']))
            ->toBeTrue()
            ->and($fields->visible('console_port', ['standalone' => true, 'console' => 'rest']))
            ->toBeFalse();
    });

    test('keep the offline messages with the helpers or in the simulator itself, never both', function () {
        $planner = planner();

        // There is no both: it is the default, the module V2
        expect($planner->resolve(['standalone' => true, 'helpers' => true, 'offline' => 'both'])['offline'])
            ->toBe('robust')
            ->and($planner->problems(['standalone' => true, 'helpers' => true, 'offline' => 'helpers']))
            ->not->toHaveKey('offline')
            ->and($planner->problems(['standalone' => true, 'helpers' => false, 'offline' => 'helpers']))
            ->toHaveKey('offline')
            ->and($planner->problems(['standalone' => true, 'helpers' => true, 'offline' => 'robust']))
            ->not->toHaveKey('offline');
    });

    test('do not ask its simulator for the port and the database it has from the grid', function () {
        $fields = new FieldSet(Simulator::fields(['standalone' => true, 'accounts' => []]));
        $others = new FieldSet(Simulator::fields(['accounts' => []]));

        foreach (['http_port', 'database_host', 'database_name', 'database_user', 'database_password'] as $name) {
            expect($fields->visible($name, []))->toBeFalse()->and($others->visible($name, ['database_driver' => 'mysql']))->toBeTrue();
        }
        expect($fields->visible('database_driver', []))->toBeFalse()
            ->and($others->visible('database_driver', ['database_driver' => 'mysql']))->toBeTrue();
        expect($fields->visible('estate_name', []))->toBeTrue();
    });

    test('are refused a second simulator in a file', function () {
        $simulator = ['name' => 'Welcome', 'database' => ['user' => 'a', 'password' => 'b']];
        $data = [
            'grid' => ['name' => 'Solo', 'standalone' => true, 'database' => ['user' => 'a', 'password' => 'b']],
            'simulators' => [$simulator, ['name' => 'Second'] + $simulator],
        ];

        expect(SetupFile::problems($data))
            ->toContain('a standalone has one simulator (grid.standalone is true)')
            ->and(SetupFile::problems(['grid' => ['standalone' => false] + $data['grid']] + $data))
            ->not->toContain('a standalone has one simulator (grid.standalone is true)');
    });

    test('allow SQLite for a standalone without SQL account credentials', function () {
        $data = [
            'grid' => ['name' => 'Solo', 'standalone' => true, 'database' => ['driver' => 'sqlite']],
            'simulators' => [['name' => 'Solo', 'regions' => [['name' => 'Solo']]]],
        ];

        expect(SetupFile::problems($data))->toBe([]);
    });

    test('allow SQLite for a simulator that joins a grid without SQL account credentials', function () {
        $data = [
            'grid' => ['nick' => 'remote'],
            'simulators' => [['name' => 'Welcome', 'database' => ['driver' => 'sqlite']]],
        ];

        expect(SetupFile::problems($data))->toBe([]);
    });

    test('skip MySQL account provisioning for a SQLite standalone', function () {
        $plan = new GridPlan();
        $plan->standalone = true;
        $plan->dbDriver = 'sqlite';
        $plan->dbName = 'solo';
        $ui = new NullUi();

        expect((new DatabaseService($ui))->ensure($plan))->toBe(DatabaseService::OK)
            ->and($ui->said)->toContain(['note', 'SQLite will initialize the simulator database when OpenSim starts.']);
    })->skip(fn() => !extension_loaded('pdo_sqlite'), 'pdo_sqlite missing');

    test('skip MySQL account provisioning for a SQLite grid simulator', function () {
        $plan = new GridPlan();
        $plan->standalone = false;
        $plan->dbDriver = 'sqlite';
        $plan->dbName = 'simulator';
        $ui = new NullUi();

        expect((new DatabaseService($ui))->ensure($plan))->toBe(DatabaseService::OK)
            ->and($ui->said)->toContain(['note', 'SQLite will initialize the simulator database when OpenSim starts.']);
    })->skip(fn() => !extension_loaded('pdo_sqlite'), 'pdo_sqlite missing');

    test('refuse SQLite for a grid and unknown database drivers', function () {
        $grid = [
            'grid' => ['name' => 'Grid', 'database' => ['driver' => 'sqlite']],
            'simulators' => [['name' => 'Welcome']],
        ];
        $unknown = [
            'grid' => ['name' => 'Solo', 'standalone' => true, 'database' => ['driver' => 'postgres']],
            'simulators' => [['name' => 'Solo']],
        ];

        expect(SetupFile::problems($grid))
            ->toContain('grid.database.driver must be mysql for a grid')
            ->and(SetupFile::problems($unknown))
            ->toContain('grid.database.driver must be mysql or sqlite');
    });

    test('keep the selected driver in the grid plan and setup file', function () {
        $plan = new GridPlan();
        $plan->standalone = true;
        $plan->dbDriver = 'sqlite';
        $file = SetupFile::withGrid([], $plan);

        expect($plan->dbDriver)
            ->toBe('sqlite')
            ->and($file['grid']['database']['driver'])
            ->toBe('sqlite')
            ->and(SetupFile::gridValues($file)['database_driver'])
            ->toBe('sqlite');
    });

    test('keeps a simulator public address in its setup file', function () {
        $values = SetupFile::simulatorValues([
            'simulators' => [['external_host' => 'vonda.magiiic.com']],
        ], 0);
        $plan = new \W4OS\Engine\Provisioning\SimulatorPlan();
        $plan->externalHost = 'vonda.magiiic.com';

        expect($values)->toMatchArray(['external_host' => 'vonda.magiiic.com']);
        expect(SetupFile::withSimulator([], $plan)['simulators'][0])
            ->toMatchArray(['external_host' => 'vonda.magiiic.com']);
    });
});

describe('The master of a standalone', function () {
    test('includes the architecture of a standalone, with the address and the port of its description', function () {
        [$dir, $bin] = standalone_folder();

        $ini = ConfigReader::load((string) (new SimulatorMaster())->ensure($dir, $bin), expand: false);

        expect($ini['Architecture']['Include-Architecture'])
            ->toBe("$dir/config-include/StandaloneHypergrid.ini")
            ->and($ini['Const'])
            ->toMatchArray(['BaseHostname' => 'solo.example.org', 'PublicPort' => '9000']);
    });
});

describe('The config of the simulator of a standalone', function () {
    /** The plan of a simulator of a standalone whose owner has no account yet. */
    function standalone_simulator_plan(): \W4OS\Engine\Provisioning\SimulatorPlan
    {
        $plan = new \W4OS\Engine\Provisioning\SimulatorPlan();
        $plan->standalone = true;
        $plan->gridDir = test_tmp() . '/solosim-' . bin2hex(random_bytes(4));
        $plan->gridNick = 'solo';
        $plan->gridName = 'Solo World';
        $plan->slug = 'solo_welcome';
        $plan->simulatorName = 'Welcome';
        $plan->estateName = 'Solo Estate';
        $plan->estateOwner = 'Ada Love';
        $plan->createOwner = true;
        $plan->ownerEmail = 'ada@example.org';
        $plan->ownerPassword = 'secret123';
        $plan->ownerUuid = 'aaaaaaaa-1111-4111-8111-aaaaaaaaaaaa';
        mkdir($plan->gridDir, 0o755, true);

        return $plan;
    }

    test('has the account of its owner made by OpenSim at its first start, then forgets the password', function () {
        $plan = standalone_simulator_plan();
        $path = (new SimulatorConfig())->write($plan);

        expect(ConfigReader::file($path)['Estates'])->toMatchArray([
            'DefaultEstateOwnerName' => 'Ada Love',
            'DefaultEstateOwnerUUID' => 'aaaaaaaa-1111-4111-8111-aaaaaaaaaaaa',
            'DefaultEstateOwnerEMail' => 'ada@example.org',
            'DefaultEstateOwnerPassword' => 'secret123',
        ]);

        (new SimulatorConfig())->forgetOwnerPassword($path);

        expect(ConfigReader::file($path)['Estates'])
            ->not->toHaveKey('DefaultEstateOwnerPassword')
            ->toHaveKey('DefaultEstateOwnerName');
    });

    test('includes the architecture of a standalone when it has no master', function () {
        $plan = standalone_simulator_plan();

        expect((new SimulatorConfig())->render($plan))->toContain(
            'Include-Architecture = "' . $plan->gridDir . '/config-include/StandaloneHypergrid.ini"',
        );
    });

    test('has no account to make when the owner has one', function () {
        $plan = standalone_simulator_plan();
        $plan->createOwner = false;

        expect((new SimulatorConfig())->render($plan))->not->toContain('DefaultEstateOwnerPassword');
    });
});

describe('The life of a standalone', function () {
    /** The standalone machine, its simulator running, and the region it describes. */
    function standalone_running(bool $enabled = true): Machine
    {
        $machine = standalone_machine(true, $enabled);
        $machine->write(
            $machine->etc . '/grids/solo/sims/solo/regions/Welcome.ini',
            "[Welcome]\nLocation = 1000,1000\n",
        );
        $machine->processes->add('dotnet OpenSim.dll -inifile=' . $machine->etc . '/opensim.d/solo.ini');
        $machine->consoles->console('solo')->onSend = fn(string $line) => $line === 'shutdown' &&
            $machine->processes->remove(4000);

        return $machine;
    }

    test('is stopped by the name of the grid, which names its simulator', function () {
        $machine = standalone_running();

        $results = OpenSim::stop('solo', true, $machine->environment);

        expect($results)
            ->toHaveCount(1)
            ->and(array_values($results)[0])
            ->toBe(Outcome::Stopped)
            ->and($machine->processes->all())
            ->toBe([]);
    });

    test('says when it has no simulator to run', function () {
        $machine = standalone_running(enabled: false);

        $results = OpenSim::start('solo', $machine->environment);

        expect($results)
            ->toHaveCount(1)
            ->and($results['solo'])
            ->toBeInstanceOf(InstanceFailed::class)
            ->and($results['solo']->getMessage())
            ->toContain('no simulator enabled');
    });

    test('has its simulator and its regions in the monitor, up while the simulator runs', function () {
        $machine = standalone_running();
        $grid = Grid::find($machine->environment, 'solo');
        // Its simulator answers at its login address while it runs
        $machine->http[rtrim((string) $grid->loginUrl(), '/') . '/get_grid_info'] = '<gridinfo><gridname>Solo</gridname></gridinfo>';

        $up = GridMonitor::of($grid);
        OpenSim::stop('solo', true, $machine->environment);
        $machine->http = [];
        $machine->clock->sleep(GridMonitor::ANSWER_TTL + 1);
        $down = GridMonitor::of($grid);

        expect($up['simulators'][0])
            ->toMatchArray(['name' => 'Solo', 'slug' => 'solo', 'local' => true, 'running' => true, 'regions' => 1, 'online' => 1])
            ->and($up['regions'])
            ->toBe(['total' => 1, 'online' => 1])
            ->and($up['level'])
            ->toBe(GridMonitor::OK)
            ->and($down['regions'])
            ->toBe(['total' => 1, 'online' => 0])
            // Its simulator is the grid: stopped, it no longer answers, the grid is down
            ->and($down['level'])
            ->toBe(GridMonitor::DOWN);
    });
});
