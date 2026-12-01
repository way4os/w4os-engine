<?php

declare(strict_types=1);

/**
 * The instances of this machine started, stopped and restarted through the API (`POST /instances/{name}/start|stop|restart`), as the
 * command line does: by the user that runs them only, a clean refusal for any other (the web server of a site).
 */

use W4OS\Engine\Api\Api;
use W4OS\Engine\Api\Router;
use W4OS\Engine\Config\Layout;
use W4OS\Engine\Runtime\InstanceAccess;
use W4OS\Engine\Testing\Machine;

/** A machine whose instances come up when they are started, and go when their console is told to shut down. */
function control_machine(): Machine
{
    $machine = new Machine();
    $machine->launcher->behavior = function ($spec) use ($machine) {
        $lines = $spec->name === 'demo'
            ? ['[SERVER]: AssetServiceConnector loaded successfully', '[SERVER]: GridServiceConnector loaded successfully']
            : ['[RegionReady]: Region "Plaza" is ready'];
        file_put_contents($machine->root . "/logs/{$spec->name}.log", implode("\n", $lines) . "\n", FILE_APPEND);
    };
    foreach (['demo', 'alpha', 'beta'] as $name) {
        $machine->consoles->console($name)->onSend = function (string $line) use ($machine, $name) {
            if ($line === 'shutdown') {
                foreach ($machine->processes->all() as $p) {
                    str_contains($p->arguments, "/$name.ini") && $machine->processes->remove($p->pid);
                }
            }
        };
    }

    return $machine;
}

describe('Who may start and stop the instances', function () {
    test('is the user that runs them; any user when the install names none', function () {
        expect(InstanceAccess::refusal(new Layout(['SystemUser' => 'opensim']), 'opensim'))
            ->toBeNull()
            ->and(InstanceAccess::refusal(new Layout([]), 'magic'))
            ->toBeNull()
            ->and(InstanceAccess::refusal(new Layout(['SystemUser' => 'opensim']), 'www-data'))
            ->toContain('www-data', 'opensim');
    });
});

describe('The API, for the instances', function () {
    test('starts an instance, its simulators when asked, and says what became of each', function () {
        $machine = control_machine();
        $router = new Router(new Api($machine->environment));

        $started = $router->post('/instances/demo/start', ['data' => ['type' => 'operations', 'attributes' => ['simulators' => true]]]);

        expect($started->status)
            ->toBe(200)
            ->and($started->document['data']['attributes']['action'])
            ->toBe('start')
            ->and(array_column($started->document['data']['attributes']['results'], 'outcome', 'instance'))
            ->toBe(['demo' => 'started', 'alpha' => 'started', 'beta' => 'started'])
            ->and(count($machine->processes->all()))
            ->toBe(3);
    });

    test('stops and restarts one, and says it does not know one that is not there', function () {
        $machine = control_machine();
        $router = new Router(new Api($machine->environment));
        $router->post('/instances/demo/start', ['data' => ['type' => 'operations', 'attributes' => ['simulators' => true]]]);

        $stopped = $router->post('/instances/alpha/stop', ['data' => ['type' => 'operations', 'attributes' => ['now' => true]]]);
        $restarted = $router->post('/instances/alpha/restart', ['data' => ['type' => 'operations', 'attributes' => ['now' => true]]]);
        $unknown = $router->post('/instances/nowhere/start', ['data' => ['type' => 'operations', 'attributes' => []]]);
        $wrong = $router->post('/instances/alpha/jump', ['data' => ['type' => 'operations', 'attributes' => []]]);

        expect([$stopped->status, $stopped->document['data']['attributes']['results'][0]['outcome']])
            ->toBe([200, 'stopped'])
            ->and([$restarted->status, $restarted->document['data']['attributes']['results'][0]['outcome']])
            ->toBe([200, 'started'])
            ->and([$unknown->status, $unknown->document['code'] ?? null])
            ->toBe([404, 'not-found'])
            ->and($wrong->status)
            ->toBe(404);
    });

    test('refuses cleanly, nothing done, when this process is not the user that runs the instances', function () {
        $machine = control_machine();
        $api = new Api($machine->environment, instanceAccess: static fn(): ?string => 'this process runs as www-data, the instances as opensim');

        $refused = $api->control('start', 'demo', []);

        expect([$refused->status, $refused->document['code']])
            ->toBe([403, 'instance-user-required'])
            ->and($refused->document['detail'])
            ->toContain('www-data')
            ->and($machine->processes->all())
            ->toBe([]);
    });
});

describe('A notice of a restart', function () {
    test('carries the operation that does it, where this engine runs the instances: a bridge shows a button, the command stays', function () {
        $machine = control_machine();
        $router = new Router(new Api($machine->environment));
        $router->post('/instances/demo/start', ['data' => ['type' => 'operations', 'attributes' => ['simulators' => true]]]);
        $patch = static fn(string $path, string $type, array $attributes) => $router->patch($path, ['data' => ['type' => $type, 'attributes' => $attributes]]);

        $robust = $patch('/grids/demo/settings/economy', 'settings', ['currencySymbol' => 'QQ$'])->document['meta']['reminders'][0];
        $simulator = $patch('/simulators/alpha', 'simulators', ['httpPort' => 9031])->document['meta']['reminders'][0];

        // Each scope its operation: the name of the instance, what its body asks, the question asked before, who may
        expect($robust['code'])->toBe('restart-robust')
            ->and($robust['action'])->toBe([
                'label' => 'action_restart_robust', 'method' => 'POST', 'path' => '/instances/{name}/restart', 'operation' => 'restartInstance',
                'name' => 'demo', 'attributes' => ['simulators' => false], 'ask' => 'ask_restart_robust',
                'access' => ['level' => W4OS\Engine\Models\Avatar::GOD_FULL, 'self' => false],
            ])
            ->and($simulator['action'])->toMatchArray(['name' => 'alpha', 'attributes' => []])
            // The button names what restarts
            ->and(array_map(static fn(string $scope): string => vsprintf(W4OS\Engine\I18n\Catalog::MESSAGES[W4OS\Engine\Api\Api::restartAction($scope, 'alpha')['label']], W4OS\Engine\Api\Api::restartAction($scope, 'alpha')['labelParams'] ?? []), ['robust', 'grid', 'simulators', 'simulator']))
                ->toBe(['Restart Robust', 'Restart grid and simulators', 'Restart simulators', 'Restart alpha'])
            ->and($simulator['action']['ask'])->toBe('ask_restart_instance')
            // Each scope the question it is asked before: what restarts, who is sent away
            ->and(array_map(static fn(string $scope): string => W4OS\Engine\Api\Api::restartAction($scope, 'demo')['ask'], ['robust', 'grid', 'simulators', 'simulator']))
                ->toBe(['ask_restart_robust', 'ask_restart_grid', 'ask_restart_simulators', 'ask_restart_instance'])
            // The whole grid, its simulators alone: the body says it
            ->and(W4OS\Engine\Api\Api::restartAction('grid', 'demo')['attributes'])->toBe(['simulators' => true])
            ->and(W4OS\Engine\Api\Api::restartAction('simulators', 'demo')['attributes'])->toBe(['simulators' => true, 'robust' => false])
            // A restart that stops simulators: the avatars warned first (the default), or immediately; one line says what warning
            // does, the choices are short (never a description in a choice)
            ->and(W4OS\Engine\Api\Api::restartAction('simulator', 'demo')['choices'])->toBe(W4OS\Engine\Data\Listing::RESTART_CHOICES)
            ->and(W4OS\Engine\Api\Api::restartAction('grid', 'demo')['choicesHelp'])->toBe('restart_choices_help')
            ->and(array_map(static fn(array $choice): string => W4OS\Engine\I18n\Catalog::MESSAGES[$choice['label']], W4OS\Engine\Data\Listing::RESTART_CHOICES))->toBe(['Warn avatars before', 'Immediately'])
            ->and(W4OS\Engine\I18n\Catalog::MESSAGES['restart_choices_help'])->toBe('Warn avatars to give them time to leave the regions. Simulators will be restarted as soon as they are empty or after 2 minutes.')
            ->and(W4OS\Engine\Data\Listing::RESTART_CHOICES)->toBe([
                ['name' => 'wait', 'label' => 'restart_choice_wait', 'attributes' => ['now' => false], 'default' => true],
                ['name' => 'now', 'label' => 'restart_choice_now', 'attributes' => ['now' => true]],
            ])
            ->and(array_map(static fn(string $scope): bool => isset(W4OS\Engine\Api\Api::restartAction($scope, 'demo')['choices']), ['robust', 'grid', 'simulators', 'simulator']))
                ->toBe([false, true, true, true])
            // Each question says only what is true for it: Robust leaves the avatars in-world, a simulator that stops disconnects them
            ->and(W4OS\Engine\I18n\Catalog::MESSAGES['ask_restart_robust'])->toContain('stay in-world')->not->toContain('logged out')
            ->and(W4OS\Engine\I18n\Catalog::MESSAGES['ask_restart_instance'])->toContain('disconnected')
            ->and(W4OS\Engine\I18n\Catalog::MESSAGES['ask_restart_grid'])->toContain('Signing in', 'disconnected when their simulator stops');
    });

    test('has no operation where this engine cannot run the instances: the command alone', function () {
        $machine = control_machine();
        $router = new Router(new Api($machine->environment, instanceAccess: static fn(): ?string => 'this process runs as www-data, the instances as opensim'));

        $reminder = $router->patch('/grids/demo/settings/economy', ['data' => ['type' => 'settings', 'attributes' => ['currencySymbol' => 'QQ$']]])->document['meta']['reminders'][0];

        expect($reminder['code'])->toBe('restart-robust')
            ->and($reminder)->not->toHaveKey('action')
            ->and($reminder['params']['restart'])->toBe('opensim restart demo --robust');
    });

    test('is done by its operation: the simulators of a grid alone, Robust left as it is', function () {
        $machine = control_machine();
        $router = new Router(new Api($machine->environment));
        $router->post('/instances/demo/start', ['data' => ['type' => 'operations', 'attributes' => ['simulators' => true]]]);
        $action = W4OS\Engine\Api\Api::restartAction('simulators', 'demo');

        $done = $router->post(str_replace('{name}', $action['name'], $action['path']), ['data' => ['type' => 'operations', 'attributes' => $action['attributes'] + ['now' => true]]]);

        expect($done->status)->toBe(200)
            ->and(array_column($done->document['data']['attributes']['results'], 'instance'))->toBe(['alpha', 'beta']);
    });
});

describe('A restart of Robust', function () {
    test('has the health of its grid checked again: what it says of itself now, the notice of its restart gone', function () {
        $machine = control_machine();
        $machine->write($machine->grid . '/Robust.HG.ini', file_get_contents($machine->grid . '/Robust.HG.ini') . "\n[GridInfoService]\n    gridname = \"New name\"\n    login = \"http://localhost:8002/\"\n");
        $router = new Router(new Api($machine->environment));
        $router->post('/instances/demo/start', ['data' => ['type' => 'operations', 'attributes' => ['simulators' => true]]]);
        // The running Robust says what its config said when it started
        $machine->http['http://localhost:8002/get_grid_info'] = '<?xml version="1.0"?><gridinfo><gridname>Old name</gridname><login>http://localhost:8002/</login></gridinfo>';
        $router->get('/grids/demo/health', ['refresh' => '1']);
        $before = array_column($router->get('/grids/demo/notices')->document['data'], 'id');

        // Restarted, it says what its config says
        $machine->http['http://localhost:8002/get_grid_info'] = '<?xml version="1.0"?><gridinfo><gridname>New name</gridname><login>http://localhost:8002/</login></gridinfo>';
        $done = $router->post('/instances/demo/restart', ['data' => ['type' => 'operations', 'attributes' => ['now' => true]]]);
        $after = array_column($router->get('/grids/demo/notices')->document['data'], 'id');

        expect($before)->toBe(['restart-robust'])
            ->and($done->status)->toBe(200)
            ->and($after)->toBe([]);
    });
});
