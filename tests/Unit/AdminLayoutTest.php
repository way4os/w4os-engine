<?php

declare(strict_types=1);

/**
 * The admin of a site, said once for every bridge (`x-admin` of the contract): its menu, what each page and tab shows, the form of
 * the settings a site has of its own, the cards and the notices of its dashboard, and the titles of the groups of the health
 * report.
 */

use W4OS\Engine\Api\Admin;
use W4OS\Engine\Api\Contract;
use W4OS\Engine\Health\Health;
use W4OS\Engine\Health\HealthCheck;
use W4OS\Engine\I18n\Catalog;

/** Every part of the pages of a tree: of a page, and of the pages under it. */
function admin_parts(array $pages): array
{
    $parts = [];
    foreach ($pages as $page) {
        array_push($parts, ...($page['parts'] ?? []), ...admin_parts($page['children'] ?? []));
    }

    return $parts;
}

/** Every label key a tree names. */
function admin_labels(array $pages): array
{
    $labels = [];
    foreach ($pages as $page) {
        array_push($labels, $page['label'], ...(isset($page['own']) ? [$page['own']] : []), ...admin_labels($page['children'] ?? []));
    }

    return $labels;
}

/** Every page of a tree, the pages under one after it. */
function admin_tree(array $pages): array
{
    $all = [];
    foreach ($pages as $page) {
        $all = [...$all, $page, ...admin_tree($page['children'] ?? [])];
    }

    return $all;
}

/** The names of a tree, the pages under one after it between brackets: "avatars[models posts settings]". */
function admin_names(array $pages): string
{
    return implode(' ', array_map(static fn(array $page): string => $page['name'] . (isset($page['children']) ? '[' . admin_names($page['children']) . ']' : ''), $pages));
}

describe('The admin of a site', function () {
    test('is in the contract: its pages in the order of the menu, the grid the first page of settings, the health last', function () {
        $admin = Contract::document()['x-admin'];
        $pages = $admin['pages'];

        expect(admin_names($pages))->toBe('dashboard grid[connection login-service] simulators regions[map] avatars[models posts settings] services[helpers search guide webmap splash economy offline assets] site[platform links shortcodes] health')
            ->and($admin)->toBe(Admin::document())
            // A page shows parts, has pages under it, or both; a heading has pages only. Nothing says how a client draws them
            ->and(array_filter($pages, static fn(array $page): bool => !isset($page['parts']) && !isset($page['children'])))->toBe([])
            ->and(array_column(array_filter($pages, static fn(array $page): bool => !isset($page['parts'])), 'name'))->toBe(['services'])
            // Page › sections (its tabs) › headings: inside a tab, plain titles, never a smaller tab. No page lists its headings as links
            ->and($admin['headings'])->toBe('titles')
            ->and($admin)->not->toHaveKey('sections')
            ->and(array_filter(admin_tree($pages), static fn(array $page): bool => isset($page['headings'])))->toBe([])
            ->and(json_encode($admin))->not->toContain('"pages":[{"name":"search"');
    });

    test('names the icon of each page in Tabler Icons, the ones of the menu of every site', function () {
        $icons = array_column(admin_tree(Admin::document()['pages']), 'icon', 'name');

        expect($icons)->toBe([
            'dashboard' => 'layout-dashboard', 'grid' => 'world-cog', 'connection' => 'plug-connected', 'login-service' => 'login',
            'simulators' => 'server', 'regions' => 'map', 'map' => 'map-2',
            'avatars' => 'users', 'models' => 'shirt', 'posts' => 'message-circle', 'settings' => 'user-cog',
            'helpers' => 'apps', 'search' => 'search', 'guide' => 'map-pin', 'webmap' => 'map-search', 'splash' => 'app-window',
            'economy' => 'coin', 'offline' => 'mail', 'assets' => 'photo',
            'site' => 'world-www', 'platform' => 'settings', 'links' => 'link', 'shortcodes' => 'code',
            'health' => 'heartbeat',
        ]);
    });

    test('names the icons every page of the admin shares: the levels of the health, the links and buttons of an item', function () {
        expect(Admin::document()['icons'])->toBe([
            'health' => ['ok' => 'circle-check', 'error' => 'circle-x', 'warning' => 'alert-triangle', 'slow' => 'clock', 'unset' => 'circle-dashed', 'none' => 'point'],
            'actions' => ['view' => 'eye', 'edit' => 'pencil', 'create' => 'plus', 'more' => 'dots-vertical', 'unlock' => 'lock', 'check' => 'refresh'],
        ]);
    });

    test('says what each page shows: a section of the form of the grid goes where it belongs, with the settings of the site that go with it', function () {
        $pages = array_column(Admin::document()['pages'], null, 'name');
        $under = static fn(string $page): array => array_column($pages[$page]['children'], 'parts', 'name');

        // The grid: its grid info (what it is, every address it announces), the connection of the site to it, its Robust
        // Grid Info the page itself; its connection and its Robust a page beside it, a main tab as before
        expect($pages['grid']['parts'])->toBe([['kind' => 'settings', 'group' => 'gridinfo']])
            ->and($under('grid')['connection'])->toBe([['kind' => 'site', 'section' => 'connection'], ['kind' => 'settings', 'group' => 'grid', 'sections' => ['robust', 'services']]])
            // Among the pages under it, the page itself named for what it shows; a list's own entry named by the client
            ->and(array_column($pages, 'own', 'name'))->toBe(['grid' => 'group_grid_info', 'site' => 'admin_settings'])
            // The settings of the site named as its own page (no section Avatars: they are the site's); the bridge's own a tab beside
            ->and($pages['site']['parts'])->toBe([['kind' => 'site', 'section' => 'avatars', 'label' => 'admin_settings']])
            ->and($under('site')['platform'])->toBe([['kind' => 'bridge']])
            ->and(array_keys($under('site')))->toBe(['platform', 'links', 'shortcodes'])
            // How the links to the places are written is a setting of the site: under the site, named Teleport links
            ->and($under('site')['links'])->toBe([['kind' => 'settings', 'group' => 'grid', 'sections' => ['links']]])
            // The shortcodes with the settings of the site they read: the grids the visit from another grid names
            ->and($under('site')['shortcodes'])->toBe([['kind' => 'site', 'section' => 'shortcodes'], ['kind' => 'shortcodes']])
            ->and(Catalog::MESSAGES['group_links'])->toBe('Teleport links')
            // On the page of the avatars, their settings are Settings
            ->and(array_column($pages['avatars']['children'], 'label', 'name')['settings'])->toBe('admin_settings')
            // The connection on the page of the grid, no page of its own
            ->and($pages)->not->toHaveKey('connection')
            // The address of the helpers with the services of the helpers; the services of the grid (Robust) on the page of the grid
            ->and($under('services')['helpers'])->toBe([['kind' => 'site', 'section' => 'helpers']])
            // The addresses the login gives, a section of the page of the grid: one field for each service
            ->and($under('grid')['login-service'])->toBe([['kind' => 'settings', 'group' => 'grid', 'sections' => ['login']]])
            ->and(Catalog::MESSAGES[array_column($pages['grid']['children'], 'label', 'name')['login-service']])->toBe('Login Service')
            // The settings of the avatars alone with the avatars: the registration, several avatars for an email, the names forbidden
            ->and($under('avatars')['settings'])->toBe([['kind' => 'settings', 'group' => 'avatars']])
            ->and($pages['regions']['parts'])->toBe([['kind' => 'list', 'type' => 'regions']])
            ->and($under('regions'))->toBe(['map' => [['kind' => 'settings', 'group' => 'map']]])
            ->and($pages['avatars']['parts'])->toBe([['kind' => 'list', 'type' => 'avatars']]);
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
            ->and(array_column($of('list'), 'type'))->toBe(['simulators', 'regions', 'avatars', 'posts']);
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

        expect(array_keys($fields))->toBe(['engine', 'loginUri', 'database', 'apiUrl', 'apiKey', 'grid', 'helpersUrl', 'loginPage', 'termsPage', 'adminLevel', 'confirmEmail', 'sendMail', 'hypergridExamples', 'hypergridCount'])
            // The page a visitor agrees to before registering: a page of the site, chosen as the login page is, none by default
            ->and($fields['termsPage'])->toBe(['group' => 'avatars', 'name' => 'termsPage', 'type' => 'page', 'searchable' => true, 'empty' => 'value_none', 'label' => 'site_terms_page', 'description' => 'site_terms_page_help'])
            // The grids the visit from another grid names, a few each day: on the page of the shortcodes
            ->and([$fields['hypergridExamples']['group'], $fields['hypergridExamples']['type'], $fields['hypergridExamples']['multiple'], $fields['hypergridCount']['type'], $fields['hypergridCount']['default']])->toBe(['shortcodes', 'string', true, 'integer', 3])
            ->and(count($fields['hypergridExamples']['default']))->toBe(10)
            // Whether an email is confirmed (a registration, a new email of one's own): the one switch every site has
            ->and($fields['confirmEmail'])->toBe(['group' => 'avatars', 'name' => 'confirmEmail', 'type' => 'boolean', 'widget' => 'switch', 'label' => 'site_confirm_email', 'description' => 'site_confirm_email_help', 'default' => true])
            // Where a visitor signs in: a page of the site, chosen by the site's own chooser; none chosen, the page of its profiles
            ->and($fields['loginPage'])->toBe(['group' => 'avatars', 'name' => 'loginPage', 'type' => 'page', 'searchable' => true, 'empty' => 'value_none', 'purpose' => 'login', 'override' => ['label' => 'web_address_override', 'default' => true], 'label' => 'site_login_page', 'description' => 'site_login_page_help', 'default' => 'profile'])
            ->and(array_column($form['groups'], 'name'))->toBe(['connection', 'helpers', 'avatars', 'shortcodes'])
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
            ->and([$fields['adminLevel']['default'], $fields['sendMail']['default'], $fields['sendMail']['type']])->toBe(['100', true, 'boolean'])
            // The admin level: a choice among the levels of OpenSimulator, each named by its role, never a level in between
            ->and($fields['adminLevel']['type'])->toBe('select')
            ->and($fields['adminLevel']['options'])->toBe(['0' => 'role_resident', '1' => 'role_god_like', '100' => 'role_customer_service', '150' => 'role_liaison', '200' => 'role_god', '250' => 'role_maintenance'])
            ->and($fields['adminLevel']['options'])->toBe(array_combine(array_map('strval', W4OS\Engine\Models\Avatar::ROLES), array_map(W4OS\Engine\I18n\Catalog::roleKey(...), array_keys(W4OS\Engine\Models\Avatar::ROLES))))
            ->and($fields['adminLevel'])->not->toHaveKeys(['minimum', 'maximum'])
            ->and(array_diff($texts, array_keys(Catalog::MESSAGES)))->toBe([]);
    });

    test('names its pages by texts of the catalog, in plain words', function () {
        $labels = admin_labels(Admin::document()['pages']);

        expect(array_diff($labels, array_keys(Catalog::MESSAGES)))->toBe([])
            ->and(array_map(static fn(string $key): string => (string) Catalog::MESSAGES[$key], ['admin_connection', 'admin_site', 'admin_shortcodes', 'admin_health', 'site_helpers']))
            ->toBe(['Connection', 'Site', 'Shortcodes', 'Diagnostics', 'Helpers']);
    });

    test('says the dashboard: the problems of the health as a notice, never a card, then the same cards for every client', function () {
        $document = Contract::document();
        $dashboard = $document['x-admin']['pages'][0]['parts'][0];
        $cards = $dashboard['cards'];
        $texts = [...array_column($cards, 'title'), ...array_column($cards, 'text'), ...array_column($dashboard['notices'], 'link')];

        expect($dashboard['kind'])->toBe('dashboard')
            // The health: how many errors and how many warnings, then a link to its page; never the list of each problem
            ->and($dashboard['notices'])->toBe([['kind' => 'health', 'link' => 'admin_health_link']])
            ->and(array_column($dashboard['notices'], 'kind'))->each->toBeIn(Admin::NOTICES)
            ->and($cards)->toBe([
                ['kind' => 'block', 'block' => 'grid-info', 'title' => 'dashboard_grid_info'],
                ['kind' => 'block', 'block' => 'grid-status', 'title' => 'dashboard_grid_status'],
                ['kind' => 'count', 'type' => 'regions', 'title' => 'regions_title', 'filter' => ['status' => 'online'], 'text' => 'regions_online'],
                ['kind' => 'count', 'type' => 'simulators', 'title' => 'simulators_title', 'filter' => ['running' => 'yes'], 'text' => 'simulators_running'],
                ['kind' => 'counts', 'type' => 'avatars', 'title' => 'manage_title', 'filters' => [['online' => 'online'], ['status' => 'pending'], ['type' => 'model'], ['type' => 'service']]],
                ['kind' => 'rows', 'type' => 'avatars', 'title' => 'recent_avatars', 'rows' => 5],
            ])
            ->and(array_column($cards, 'kind'))->each->toBeIn(Admin::CARDS)
            ->and(array_diff($texts, array_keys(Catalog::MESSAGES)))->toBe([])
            ->and(json_encode($cards))->not->toContain('health');
        // A card of a list names a list of the contract, and filters it has, by values it knows
        foreach ($cards as $card) {
            if (!isset($card['type'])) {
                continue;
            }
            $list = $document['paths']["/grids/{grid}/{$card['type']}"]['get']['x-list'] ?? $document['paths']["/{$card['type']}"]['get']['x-list'] ?? null;
            $known = array_column($list['filters'] ?? [], 'values', 'name');
            expect($list)->not->toBeNull($card['type']);
            foreach ([...(isset($card['filter']) ? [$card['filter']] : []), ...($card['filters'] ?? [])] as $filter) {
                foreach ($filter as $name => $value) {
                    expect(array_column($known[$name] ?? [], 'value'))->toContain($value);
                }
            }
        }
    });

    test('has the texts of the health notice and of a secret shown or hidden, the ones of the sites of today in their languages', function () {
        $english = array_intersect_key(Catalog::MESSAGES, array_flip(['admin_health', 'admin_health_link', 'admin_health_errors_one', 'admin_health_errors_other',
            'admin_health_warnings_one', 'admin_health_warnings_other', 'admin_health_none', 'action_show', 'action_hide']));
        $french = Catalog::messages('fr_FR', false);

        expect($english)->toEqual(['action_show' => 'Show', 'action_hide' => 'Hide', 'admin_health' => 'Diagnostics', 'admin_health_link' => 'Diagnostics page', 'admin_health_errors_one' => '%d error',
            'admin_health_errors_other' => '%d errors', 'admin_health_warnings_one' => '%d warning', 'admin_health_warnings_other' => '%d warnings', 'admin_health_none' => 'No problem'])
            // Never "Health" for a page or a link
            ->and(array_filter(Catalog::MESSAGES, static fn(string $text): bool => in_array($text, ['Health', 'Health page'], true)))->toBe([])
            ->and(array_intersect_key($french, array_flip(['admin_health', 'admin_health_link', 'admin_health_errors_other', 'admin_health_warnings_one', 'admin_health_none'])))
            ->toEqual(['admin_health' => 'Diagnostic', 'admin_health_link' => 'Page de diagnostic', 'admin_health_errors_other' => '%d erreurs', 'admin_health_warnings_one' => '%d avertissement', 'admin_health_none' => 'Aucun problème'])
            ->and(array_intersect(Catalog::PENDING, ['admin_health', 'admin_health_link', 'admin_health_errors_one', 'admin_health_none']))->toBe([])
            ->and(array_values(array_intersect(Catalog::PENDING, ['action_show', 'action_hide'])))->toBe(['action_show', 'action_hide']);
        foreach (['de_DE', 'it_IT', 'nl_NL', 'pt_BR', 'cy_GB'] as $locale) {
            expect(Catalog::messages($locale, false))->toHaveKeys(['admin_health', 'admin_health_link', 'admin_health_errors_one', 'admin_health_warnings_other', 'admin_health_none']);
        }
        // The notice of a dashboard is one sentence: how many issues, all of them, and where to see them (its link)
        expect([Catalog::MESSAGES['admin_health_issues_one'], Catalog::MESSAGES['admin_health_issues_other']])
            ->toBe(['%1$d configuration issue detected, see %2$s.', '%1$d configuration issues detected, see %2$s.'])
            ->and(sprintf(Catalog::MESSAGES['admin_health_issues_other'], 6, Catalog::MESSAGES['admin_health_link']))->toBe('6 configuration issues detected, see Diagnostics page.')
            ->and(array_values(array_intersect(Catalog::PENDING, ['admin_health_issues_one', 'admin_health_issues_other'])))->toBe(['admin_health_issues_one', 'admin_health_issues_other']);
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

    test('says on a row of the health where its setting is changed: a part of the admin, and its field there, for a setting a form has', function () {
        $groups = Health::describe([
            ['file' => 'Robust.HG.ini', 'title' => '[GridInfoService]', 'rows' => [['label' => 'gridname'], ['label' => 'web_profile_url'], ['label' => 'welcome'], ['label' => 'search'], ['label' => 'about']]],
            ['file' => 'Robust.HG.ini', 'title' => '[LoginService]', 'rows' => [['label' => 'SearchURL'], ['label' => 'DestinationGuide']]],
            ['file' => 'OpenSim.ini', 'title' => '[Search]', 'rows' => [['label' => 'SearchURL']]],
            ['file' => 'OpenSim.ini', 'title' => '[Messaging]', 'rows' => [['label' => 'OfflineMessageURL']]],
            ['file' => 'OpenSim.ini', 'title' => '[DataSnapshot]', 'rows' => [['label' => 'DATA_SRV_2do'], ['label' => 'DATA_SRV_*']]],
            ['file' => 'MoneyServer.ini', 'title' => '[MoneyServer]', 'rows' => [['label' => 'MoneyScriptAccessKey']]],
            ['file' => 'get_grid_info', 'title' => '', 'rows' => [['label' => 'gridname']]],
            ['file' => 'PHP', 'title' => '', 'rows' => [['label' => 'imagick']]],
        ]);
        $place = static fn(int $group, int $row): array => array_intersect_key($groups[$group]['rows'][$row], ['part' => 1, 'field' => 1]);
        $parts = admin_parts(Admin::document()['pages']);
        // A part a page of the admin shows: the same kind and group, one of its sections
        $shown = static function (array $part) use ($parts): bool {
            foreach ($parts as $has) {
                if (($has['kind'] ?? null) === $part['kind'] && ($has['group'] ?? null) === ($part['group'] ?? null) && (!isset($part['sections']) || array_intersect($part['sections'], $has['sections'] ?? []) !== [])) {
                    return true;
                }
            }

            return false;
        };
        $placed = array_merge(...array_map(static fn(array $group): array => array_values(array_filter($group['rows'], static fn(array $row): bool => isset($row['part']))), $groups));

        // What the grid is and every address it announces: set on its grid info
        expect($place(0, 0))->toBe(['part' => ['kind' => 'settings', 'group' => 'gridinfo'], 'field' => 'gridName'])
            ->and($place(0, 1))->toBe(['part' => ['kind' => 'settings', 'group' => 'gridinfo'], 'field' => 'webProfileUrl'])
            ->and($place(0, 2))->toBe(['part' => ['kind' => 'settings', 'group' => 'gridinfo'], 'field' => 'welcomePage'])
            ->and($place(0, 4))->toBe(['part' => ['kind' => 'settings', 'group' => 'gridinfo'], 'field' => 'aboutPage'])
            ->and($place(0, 3))->toBe(['part' => ['kind' => 'settings', 'group' => 'gridinfo'], 'field' => 'webSearchUrl'])
            // What follows the web search without a field of its own: the page where it is chosen, alone
            ->and($place(1, 0))->toBe(['part' => ['kind' => 'settings', 'group' => 'gridinfo']])
            ->and($place(1, 1))->toBe(['part' => ['kind' => 'settings', 'group' => 'gridinfo'], 'field' => 'destinationGuide'])
            // An address the page gives as a path under the site
            ->and($place(2, 0))->toBe(['part' => ['kind' => 'settings', 'group' => 'search'], 'field' => 'path'])
            ->and($place(3, 0))->toBe(['part' => ['kind' => 'settings', 'group' => 'offline'], 'field' => 'path'])
            ->and($place(4, 0))->toBe($place(4, 1))
            ->and($place(5, 0))->toBe(['part' => ['kind' => 'settings', 'group' => 'economy'], 'field' => 'moneyScriptKey'])
            // What the grid says of a setting: the same place
            ->and($place(6, 0))->toBe($place(0, 0))
            ->and($place(7, 0))->toBe([])
            ->and(count($placed))->toBeGreaterThan(8)
            ->and(array_filter($placed, static fn(array $row): bool => !$shown($row['part'])))->toBe([])
            ->and(array_keys(Contract::healthRow()))->toContain('part', 'field');
    });

    test('counts the errors and the warnings of a report and of each of its groups, the slow answers among the warnings', function () {
        $check = Health::counted(['level' => 'error', 'checkedAt' => 1, 'groups' => [
            ['file' => 'pages', 'title' => '', 'rows' => [['level' => 'error'], ['level' => 'slow'], ['level' => 'ok'], ['level' => 'warning'], ['level' => 'error']]],
            ['file' => 'PHP', 'title' => '', 'rows' => [['level' => 'ok'], ['level' => 'none'], ['level' => 'unset'], []]],
            ['file' => 'files', 'title' => '', 'rows' => []],
            // Counted again each time: what a group said before is not kept
            ['file' => 'cache', 'title' => '', 'errors' => 9, 'warnings' => 9, 'rows' => [['level' => 'slow']]],
        ]]);

        expect(array_map(static fn(array $group): array => [$group['errors'], $group['warnings']], $check['groups']))->toBe([[2, 2], [0, 0], [0, 0], [0, 1]])
            ->and([$check['errors'], $check['warnings']])->toBe([2, 3])
            ->and(array_keys($check))->toBe(['level', 'checkedAt', 'groups', 'errors', 'warnings'])
            ->and(Health::counted(['groups' => []]))->toBe(['groups' => [], 'errors' => 0, 'warnings' => 0])
            // The contract says them, of the report and of a group
            ->and(json_encode(Contract::document()['paths']['/grids/{grid}/health']['get']['responses']))->toContain('"errors"', '"warnings"');
    });

    test('gives a report kept before the groups had titles its titles when it is read', function () {
        $machine = new W4OS\Engine\Testing\Machine();
        $grid = W4OS\Engine\Models\Grid::find($machine->environment, 'demo');
        $kept = ['level' => 'ok', 'checkedAt' => 1, 'groups' => [
            ['file' => 'pages', 'title' => '', 'rows' => []],
            ['file' => 'Robust.HG.ini', 'title' => '[LoginService]', 'rows' => []],
            ['file' => 'PHP', 'title' => '', 'label' => 'kept_as_it_is', 'params' => ['x' => 1], 'rows' => []],
        ]];
        W4OS\Engine\Data\Cache::for($machine->environment, $grid->config())->set('health.demo', $kept, 0);
        $last = HealthCheck::last($machine->environment, $grid, $grid->config());

        expect(array_column($last['groups'], 'label'))->toBe(['health_group_pages', 'health_group_settings', 'kept_as_it_is'])
            // And its counts, as a report made now has them
            ->and([$last['errors'], $last['warnings'], $last['groups'][0]['errors']])->toBe([0, 0, 0])
            ->and($last['groups'][1]['params'])->toBe(['file' => 'Robust.HG.ini', 'section' => 'LoginService'])
            ->and($last['checkedAt'])->toBe(1);
    });
});
