<?php

declare(strict_types=1);

/**
 * The address of a page of the grid for people (its profiles, its splash, its web search), set in three ways in the grid info:
 * a page of the site, the helpers and a path under their base, or the whole address of another server (provided_grid() of
 * ProvideChoicesTest, address_patch() of ProvideAddressesTest).
 */

use W4OS\Engine\Api\Contract;
use W4OS\Engine\Config\ConfigReader;
use W4OS\Engine\I18n\Catalog;
use W4OS\Engine\Models\Grid;
use W4OS\Engine\Models\GridSettings;
use W4OS\Engine\Provisioning\Web\SitePages;
use W4OS\Engine\Testing\Machine;

describe('The address of a page of the grid', function () {
    test('is a field of its own type, which says its three ways, the path the helpers have for it, and the tag of a profile', function () {
        $grid = array_column(GridSettings::form('grid')['fields'], null, 'name');
        $info = array_column(GridSettings::form('gridinfo')['fields'], null, 'name');
        $search = array_column(GridSettings::form('search')['fields'], null, 'name');
        $splash = array_column(GridSettings::form('splash')['fields'], null, 'name');
        $avatars = array_column(GridSettings::form('avatars')['fields'], null, 'name');
        $ways = ['helpers' => 'web_address_helpers', 'page' => 'web_address_page', 'url' => 'web_address_url'];

        expect($info['webProfileUrl'])->toMatchArray(['type' => 'web-address', 'ways' => $ways, 'helpersPath' => 'profile', 'suffix' => '[AGENT_NAME]', 'tags' => ['[AGENT_NAME]']])
            // Its help names the tags an address may have
            ->and($info['webProfileUrl']['description'])->toBe(['web_profile_tags_help'])
            ->and(Catalog::MESSAGES['web_profile_tags_help'])->toContain('[AGENT_NAME]')
            // The splash page, chosen in the grid info, its blocks on a page of its own with the services: the helpers serve it at /splash
            ->and($grid)->not->toHaveKey('welcomePage')->not->toHaveKey('webProfileUrl')
            ->and($info['welcomePage'])->toMatchArray(['type' => 'web-address', 'ways' => $ways, 'helpersPath' => 'splash', 'label' => 'settings_splash'])
            // On the page of its blocks, its value only: the whole address it gives, no way to choose there
            ->and($splash['welcomePage'])->toMatchArray(['type' => 'value', 'helpersPath' => 'splash', 'readOnly' => true])->not->toHaveKey('ways')
            // The field is named as its page and its tab are; its blocks are the ones of the page of the helpers alone
            ->and(Catalog::MESSAGES[$info['welcomePage']['label']])->toBe('Splash page')
            // The helpers first, and the way a form offers for an address not set yet; no such way for a page they have not
            ->and(array_keys($info['welcomePage']['ways']))->toBe(['helpers', 'page', 'url'])
            ->and($info['welcomePage']['defaultWay'])->toBe('helpers')
            ->and(array_keys($info['registerPage']['ways']))->toBe(['page', 'url'])
            ->and($info['registerPage'])->not->toHaveKey('defaultWay')
            ->and($splash['splashBlocks']['condition'])->toBe(['welcomePage.way' => ['helpers']])
            ->and($info['welcomePage'])->not->toHaveKey('suffix')
            // What the page is is said once on the page of the splash, by the page; the field says where it is set, in a sentence
            ->and($splash['welcomePage']['description'] ?? [])->toBe(['value_set_on'])
            ->and(sprintf(Catalog::MESSAGES['value_set_on'], 'Grid Info'))->toBe('Set on the Grid Info settings page.')
            ->and(GridSettings::form('splash'))->toMatchArray(['title' => 'settings_splash', 'intro' => 'setting_welcome_help'])
            ->and($info['webSearchUrl'])->toMatchArray(['type' => 'web-address', 'ways' => $ways, 'helpersPath' => 'search'])
            ->and($search['webSearchUrl'])->toMatchArray(['type' => 'value', 'helpersPath' => 'search', 'readOnly' => true])
            // Every text is in the catalog
            ->and(array_diff(array_values($ways), array_keys(Catalog::MESSAGES)))->toBe([]);
    });

    test('is in the contract as its way, its address and its path', function () {
        $schema = Contract::document()['paths']['/grids/{grid}/settings/gridinfo']['patch']['requestBody']['content']['application/vnd.api+json']['schema'];
        $profile = $schema['properties']['data']['properties']['attributes']['properties']['webProfileUrl'];

        expect($profile['type'])->toBe('object')
            ->and($profile['properties']['way']['enum'])->toBe(['helpers', 'page', 'url'])
            ->and(array_keys($profile['properties']))->toBe(['way', 'url', 'path', 'base']);
    });

    test('is read with the way it is given in: under the helpers, on the site, elsewhere, or not at all', function () {
        [$machine, $router] = provided_grid();
        $read = static fn(): array => $router->get('/grids/demo/settings/gridinfo')->document['data']['attributes'];
        $robust = $machine->grid . '/Robust.HG.ini';
        $with = static function (string $lines) use ($machine, $robust): void {
            static $base = null;
            $base ??= (string) file_get_contents($robust);
            $machine->write($robust, $base . "\n[GridInfoService]\n$lines\n");
        };

        $none = $read();
        $with('    web_profile_url = "https://play.example.org/helpers/profile/[AGENT_NAME]"' . "\n" . '    welcome = "${Const|WebURL}/splash"');
        $helpers = $read();
        $with('    web_profile_url = "https://play.example.org/people/[AGENT_NAME]"' . "\n" . '    welcome = "https://other.example.org/splash.php"');
        $site = $read();
        $with('    web_profile_url = "https://other.example.org/profile.php?avatar=[AGENT_NAME]&grid=yourgrid.org:8002"');
        $elsewhere = $read();

        // Nothing set: no way, the path the helpers would serve it at
        expect($none['webProfileUrl'])->toBe(['way' => '', 'url' => '', 'path' => 'profile', 'base' => 'https://play.example.org/helpers/'])
            ->and($none['welcomePage'])->toBe(['way' => '', 'url' => '', 'path' => 'splash', 'base' => 'https://play.example.org/helpers/'])
            // Under the helpers: its path, without the tag the engine adds
            ->and($helpers['webProfileUrl'])->toBe(['way' => 'helpers', 'url' => 'https://play.example.org/helpers/profile', 'path' => 'profile', 'base' => 'https://play.example.org/helpers/'])
            ->and($helpers['welcomePage'])->toBe(['way' => 'page', 'url' => 'https://play.example.org/splash', 'path' => 'splash', 'base' => 'https://play.example.org/helpers/'])
            ->and($site['webProfileUrl'])->toBe(['way' => 'page', 'url' => 'https://play.example.org/people', 'path' => 'profile', 'base' => 'https://play.example.org/helpers/'])
            ->and($site['welcomePage'])->toBe(['way' => 'url', 'url' => 'https://other.example.org/splash.php', 'path' => 'splash', 'base' => 'https://play.example.org/helpers/'])
            // A tag elsewhere than at its end: the address as it is
            ->and($elsewhere['webProfileUrl'])->toBe(['way' => 'url', 'url' => 'https://other.example.org/profile.php?avatar=[AGENT_NAME]&grid=yourgrid.org:8002', 'path' => 'profile', 'base' => 'https://play.example.org/helpers/']);
    });

    test('is written by its way: a page of the site follows the site, the helpers their base, a custom URL is kept as it is', function () {
        [$machine, $router] = provided_grid();
        $said = static fn(string $key): ?string => ConfigReader::load($machine->grid . '/Robust.HG.ini', expand: false)['GridInfoService'][$key] ?? null;

        $page = address_patch($router, 'gridinfo', ['webProfileUrl' => ['way' => 'page', 'url' => 'https://play.example.org/people/']]);
        $splash = address_patch($router, 'gridinfo', ['welcomePage' => ['way' => 'helpers']]);
        $first = [$said('web_profile_url'), $said('welcome')];
        $helpers = address_patch($router, 'gridinfo', ['webProfileUrl' => ['way' => 'helpers', 'path' => 'who']]);
        address_patch($router, 'gridinfo', ['welcomePage' => ['way' => 'url', 'url' => 'https://other.example.org/splash.php']]);
        $second = [$said('web_profile_url'), $said('welcome')];
        $custom = address_patch($router, 'gridinfo', ['webProfileUrl' => 'https://other.example.org/profile.php?avatar=']);
        $third = $said('web_profile_url');

        expect($page->status)->toBe(200)
            ->and($first)->toBe(['${Const|WebURL}/people/[AGENT_NAME]', '${Const|WebURL}/helpers/splash'])
            ->and($page->document['data']['attributes']['webProfileUrl'])->toBe(['way' => 'page', 'url' => 'https://play.example.org/people', 'path' => 'profile', 'base' => 'https://play.example.org/helpers/'])
            ->and($splash->document['data']['attributes']['welcomePage'])->toBe(['way' => 'helpers', 'url' => 'https://play.example.org/helpers/splash', 'path' => 'splash', 'base' => 'https://play.example.org/helpers/'])
            ->and($helpers->status)->toBe(200)
            ->and($second)->toBe(['${Const|WebURL}/helpers/who/[AGENT_NAME]', 'https://other.example.org/splash.php'])
            ->and($helpers->document['data']['attributes']['webProfileUrl'])->toBe(['way' => 'helpers', 'url' => 'https://play.example.org/helpers/who', 'path' => 'who', 'base' => 'https://play.example.org/helpers/'])
            // A plain address is a custom URL, as before
            ->and($custom->status)->toBe(200)
            ->and($third)->toBe('https://other.example.org/profile.php?avatar=[AGENT_NAME]')
            ->and($custom->document['data']['attributes']['webProfileUrl'])->toBe(['way' => 'url', 'url' => 'https://other.example.org/profile.php?avatar=', 'path' => 'profile', 'base' => 'https://play.example.org/helpers/']);
    });

    test('is refused when its way cannot give one: a way that is not one, no address, something that is not an address', function () {
        [, $router] = provided_grid();

        // What is read of a page the grid has none of, sent back by a form: taken, nothing set
        $read = $router->get('/grids/demo/settings/gridinfo')->document['data']['attributes'];

        expect(address_patch($router, 'gridinfo', ['webProfileUrl' => $read['webProfileUrl']])->document['data']['attributes']['webProfileUrl']['way'] ?? null)->toBe('')
            ->and(address_patch($router, 'gridinfo', ['webProfileUrl' => ['way' => 'somewhere', 'url' => 'https://play.example.org/people']])->status)->toBe(400)
            ->and(address_patch($router, 'gridinfo', ['webProfileUrl' => ['way' => 'url', 'url' => 'people']])->status)->toBe(400)
            ->and(address_patch($router, 'gridinfo', ['webProfileUrl' => ['way' => 'helpers', 'path' => 'https://other.example.org/x']])->status)->toBe(400);
    });

    test('of the web search is set the same way in the grid info, and only there', function () {
        [$machine, $router] = provided_grid();

        $refused = address_patch($router, 'search', ['webSearchUrl' => ['way' => 'page', 'url' => 'https://play.example.org/elsewhere']]);
        $saved = address_patch($router, 'gridinfo', ['webSearchUrl' => ['way' => 'page', 'url' => 'https://play.example.org/find']]);

        expect($refused->status)->toBe(400)
            ->and($saved->status)->toBe(200)
            ->and(ConfigReader::load($machine->grid . '/Robust.HG.ini', expand: false)['GridInfoService']['search'] ?? null)->toBe('${Const|WebURL}/find')
            ->and($saved->document['data']['attributes']['webSearchUrl'])->toBe(['way' => 'page', 'url' => 'https://play.example.org/find', 'path' => 'search', 'base' => 'https://play.example.org/helpers/']);
    });
});

describe('An address of the site of the grid', function () {
    test('is written under the constant of the web, also when the address of the grid says the same: it follows the site when it moves', function () {
        $machine = new Machine();
        $robust = $machine->grid . '/Robust.HG.ini';
        // The grid and its site at the same address
        $machine->write($robust, str_replace("[Const]\n", "[Const]\n    BaseURL = \"https://play.example.org\"\n    WebURL = \"https://play.example.org\"\n", (string) file_get_contents($robust)));
        $machine->write($machine->grid . '/Helpers.ini', "[Helpers]\n    HelpersURL = \"https://play.example.org/helpers\"\n");
        $router = new W4OS\Engine\Api\Router(new W4OS\Engine\Api\Api($machine->environment));
        $said = static fn(): ?string => ConfigReader::load($robust, expand: false)['GridInfoService']['web_profile_url'] ?? null;

        // After an address of another server: no constant on the line to keep
        address_patch($router, 'gridinfo', ['webProfileUrl' => 'https://other.example.org/people']);
        address_patch($router, 'gridinfo', ['webProfileUrl' => ['way' => 'page', 'url' => 'https://play.example.org/people']]);
        $page = $said();
        address_patch($router, 'gridinfo', ['webProfileUrl' => ['way' => 'helpers']]);

        expect($page)->toBe('${Const|WebURL}/people/[AGENT_NAME]')
            ->and($said())->toBe('${Const|WebURL}/helpers/profile/[AGENT_NAME]');
    });
});

describe('The tag of the address of a profile', function () {
    test('is added at its end when the address does not have it, as it is typed', function () {
        expect(SitePages::tagged('https://example.com/profile/', '[AGENT_NAME]'))->toBe('https://example.com/profile/[AGENT_NAME]')
            ->and(SitePages::tagged('https://example.com/profile', '[AGENT_NAME]'))->toBe('https://example.com/profile/[AGENT_NAME]')
            ->and(SitePages::tagged('https://example.com/profile.php?avatar=', '[AGENT_NAME]'))->toBe('https://example.com/profile.php?avatar=[AGENT_NAME]')
            ->and(SitePages::tagged('https://example.com/profile.php?avatar=[AGENT_NAME]&grid=yourgrid.org:8002', '[AGENT_NAME]'))->toBe('https://example.com/profile.php?avatar=[AGENT_NAME]&grid=yourgrid.org:8002');
    });
});

describe('The splash page', function () {
    test('is a page of the services in the admin, beside the search and the guide', function () {
        $services = array_column(W4OS\Engine\Api\Admin::document()['pages'], null, 'name')['services']['children'];

        expect(array_column($services, 'name'))->toBe(['helpers', 'search', 'guide', 'webmap', 'splash', 'economy', 'offline', 'assets'])
            ->and(array_column($services, null, 'name')['splash'])->toBe(['name' => 'splash', 'icon' => 'app-window', 'label' => 'settings_splash', 'parts' => [['kind' => 'settings', 'group' => 'splash']]])
            ->and(GridSettings::groups())->toContain('splash');
    });

    test('of the helpers shows the blocks the grid chooses: all of them by default, the ones it says, none when it says none', function () {
        [$machine, $router] = provided_grid();
        $fields = array_column(GridSettings::form('splash')['fields'], null, 'name');
        $grid = static fn(): Grid => Grid::at($machine->environment, $machine->grid);

        $default = $router->get('/grids/demo/settings/splash')->document['data']['attributes']['splashBlocks'];
        $all = SitePages::splashBlocks($grid());
        $saved = address_patch($router, 'splash', ['splashBlocks' => ['motd', 'logo']]);
        $some = SitePages::splashBlocks($grid());
        address_patch($router, 'splash', ['splashBlocks' => []]);

        expect($fields['splashBlocks'])->toMatchArray(['type' => 'checkboxes', 'label' => 'setting_splash_blocks', 'options' => SitePages::SPLASH_BLOCKS, 'description' => 'setting_splash_blocks_help'])
            ->and(array_keys(SitePages::SPLASH_BLOCKS))->toBe(['logo', 'grid-status', 'grid-info', 'popular-places', 'motd'])
            ->and(array_diff(array_values(SitePages::SPLASH_BLOCKS), array_keys(Catalog::MESSAGES)))->toBe([])
            ->and($default)->toBe(['logo', 'grid-status', 'grid-info', 'popular-places', 'motd'])
            ->and($all)->toBe(['logo', 'grid-status', 'grid-info', 'popular-places', 'motd'])
            ->and($saved->status)->toBe(200)
            // In their own order, whatever the order they are given in
            ->and($some)->toBe(['logo', 'motd'])
            ->and(SitePages::splashBlocks($grid()))->toBe([])
            ->and(address_patch($router, 'splash', ['splashBlocks' => ['nothing']])->status)->toBe(400);
    });
});

describe('What a manager is told on every page of an admin', function () {
    $report = static fn(array $rows): array => ['groups' => [['file' => 'Robust.HG.ini', 'title' => '[GridInfoService]', 'rows' => $rows]]];
    $differs = static fn(string $key): array => ['label' => $key, 'level' => 'error', 'texts' => ['status' => ['key' => 'health_differs_grid_info', 'params' => [$key]]]];

    test('is that Robust needs to be restarted, when the grid does not say what its config says: the settings that differ, and the command for Robust alone', function () use ($report, $differs) {
        $notices = W4OS\Engine\Health\Health::notices($report([$differs('gridname'), ['label' => 'login', 'level' => 'ok', 'texts' => ['status' => ['key' => 'health_matches_grid_info', 'params' => ['login']]]], $differs('welcome')]), 'demo');

        expect($notices)->toHaveCount(1)
            ->and($notices[0])->toMatchArray(['kind' => 'restart', 'level' => 'warning', 'code' => 'restart-robust', 'params' => ['settings' => 'gridname, welcome', 'restart' => 'opensim restart demo --robust']])
            ->and($notices[0]['detail'])->toBe("robust service needs to be restarted to apply config changes (gridname, welcome).\nopensim restart demo --robust")
            // Nothing differs, or a grid never checked: nothing to tell
            ->and(W4OS\Engine\Health\Health::notices($report([['label' => 'login', 'level' => 'ok']]), 'demo'))->toBe([])
            ->and(W4OS\Engine\Health\Health::notices([], 'demo'))->toBe([]);
    });

    test('is found by a check of the health, which asks the grid now what it says: a config changed since Robust started differs', function () {
        $machine = new Machine();
        $machine->write($machine->grid . '/Robust.HG.ini', file_get_contents($machine->grid . '/Robust.HG.ini')
            . "\n[GridInfoService]\n    gridname = \"New name\"\n    login = \"http://localhost:8002/\"\n");
        // The running Robust still says what its config said when it started
        $machine->http['http://localhost:8002/get_grid_info'] = '<?xml version="1.0"?><gridinfo><gridname>Old name</gridname><login>http://localhost:8002/</login></gridinfo>';
        $router = new W4OS\Engine\Api\Router(new W4OS\Engine\Api\Api($machine->environment));

        $before = $router->get('/grids/demo/notices')->document['data'];
        $router->get('/grids/demo/health', ['refresh' => '1']);
        $after = $router->get('/grids/demo/notices')->document['data'];

        expect($before)->toBe([])
            ->and($after)->toHaveCount(1)
            ->and($after[0]['attributes'])->toMatchArray(['kind' => 'restart', 'level' => 'warning', 'code' => 'restart-robust'])
            ->and($after[0]['attributes']['params']['settings'])->toContain('gridname')
            ->and($after[0]['attributes']['params']['restart'])->toBe('opensim restart demo --robust');
    });

    test('is true within the save that leaves Robust to restart: the health checked again once its answer is sent, else at the next look', function () {
        $machine = new Machine();
        // Robust runs, what it says checked and kept, the same as its config
        $machine->http['http://localhost:8002/get_grid_info'] = '<?xml version="1.0"?><gridinfo><gridname>Demo</gridname><login>http://localhost:8002/</login></gridinfo>';
        $api = new W4OS\Engine\Api\Api($machine->environment);
        $router = new W4OS\Engine\Api\Router($api);
        $router->get('/grids/demo/health', ['refresh' => '1']);
        $save = static fn(W4OS\Engine\Api\Router $router, string $url) => $router->patch('/grids/demo/settings/gridinfo', ['data' => ['type' => 'settings', 'id' => 'gridinfo', 'attributes' => ['webSearchUrl' => $url]]]);

        $saved = $save($router, 'https://site.example.org/search');
        $answered = $router->get('/grids/demo/notices')->document['data'];
        $router->terminate();
        $after = (new W4OS\Engine\Api\Router(new W4OS\Engine\Api\Api($machine->environment)))->get('/grids/demo/notices')->document['data'];

        // A site that never calls finish(): the next look checks again, never a notice left as it was
        $other = new W4OS\Engine\Api\Router(new W4OS\Engine\Api\Api($machine->environment));
        $save($other, 'https://other.example.org/search');
        $next = (new W4OS\Engine\Api\Router(new W4OS\Engine\Api\Api($machine->environment)))->get('/grids/demo/notices')->document['data'];

        expect(array_column($saved->document['meta']['reminders'], 'code'))->toContain('restart-robust')
            ->and(array_column(array_column($after, 'attributes'), 'code'))->toBe(['restart-robust'])
            ->and($after[0]['attributes']['params']['settings'])->toContain('search')
            ->and(array_column(array_column($next, 'attributes'), 'code'))->toBe(['restart-robust'])
            // The address the site serves and links to: the config's at once, not the running grid's
            ->and(W4OS\Engine\Models\Grid::find($machine->environment, 'demo')->searchUrl())->toBe('https://other.example.org/search');
    });

    test('is true within a page the site declares, which Robust tells at its next start: the health checked again', function () {
        $machine = new Machine();
        $machine->write($machine->grid . '/Robust.HG.ini', str_replace("[Const]\n", "[Const]\n    WebURL = \"https://play.example.org\"\n", (string) file_get_contents($machine->grid . '/Robust.HG.ini')));
        $machine->http['http://localhost:8002/get_grid_info'] = '<?xml version="1.0"?><gridinfo><gridname>Demo</gridname><login>http://localhost:8002/</login></gridinfo>';
        $router = new W4OS\Engine\Api\Router(new W4OS\Engine\Api\Api($machine->environment));
        $router->get('/grids/demo/health', ['refresh' => '1']);

        $declared = $router->put('/grids/demo/site-pages/register', ['data' => ['type' => 'site-pages', 'id' => 'register', 'attributes' => ['url' => 'https://play.example.org/profile?register=1']]]);
        $notices = (new W4OS\Engine\Api\Router(new W4OS\Engine\Api\Api($machine->environment)))->get('/grids/demo/notices')->document['data'];

        expect($declared->status)->toBe(200)
            ->and(array_column(array_column($notices, 'attributes'), 'code'))->toBe(['restart-robust'])
            ->and($notices[0]['attributes']['params']['settings'])->toContain('register');
    });

    test('is true whatever wrote the config since the last check (a command, an import, a hand): its files are checked again', function () {
        $machine = new Machine();
        $robust = $machine->grid . '/Robust.HG.ini';
        $machine->http['http://localhost:8002/get_grid_info'] = '<?xml version="1.0"?><gridinfo><gridname>Demo</gridname><login>http://localhost:8002/</login></gridinfo>';
        $router = static fn() => new W4OS\Engine\Api\Router(new W4OS\Engine\Api\Api($machine->environment));
        $router()->get('/grids/demo/health', ['refresh' => '1']);
        $before = $router()->get('/grids/demo/notices')->document['data'];

        // Written by no settings page: the running Robust does not say it yet
        file_put_contents($robust, (string) file_get_contents($robust) . "\n[GridInfoService]\n    help = \"https://play.example.org/help\"\n");
        clearstatcache();
        $after = $router()->get('/grids/demo/notices')->document['data'];

        expect($before)->toBe([])
            ->and(array_column(array_column($after, 'attributes'), 'code'))->toBe(['restart-robust'])
            ->and($after[0]['attributes']['params']['settings'])->toContain('help');
    });

    test('names an address the config no longer has while the grid says it (removed since Robust started), a check kept by another engine checked again', function () {
        $machine = new Machine();
        // As on metis: Robust says a splash page its config no longer has
        $machine->http['http://localhost:8002/get_grid_info'] = '<?xml version="1.0"?><gridinfo><gridname>Demo</gridname><login>http://localhost:8002/</login><welcome>https://play.example.org/splash/</welcome></gridinfo>';
        $router = static fn() => new W4OS\Engine\Api\Router(new W4OS\Engine\Api\Api($machine->environment));
        $router()->get('/grids/demo/health', ['refresh' => '1']);
        $now = $router()->get('/grids/demo/notices')->document['data'];
        // The check kept by the engine of before, which did not know it: checked again, whatever the files say
        $grid = W4OS\Engine\Models\Grid::find($machine->environment, 'demo');
        $cache = W4OS\Engine\Data\Cache::for($machine->environment, $grid->config());
        $kept = $cache->get('health.demo');
        $cache->set('health.demo', ['engine' => 'older', 'groups' => array_map(static fn(array $group): array => ['rows' => []] + $group, [])] + $kept, 0);
        $again = $router()->get('/grids/demo/notices')->document['data'];

        expect(array_column(array_column($now, 'attributes'), 'code'))->toBe(['restart-robust'])
            ->and($now[0]['attributes']['params']['settings'])->toContain('welcome')
            ->and(array_column(array_column($again, 'attributes'), 'code'))->toBe(['restart-robust']);
    });

    test('is given by an operation the admin names once, read from the last check kept, never a new check', function () {
        [, $router] = provided_grid();
        $admin = W4OS\Engine\Api\Admin::document();
        $operation = Contract::document()['paths']['/grids/{grid}/notices']['get'] ?? [];

        $never = $router->get('/grids/demo/notices');

        expect($admin['notices'])->toBe(['operation' => 'listNotices', 'method' => 'GET', 'path' => '/grids/{grid}/notices'])
            ->and($operation['operationId'] ?? null)->toBe('listNotices')
            // A grid never checked: nothing, and no check made for it
            ->and($never->status)->toBe(200)
            ->and($never->document['data'])->toBe([])
            ->and($router->get('/grids/nowhere/notices')->status)->toBe(404);
    });
});
