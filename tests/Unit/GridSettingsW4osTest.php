<?php

declare(strict_types=1);

/**
 * The settings pages of the services, ported from w4os-wp's v2 pages (v2/class-helpers-economy.php, -search.php, class-w4os-guide.php,
 * -offline.php, -assets.php): their fields in its order, its labels and help, its conditions, its placeholders, its sidebar as the
 * help of the page, the ini lines each shows, made by the engine for the grid (never a secret).
 */

use W4OS\Engine\Api\Api;
use W4OS\Engine\Api\Router;
use W4OS\Engine\I18n\Catalog;
use W4OS\Engine\Models\GridSettings;
use W4OS\Engine\Testing\Machine;

/** @return list<string> the names of the fields of a page, in their order */
function page_fields(string $page): array
{
    return array_column(GridSettings::form($page)['fields'], 'name');
}

/** @return array<string,array<string,mixed>> the fields of a page by name */
function page_field(string $page): array
{
    return array_column(GridSettings::form($page)['fields'], null, 'name');
}

/** @param list<string>|string $keys @return list<string> their English texts */
function english(array|string $keys): array
{
    return array_map(static fn(string $key): string => Catalog::MESSAGES[$key] ?? "($key)", (array) $keys);
}

describe('The pages of the services, as w4os-wp', function () {
    test('have its fields in its order', function () {
        expect(page_fields('economy'))->toBe(['provide', 'path', 'economyUrl', 'economyModule', 'moneyServerWarning', 'currencySymbol', 'moneyDatabase', 'moneyBanker', 'gloebitEnvironment', 'gloebitKey', 'gloebitSecret', 'gloebitOwnerName', 'gloebitOwnerEmail', 'gloebitDatabase', 'currencyRate', 'gloebitConfiguration', 'moneyScriptKey', 'podexMessage', 'podexUrl'])
            ->and(page_fields('search'))->toBe(['provide', 'searchDatabase', 'path', 'searchExternalUrl', 'registerPath', 'include2do', 'registers', 'webSearchUrl', 'eventsUrl'])
            ->and(page_fields('guide'))->toBe(['destinationGuide', 'guideSource'])
            ->and(page_fields('offline'))->toBe(['provide', 'offlineModule', 'path', 'offlineDatabase', 'mailSender'])
            ->and(page_fields('assets'))->toBe(['assetsUrl']);
    });

    test('in its words: the labels, the help in points, the sidebar as the help of the page', function () {
        $economy = page_field('economy');
        $search = page_field('search');
        $guide = page_field('guide');
        $offline = page_field('offline');

        expect(english([$economy['path']['label'], $economy['moneyScriptKey']['label'], $economy['gloebitConfiguration']['label'], $search['path']['label'], $search['registerPath']['label'], $guide['destinationGuide']['label'], $offline['path']['label']]))
            ->toBe(['Economy Helper URI', 'Money Script Access Key', 'Gloebit Configuration', 'Search Engine URL', 'Search Register URL', 'Destinations Guide URL', 'Offline Messages Helper'])
            // The engine writes the address where it belongs: no description that tells to set it elsewhere
            ->and($economy['path'])->not->toHaveKey('description')
            ->and(english($search['path']['description'])[0])->toBe('URL of the search engine used by the viewer to provide search results (without arguments).')
            ->and(english($search['registerPath']['description']))->toBe(['Data service, used to register regions, objects or land for sale.'])
            ->and($search['registers'])->not->toHaveKey('description')
            ->and(count($guide['guideSource']['description']) + count(GridSettings::form('guide')['description']))->toBe(3)
            ->and(english(GridSettings::form('offline')['description']))->toBe(['Honor "Email me IMs when I\'m offline" viewer option.', 'OpenSimulator core offline messages module doesn\'t handle e-mail forwarding option available in the viewer settings.'])
            // Each page of a service says what it is in one sentence, at its top; the points of its help are apart
            ->and(english([GridSettings::form('economy')['intro']]))->toBe(['Economy helpers are additional scripts needed if you implement economy on your grid (with real or fake currency).'])
            ->and(english([GridSettings::form('guide')['intro']]))->toBe(['Destinations guide is a Viewer 3 feature, providing a window with places suggestions.'])
            ->and(english([GridSettings::form('offline')['intro']]))->toBe(['Handling of Instant Messages sent to an offline avatar.'])
            ->and(array_map(static fn(string $page): bool => isset(GridSettings::form($page)['intro']), ['economy', 'search', 'guide', 'offline', 'assets']))->toBe([true, true, true, true, true])
            ->and(GridSettings::form('economy')['description'])->not->toContain(GridSettings::form('economy')['intro'])
            ->and(GridSettings::form('assets'))->not->toHaveKey('description')
            // The search: providing it is not only for a grid alone, registering elsewhere goes with it
            ->and(GridSettings::form('search')['description'])->toBe(['search_help_local', 'search_help_external', 'search_help_both', 'search_help_module', 'search_help_binary'])
            ->and(implode(' ', english(GridSettings::form('search')['description'])))->not->toContain('only local')->not->toContain('private grids')
            ->and($offline['provide'])->not->toHaveKey('description');
    });

    test('with its conditions, its defaults and examples, what it requires', function () {
        $economy = page_field('economy');
        $guide = page_field('guide');
        $offline = page_field('offline');
        $search = page_field('search');

        expect($economy['currencyRate']['condition'])->toBe(['provide' => [true], 'economyModule' => ['BetaGridLikeMoneyModule', 'DTLNSLMoneyModule', 'Podex']])
            ->and($economy['currencyRate']['default'])->toBe(10.0)
            ->and($economy['gloebitConfiguration'])->toMatchArray(['type' => 'note', 'condition' => ['provide' => [true], 'economyModule' => ['Gloebit']]])
            // Left empty, it is the guide of 2do.directory: not required
            ->and($guide['guideSource'])->not->toHaveKey('required')
            ->and($offline['mailSender'])->toMatchArray(['type' => 'email', 'required' => true, 'example' => 'no-reply@example.org'])
            ->and($search['eventsUrl']['default'])->toBe('https://2do.directory/events')
            // The web search page is shown whatever Provide, chosen in the grid info: the one of 2do.directory as its example there
            ->and($search['webSearchUrl'])->not->toHaveKey('condition')
            ->and($search['webSearchUrl']['readOnly'] ?? false)->toBeTrue()
            ->and(page_field('gridinfo')['webSearchUrl']['example'])->toBe('https://2do.directory/charm/search')
            ->and($search['eventsUrl']['condition'])->toBe(['provide' => [true]])
            // The web assets: their address in ways, the helpers offered first; nothing to require, the helpers have them
            ->and(page_field('assets')['assetsUrl'])->toMatchArray(['type' => 'web-address', 'defaultWay' => 'helpers', 'example' => 'https://example.org/assets'])
            ->and(page_field('assets')['assetsUrl'])->not->toHaveKey('condition');
    });
});

describe('The ini lines of the pages', function () {
    test('are one block for each file at the end of the page, for the values chosen, never with a secret', function () {
        $machine = new Machine();
        $machine->write($machine->grid . '/Robust.HG.ini', file_get_contents($machine->grid . '/Robust.HG.ini') . "\n[Const]\n    WebURL = \"https://play.example.org\"\n[GridInfoService]\n    economy = \"https://play.example.org/helpers/\"\n");
        $machine->write($machine->grid . '/MoneyServer.ini', "[MoneyServer]\n    MoneyScriptAccessKey = \"k3y-s3cret\"\n");
        $machine->write($machine->grid . '/OpenSim.ini', "[Economy]\n    economymodule = DTLNSLMoneyModule\n");
        $router = new Router(new Api($machine->environment));
        $blocks = static fn(string $page): array => array_column($router->get("/grids/demo/settings/$page")->document['meta']['snippets'] ?? [], 'text', 'file');

        $economy = $blocks('economy');
        $search = $blocks('search');

        // One block for each file, the file named once; the lines of the module chosen only
        expect(array_keys($economy))->toBe(['Robust.HG.ini', 'OpenSim.ini', 'MoneyServer.ini', 'Helpers.ini'])
            ->and($economy['Robust.HG.ini'])->toContain("[GridInfoService]\n    economy = https://play.example.org/helpers/")
            ->and($economy['OpenSim.ini'])->toContain('economymodule = DTLNSLMoneyModule')->not->toContain('Gloebit')
            ->and($economy['MoneyServer.ini'])->toContain('EnableScriptSendMoney = true')->toContain('MoneyScriptAccessKey = (your key)')->toContain('[MySql]')
            ->and($economy['Helpers.ini'])->toContain('CurrencyRate = ')
            ->and(json_encode($economy))->not->toContain('k3y-s3cret')
            ->and(array_keys($search))->toBe(['OpenSim.ini', 'Helpers.ini'])
            ->and($search['OpenSim.ini'])->toContain("[Search]\n    Module = OpenSimSearch")->toContain('index_sims = true')->toContain('DATA_SRV_')
            ->and($blocks('guide'))->toHaveKeys(['Robust.HG.ini', 'Helpers.ini'])
            ->and($blocks('guide')['Robust.HG.ini'])->toContain('DestinationGuide = ')
            ->and($router->get('/grids/demo/settings/guide')->document['meta']['examples'][0]['text'])->toContain('Display Name|yourgrid.org:8002/Region Name')
            // The offline messages kept by Robust by default (V2)
            ->and($blocks('offline')['OpenSim.ini'])->toContain('OfflineMessageModule = "Offline Message Module V2"');
    });
});
