<?php

declare(strict_types=1);

/**
 * The admin of a site, said once for every bridge (`x-admin` of the contract): its menu, what each page and tab shows, the form of
 * the settings a site has of its own, and the titles of the groups of the health report.
 */

use W4OS\Engine\Api\Admin;
use W4OS\Engine\Api\Contract;
use W4OS\Engine\Health\Health;
use W4OS\Engine\I18n\Catalog;

/** Every part of the pages of a tree: of a page, of its tabs, of the pages under it. */
function admin_parts(array $pages): array
{
    $parts = [];
    foreach ($pages as $page) {
        array_push($parts, ...($page['parts'] ?? []), ...array_merge(...array_column($page['tabs'] ?? [], 'parts') ?: [[]]), ...admin_parts($page['pages'] ?? []));
    }

    return $parts;
}

/** Every label key a tree names. */
function admin_labels(array $pages): array
{
    $labels = [];
    foreach ($pages as $page) {
        array_push($labels, $page['label'], ...array_column($page['tabs'] ?? [], 'label'), ...admin_labels($page['pages'] ?? []));
    }

    return $labels;
}

describe('The admin of a site', function () {
    test('is in the contract: its pages in the order of the menu, Settings after the Dashboard, Health last', function () {
        $admin = Contract::document()['x-admin'];
        $pages = $admin['pages'];

        expect(array_column($pages, 'name'))->toBe(['dashboard', 'settings', 'avatars', 'regions', 'simulators', 'services', 'shortcodes', 'health'])
            ->and($admin)->toBe(Admin::document())
            // A page shows parts, or has tabs that do, or is a heading over pages
            ->and(array_filter($pages, static fn(array $page): bool => count(array_intersect_key($page, ['parts' => 1, 'tabs' => 1, 'pages' => 1])) !== 1))->toBe([])
            ->and(array_column($pages[1]['tabs'], 'name'))->toBe(['grid', 'connection', 'services'])
            ->and(array_column($pages[2]['tabs'], 'name'))->toBe(['list', 'models', 'settings', 'posts'])
            ->and(array_column($pages[3]['tabs'], 'name'))->toBe(['list', 'map'])
            ->and(array_column($pages[5]['pages'], 'name'))->toBe(['search', 'guide', 'economy', 'offline', 'assets']);
    });

    test('says what each tab shows: a section of the form of the grid goes where it belongs, with the settings of the site that go with it', function () {
        $pages = Admin::document()['pages'];
        $tabs = static fn(int $page): array => array_column($pages[$page]['tabs'], 'parts', 'name');

        expect($tabs(1))->toBe([
            'grid' => [['kind' => 'settings', 'group' => 'grid', 'sections' => ['grid', 'links']]],
            'connection' => [['kind' => 'site', 'section' => 'connection'], ['kind' => 'settings', 'group' => 'grid', 'sections' => ['robust']]],
            'services' => [['kind' => 'site', 'section' => 'helpers'], ['kind' => 'settings', 'group' => 'grid', 'sections' => ['services']]],
        ])
            ->and($tabs(2)['settings'])->toBe([['kind' => 'settings', 'group' => 'avatars'], ['kind' => 'settings', 'group' => 'grid', 'sections' => ['avatars']], ['kind' => 'site', 'section' => 'avatars']])
            ->and($tabs(3))->toBe(['list' => [['kind' => 'list', 'type' => 'regions']], 'map' => [['kind' => 'settings', 'group' => 'map']]]);
    });

    test('names only what the contract has, each once: every list, every group of settings, every section of the grid and of the site', function () {
        $document = Contract::document();
        $parts = admin_parts($document['x-admin']['pages']);
        $of = static fn(string $kind): array => array_values(array_filter($parts, static fn(array $part): bool => $part['kind'] === $kind));
        $groups = array_values(array_unique(array_column($of('settings'), 'group')));
        $gridSections = array_merge(...array_column(array_filter($of('settings'), static fn(array $part): bool => $part['group'] === 'grid'), 'sections'));
        $siteSections = array_column($of('site'), 'section');
        sort($groups);
        sort($gridSections);
        sort($siteSections);
        $settings = [];
        foreach (array_keys($document['paths']) as $path) {
            preg_match('#^/grids/\{grid\}/settings/([a-z]+)$#', $path, $m) === 1 && ($settings[] = $m[1]);
        }
        sort($settings);
        $grid = array_column($document['paths']['/grids/{grid}/settings/grid']['get']['x-form']['groups'], 'name');
        sort($grid);
        $site = array_column($document['x-admin']['site']['groups'], 'name');
        sort($site);

        expect(array_unique(array_column($parts, 'kind')))->each->toBeIn(Admin::KINDS)
            ->and($groups)->toBe($settings)
            ->and($gridSections)->toBe($grid)
            ->and($siteSections)->toBe($site)
            ->and(array_column($of('list'), 'type'))->toBe(['avatars', 'posts', 'regions', 'simulators']);
        foreach (array_column($of('list'), 'type') as $type) {
            // Of a grid, or of the machine (its simulators)
            expect($document['paths']["/grids/{grid}/$type"]['get']['x-list'] ?? $document['paths']["/$type"]['get']['x-list'] ?? null)->not->toBeNull($type);
        }
    });

    test('has the form of the settings of a site: what a connection needs by its type, the secrets as secrets, each label and help a text of the catalog', function () {
        $form = Admin::document()['site'];
        $fields = array_column($form['fields'], null, 'name');
        $texts = [];
        array_walk_recursive($form, static function ($value, $key) use (&$texts): void {
            in_array($key, ['label', 'description', 'title', 'submit', 'saved', 'bundled', 'remote'], true) && is_string($value) && ($texts[] = $value);
        });

        expect(array_keys($fields))->toBe(['engine', 'loginUri', 'database', 'apiUrl', 'apiKey', 'grid', 'helpersUrl', 'adminLevel', 'sendMail'])
            ->and(array_column($form['groups'], 'name'))->toBe(['connection', 'helpers', 'avatars'])
            ->and($fields['engine'])->toMatchArray(['type' => 'select', 'widget' => 'radio', 'group' => 'connection', 'options' => ['bundled' => 'site_engine_bundled', 'remote' => 'site_engine_remote']])
            ->and($fields['engine']['optionDescriptions'])->toBe(['bundled' => 'site_engine_bundled_help', 'remote' => 'site_engine_remote_help'])
            // Shown by the type of the connection
            ->and([$fields['loginUri']['condition'], $fields['database']['condition']])->toBe([['engine' => ['bundled']], ['engine' => ['bundled']]])
            ->and([$fields['apiUrl']['condition'], $fields['apiKey']['condition']])->toBe([['engine' => ['remote']], ['engine' => ['remote']]])
            ->and($fields['apiKey']['type'])->toBe('secret')
            ->and(array_column($fields['database']['fields'], 'type', 'name'))->toBe(['host' => 'string', 'port' => 'integer', 'database' => 'string', 'user' => 'string', 'password' => 'secret'])
            ->and(array_column($fields['database']['fields'], 'default', 'name'))->toBe(['host' => 'localhost', 'port' => 3306])
            // The examples: a site at example.org, the server of a grid at yourgrid.org
            ->and([$fields['loginUri']['example'], $fields['apiUrl']['example'], $fields['helpersUrl']['example']])->toBe(['yourgrid.org:8002', 'https://yourgrid.org/api', 'https://yourgrid.org/helpers'])
            ->and(json_encode($form))->not->toContain('grid.example.org')
            ->and([$fields['helpersUrl']['group'], $fields['adminLevel']['group'], $fields['sendMail']['group']])->toBe(['helpers', 'avatars', 'avatars'])
            ->and([$fields['adminLevel']['default'], $fields['sendMail']['default'], $fields['sendMail']['type']])->toBe([100, true, 'boolean'])
            ->and(array_diff($texts, array_keys(Catalog::MESSAGES)))->toBe([]);
    });

    test('names its pages and tabs by texts of the catalog, in plain words', function () {
        $labels = admin_labels(Admin::document()['pages']);

        expect(array_diff($labels, array_keys(Catalog::MESSAGES)))->toBe([])
            ->and(array_map(static fn(string $key): string => (string) Catalog::MESSAGES[$key], ['admin_settings', 'admin_connection', 'admin_tab_list', 'admin_shortcodes', 'admin_health']))
            ->toBe(['Settings', 'Connection', 'List', 'Shortcodes', 'Health']);
    });

    test('gives each group of the health report a title: a text of the catalog, never a code nor brackets', function () {
        $groups = array_map(Health::titled(...), [
            ['file' => 'get_grid_info', 'title' => '', 'rows' => []],
            ['file' => 'pages', 'title' => '', 'rows' => []],
            ['file' => 'PHP-FPM', 'title' => '', 'rows' => []],
            ['file' => 'Robust.HG.ini', 'title' => '[GridInfoService]', 'rows' => []],
            ['file' => 'something-new', 'title' => '', 'rows' => []],
        ]);

        expect(array_column($groups, 'label'))->toBe(['health_group_grid_info', 'health_group_pages', 'health_group_php_fpm', 'health_group_settings', 'health_group_other'])
            ->and($groups[3]['params'])->toBe(['file' => 'Robust.HG.ini', 'section' => 'GridInfoService'])
            ->and($groups[4]['params'])->toBe(['name' => 'something-new'])
            // What it had stays: the bridges that read file and title lose nothing
            ->and($groups[3]['file'] . $groups[3]['title'])->toBe('Robust.HG.ini[GridInfoService]')
            ->and(array_diff(array_column($groups, 'label'), array_keys(Catalog::MESSAGES)))->toBe([]);
        foreach (Health::GROUPS as $key) {
            expect(Catalog::MESSAGES[$key] ?? '')->not->toBe('')->not->toContain('[')->not->toContain('_');
        }
    });
});
