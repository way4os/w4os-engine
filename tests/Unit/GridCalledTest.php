<?php

declare(strict_types=1);

/**
 * The grid a command or a request names: by its nick, or by its name as a person writes it.
 */

use W4OS\Engine\Api\Api;
use W4OS\Engine\Api\Router;
use W4OS\Engine\Exceptions\InvalidValue;
use W4OS\Engine\Models\Grid;
use W4OS\Engine\Provisioning\SetupApply;
use W4OS\Engine\Testing\Machine;

/** A machine whose grid demo is named Kimbe Test. */
function called_machine(): Machine
{
    $machine = new Machine();
    $machine->write("{$machine->grid}/demo.conf", "[Grid]\nGridName = Kimbe Test\nCoreDirectory = {$machine->core}\n");

    return $machine;
}

describe('The grid a command names', function () {
    test('is found by its nick, or by its name whatever its capitals and its spaces, the only one it can be', function () {
        $machine = called_machine();
        $nick = static fn(string $given): ?string => Grid::called($machine->environment, $given)?->nick();

        expect(Grid::find($machine->environment, 'demo')?->name())->toBe('Kimbe Test')
            ->and(array_map($nick, ['demo', 'DEMO', 'Kimbe Test', 'kimbe test', 'KimbeTest', 'kimbe-test', ' Kimbe  Test ']))
            ->toBe(['demo', 'demo', 'demo', 'demo', 'demo', 'demo', 'demo'])
            ->and($nick('Kimbe'))->toBeNull()
            ->and($nick(''))->toBeNull()
            // By its nick alone where a nick is meant: a name is never taken for one
            ->and(Grid::find($machine->environment, 'Kimbe Test'))->toBeNull();
    });

    test('is none of two that have the name: they are said by their nicks', function () {
        $machine = called_machine();
        $other = dirname($machine->grid) . '/second';
        $machine->write("$other/second.conf", "[Grid]\nGridName = Kimbe  test\nCoreDirectory = {$machine->core}\n");
        $machine->write("$other/Robust.HG.ini", (string) file_get_contents("{$machine->grid}/Robust.HG.ini"));

        expect(fn() => Grid::called($machine->environment, 'Kimbe Test'))
            ->toThrow(InvalidValue::class, "several grids are called 'Kimbe Test': demo, second.\nGive the nick of one")
            ->and(Grid::called($machine->environment, 'second')?->nick())->toBe('second');
    });

    test('is the one of a request and of a setup file: its nick in what they answer', function () {
        $machine = called_machine();
        $router = new Router(new Api($machine->environment));
        $answer = $router->get('/grids/' . rawurlencode('Kimbe Test'));
        $plan = SetupApply::prepare($machine->environment, ['grid' => ['nick' => 'kimbe test'], 'simulators' => [['name' => 'alpha', 'regions' => [['name' => 'Alpha Two']]]]])->document();

        expect($answer->status)->toBe(200)
            ->and($answer->document['data']['id'] ?? null)->toBe('demo')
            ->and($router->get('/grids/nowhere')->status)->toBe(404)
            ->and($plan['grid'])->toBe('demo')
            ->and($plan['problems'])->toBe([]);
    });
});
