<?php

declare(strict_types=1);

/**
 * What a change of the settings of a grid leaves to do: the restart of the instances that read the file it went to (Robust for
 * Robust.ini, the simulators for theirs), none for what the helpers and the site read at each request, none when nothing changed.
 * Said the same everywhere: what must restart, why (the settings changed), and the command that restarts just that.
 */

use W4OS\Engine\Api\Api;
use W4OS\Engine\Api\Router;
use W4OS\Engine\Testing\Machine;

function restart_patch(Router $router, string $page, array $attributes)
{
    return $router->patch("/grids/demo/settings/$page", ['data' => ['type' => 'settings', 'id' => $page, 'attributes' => $attributes]]);
}

describe('A change of the settings of a grid', function () {
    test('in the config of Robust says Robust needs to be restarted, with the settings changed and the command for Robust alone, once', function () {
        $router = new Router(new Api((new Machine())->environment));

        $changed = restart_patch($router, 'economy', ['currencySymbol' => 'ZZ$']);
        $again = restart_patch($router, 'economy', ['currencySymbol' => 'ZZ$']);
        $reminders = $changed->document['meta']['reminders'] ?? [];

        expect(array_column($reminders, 'code'))
            ->toBe(['restart-robust'])
            ->and($reminders[0]['params']['restart'])
            ->toBe('opensim restart demo --robust')
            ->and($reminders[0]['params']['settings'])
            ->not->toBe('')
            ->and($reminders[0]['detail'])
            ->toBe("robust service needs to be restarted to apply config changes ({$reminders[0]['params']['settings']}).\nopensim restart demo --robust")
            ->and($again->document['meta']['reminders'] ?? [])
            ->toBe([]);
    });

    test('in the files of the simulators says the simulators need to be restarted, with the command for them alone', function () {
        $router = new Router(new Api((new Machine())->environment));

        $changed = restart_patch($router, 'grid', ['assetServerUri' => 'http://assets.example.org:8003']);
        $reminders = $changed->document['meta']['reminders'] ?? [];

        expect($changed->status)
            ->toBe(200)
            ->and(array_column($reminders, 'code'))
            ->toBe(['restart-simulators'])
            ->and($reminders[0]['params']['restart'])
            ->toBe('opensim restart demo --simulators')
            ->and($reminders[0]['detail'])
            ->toBe("simulators need to be restarted to apply config changes ({$reminders[0]['params']['settings']}).\nopensim restart demo --simulators");
    });

    test('in the config of Robust and in the files of the simulators says one full restart of the grid', function () {
        $settings = new W4OS\Engine\Models\GridSettings(W4OS\Engine\Models\Grid::find((new Machine())->environment, 'demo'));
        $settings->write('economy', ['currencySymbol' => 'YY$']);
        $settings->write('grid', ['assetServerUri' => 'http://assets.example.org:8003']);
        $reminders = $settings->reminders();

        expect(array_column($reminders, 'code'))->toBe(['restart-grid'])
            ->and($reminders[0]['params']['restart'])->toBe('opensim restart demo --full')
            ->and($reminders[0]['detail'])->toStartWith('a full grid restart is required to apply config changes (');
    });

    test('that the helpers read says nothing to restart', function () {
        $router = new Router(new Api((new Machine())->environment));

        expect(restart_patch($router, 'models', ['match' => 'last', 'pattern' => 'Model'])->document['meta']['reminders'] ?? [])->toBe([]);
    });
});

describe('A change of a simulator', function () {
    test('says that simulator needs to be restarted, with the command for it alone', function () {
        $machine = new Machine();
        $router = new Router(new Api($machine->environment));

        $changed = $router->patch('/simulators/alpha', ['data' => ['type' => 'simulators', 'attributes' => ['httpPort' => 9020]]]);

        expect($changed->status)
            ->toBe(200)
            ->and(array_column($changed->document['meta']['reminders'] ?? [], 'code'))
            ->toBe(['restart-simulator'])
            ->and($changed->document['meta']['reminders'][0]['params'])
            ->toBe(['name' => 'alpha', 'settings' => 'httpPort', 'restart' => 'opensim restart alpha'])
            ->and($changed->document['meta']['reminders'][0]['detail'])
            ->toBe("alpha simulator needs to be restarted to apply config changes (httpPort).\nopensim restart alpha");
    });
});
