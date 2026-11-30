<?php

declare(strict_types=1);

/**
 * The address of a service is always changed on its page (provided_grid() of ProvideChoicesTest): off, the whole address; on, the
 * path under the site (the guide, the prefix of the economy: currency.php and landtool.php are fixed under it), or under the helpers
 * for what the viewers and the simulators call (the search, the registration, the offline messages); the web assets under the site,
 * a tool of their own. The address
 * of another search is kept apart, so that it is not lost when Provide is switched.
 */

/** The PATCH of a page of the demo grid. */
function address_patch(W4OS\Engine\Api\Router $router, string $page, array $attributes): W4OS\Engine\Api\Response
{
    return $router->patch("/grids/demo/settings/$page", ['data' => ['type' => 'settings', 'id' => $page, 'attributes' => $attributes]]);
}

describe('The economy', function () {
    test('provided or not is said in the helpers, and read from there: the address alone never decides', function () {
        [$machine, $router] = provided_grid();
        $off = address_patch($router, 'economy', ['provide' => false, 'economyUrl' => 'https://play.example.org/money/']);
        $helpers = (string) file_get_contents($machine->grid . '/Helpers.ini');
        $on = address_patch($router, 'economy', ['provide' => true]);

        // An address of the site itself, run by another application: off, as said
        expect($off->status)->toBe(200)
            ->and($off->document['data']['attributes']['provide'])->toBeFalse()
            ->and($helpers)->toMatch('/EconomyProvided\s*=\s*false/')
            ->and($on->document['data']['attributes']['provide'])->toBeTrue()
            ->and((string) file_get_contents($machine->grid . '/Helpers.ini'))->toMatch('/EconomyProvided\s*=\s*true/');
    });
});

describe('The address of a service', function () {
    test('on, is a path under the site, or under the helpers for what the viewers and the simulators call', function () {
        [$machine, $router] = provided_grid();
        $bases = array_map(static fn(string $page): ?string => provided_fields($page)['path']['base'] ?? null, PROVIDED_PAGES);

        $search = address_patch($router, 'search', ['provide' => true, 'path' => 'search/query.php']);
        $economy = address_patch($router, 'economy', ['provide' => true, 'path' => '/money/']);

        // The web assets have no path of their own: their address is given in ways
        expect($bases)->toBe(['site', 'helpers', 'helpers', null])
            ->and($search->document['data']['attributes']['path'])->toBe('search/query.php')
            ->and(file_get_contents($machine->grid . '/OpenSim.ini'))->toContain('SearchURL = "https://play.example.org/helpers/search/query.php"')
            ->and($economy->document['data']['attributes']['path'])->toBe('money/')
            ->and(file_get_contents($machine->grid . '/Robust.HG.ini'))->toContain('${Const|WebURL}/money/');
    });

    test('read and written back, is the same address, also on the site out of the helpers', function () {
        // The register of the grid under another key, as the pages wrote it before under the name of the grid
        [$machine, $router] = provided_grid("[Search]\n    SearchURL = \"https://play.example.org/helpers/query.php\"\n[DataSnapshot]\n    DATA_SRV_OldName = \"https://play.example.org/helpers/register.php\"\n");
        // The helpers elsewhere on the site: where currency.php is, the economy's prefix
        $machine->write($machine->grid . '/Helpers.ini', "[Helpers]\n    HelpersURL = \"https://play.example.org/economy\"\n");

        $read = $router->get('/grids/demo/settings/search')->document['data']['attributes'];
        $written = address_patch($router, 'search', array_intersect_key($read, array_flip(['provide', 'path', 'registerPath', 'include2do', 'registers'])));
        $ini = file_get_contents($machine->grid . '/OpenSim.ini');

        expect([$read['provide'], $read['path'], $read['registerPath'], $read['registers']])->toBe([true, '/helpers/query.php', '/helpers/register.php', []])
            ->and($written->status)->toBe(200)
            ->and($written->document['data']['attributes']['path'])->toBe('/helpers/query.php')
            ->and($ini)->toContain('SearchURL = "https://play.example.org/helpers/query.php"')
            // Once, under the key of its nick, the one the search preset lays in the master of the simulators; the other left commented
            ->and(preg_match_all('#^\s*DATA_SRV_\w+ = "https://play.example.org/helpers/register.php"#m', $ini))->toBe(1)
            ->and($ini)->toContain('DATA_SRV_demo = "https://play.example.org/helpers/register.php"')
            ->and($ini)->toContain(';DATA_SRV_OldName')
            ->and($ini)->not->toContain('/economy/');
    });

    test('of another search engine is kept apart, 2do.directory by default, and not lost when Provide is switched', function () {
        [$machine, $router] = provided_grid();
        $fields = provided_fields('search');

        $default = $router->get('/grids/demo/settings/search')->document['data']['attributes'];
        $off = address_patch($router, 'search', ['provide' => false, 'searchExternalUrl' => 'https://search.example.org/query.php', 'registers' => ['https://search.example.org/register.php']]);
        $offIni = file_get_contents($machine->grid . '/OpenSim.ini');
        $on = address_patch($router, 'search', ['provide' => true, 'registers' => ['http://2do.directory/helpers/register.php', 'https://search.example.org/register.php']]);
        $onIni = file_get_contents($machine->grid . '/OpenSim.ini');

        expect([$fields['searchExternalUrl']['condition'], $fields['registerPath']['condition']])->toBe([['provide' => [false]], ['provide' => [true]]])
            ->and($fields['registers'])->toMatchArray(['type' => 'url', 'multiple' => true])
            ->and($fields['registers'])->not->toHaveKey('condition')
            ->and($fields['registerPath']['base'])->toBe('helpers')
            ->and(array_keys($fields))->not->toContain('searchUrl')->not->toContain('dataServices')->not->toContain('registerExternalUrl')
            // 2do.directory, recommended, by its box; the list the other search engines
            ->and([$default['searchExternalUrl'], $default['include2do'], $default['registers']])->toBe(['http://2do.directory/helpers/query.php', true, []])
            ->and($off->status)->toBe(200)
            ->and($offIni)->toContain('SearchURL = "https://search.example.org/query.php"')->toContain('DATA_SRV_SearchExampleOrg = "https://search.example.org/register.php"')
            ->and($on->document['data']['attributes'])->toMatchArray(['provide' => true, 'searchExternalUrl' => 'https://search.example.org/query.php'])
            ->and([$on->document['data']['attributes']['include2do'], $on->document['data']['attributes']['registers']])->toBe([true, ['https://search.example.org/register.php']])
            ->and($onIni)->toContain('SearchURL = "https://play.example.org/helpers/query')->toContain('= "https://play.example.org/helpers/register')
            ->and($onIni)->toContain('DATA_SRV_2do = "http://2do.directory/helpers/register.php"');
    });

    test('of the web search is the page people search in, apart from what the simulators call, given at login and by get_grid_info', function () {
        [$machine, $router] = provided_grid();
        $fields = provided_fields('search');
        $info = provided_fields('gridinfo');

        $done = address_patch($router, 'gridinfo', ['webSearchUrl' => 'https://play.example.org/search/']);
        $robust = file_get_contents($machine->grid . '/Robust.HG.ini');

        // Chosen in the grid info, shown on the page of the search beside the address the simulators call
        expect($info['webSearchUrl'])->toMatchArray(['label' => 'web_search_url', 'description' => ['web_search_help']])
            ->and($fields['webSearchUrl'])->toMatchArray(['readOnly' => true])
            ->and(W4OS\Engine\I18n\Catalog::MESSAGES[$fields['path']['tip']])->toBe('Used directly by the simulators')
            // A tip that says the label again is none
            ->and(W4OS\Engine\I18n\Catalog::MESSAGES)->not->toHaveKey('tip_web_search')
            ->and($done->status)->toBe(200)
            ->and($robust)->toContain('[LoginService]')->toContain('SearchURL = "${Const|WebURL}/search/"')->toContain('search = "${Const|WebURL}/search/"');
    });

    test('of the web search is set whatever Provide: the search not provided, saved without one, gets the page of 2do.directory', function () {
        [, $router] = provided_grid();
        $web = static fn(): string => (string) ($router->get('/grids/demo/settings/search')->document['data']['attributes']['webSearchUrl']['url'] ?? '');

        // Provided: an empty web search stays empty, the viewers keep their own
        address_patch($router, 'search', ['provide' => true]);
        address_patch($router, 'gridinfo', ['webSearchUrl' => '']);
        $provided = $web();
        address_patch($router, 'search', ['provide' => false]);
        $shared = $web();
        // One typed is kept, provided or not
        address_patch($router, 'gridinfo', ['webSearchUrl' => 'https://play.example.org/find']);

        expect($provided)->toBe('')
            ->and($shared)->toBe(W4OS\Engine\Models\Grid::SHARED_WEB_SEARCH)
            ->and($web())->toBe('https://play.example.org/find');
    });

    test('shows the lines of the files for what is chosen, once', function () {
        [, $router] = provided_grid();

        $snippets = $router->get('/grids/demo/settings/search')->document['meta']['snippets'] ?? [];

        $opensim = array_column($snippets, 'text', 'file')['OpenSim.ini'] ?? '';

        expect(array_count_values(array_column($snippets, 'file'))['OpenSim.ini'] ?? 0)->toBe(1)
            ->and(substr_count($opensim, 'SearchURL'))->toBe(1)
            // Its own register once, and 2do.directory's
            ->and(substr_count($opensim, 'DATA_SRV_demo'))->toBe(1)
            ->and(substr_count($opensim, 'DATA_SRV_2do'))->toBe(1);
    });
});

describe('The path of a service', function () {
    test('never starts with a slash: the slash ends its base, the part that is not changed (meta.service.prefix)', function () {
        [, $router] = provided_grid();
        $read = static fn(string $page): array => $router->get("/grids/demo/settings/$page")->document;

        $paths = array_map(static fn(string $page): string => (string) $read($page)['data']['attributes']['path'], PROVIDED_PAGES);
        $prefixes = array_map(static fn(string $page): string => (string) ($read($page)['meta']['service']['prefix'] ?? ''), PROVIDED_PAGES);
        $saved = address_patch($router, 'economy', ['provide' => true, 'path' => '/places/economy'])->document['data']['attributes']['path'];

        expect(array_filter($paths, static fn(string $path): bool => str_starts_with($path, '/')))->toBe([])
            ->and($paths[0])->toBe('helpers/')
            ->and($prefixes)->toBe(['https://play.example.org/', 'https://play.example.org/helpers/', 'https://play.example.org/helpers/', 'https://play.example.org/'])
            ->and($saved)->toBe('places/economy');
    });
});

describe('The address of the destination guide and of the web assets', function () {
    test('is a field given in ways, as the one of a page for people: the helpers first and offered, no Provide nor path', function () {
        $guide = provided_fields('guide');
        $info = provided_fields('gridinfo');
        $assets = provided_fields('assets');

        // The guide: chosen in the grid info, its page its value and its default source, no Provide (its way says who serves it)
        expect(array_keys($guide))->toBe(['destinationGuide', 'guideSource'])
            ->and($info['destinationGuide'])->toMatchArray(['type' => 'web-address', 'helpersPath' => 'guide', 'defaultWay' => 'helpers',
                'ways' => ['helpers' => 'web_address_helpers', 'page' => 'web_address_page', 'url' => 'web_address_url'], 'settings' => ['part' => ['kind' => 'settings', 'group' => 'guide'], 'title' => 'settings_guide']])
            ->and($guide['destinationGuide'])->toMatchArray(['type' => 'value', 'readOnly' => true, 'place' => ['part' => ['kind' => 'settings', 'group' => 'gridinfo'], 'field' => 'destinationGuide', 'title' => 'group_grid_info']])
            // Its source shown whatever the way: a block of the guide shows it on any page
            ->and($guide['guideSource'])->not->toHaveKey('condition')
            // The web assets are no page of a site: the helpers, or the address of another server
            ->and(array_keys($assets))->toBe(['assetsUrl'])
            ->and($assets['assetsUrl'])->toMatchArray(['type' => 'web-address', 'helpersPath' => 'assets', 'defaultWay' => 'helpers', 'label' => 'assets_url',
                'ways' => ['helpers' => 'web_address_helpers', 'url' => 'web_address_url']]);
    });

    test('is saved in each of its ways, read back the same, and written in the config of the grid', function () {
        [$machine, $router] = provided_grid();
        $read = static fn(string $page, string $name): array => $router->get("/grids/demo/settings/$page")->document['data']['attributes'][$name];
        $robust = static fn(): string => (string) file_get_contents($machine->grid . '/Robust.HG.ini');
        $helpers = static fn(): string => (string) file_get_contents($machine->grid . '/Helpers.ini');
        $base = 'https://play.example.org/helpers/';

        // Not set: no way, the path the helpers have for it; sent back as it is read, nothing is set
        $none = $read('gridinfo', 'destinationGuide');
        $back = address_patch($router, 'gridinfo', ['destinationGuide' => $none]);
        $unset = $robust();

        // The guide: the helpers at their path, at another one, a page of the site, another server
        $own = address_patch($router, 'gridinfo', ['destinationGuide' => ['way' => 'helpers', 'path' => '']]);
        $first = [$read('gridinfo', 'destinationGuide'), $robust()];
        address_patch($router, 'gridinfo', ['destinationGuide' => ['way' => 'helpers', 'path' => '/places/']]);
        $second = [$read('gridinfo', 'destinationGuide'), $robust()];
        $page = address_patch($router, 'gridinfo', ['destinationGuide' => ['way' => 'page', 'url' => 'https://play.example.org/visit/guide']]);
        $third = [$read('gridinfo', 'destinationGuide'), $robust()];
        $custom = address_patch($router, 'gridinfo', ['destinationGuide' => ['way' => 'url', 'url' => 'https://other.example.org/guide']]);
        $fourth = [$read('gridinfo', 'destinationGuide'), $robust()];

        expect($none)->toBe(['way' => '', 'url' => '', 'path' => 'guide', 'base' => $base])
            ->and($back->status)->toBe(200)
            ->and($unset)->not->toContain('DestinationGuide = "')
            ->and([$own->status, $page->status, $custom->status])->toBe([200, 200, 200])
            ->and($first[0])->toBe(['way' => 'helpers', 'url' => $base . 'guide', 'path' => 'guide', 'base' => $base])
            ->and($first[1])->toContain('DestinationGuide = "${Const|WebURL}/helpers/guide"')
            ->and($second[0])->toBe(['way' => 'helpers', 'url' => $base . 'places', 'path' => 'places', 'base' => $base])
            ->and($second[1])->toContain('DestinationGuide = "${Const|WebURL}/helpers/places"')
            ->and($third[0])->toBe(['way' => 'page', 'url' => 'https://play.example.org/visit/guide', 'path' => 'guide', 'base' => $base])
            ->and($third[1])->toContain('DestinationGuide = "${Const|WebURL}/visit/guide"')
            ->and($fourth[0])->toBe(['way' => 'url', 'url' => 'https://other.example.org/guide', 'path' => 'guide', 'base' => $base])
            ->and($fourth[1])->toContain('DestinationGuide = "https://other.example.org/guide"');

        // The web assets: the helpers at their path, at another one, another server; an address of the site out of the helpers is one too
        address_patch($router, 'assets', ['assetsUrl' => ['way' => 'helpers']]);
        $default = [$read('assets', 'assetsUrl'), $helpers()];
        address_patch($router, 'assets', ['assetsUrl' => ['way' => 'helpers', 'path' => 'pictures']]);
        $moved = [$read('assets', 'assetsUrl'), $helpers()];
        address_patch($router, 'assets', ['assetsUrl' => ['way' => 'url', 'url' => 'https://play.example.org/assets']]);
        $site = $read('assets', 'assetsUrl');
        address_patch($router, 'assets', ['assetsUrl' => ['way' => 'url', 'url' => 'https://assets.example.org/a']]);
        $elsewhere = [$read('assets', 'assetsUrl'), $helpers()];

        expect($default[0])->toBe(['way' => 'helpers', 'url' => $base . 'assets', 'path' => 'assets', 'base' => $base])
            ->and($default[1])->toContain('AssetsURL = "https://play.example.org/helpers/assets"')
            ->and($moved[0])->toBe(['way' => 'helpers', 'url' => $base . 'pictures', 'path' => 'pictures', 'base' => $base])
            ->and($moved[1])->toContain('AssetsURL = "https://play.example.org/helpers/pictures"')
            ->and($site)->toBe(['way' => 'url', 'url' => 'https://play.example.org/assets', 'path' => 'assets', 'base' => $base])
            ->and($elsewhere[0])->toBe(['way' => 'url', 'url' => 'https://assets.example.org/a', 'path' => 'assets', 'base' => $base])
            ->and($elsewhere[1])->toContain('AssetsURL = "https://assets.example.org/a"');
    });

    test('is refused when its way cannot give one, and still taken as it was given before', function () {
        [$machine, $router] = provided_grid();
        $status = static fn(string $page, array $attributes): int => address_patch($router, $page, $attributes)->status;

        // The web assets are no page; a way that is not one; a path that is not one
        expect($status('assets', ['assetsUrl' => ['way' => 'page', 'url' => 'https://play.example.org/assets']]))->toBe(400)
            ->and($status('gridinfo', ['destinationGuide' => ['way' => 'somewhere', 'url' => 'https://play.example.org/guide']]))->toBe(400)
            ->and($status('gridinfo', ['destinationGuide' => ['way' => 'helpers', 'path' => 'https://other.example.org/x']]))->toBe(400)
            // Empty, none: as every address of the grid info
            ->and($status('gridinfo', ['destinationGuide' => ['way' => 'url', 'url' => '']]))->toBe(200)
            // Chosen in the grid info only: its page has no Provide nor path, and refuses its address changed there
            ->and($status('guide', ['provide' => true, 'path' => '/places/guide']))->toBe(400)
            ->and($status('guide', ['destinationGuide' => ['way' => 'url', 'url' => 'https://other.example.org/guide']]))->toBe(400)
            // As a site of before sends it: a plain address
            ->and($status('gridinfo', ['destinationGuide' => 'https://play.example.org/places/guide']))->toBe(200)
            ->and($router->get('/grids/demo/settings/guide')->document['data']['attributes']['destinationGuide'])->toMatchArray(['way' => 'page', 'url' => 'https://play.example.org/places/guide'])
            ->and($status('assets', ['assetsUrl' => 'https://assets.example.org/a']))->toBe(200)
            ->and($router->get('/grids/demo/settings/assets')->document['data']['attributes']['assetsUrl'])->toMatchArray(['way' => 'url', 'url' => 'https://assets.example.org/a']);
    });
});
