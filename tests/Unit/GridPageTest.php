<?php

declare(strict_types=1);

/**
 * The page of the grid (provided_grid() of ProvideChoicesTest, address_patch() of ProvideAddressesTest): the ways to reach its
 * Robust in one place (its address, its database, its console), the services that may be in Robust instances of their own (the
 * assets, the profiles: Use default), the links to the places. What it is (its login URI, its name, its nick) is in its grid info,
 * what the numbers leave out with the avatars.
 */

use W4OS\Engine\Config\ConfigReader;
use W4OS\Engine\Config\Settings;
use W4OS\Engine\Data\OSPDO;
use W4OS\Engine\Data\Stats;
use W4OS\Engine\I18n\Catalog;
use W4OS\Engine\Models\GridSettings;

/** A database of accounts: two people, a model, a console account without email; a visitor of another grid came this month. */
function excluded_stats_database(): OSPDO
{
    $pdo = new OSPDO(['driver' => 'sqlite', 'name' => ':memory:']);
    $pdo->exec('CREATE TABLE UserAccounts (PrincipalID CHAR(36), FirstName VARCHAR(64), LastName VARCHAR(64), Email VARCHAR(64), active INT DEFAULT 1)');
    $pdo->exec("INSERT INTO UserAccounts VALUES ('u1', 'Ada', 'Love', 'ada@example.org', 1), ('u2', 'Bob', 'Root', 'bob@example.org', 1), ('m1', 'Default', 'Ruth', 'models@example.org', 1), ('s1', 'Service', 'Bot', '', 1)");
    $recent = STATS_NOW - 86400;
    $pdo->exec('CREATE TABLE GridUser (UserID VARCHAR(255), Login CHAR(16))');
    $pdo->exec("INSERT INTO GridUser VALUES ('u1', '$recent'), ('m1', '$recent'), ('s1', '$recent'), ('v1;http://other.example.org;Vis One', '$recent')");
    $pdo->exec('CREATE TABLE Presence (UserID VARCHAR(255), RegionID CHAR(36))');
    $pdo->exec("INSERT INTO Presence VALUES ('u1', 'r1'), ('m1', 'r1'), ('s1', 'r1'), ('v1;http://other.example.org;Vis One', 'r1')");
    $pdo->exec('CREATE TABLE regions (uuid VARCHAR(36), sizeX INT, sizeY INT)');
    $pdo->exec("INSERT INTO regions VALUES ('r1', 256, 256)");

    return $pdo;
}

describe('The page of the grid', function () {
    test('has the ways to reach its Robust in one place, its services apart; what the numbers leave out is with the avatars', function () {
        $form = GridSettings::form('grid');
        $fields = array_column($form['fields'], null, 'name');
        $avatars = array_column(GridSettings::form('avatars')['fields'], null, 'name');
        $en = static fn(string $key): string => Catalog::MESSAGES[$key] ?? $key;

        expect(array_map(static fn(array $field): array => [$field['name'], $field['group'] ?? null], $form['fields']))->toBe([
            ['gridServerUri', 'robust'], ['database', 'robust'], ['consoleUser', 'robust'], ['consolePass', 'robust'], ['consolePort', 'robust'],
            ['assetServerUri', 'services'], ['profileServiceUrl', 'services'],
            ['srvHomeUri', 'login'], ['srvInventoryServerUri', 'login'], ['srvAssetServerUri', 'login'], ['srvProfileServerUri', 'login'],
            ['srvFriendsServerUri', 'login'], ['srvImServerUri', 'login'], ['srvGroupsServerUri', 'login'],
            ['linkFormatBrowser', 'links'], ['linkFormatViewer', 'links'],
        ])
            // The services of the grid, never named as the Services of the helpers
            ->and(array_map(static fn(array $group): string => $en($group['label']), $form['groups']))->toBe(['Robust', 'Grid services', 'Login Service', 'Teleport links'])
            ->and(array_map(static fn(array $field): string => $en($field['label']), $form['fields']))->toBe([
                'Robust URI', 'ROBUST Database', 'Console User', 'Console Password', 'Console Port',
                'Assets Service URI', 'Profile Service URI',
                'Home URI', 'Inventory service', 'Assets service', 'Profiles service', 'Friends service', 'Instant messages service', 'Groups service',
                'Links in a web browser', 'Links in the viewer',
            ])
            // Each address the login service gives the viewers, the login URI when it is left empty: said once for the section, no
            // help on each field
            ->and(array_column(array_filter($form['fields'], static fn(array $field): bool => ($field['group'] ?? '') === 'login'), 'description'))->toBe([])
            ->and($en(array_column($form['groups'], 'description', 'name')['login'] ?? ''))->toBe('The addresses the login gives the viewers, one for each service. Leave a field empty to use the login URI.')
            // The link of the places, GRID by default in both (the only one seen working in every place tried, 2026-11)
            ->and([$fields['linkFormatBrowser']['default'], $fields['linkFormatViewer']['default']])->toBe(['HOP', 'GRID'])
            ->and($fields['consolePass']['type'])->toBe('secret')
            // What Robust URI is, not the text of the grid service
            ->and($en($fields['gridServerUri']['description']))->toBe("Robust's private address, which the simulators call for the grid services.")
            // Use default: a field of its own label, the switch saying Use default only
            ->and([$fields['assetServerUri']['fallback'], $fields['profileServiceUrl']['fallback']])->toBe(['db_use_default', 'db_use_default'])
            ->and([$fields['assetServerUri']['description'], $fields['profileServiceUrl']['description']])->toBe([['uri_default_robust'], ['uri_default_login']])
            ->and($avatars['excludeFromStats'])->toMatchArray(['type' => 'checkboxes', 'default' => ['models', 'nomail'], 'label' => 'setting_exclude_from_stats'])
            ->and($en($avatars['excludeFromStats']['label']))->toBe('Exclude from stats')
            ->and(array_map($en, $avatars['excludeFromStats']['options']))->toBe(['models' => 'Models', 'nomail' => 'Accounts without mail address', 'hypergrid' => 'Hypergrid visitors'])
            ->and(Catalog::MESSAGES[$form['title']])->toBe('Grid Settings');
        foreach (Catalog::LOCALES as $locale) {
            // A text whose English changed is in English until it is translated (Catalog::PENDING)
            expect(Catalog::messages($locale, false))->toHaveKeys(array_values(array_diff([$form['title'], $form['menu'], ...array_column($form['groups'], 'label'), ...array_column($form['fields'], 'label'), 'uri_default_robust', 'uri_default_login', ...array_values($avatars['excludeFromStats']['options'])], Catalog::PENDING)));
        }
    });

    test('changes the console of Robust, its secret masked; a service on the address of Robust by default', function () {
        [$machine, $router] = provided_grid();

        $saved = address_patch($router, 'grid', ['consoleUser' => 'admin', 'consolePass' => 'c0nsole-s3cret', 'consolePort' => 8404, 'assetServerUri' => 'http://assets.example.org:8003']);
        $robust = ConfigReader::load($machine->grid . '/Robust.HG.ini', expand: false);
        $assets = ConfigReader::load($machine->grid . '/OpenSim.ini', expand: false)['AssetService']['AssetServerURI'] ?? null;
        $default = address_patch($router, 'grid', ['assetServerUri' => ['useDefault' => true]]);

        expect($saved->status)->toBe(200)
            ->and([$robust['Network']['ConsoleUser'] ?? null, $robust['Network']['ConsolePass'] ?? null, $robust['Network']['ConsolePort'] ?? null])->toBe(['admin', 'c0nsole-s3cret', '8404'])
            ->and($saved->document['data']['attributes'])->toMatchArray(['consoleUser' => 'admin', 'consolePass' => Settings::MASK, 'consolePort' => 8404, 'assetServerUri' => 'http://assets.example.org:8003'])
            ->and($assets)->toBe('http://assets.example.org:8003')
            ->and(ConfigReader::load($machine->grid . '/OpenSim.ini', expand: false)['AssetService']['AssetServerURI'] ?? null)->toBeNull()
            ->and($default->status)->toBe(200)
            ->and(json_encode($saved->document))->not->toContain('c0nsole-s3cret');
    });

    test('gives null for a service on its default, an empty value too; an empty one sent is the default, never an empty key', function () {
        [$machine, $router] = provided_grid("[AssetService]\n    AssetServerURI = \"\"\n[GridService]\n    GridServerURI = \" \"\n");

        $read = $router->get('/grids/demo/settings/grid')->document['data']['attributes'];
        $saved = address_patch($router, 'grid', ['assetServerUri' => '', 'profileServiceUrl' => '']);
        $ini = ConfigReader::load($machine->grid . '/OpenSim.ini', expand: false);

        // Kept by the site as quotes only, as an empty value of a file
        $store = new W4OS\Engine\Config\ArraySettings();
        $store->set('AssetService', 'AssetServerURI', '""');
        $kept = (new W4OS\Engine\Api\Router(new W4OS\Engine\Api\Api($machine->environment->withSettings($store))))->get('/grids/demo/settings/grid')->document['data']['attributes'];

        expect([$read['assetServerUri'], $read['gridServerUri'], $read['profileServiceUrl']])->toBe([null, null, null])
            ->and($kept['assetServerUri'])->toBeNull()
            ->and($saved->status)->toBe(200)
            ->and([$saved->document['data']['attributes']['assetServerUri'], $saved->document['data']['attributes']['profileServiceUrl']])->toBe([null, null])
            ->and(array_key_exists('AssetServerURI', $ini['AssetService'] ?? []))->toBeFalse()
            ->and(array_key_exists('ProfileServiceURL', $ini['UserProfiles'] ?? []))->toBeFalse();
    });

    test('gives the addresses of the login service, none while each is the login URI; one left empty writes the login URI again, never nothing', function () {
        [$machine, $router] = provided_grid();
        $robust = $machine->grid . '/Robust.HG.ini';
        file_put_contents($robust, (string) file_get_contents($robust) . "\n[LoginService]\n    SRV_HomeURI = \"\${Const|BaseURL}:\${Const|PublicPort}\"\n    SRV_AssetServerURI = \"https://assets.example.org\"\n");

        $document = $router->get('/grids/demo/settings/grid')->document;
        $read = $document['data']['attributes'];
        $login = rtrim((string) W4OS\Engine\Models\Grid::find($machine->environment, 'demo')->loginUrl(), '/');
        $saved = address_patch($router, 'grid', ['srvAssetServerUri' => '', 'srvImServerUri' => 'https://im.example.org']);
        $ini = ConfigReader::load($robust, expand: false)['LoginService'];
        $entry = Settings::named('srvHomeUri');

        expect([$read['srvHomeUri'], $read['srvAssetServerUri'], $read['srvFriendsServerUri']])->toBe([null, 'https://assets.example.org', null])
            // The login URI of the grid shown in each field left empty, what it means
            ->and($login)->not->toBe('')
            ->and($document['meta']['placeholders'] ?? [])->toMatchArray(['srvHomeUri' => $login, 'srvGroupsServerUri' => $login])
            ->and($document['meta']['placeholders'] ?? [])->toHaveCount(7)
            ->and($saved->status)->toBe(200)
            ->and([$ini['SRV_AssetServerURI'] ?? null, $ini['SRV_HomeURI'] ?? null, $ini['SRV_IMServerURI'] ?? null])->toBe(['${Const|BaseURL}:${Const|PublicPort}', '${Const|BaseURL}:${Const|PublicPort}', 'https://im.example.org'])
            // Robust reads them: it restarts for them, the health names them by their setting
            ->and(array_column($saved->document['meta']['reminders'] ?? [], 'code'))->toContain('restart-robust')
            ->and([$entry['instance'], $entry['section'], $entry['key']])->toBe(['robust', 'LoginService', 'SRV_HomeURI']);
    });

    test('leaves out of the numbers what it says: the models and the accounts without email by default, the visitors too when asked', function () {
        $db = excluded_stats_database();
        $count = static fn(array $exclude): array => array_intersect_key(
            Stats::counts(static fn() => $db, STATS_NOW, $exclude, ['FirstName = :model_pattern OR LastName = :model_pattern', ['model_pattern' => 'Default']]) ?? [],
            ['members' => 1, 'active_members' => 1, 'members_in_world' => 1, 'active_users' => 1, 'total_users' => 1],
        );

        expect($count([]))->toBe(['members' => 4, 'active_members' => 3, 'members_in_world' => 3, 'active_users' => 4, 'total_users' => 4])
            ->and($count(['models', 'nomail']))->toBe(['members' => 2, 'active_members' => 1, 'members_in_world' => 1, 'active_users' => 2, 'total_users' => 2])
            ->and($count(['models', 'nomail', 'hypergrid']))->toBe(['members' => 2, 'active_members' => 1, 'members_in_world' => 1, 'active_users' => 1, 'total_users' => 1]);
    });
});

describe('The login URI in the grid info', function () {
    test('is shown as host:port, and written as the URL OpenSimulator says at get_grid_info, whatever form it is given in', function () {
        [$machine, $router] = provided_grid();
        $robust = $machine->grid . '/Robust.HG.ini';
        $machine->write($robust, file_get_contents($robust) . "\n[GridInfoService]\n    login = \"http://play.example.org:8002/\"\n");
        $read = static fn(): mixed => $router->get('/grids/demo/settings/gridinfo')->document['data']['attributes']['loginUri'] ?? null;
        $shown = $read();
        $written = [];
        foreach (['play.example.org:8012', 'http://play.example.org:8012/', 'hop://play.example.org:8012/Welcome/128/128/25'] as $given) {
            // Set, it is locked: changed with its unlock (LockedSettingsTest)
            $router->patch('/grids/demo/settings/gridinfo', ['data' => ['type' => 'settings', 'id' => 'gridinfo', 'attributes' => ['loginUri' => $given, 'unlock' => ['loginUri']]]]);
            $written[] = [ConfigReader::load($robust)['GridInfoService']['login'] ?? null, $read()];
        }
        $wrong = $router->patch('/grids/demo/settings/gridinfo', ['data' => ['type' => 'settings', 'id' => 'gridinfo', 'attributes' => ['loginUri' => 'not an address', 'unlock' => ['loginUri']]]]);

        expect($shown)
            ->toBe('play.example.org:8002')
            ->and($written)
            ->toBe(array_fill(0, 3, ['http://play.example.org:8012/', 'play.example.org:8012']))
            ->and($wrong->status)
            ->toBe(400);
    });
});
