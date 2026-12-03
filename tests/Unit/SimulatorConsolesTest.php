<?php

declare(strict_types=1);

/**
 * The consoles of the simulators of other machines, kept by their grid: given by the simulator's machine through the engine API of
 * the grid (its import, its setup), read by the page of the simulator, changed there by a manager. Each simulator its own.
 */

use W4OS\Engine\Api\Api;
use W4OS\Engine\Api\Router;
use W4OS\Engine\Config\Settings;
use W4OS\Engine\Console\SimulatorConsoles;
use W4OS\Engine\Data\Connections;
use W4OS\Engine\Data\OSPDO;
use W4OS\Engine\Models\Grid;
use W4OS\Engine\Models\Simulator;
use W4OS\Engine\Testing\Machine;

/** The PUT of the console of a simulator of another machine, on the engine of the grid. */
function simulator_console_put(Router $router, string $id, array $attributes)
{
    return $router->put('/grids/demo/simulator-consoles/' . rawurlencode($id), ['data' => ['type' => 'simulator-consoles', 'attributes' => $attributes]]);
}

describe('The consoles of the simulators of other machines', function () {
    test('are kept by the grid, by the address of the simulator, the password never said, a file of mode 640', function () {
        $machine = new Machine();
        $router = new Router(new Api($machine->environment));

        $put = simulator_console_put($router, 'Sim.Example.org:9100', ['port' => 9104, 'user' => 'console-hal', 'password' => 'c0nsole-s3cret']);
        $file = $machine->grid . '/' . SimulatorConsoles::FILE;

        expect($put->status)->toBe(200)
            ->and($put->document['data']['id'])->toBe('sim.example.org:9100')
            ->and($put->document['data']['attributes'])->toBe(['host' => 'sim.example.org', 'port' => 9104, 'user' => 'console-hal', 'password' => Settings::MASK, 'instance' => null, 'reachable' => false])
            ->and(json_encode($put->document))->not->toContain('c0nsole-s3cret')
            ->and(SimulatorConsoles::in($machine->grid)->get('sim.example.org:9100'))->toMatchArray(['port' => 9104, 'user' => 'console-hal', 'password' => 'c0nsole-s3cret'])
            ->and(fileperms($file) & 0o777)->toBe(0o640);

        return $machine;
    });

    test('keep the password when the mask or nothing is sent back, and refuse what is not a console', function (Machine $machine) {
        $router = new Router(new Api($machine->environment));

        $again = simulator_console_put($router, 'sim.example.org:9100', ['port' => 9105, 'user' => 'console-hal', 'password' => Settings::MASK]);
        $port = simulator_console_put($router, 'sim.example.org:9100', ['port' => 'nine', 'user' => 'x', 'password' => 'y']);
        $address = simulator_console_put($router, 'no-port', ['port' => 9104, 'user' => 'x', 'password' => 'y']);
        $none = simulator_console_put($router, 'other.example.org:9000', ['port' => 9004, 'user' => 'x']);
        $name = simulator_console_put($router, 'sim.example.org:9100', ['port' => 9105, 'user' => 'console-hal', 'instance' => 'not an instance']);

        expect($again->status)->toBe(200)
            ->and(SimulatorConsoles::in($machine->grid)->get('sim.example.org:9100'))->toMatchArray(['port' => 9105, 'password' => 'c0nsole-s3cret'])
            ->and([$port->status, $address->status, $none->status, $name->status])->toBe([400, 400, 400, 400])
            ->and($none->document['detail'])->toContain('password');

        return $machine;
    })->depends('are kept by the grid, by the address of the simulator, the password never said, a file of mode 640');

    test('are read by the page of the simulator of another machine, and changed there, its console only', function (Machine $machine) {
        $grid = Grid::find($machine->environment, 'demo');
        $simulator = Simulator::elsewhere($machine->environment, $grid, 'sim.example.org:9100', true);
        $unknown = Simulator::elsewhere($machine->environment, $grid, 'other.example.org:9200', true);

        $detail = $simulator->detail();
        $simulator->update(['consoleUser' => 'root', 'consolePass' => Settings::MASK]);
        $refused = null;
        try {
            $simulator->update(['httpPort' => 9200]);
        } catch (\W4OS\Engine\Exceptions\InvalidValue $error) {
            $refused = $error->getMessage();
        }

        expect([$detail['consolePort'], $detail['consoleUser'], $detail['consolePass'], $detail['console']])->toBe([9105, 'console-hal', Settings::MASK, 'rest'])
            ->and($simulator->connections()['console'])->toBe('configured')
            ->and($simulator->remoteConsole())->toBe(['port' => 9105, 'user' => 'root', 'password' => 'c0nsole-s3cret', 'host' => 'sim.example.org'])
            ->and($refused)->toContain('httpPort')
            ->and([$unknown->detail()['consoleUser'], $unknown->connections()['console']])->toBe([null, 'none']);
    })->depends('keep the password when the mask or nothing is sent back, and refuse what is not a console');
});

afterEach(fn() => Connections::using(null));

describe('The grid that knows a simulator by its IP', function () {
    test('keeps its console under the address its regions give it, reached at that address, and shows the name of its instance', function () {
        $machine = new Machine();
        $db = new OSPDO(['driver' => 'sqlite', 'name' => ':memory:']);
        $db->exec('CREATE TABLE regions (uuid VARCHAR(36), regionHandle BIGINT, regionName VARCHAR(128), locX INT, locY INT, sizeX INT DEFAULT 0, sizeY INT DEFAULT 0, serverIP VARCHAR(64), serverPort INT, serverURI VARCHAR(255), flags INT DEFAULT 0)');
        $db->exec("INSERT INTO regions VALUES ('aaaaaaaa-0000-0000-0000-000000000009', 9, 'Lab', 1, 1, 256, 256, '192.0.2.7', 9001, 'http://192.0.2.7:9000/', 4)");
        Connections::using(static fn() => $db);
        $router = new Router(new Api($machine->environment));

        $before = Simulator::elsewhere($machine->environment, Grid::find($machine->environment, 'demo'), '192.0.2.7:9000', true, names: ['Lab', 'Something'])->displayName();
        $put = simulator_console_put($router, 'hal-not-resolved.invalid:9000', ['host' => 'hal-not-resolved.invalid', 'port' => 9004, 'user' => 'console-lab', 'password' => 'lab-s3cret', 'instance' => 'demo.lab', 'addresses' => ['10.1.1.1', '192.0.2.7']]);
        $lab = Simulator::elsewhere($machine->environment, Grid::find($machine->environment, 'demo'), '192.0.2.7:9000', true);

        expect($put->status)->toBe(200)
            ->and($put->document['data']['id'])->toBe('192.0.2.7:9000')
            ->and($put->document['data']['attributes']['host'])->toBe('192.0.2.7')
            ->and($put->document['data']['attributes']['instance'])->toBe('demo.lab')
            ->and([$lab->detail()['consoleUser'], $lab->detail()['consolePort']])->toBe(['console-lab', 9004])
            // Named by its instance there once it gave it, by its regions before
            ->and([$before, $lab->displayName(), $lab->detail()['instance'], $lab->detail()['slug']])->toBe(['Lab, Something', 'Lab', 'demo.lab', null]);
    });
});

describe('A simulator that joins a grid of another machine', function () {
    test('gives its own console to the engine of the grid, through its API, never saying the password nor the key', function () {
        $here = new Machine();
        $grid = new Machine();
        $gridRouter = new Router(new Api($grid->environment));
        $asked = [];
        // The engine API of the grid, reached as the client of a site reaches it
        $send = static function (string $method, string $url, array $headers, ?string $body) use ($gridRouter, &$asked): array {
            $asked[] = [$method, $url, $headers['Authorization'] ?? ''];
            $answer = $gridRouter->route($method, substr((string) parse_url($url, PHP_URL_PATH), strlen("/api")), [], (string) $body);

            return [$answer->status, json_encode($answer->document)];
        };

        $given = (new Api($here->environment))->handOverSimulatorConsole('alpha', ['api' => 'http://grid.example.org:8005/api', 'key' => 'osk_test-key'], $send);
        $uri = Simulator::find($here->environment, 'alpha')->uri();

        expect($given->status)->toBe(200)
            ->and($given->document['data']['attributes'])->toMatchArray(['simulator' => 'alpha', 'uri' => strtolower($uri), 'grid' => 'demo', 'port' => 9004, 'user' => 'u', 'reachable' => false])
            ->and($asked)->toBe([['PUT', 'http://grid.example.org:8005/api/grids/demo/simulator-consoles/' . rawurlencode($uri), 'Bearer osk_test-key']])
            ->and(SimulatorConsoles::in($grid->grid)->get($uri))->toMatchArray(['port' => 9004, 'user' => 'u', 'password' => 'p', 'instance' => 'alpha'])
            ->and(json_encode($given->document))->not->toContain('osk_test-key')->not->toContain('"p"');
    });

    test('says what is missing without asking the grid: its address, its key', function () {
        $here = new Machine();
        $api = new Api($here->environment);
        $send = static fn() => throw new \LogicException('the grid is not asked');

        $noKey = $api->handOverSimulatorConsole('alpha', ['api' => 'http://grid.example.org:8005/api'], $send);
        $noApi = $api->handOverSimulatorConsole('alpha', ['key' => 'osk_test-key'], $send);
        $refused = $api->handOverSimulatorConsole('alpha', ['api' => 'http://grid.example.org:8005/api', 'key' => 'osk_wrong'], static fn(): array => [401, json_encode(['status' => 401, 'title' => 'Unauthorized', 'detail' => 'The operation needs an API key'])]);

        expect([$noKey->status, $noApi->status, $refused->status])->toBe([400, 400, 502])
            ->and($noKey->document['detail'])->toContain('key')
            ->and($noApi->document['detail'])->toContain('api')
            ->and($refused->document['code'])->toBe('grid-api-refused')
            ->and($refused->document['detail'])->toContain('401');
    });
});
