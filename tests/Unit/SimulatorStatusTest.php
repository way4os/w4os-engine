<?php

use W4OS\Engine\Api\Api;
use W4OS\Engine\Data\Connections;
use W4OS\Engine\Data\OSPDO;
use W4OS\Engine\Exceptions\ChannelUnavailable;
use W4OS\Engine\Models\Simulator;
use W4OS\Engine\Testing\Machine;

/**
 * The status of the simulators: enabled and running, the ways the engine reaches each, and the simulators of other machines that
 * run regions of a grid of this one.
 */

/** The regions of the grid demo: Plaza of its simulator alpha, and Suzi's region of another machine, online. */
function status_regions(): OSPDO
{
    $pdo = new OSPDO(['driver' => 'sqlite', 'name' => ':memory:']);
    $pdo->exec(
        'CREATE TABLE regions (uuid VARCHAR(36) PRIMARY KEY, regionHandle BIGINT, regionName VARCHAR(128), locX INT, locY INT, sizeX INT DEFAULT 0, sizeY INT DEFAULT 0, serverIP VARCHAR(64), serverPort INT, serverURI VARCHAR(255), flags INT DEFAULT 0, last_seen INT DEFAULT 0, owner_uuid CHAR(36), access INT DEFAULT 21, ScopeID CHAR(36), regionMapTexture VARCHAR(36))',
    );
    $here = gethostname();
    $pdo->exec("INSERT INTO regions (uuid, regionName, locX, locY, serverURI, flags) VALUES
        ('11111111-1111-4111-8111-111111111111', 'Plaza', 256000, 256000, 'http://$here:9000/', 4),
        ('22222222-1111-4111-8111-111111111111', 'Suzi Home', 256256, 256000, 'http://suzi.osgrid.example:9000/', 4),
        ('33333333-1111-4111-8111-111111111111', 'Elsewhere', 0, 0, 'http://other.example.org:8002/', 512)");

    return $pdo;
}

describe('The list of the simulators', function () {
    test('shows their status in one column: enabled and running as the buttons that change them, then the ways to each', function () {
        $listing = Simulator::listing();
        $status = array_column($listing->columns, null, 'name')['status'];
        $indicators = array_column($status['indicators'], null, 'name');
        $actions = array_column($listing->actions, null, 'name');

        expect($status['type'])
            ->toBe('indicators')
            ->and(array_keys($indicators))
            ->toBe(['enabled', 'state', 'connections.console', 'connections.screen', 'connections.config', 'connections.regions', 'connections.mysql', 'connections.sqlite'])
            ->and($indicators['state'])
            ->toMatchArray(['icon' => 'player-play', 'actions' => ['start', 'stop']])
            // Each icon by its name in Tabler Icons, the set the sites draw
            ->and(array_map(static fn(array $indicator): string => $indicator['icon'], $indicators))
            ->toBe(['enabled' => 'power', 'state' => 'player-play', 'connections.console' => 'terminal-2', 'connections.screen' => 'device-desktop', 'connections.config' => 'file-text', 'connections.regions' => 'files', 'connections.mysql' => 'database', 'connections.sqlite' => 'database'])
            // Play while it runs, pause while it does not; red when it should answer and does not
            ->and($indicators['state']['states'])
            ->toBe([
                ['value' => 'running', 'label' => 'state_running', 'tone' => 'ok', 'icon' => 'player-play'],
                ['value' => 'stopped', 'label' => 'state_stopped', 'tone' => 'off', 'icon' => 'player-pause'],
                ['value' => 'unresponsive', 'label' => 'state_unresponsive', 'tone' => 'failed', 'icon' => 'player-play'],
                ['value' => 'crashed', 'label' => 'state_crashed', 'tone' => 'failed', 'icon' => 'player-pause'],
            ])
            ->and(W4OS\Engine\Data\Listing::TONES)
            ->toBe(['ok', 'off', 'warning', 'failed'])
            ->and($indicators['enabled']['actions'])
            ->toBe(['enable', 'disable'])
            // None shows no icon; each state says it all on its own: the thing, and what is wrong with it when something is
            ->and(array_column($indicators['connections.mysql']['states'], 'label', 'value'))
            ->toBe(['configured' => 'connection_mysql', 'ok' => 'connection_mysql', 'failed' => 'connection_mysql_failed'])
            ->and(array_column($indicators['connections.mysql']['states'], 'tone', 'value'))
            ->toBe(['configured' => 'off', 'ok' => 'ok', 'failed' => 'failed'])
            ->and(W4OS\Engine\I18n\Catalog::MESSAGES['connection_config'])
            ->toBe('OpenSim.ini')
            ->and(W4OS\Engine\I18n\Catalog::MESSAGES['connection_config_failed'])
            ->toBe('OpenSim.ini unreadable')
            // The thing as it is named, the same in every language
            ->and(array_unique(array_map(
                static fn(string $locale): string => W4OS\Engine\I18n\Catalog::messages($locale)['connection_regions'] ?? '',
                ['en_US', 'cy_GB', 'de_DE', 'fr_FR', 'it_IT', 'nl_NL', 'pt_BR'],
            )))
            ->toBe(['Regions .ini'])
            ->and(array_column($listing->columns, 'name'))
            ->not->toContain('enabled', 'running', 'state')
            // An instance of this machine only is started or stopped
            ->and([$actions['start']['requires'], $actions['stop']['requires'], $actions['stop']['ask']])
            ->toBe([['slug'], ['slug'], 'ask_stop_instance']);
    });
});

describe('The ways the engine reaches a simulator', function () {
    test('are checked in a list by what costs nothing (its files, the ports bound), tried when it is asked alone', function () {
        $machine = new Machine();
        $stopped = Simulator::find($machine->environment, 'alpha')->connections();
        $machine->processes->add('dotnet OpenSim.dll -inifile=' . $machine->etc . '/opensim.d/alpha.ini');
        $machine->processes->listening = [9000];
        $deaf = Simulator::find($machine->environment, 'alpha')->connections();
        $machine->processes->listening = [9000, 9004];
        $listening = Simulator::find($machine->environment, 'alpha')->connections();
        $alone = Simulator::find($machine->environment, 'alpha');
        $alone->probe();

        // Its console is not tried while it does not run: not there is normal then
        expect($stopped)
            ->toBe(['console' => 'configured', 'screen' => 'none', 'config' => 'ok', 'regions' => 'ok', 'mysql' => 'none', 'sqlite' => 'none'])
            ->and([$deaf['console'], $listening['console']])
            ->toBe(['failed', 'ok'])
            // Alone, it is tried: nothing listens at its console in a test
            ->and($alone->connections()['console'])
            ->toBe('failed');
    });

    test('name its database by what it is: MySQL, or SQLite, a file read and never made by trying it', function () {
        $machine = new Machine();
        $file = $machine->root . '/data/beta.db';
        $ini = W4OS\Engine\Config\GridConfig::simulatorsDirectory($machine->grid) . '/beta.ini';
        file_put_contents($ini, (string) file_get_contents($ini) . "\n[DatabaseService]\nStorageProvider = \"OpenSim.Data.SQLite.dll\"\nConnectionString = \"URI=file:$file,version=3\"\n");
        $beta = Simulator::find($machine->environment, 'beta');
        $beta->probe();
        $missing = array_intersect_key($beta->connections(), ['mysql' => 1, 'sqlite' => 1]);
        touch($file);

        expect($missing)
            ->toBe(['mysql' => 'none', 'sqlite' => 'failed'])
            ->and(is_file($file))
            ->toBeTrue()
            ->and($beta->connections()['sqlite'])
            ->toBe('ok');
    });

    test('are tried by the API for one simulator, not for the list', function () {
        $machine = new Machine();
        $machine->processes->add('dotnet OpenSim.dll -inifile=' . $machine->etc . '/opensim.d/alpha.ini');
        $machine->processes->listening = [9000];
        $api = new Api($machine->environment);
        $list = array_column(array_column($api->list('simulators')->document['data'], 'attributes'), null, 'slug');
        $one = $api->get('simulators', 'alpha')->document['data']['attributes'];

        // Its port bound is enough for the list; alone, its /simstatus/ does not answer in a test
        expect([$list['alpha']['state'], $list['alpha']['connections']['config']])
            ->toBe(['running', 'ok'])
            ->and([$one['state'], $one['local']])
            ->toBe(['unresponsive', true]);
    });
});

describe('The state of a simulator', function () {
    test('is running, stopped, unresponsive when its process does not answer, crashed when its session is left without it', function () {
        $machine = new Machine();
        $state = static fn(bool $probe = false): string => (static function (Simulator $simulator) use ($probe): string {
            $probe && $simulator->probe();

            return $simulator->detail()['state'];
        })(Simulator::find($machine->environment, 'alpha'));
        $stopped = $state();
        $process = $machine->processes->add('dotnet OpenSim.dll -inifile=' . $machine->etc . '/opensim.d/alpha.ini');
        // Up, its port not bound: in a list it does not answer
        $deaf = $state();
        $machine->processes->listening = [9000];
        $listed = $state();
        // Alone, it is asked: /simstatus/ answers OK
        $silent = $state(true);
        $machine->http['http://127.0.0.1:9000/simstatus/'] = 'OK';
        $answering = $state(true);
        // Its screen session stays, its process is gone
        $machine->processes->remove($process->pid);
        $machine->consoles->sessions['alpha'] = true;
        $crashed = $state();

        expect([$stopped, $deaf, $listed, $silent, $answering, $crashed])
            ->toBe(['stopped', 'unresponsive', 'running', 'unresponsive', 'running', 'crashed']);
    });
});

describe('A simulator of another machine', function () {
    test('is listed when it runs regions of a grid of this one: named by its regions, running while it answers, no way to it', function () {
        $machine = new Machine();
        $machine->http['http://suzi.osgrid.example:9000/simstatus/'] = 'OK';
        Connections::using(static fn() => status_regions());
        try {
            $all = Simulator::all($machine->environment)->items();
            $suzi = Simulator::find($machine->environment, 'suzi.osgrid.example:9000');
            $detail = $suzi?->detail();
            try {
                $suzi?->enable();
            } catch (ChannelUnavailable $e) {
                $refused = $e;
            }
        } finally {
            Connections::using(null);
        }

        expect(array_map(static fn(Simulator $simulator): string => $simulator->displayName(), $all))
            ->toBe(['Alpha', 'Beta', 'Suzi Home'])
            ->and(array_intersect_key($detail, array_flip(['uri', 'name', 'slug', 'grid', 'enabled', 'running', 'local', 'httpPort'])))
            ->toBe(['uri' => 'suzi.osgrid.example:9000', 'name' => 'Suzi Home', 'slug' => null, 'grid' => 'demo', 'enabled' => null, 'running' => true, 'local' => false, 'httpPort' => 9000])
            ->and(array_unique($detail['connections']))
            ->toBe(['console' => 'none'])
            ->and($refused ?? null)
            ->toBeInstanceOf(ChannelUnavailable::class);
    });
});

describe('A simulator of another machine that does not answer', function () {
    test('is stopped, though the grid still says its regions are online', function () {
        $machine = new Machine();
        Connections::using(static fn() => status_regions());
        try {
            $suzi = Simulator::find($machine->environment, 'suzi.osgrid.example:9000');
        } finally {
            Connections::using(null);
        }

        expect([$suzi?->state(), $suzi?->isRunning()])->toBe([Simulator::STOPPED, false]);
    });
});

describe('The name of a simulator of another machine', function () {
    test('is the one of its region, of its first two and how many more, in their order; its address when it has none', function () {
        expect(Simulator::nameOfRegions(['Reaction']))->toBe('Reaction')
            ->and(Simulator::nameOfRegions(['Marché', 'Grand Place']))->toBe('Grand Place, Marché')
            ->and(Simulator::nameOfRegions(['Region 10', 'Region 2', 'Region 3', 'Region 1']))->toBe('Region 1, Region 2 +2')
            ->and(Simulator::nameOfRegions([]))->toBe('');
    });
});

describe('The size and the load of a simulator', function () {
    test('are its regions, their area, and the cpu and memory of its process while it runs, read once for the list', function () {
        $machine = new Machine();
        $regions = W4OS\Engine\Config\GridConfig::simulatorsDirectory($machine->grid) . '/alpha/regions';
        file_put_contents("$regions/Big.ini", "[Big]\nRegionUUID = 33333333-1111-4111-8111-111111111111\nSizeX = 512\nSizeY = 512\nInternalPort = 9003\n");
        file_put_contents("$regions/Off.ini.disabled", "[Off]\nRegionUUID = 44444444-1111-4111-8111-111111111111\n");
        // 50 % of one of the 4 CPUs of the machine; 400 MB of its 16 GB
        $machine->processes->cpus = 4;
        $machine->processes->memory = 16 * 1024 * 1024;
        $machine->processes->add('dotnet OpenSim.dll -inifile=' . $machine->etc . '/opensim.d/alpha.ini', cpu: 50.0, memory: 2.44, rss: 400 * 1024);
        $rows = array_column(array_map(static fn(Simulator $simulator): array => $simulator->detail(), Simulator::all($machine->environment)->items()), null, 'slug');
        $columns = array_column(Simulator::listing()->columns, null, 'name');

        // Plaza (256 x 256) and Big (512 x 512); the disabled one is not loaded
        expect(array_intersect_key($rows['alpha'], array_flip(['regions', 'area', 'cpu', 'memory', 'memoryUsed', 'memoryTotal'])))
            ->toBe(['regions' => 2, 'area' => 65536 + 262144, 'cpu' => 12.5, 'memory' => 2.44, 'memoryUsed' => 400, 'memoryTotal' => 16384])
            ->and([$rows['beta']['cpu'], $rows['beta']['memory'], $rows['beta']['memoryUsed'], $rows['beta']['regions']])
            ->toBe([null, null, null, 1])
            ->and(array_map(static fn(string $name): ?string => $columns[$name]['sort'] ?? null, ['regions', 'area', 'cpu', 'memory']))
            ->toBe(['regions', 'area', 'cpu', 'memory'])
            // An area with its unit, a usage as a bar with its thresholds; the memory with what it takes of the total
            ->and($columns['area']['type'])->toBe('area')
            ->and($columns['cpu'])->toMatchArray(['type' => 'usage', 'usage' => ['warning' => 70, 'critical' => 90]])
            ->and($columns['memory'])->toMatchArray(['type' => 'usage', 'usage' => ['warning' => 70, 'critical' => 90, 'used' => 'memoryUsed', 'total' => 'memoryTotal', 'unit' => 'unit_mb']]);
    });

    test('of another machine are its regions in the table of the grid, by its address', function () {
        $machine = new Machine();
        Connections::using(static fn() => status_regions());
        try {
            $suzi = Simulator::find($machine->environment, 'suzi.osgrid.example:9000')?->detail();
        } finally {
            Connections::using(null);
        }

        expect(array_intersect_key($suzi, array_flip(['regions', 'area', 'cpu', 'memory'])))
            ->toBe(['regions' => 1, 'area' => 65536, 'cpu' => null, 'memory' => null]);
    });
});

describe('The server of a simulator', function () {
    test('is the machine its address resolves to: its aliases and IPs one server, named by its reverse DNS, this one by its name', function () {
        $machine = new Machine();
        W4OS\Engine\Data\Cache::flush();
        $asked = [];
        W4OS\Engine\Network\ServerNames::using([
            'addresses' => static function (string $host) use (&$asked): array {
                $asked[] = $host;

                return ['suzi.osgrid.example' => ['203.0.113.7'], 'alias.osgrid.example' => ['203.0.113.7']][$host] ?? [];
            },
            'name' => static fn(string $ip): ?string => ['203.0.113.7' => 'srv7.osgrid.example'][$ip] ?? null,
            'self' => static fn(): array => ['name' => (string) gethostname(), 'addresses' => ['10.0.0.5']],
        ]);
        $pdo = status_regions();
        $pdo->exec("INSERT INTO regions (uuid, regionName, locX, locY, serverURI, flags) VALUES ('55555555-1111-4111-8111-111111111111', 'Alias', 0, 256, 'http://alias.osgrid.example:9010/', 4), ('66666666-1111-4111-8111-111111111111', 'Bare', 0, 512, 'http://203.0.113.7:9020/', 0), ('77777777-1111-4111-8111-111111111111', 'Here', 0, 768, 'http://10.0.0.5:9030/', 0)");
        Connections::using(static fn() => $pdo);
        try {
            $all = Simulator::all($machine->environment);
            $servers = array_column(array_map(static fn(Simulator $s): array => $s->detail(), $all->items()), 'server', 'uri');
            $suzi = Simulator::all($machine->environment, ['filters' => ['server' => '203.0.113.7']])->items();
        } finally {
            Connections::using(null);
            W4OS\Engine\Network\ServerNames::using(offline_names());
            W4OS\Engine\Data\Cache::flush();
        }
        $here = (string) gethostname();

        expect($servers)
            ->toMatchArray([
                "$here:9000" => $here,
                'suzi.osgrid.example:9000' => 'srv7.osgrid.example',
                'alias.osgrid.example:9010' => 'srv7.osgrid.example',
                '203.0.113.7:9020' => 'srv7.osgrid.example',
                // One of the addresses of this machine
                '10.0.0.5:9030' => $here,
            ])
            ->and(array_map(static fn(Simulator $s): string => (string) $s->uri(), $suzi))
            ->toBe(['203.0.113.7:9020', 'alias.osgrid.example:9010', 'suzi.osgrid.example:9000'])
            ->and($all->available()['server'] ?? [])
            ->toContain(['value' => '203.0.113.7', 'label' => 'srv7.osgrid.example'])
            // A host is resolved once for the list
            ->and(count($asked))
            ->toBe(count(array_unique($asked)));
    });
});

describe('The people in a simulator and its regions', function () {
    test('are the members and the visitors of other grids in its regions, as the grid counts them, never a NPC', function () {
        $machine = new Machine();
        $pdo = status_regions();
        $pdo->exec('CREATE TABLE UserAccounts (PrincipalID CHAR(36), active INT DEFAULT 1)');
        $pdo->exec("INSERT INTO UserAccounts (PrincipalID) VALUES ('aaaaaaaa-0000-4000-8000-000000000001'), ('aaaaaaaa-0000-4000-8000-000000000002')");
        $pdo->exec('CREATE TABLE GridUser (UserID VARCHAR(255), Login CHAR(16))');
        $pdo->exec('CREATE TABLE Presence (UserID VARCHAR(255), RegionID CHAR(36))');
        // A member and a visitor of another grid in Plaza, a member in Suzi's region, one logged out; a NPC is never in Presence
        $pdo->exec("INSERT INTO Presence VALUES ('aaaaaaaa-0000-4000-8000-000000000001', '11111111-1111-4111-8111-111111111111'), ('bbbbbbbb-0000-4000-8000-000000000009', '11111111-1111-4111-8111-111111111111'), ('aaaaaaaa-0000-4000-8000-000000000002', '22222222-1111-4111-8111-111111111111'), ('cccccccc-0000-4000-8000-000000000003', '00000000-0000-0000-0000-000000000000')");
        Connections::using(static fn() => $pdo);
        try {
            $simulators = array_column(array_map(static fn(Simulator $s): array => $s->detail(), Simulator::all($machine->environment)->items()), null, 'uri');
            $regions = array_column(W4OS\Engine\Models\Region::all(W4OS\Engine\Config\GridConfig::fromFolder($machine->grid))->array(), null, 'name');
            $stats = W4OS\Engine\Data\Stats::of(W4OS\Engine\Config\GridConfig::fromFolder($machine->grid));
        } finally {
            Connections::using(null);
        }
        $here = gethostname() . ':9000';

        expect(array_intersect_key($simulators[$here], array_flip(['avatars', 'members', 'visitors'])))
            ->toBe(['avatars' => 2, 'members' => 1, 'visitors' => 1])
            ->and($simulators['suzi.osgrid.example:9000']['avatars'])
            ->toBe(1)
            ->and(array_intersect_key($regions['Plaza'], array_flip(['avatars', 'members', 'visitors'])))
            ->toBe(['avatars' => 2, 'members' => 1, 'visitors' => 1])
            // The same people the status of the grid counts
            ->and(array_sum(array_column($regions, 'avatars')))
            ->toBe($stats['total_users'] ?? null);
    });
});

describe('An area', function () {
    test('is shown in km², two decimals under 10, none above, as the grid status of w4os-wp', function () {
        expect(array_map(static fn(int $m2): array => W4OS\Engine\Text\Units::area($m2), [512, 65536, 16 * 65536, 152 * 65536, 400 * 65536]))
            ->toBe([[0.000512, 'unit_km2', 2], [0.065536, 'unit_km2', 2], [1.048576, 'unit_km2', 2], [9.961472, 'unit_km2', 2], [26.2144, 'unit_km2', 0]])
            ->and(W4OS\Engine\I18n\Catalog::MESSAGES)->not->toHaveKey('unit_ha')->not->toHaveKey('unit_m2');
    });
});
