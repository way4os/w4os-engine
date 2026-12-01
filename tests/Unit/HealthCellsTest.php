<?php

declare(strict_types=1);

/**
 * What a row of the health report shows is said once, by the engine: its cells in the columns of the report, each a list of
 * lines a client says the same way, whatever the client (a site, the command line). A client adds only where it leads.
 */

use W4OS\Engine\Health\Health;
use W4OS\Engine\I18n\Catalog;

/** The cells of a row, by column. */
function health_cells(array $row): array
{
    return Health::shown(['groups' => [['file' => 'x', 'title' => '', 'rows' => [$row]]]])['groups'][0]['rows'][0]['cells'];
}

describe('What a row of the health shows', function () {
    test('is in the columns the report names, the same for every row: what is checked, its value, what it should be, what was found', function () {
        $report = Health::shown(['level' => 'ok', 'groups' => []]);

        expect(array_column($report['columns'], 'name'))->toBe(['what', 'value', 'expected', 'answer'])
            ->and(array_column($report['columns'], 'label'))->toBe(['admin_health_setting', 'admin_health_value', 'admin_health_expected', 'admin_health_answer'])
            ->and(array_diff(array_column($report['columns'], 'label'), array_keys(Catalog::MESSAGES)))->toBe([])
            ->and(array_keys(health_cells(['label' => 'x', 'kind' => 'value'])))->toBe(['what', 'value', 'expected', 'answer'])
            // The head of the first column of a group says what it lists: settings, else extensions, paths, instances
            ->and(array_column(Health::shown(['groups' => [
                ['file' => 'Robust.HG.ini', 'title' => '[LoginService]', 'rows' => [['label' => 'x', 'kind' => 'address']]],
                ['file' => 'PHP', 'title' => '', 'rows' => [['label' => 'intl', 'kind' => 'requirement']]],
                ['file' => 'cache', 'title' => '', 'rows' => [['label' => 'assets', 'kind' => 'folder']]],
                ['file' => 'options', 'title' => '', 'rows' => [['label' => 'sim1', 'kind' => 'option']]],
                ['file' => 'files', 'title' => '', 'rows' => []],
            ]])['groups'], 'what'))->toBe(['admin_health_setting', 'admin_health_extension', 'admin_health_path', 'admin_health_instance', 'admin_health_setting']);
    });

    test('an address: its link, what it must answer and where it should be, what it answered; the reason of one that is not set', function () {
        $cells = health_cells([
            'label' => 'DestinationGuide', 'kind' => 'address', 'name' => 'setting_guide', 'description' => 'setting_guide_help', 'tag' => 'Web search',
            'url' => 'https://example.org/guide?x=1', 'display' => 'https://example.org/guide', 'level' => 'error',
            'status' => '404 Not Found', 'texts' => ['status' => ['key' => 'health_not_found', 'params' => [404]], 'tag' => ['key' => 'health_web_search', 'params' => []]],
            'expectedStatus' => '2xx', 'expectedLocation' => 'https://example.org/register', 'expected' => 'https://example.org/destinations',
            'snippet' => "[LoginService]\n    DestinationGuide = x", 'location' => 'https://example.org/elsewhere', 'thirdParty' => true, 'detail' => 'More on it',
        ]);
        $unset = health_cells(['label' => 'economy', 'kind' => 'address', 'level' => 'unset', 'reason' => 'health_unset']);

        expect($cells['what'])->toBe([
            ['text' => 'DestinationGuide', 'code' => true],
            ['text' => 'Web search', 'key' => 'health_web_search', 'params' => [], 'tag' => true],
            ['key' => 'setting_guide', 'secondary' => true],
        ])->and($cells['value'])->toBe([['text' => 'https://example.org/guide', 'url' => 'https://example.org/guide?x=1']])
            ->and($cells['expected'])->toBe([
                ['text' => '2xx'],
                ['text' => 'https://example.org/register', 'secondary' => true],
                ['text' => 'https://example.org/destinations'],
                ['text' => "[LoginService]\n    DestinationGuide = x", 'code' => true],
            ])
            ->and($cells['answer'])->toBe([
                ['text' => '404 Not Found', 'key' => 'health_not_found', 'params' => [404]],
                ['text' => 'https://example.org/elsewhere', 'secondary' => true],
                ['key' => 'health_third_party', 'secondary' => true],
                ['text' => 'More on it', 'secondary' => true],
            ])
            ->and($unset['value'])->toBe([['key' => 'health_unset', 'secondary' => true]])
            ->and([$unset['expected'], $unset['answer']])->toBe([[], []]);
    });

    test('each other kind in the same columns: a value, a secret, a requirement, a folder, a file, what an instance runs', function () {
        $value = health_cells(['label' => 'gridname', 'kind' => 'value', 'text' => 'Friendly Fowl', 'level' => 'ok', 'status' => 'as the grid says', 'expected' => 'Other', 'snippet' => 'gridname = Other']);
        $secret = health_cells(['label' => 'MoneyScriptAccessKey', 'kind' => 'secret', 'set' => false, 'level' => 'unset', 'reason' => 'health_unset']);
        $requirement = health_cells(['label' => 'imagick JPEG 2000', 'kind' => 'requirement', 'installed' => false, 'version' => null, 'level' => 'warning', 'detail' => 'Shown another way']);
        $installed = health_cells(['label' => 'intl', 'kind' => 'requirement', 'installed' => true, 'version' => '8.3.6', 'level' => 'ok']);
        $folder = health_cells(['label' => 'assets', 'kind' => 'folder', 'path' => '/var/cache/x', 'exists' => true, 'writable' => false, 'level' => 'error', 'status' => 'not writable']);
        $file = health_cells(['label' => 'Robust.HG.ini', 'kind' => 'file', 'path' => '/etc/x/Robust.HG.ini', 'readable' => true, 'level' => 'ok']);
        $option = health_cells(['label' => 'sim1', 'kind' => 'option', 'level' => 'error', 'status' => 'misses 2 options', 'fix' => 'POST /grids/{grid}/options/repair']);

        expect($value['value'])->toBe([['text' => 'Friendly Fowl']])
            ->and($value['expected'])->toBe([['text' => 'Other'], ['text' => 'gridname = Other', 'code' => true]])
            ->and($value['answer'])->toBe([['text' => 'as the grid says']])
            // What a yes or a no is about is said with it
            ->and($secret['value'])->toBe([['label' => 'admin_health_set', 'key' => 'no'], ['key' => 'health_unset', 'secondary' => true]])
            ->and($requirement['value'])->toBe([])
            ->and($requirement['answer'])->toBe([['key' => 'admin_health_missing'], ['text' => 'Shown another way', 'secondary' => true]])
            ->and($installed['value'])->toBe([['text' => '8.3.6']])
            ->and($installed['answer'])->toBe([['key' => 'admin_health_installed']])
            ->and($folder['what'])->toBe([['text' => 'assets', 'code' => true], ['text' => '/var/cache/x', 'code' => true, 'secondary' => true]])
            ->and($folder['value'])->toBe([['label' => 'admin_health_exists', 'key' => 'yes']])
            ->and($folder['answer'])->toBe([['label' => 'admin_health_writable', 'key' => 'no'], ['text' => 'not writable', 'secondary' => true]])
            ->and($file['answer'])->toBe([['label' => 'admin_health_readable', 'key' => 'yes']])
            ->and($option['answer'])->toBe([['text' => 'misses 2 options'], ['text' => 'POST /grids/{grid}/options/repair', 'code' => true]]);
    });

    test('is said the same by every client: a line as text, in a language, by one rule', function () {
        $en = static fn(string $key, array $params = []): string => vsprintf(Catalog::MESSAGES[$key] ?? $key, $params);

        expect(Health::lineText(['text' => '404 Not Found'], $en))->toBe('404 Not Found')
            // Its text of the catalog when it has one, with its values; the English it came with otherwise
            ->and(Health::lineText(['text' => 'fallback', 'key' => 'yes'], $en))->toBe('Yes')
            ->and(Health::lineText(['label' => 'admin_health_set', 'key' => 'no'], $en))->toBe('Set: No')
            ->and(Health::lineText(['key' => 'health_unset', 'secondary' => true], $en))->toBe(Catalog::MESSAGES['health_unset'])
            ->and(Health::lineText(['text' => 'https://example.org/guide', 'url' => 'https://example.org/guide?x=1'], $en))->toBe('https://example.org/guide')
            // A whole row on a line, for a client that has only text: its cells in the order of the columns
            ->and(Health::rowText(['cells' => health_cells(['label' => 'assets', 'kind' => 'folder', 'path' => '/var/cache/x', 'exists' => true, 'writable' => false, 'status' => 'not writable'])], $en))
            ->toBe(['what' => 'assets, /var/cache/x', 'value' => 'Exists: Yes', 'expected' => '', 'answer' => 'Writable: No, not writable']);
    });

    test('is the same as text, for the command line: the report with its counts, each group, each row its cells under the heads of the columns', function () {
        $machine = new W4OS\Engine\Testing\Machine();
        $grid = W4OS\Engine\Models\Grid::find($machine->environment, 'demo');
        W4OS\Engine\Data\Cache::for($machine->environment, $grid->config())->set('health.demo', ['level' => 'error', 'checkedAt' => 1, 'stamp' => $grid->configStamp(), 'engine' => W4OS\Engine\Support\Versions::engine(), 'groups' => [
            ['file' => 'Robust.HG.ini', 'title' => '[LoginService]', 'rows' => [
                ['id' => 'a1', 'label' => 'DestinationGuide', 'kind' => 'address', 'url' => 'https://example.org/guide', 'level' => 'error', 'status' => '404 Not Found', 'expectedStatus' => '2xx', 'snippet' => "[LoginService]\n    DestinationGuide = x"],
                ['id' => 's1', 'label' => 'MoneyScriptAccessKey', 'kind' => 'secret', 'set' => true, 'level' => 'ok'],
            ]],
            ['file' => 'PHP', 'title' => '', 'rows' => [['id' => 'r1', 'label' => 'intl', 'kind' => 'requirement', 'installed' => true, 'version' => '8.3', 'level' => 'slow']]],
            ['file' => 'files', 'title' => '', 'rows' => []],
        ]], 0);
        $router = new W4OS\Engine\Api\Router(new W4OS\Engine\Api\Api($machine->environment));
        $text = $router->get('/grids/demo/health', ['format' => 'text']);
        $json = $router->get('/grids/demo/health')->document['data']['attributes'];

        expect($text->headers['Content-Type'])->toBe('text/plain; charset=utf-8')
            ->and($text->body())->toBe(implode("\n", [
                'Diagnostics: 1 error, 1 warning',
                '',
                'LoginService settings, Robust.HG.ini (1 error)',
                '  error   DestinationGuide',
                '          Value: https://example.org/guide',
                '          Expected: 2xx, [LoginService]',
                '                DestinationGuide = x',
                '          Answer: 404 Not Found',
                '  ok      MoneyScriptAccessKey',
                '          Value: Set: Yes',
                '',
                'PHP (1 warning)',
                '  slow    intl',
                '          Value: 8.3',
                '          Answer: Installed',
                '',
            ]))
            // The same cells as the document a site reads
            ->and(Health::rowText($json['groups'][0]['rows'][0], static fn(string $key, array $params = []): string => vsprintf(Catalog::MESSAGES[$key] ?? $key, $params))['answer'])->toBe('404 Not Found')
            ->and(Health::text(['groups' => []]))->toBe("Diagnostics: No problem\n");
    });

    test('is in the report as the API gives it, a kept one too, and in a row checked again alone; the contract says it', function () {
        $machine = new W4OS\Engine\Testing\Machine();
        $grid = W4OS\Engine\Models\Grid::find($machine->environment, 'demo');
        W4OS\Engine\Data\Cache::for($machine->environment, $grid->config())->set('health.demo', ['level' => 'ok', 'checkedAt' => 1, 'groups' => [
            ['file' => 'PHP', 'title' => '', 'rows' => [['id' => 'r1', 'label' => 'intl', 'kind' => 'requirement', 'installed' => true, 'version' => '8.3', 'level' => 'ok']]],
        ]], 0);
        $last = W4OS\Engine\Health\HealthCheck::last($machine->environment, $grid, $grid->config());

        // Read again, it is what it was: its keys in the same order too
        expect(Health::shown(Health::counted($last)))->toBe($last)
            ->and(array_column($last['columns'], 'name'))->toBe(['what', 'value', 'expected', 'answer'])
            ->and($last['groups'][0]['rows'][0]['cells']['answer'])->toBe([['key' => 'admin_health_installed']])
            ->and(array_keys(W4OS\Engine\Api\Contract::healthRow()))->toContain('cells')
            ->and(json_encode(W4OS\Engine\Api\Contract::document()['paths']['/grids/{grid}/health']['get']['responses']))->toContain('"columns"');
        foreach (['admin_health_setting', 'admin_health_value', 'admin_health_expected', 'admin_health_answer', 'admin_health_time', 'admin_health_set', 'admin_health_exists',
            'admin_health_writable', 'admin_health_readable', 'admin_health_installed', 'admin_health_missing', 'admin_health_extension', 'admin_health_path', 'admin_health_instance'] as $key) {
            expect(Catalog::MESSAGES)->toHaveKey($key);
            expect(Catalog::messages('fr_FR', false))->toHaveKey($key);
        }
    });
});
