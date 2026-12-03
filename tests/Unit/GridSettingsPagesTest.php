<?php

declare(strict_types=1);

/**
 * The settings pages of the services of a grid, as w4os-wp has them (Economy, Search Engine, Destinations Guide, Offline Messages,
 * Web Assets Server), made from the registry of the settings: each setting in its own file, what the options of the grid set shown
 * and not changed here, the secrets never said.
 */

use W4OS\Engine\Api\Api;
use W4OS\Engine\Api\Router;
use W4OS\Engine\Config\ConfigReader;
use W4OS\Engine\Config\Settings;
use W4OS\Engine\I18n\Catalog;
use W4OS\Engine\Models\GridSettings;
use W4OS\Engine\Testing\Machine;

/** @return array{0:Machine,1:Closure(string,array<string,mixed>):W4OS\Engine\Api\Response,2:Closure(string):W4OS\Engine\Api\Response} */
function settings_pages(): array
{
    $machine = new Machine();
    $router = new Router(new Api($machine->environment));
    $patch = static fn(string $page, array $attributes) => $router->patch("/grids/demo/settings/$page", ['data' => ['type' => 'settings', 'id' => $page, 'attributes' => $attributes]]);
    $get = static fn(string $page) => $router->get("/grids/demo/settings/$page");

    return [$machine, $patch, $get];
}

describe('The settings pages of the services', function () {
    test('are the ones of w4os-wp, in its words, beside the avatar models', function () {
        $pages = ['economy', 'search', 'guide', 'offline', 'assets'];
        $fields = static fn(string $page): array => array_column(GridSettings::form($page)['fields'], 'name');
        $en = static fn(string $key): ?string => Catalog::MESSAGES[$key] ?? null;
        $fr = Catalog::messages('fr_FR');

        // The splash page after them: a page for people, no helper to provide; then the map, under the regions of a site (MapSettingsTest), and the web map, among the services (WebMapTest)
        expect(GridSettings::groups())
            ->toBe(['grid', 'models', 'avatars', ...$pages, 'splash', 'gridinfo', 'map', 'webmap'])
            ->and(array_map(static fn(string $page): ?string => $en(GridSettings::form($page)['title']), $pages))
            ->toBe(['Economy Settings', 'Search Engine Settings', 'Destinations Guide Settings', 'Offline Messages Settings', 'Web Assets Server'])
            ->and(array_map($fields, $pages))
            ->toBe([
                // In the order of w4os-wp (GridSettingsW4osTest)
                ['provide', 'path', 'economyUrl', 'economyModule', 'moneyServerWarning', 'currencySymbol', 'moneyDatabase', 'moneyBanker', 'gloebitEnvironment', 'gloebitKey', 'gloebitSecret', 'gloebitOwnerName', 'gloebitOwnerEmail', 'gloebitDatabase', 'currencyRate', 'gloebitConfiguration', 'moneyScriptKey', 'podexMessage', 'podexUrl'],
                ['provide', 'searchDatabase', 'path', 'searchExternalUrl', 'registerPath', 'include2do', 'registers', 'webSearchUrl', 'eventsUrl'],
                ['destinationGuide', 'guideSource'],
                ['provide', 'offlineModule', 'path', 'offlineDatabase', 'mailSender'],
                ['assetsUrl'],
            ])
            ->and(array_map(static fn(array $field): ?string => $en($field['label']), GridSettings::form('economy')['fields']))
            ->toBe(['Provide Economy Helper', 'Economy Helper URI', 'Economy Helper URI', 'Economy Module', 'Security', 'Currency Symbol', 'Economy Database', 'Banker Avatar', 'Gloebit Environment', 'Gloebit App Key', 'Gloebit App Secret', 'Banker Name', 'Banker Email', 'Economy Database', 'Currency Conversion Rate', 'Gloebit Configuration', 'Money Script Access Key', 'Podex Redirect Message', 'Exchange Teleport URL'])
            // The translations of w4os-wp
            ->and([$fr['settings_economy'], $fr['setting_currency_rate'], $fr['setting_search_database'], $fr['setting_events_url'], $fr['setting_mail_sender'], $fr['setting_assets_url']])
            ->toBe(["Réglages de l'économie", 'Taux de conversion des devises', 'Base de données du moteur de recherche', "URL du serveur d'événements", "Adresse e-mail de l'expéditeur", 'URL du serveur de ressources web']);
    });

    test('give their short label for a menu and the message once saved, in the words of w4os-wp and WordPress', function () {
        $en = Catalog::MESSAGES;
        $fr = Catalog::messages('fr_FR');
        $forms = array_map(static fn(string $page): array => GridSettings::form($page), GridSettings::groups());

        expect(array_map(static fn(array $form): string => $en[$form['menu']], $forms))
            ->toBe(['Grid', 'Avatar Models', 'Avatar Settings', 'Economy', 'Search Engine', 'Destination Guide', 'Offline Messages', 'Web Assets', 'Splash page', 'Grid Info', 'Map', 'Map'])
            ->and(array_unique(array_column($forms, 'saved')))
            ->toBe(['settings_saved'])
            ->and([$en['settings_saved'], $fr['settings_saved'], $fr[$forms[4]['menu']]])
            ->toBe(['Settings saved.', 'Réglages enregistrés.', 'Moteur de recherche']);
        foreach (Catalog::LOCALES as $language) {
            // A label that waits for its translation is said in English until then
            expect(Catalog::messages($language))->toHaveKeys(['settings_saved', ...array_diff(array_column($forms, 'menu'), Catalog::PENDING)]);
        }
    });

    test('describe their fields in the standard format: a database by its parts, a secret, a choice shown only for the module that needs it', function () {
        $economy = array_column(GridSettings::form('economy')['fields'], null, 'name');
        $search = array_column(GridSettings::form('search')['fields'], null, 'name');

        expect($search['searchDatabase'])
            ->toMatchArray(['type' => 'connection-string'])
            ->and(array_column($search['searchDatabase']['fields'], 'name'))
            ->toBe(['host', 'port', 'database', 'user', 'password'])
            ->and($economy['moneyScriptKey'])
            ->toMatchArray(['type' => 'secret', 'condition' => ['provide' => [true], 'economyModule' => ['DTLNSLMoneyModule', 'Podex']]])
            ->and($economy['currencyRate'])
            ->toMatchArray(['type' => 'number', 'description' => 'setting_currency_rate_help'])
            // What w4os-wp shows in them empty: the message the helpers take, the address of an example
            ->and([$economy['podexMessage']['default'], $economy['podexUrl']['example'], $economy['podexUrl']['required'] ?? false])
            ->toBe(['Please use our terminals in-world to proceed. Click OK to teleport to Podex Exchange area.', 'secondlife://Podex Exchange/128/128/21', true])
            ->and($economy['economyModule']['type'])->toBe('select')
            ->and(array_keys($economy['economyModule']['options']))
            ->toBe(['BetaGridLikeMoneyModule', 'DTLNSLMoneyModule', 'Gloebit', 'Podex'])
            // Where each is kept stays the engine's
            ->and(array_merge(...array_map(static fn(string $page): array => GridSettings::form($page)['fields'], GridSettings::groups())))
            ->each->not->toHaveKeys(['section', 'key', 'instance', 'admin', 'readers']);
    });

    test('show what the options of the grid set, and change it here', function () {
        [$machine, $patch, $get] = settings_pages();
        $machine->write($machine->grid . '/OpenSim.ini', "[Search]\n    SearchURL = \"https://play.example.org/helpers/query.php\"\n[DataSnapshot]\n    DATA_SRV_demo = \"https://play.example.org/helpers/register.php\"\n    DATA_SRV_2do = \"https://2do.directory/helpers/register.php\"\n[Economy]\n    economymodule = Gloebit\n");

        $search = $get('search')->document['data']['attributes'];

        expect($search)
            ->toMatchArray(['provide' => false, 'searchExternalUrl' => 'https://play.example.org/helpers/query.php', 'include2do' => true, 'registers' => [], 'eventsUrl' => 'https://2do.directory/events'])
            ->and($get('economy')->document['data']['attributes']['economyModule'])
            ->toBe('Gloebit')
            // The address of the search is the one of Provide (its page); the module of the economy is chosen here too
            ->and([$patch('economy', ['economyModule' => 'DTLNSLMoneyModule'])->status, $patch('search', ['provide' => false, 'searchExternalUrl' => 'https://x.example.org/q.php'])->status])
            ->toBe([200, 200])
            // A form sends back what it shows, never a field it shows read only (the web search, chosen in the grid info)
            ->and($patch('search', array_diff_key($search, ['webSearchUrl' => 1]) + ['eventsUrl' => 'https://events.example.org'])->status)
            ->toBe(200);
    });

    test('write each setting in its own file: Robust, the helpers, the money server', function () {
        [$machine, $patch] = settings_pages();

        $done = $patch('economy', ['economyUrl' => 'https://play.example.org/helpers/', 'currencyRate' => '5.5', 'moneyScriptKey' => 'k3y-s3cret']);
        $robust = ConfigReader::load($machine->grid . '/Robust.HG.ini', expand: false);
        $helpers = ConfigReader::load($machine->grid . '/Helpers.ini', expand: false);
        $money = ConfigReader::load($machine->grid . '/MoneyServer.ini', expand: false);

        expect($done->status)
            ->toBe(200)
            ->and([$robust['GridInfoService']['economy'] ?? null, $helpers['Helpers']['CurrencyRate'] ?? null, $money['MoneyServer']['MoneyScriptAccessKey'] ?? null])
            ->toBe(['https://play.example.org/helpers/', '5.5', 'k3y-s3cret'])
            ->and($done->document['data']['attributes'])
            ->toMatchArray(['economyUrl' => 'https://play.example.org/helpers/', 'currencyRate' => 5.5, 'moneyScriptKey' => Settings::MASK])
            ->and(json_encode($done->document))
            ->not->toContain('k3y-s3cret');

        // The mask given back keeps the secret
        $patch('economy', ['moneyScriptKey' => Settings::MASK, 'podexMessage' => 'Go to the exchange']);

        expect(ConfigReader::load($machine->grid . '/MoneyServer.ini', expand: false)['MoneyServer']['MoneyScriptAccessKey'] ?? null)->toBe('k3y-s3cret');
    });

    test('keep a database by its parts, its password never said, kept when its mask comes back', function () {
        [$machine, $patch, $get] = settings_pages();

        $patch('search', ['searchDatabase' => ['host' => 'db.example.org', 'port' => 3307, 'database' => 'ossearch', 'user' => 'opensim', 'password' => 'pa55']]);
        $read = $get('search')->document['data']['attributes']['searchDatabase'];
        $patch('search', ['searchDatabase' => ['database' => 'search2'] + $read]);
        $written = ConfigReader::load($machine->grid . '/Helpers.ini', expand: false)['Helpers']['SearchConnectionString'] ?? null;

        expect($read)
            ->toMatchArray(['host' => 'db.example.org', 'port' => 3307, 'database' => 'ossearch', 'user' => 'opensim', 'password' => Settings::MASK])
            ->and($written)
            ->toBe('Data Source=db.example.org;Port=3307;Database=search2;User ID=opensim;Password=pa55;');
    });

    test('refuse what a field does not take', function () {
        [, $patch] = settings_pages();

        expect([
            $patch('economy', ['currencyRate' => 'cheap'])->status,
            $patch('offline', ['mailSender' => 'nobody'])->status,
            $patch('assets', ['assetsUrl' => 'not an address'])->status,
            $patch('guide', ['nothing' => 'x'])->status,
            $patch('assets', ['assetsUrl' => 'https://assets.example.org/a'])->status,
        ])->toBe([400, 400, 400, 400, 200]);
    });
});
