<?php

declare(strict_types=1);

/**
 * The engine a site bundles (W4OS\Engine\Client\Bundled), the same for every bridge: its grid described from its login address and
 * its database, or built from what the engine of the grid's machine says of it; its API asked in-process, the web answered only
 * what is public.
 */

use W4OS\Engine\Client\Bundled;

/** What the engine of the grid's machine says of it for a site (GET /grids/{grid}/site-description), with this config. */
function client_bundled_description(array $config): array
{
    return ['grid' => ['nick' => 'demo', 'name' => 'Demo Grid', 'baseHostname' => 'grid.example.org', 'publicPort' => 8002, 'standalone' => false],
        'config' => $config, 'destinations' => null, 'checkedAt' => '2026-11-19T00:00:00Z'];
}

describe('The engine a site bundles', function () {
    test('describes a grid that runs elsewhere from its login address and its database', function () {
        $root = test_tmp().'/client-bundled-'.bin2hex(random_bytes(4));
        $asked = [];
        $bundled = new Bundled(
            ['login' => 'http://grid.example.org:8002/', 'database' => ['host' => 'db.example.org', 'name' => 'robust', 'user' => 'opensim', 'password' => 'secret']],
            $root,
            function (string $url) use (&$asked) {
                $asked[] = $url;

                return '<gridinfo><gridname>Demo World</gridname><gridnick>demo</gridnick><login>http://grid.example.org:8002/</login></gridinfo>';
            },
        );

        expect($bundled->nick())->toBe('demo')
            ->and($asked)->toBe(['http://grid.example.org:8002/get_grid_info'])
            ->and((string) file_get_contents("$root/etc/grids/demo/demo.conf"))->toContain('Remote = true', 'GridName = Demo World', 'GridNick = demo', 'BaseHostname = grid.example.org', 'PublicPort = 8002', 'PrivatePort = 8003')
            ->and((string) file_get_contents("$root/etc/grids/demo/Helpers.ini"))->toContain('Data Source=db.example.org;Database=robust;User ID=opensim;Password=secret;Old Guids=true;')->toContain('gridname = "Demo World"')
            ->and(decoct(fileperms("$root/etc/grids/demo/Helpers.ini") & 0777))->toBe('640');

        exec('rm -rf '.escapeshellarg($root));
    });

    test('describes the grid again when its login address changes in the settings, its cache dropped; the same login keeps both', function () {
        $root = test_tmp().'/client-bundled-'.bin2hex(random_bytes(4));
        $settings = ['login' => 'http://grid.example.org:8002/', 'database' => ['host' => 'db.example.org', 'name' => 'robust', 'user' => 'opensim', 'password' => 'secret']];
        $says = fn (string $login) => fn (string $url) => "<gridinfo><gridname>Demo World</gridname><gridnick>demo</gridnick><login>$login</login></gridinfo>";
        (new Bundled($settings, $root, $says('http://grid.example.org:8002/'), "$root/cache"))->nick();
        mkdir("$root/cache/demo/info", 0700, true);
        file_put_contents("$root/cache/demo/info/grid.json", '{"login":"http://grid.example.org:8002/"}');

        // The same login: its description and its cache kept
        (new Bundled($settings, $root, $says('http://grid.example.org:8002/'), "$root/cache"))->nick();
        expect("$root/cache/demo/info/grid.json")->toBeFile();

        // Another login: described from it, the cache of the old one gone
        $moved = new Bundled(['login' => 'http://copy.example.org:3405'] + $settings, $root, $says('http://copy.example.org:3405/'), "$root/cache");

        expect($moved->nick())->toBe('demo')
            ->and((string) file_get_contents("$root/etc/grids/demo/demo.conf"))->toContain('BaseHostname = copy.example.org', 'PublicPort = 3405')->not->toContain('grid.example.org')
            ->and((string) file_get_contents("$root/etc/grids/demo/Helpers.ini"))->toContain('login = "http://copy.example.org:3405/"')
            ->and("$root/cache/demo/info/grid.json")->not->toBeFile()
            ->and($moved->grid()?->baseHostname())->toBe('copy.example.org');

        exec('rm -rf '.escapeshellarg($root));
    });

    test('takes the nick a wrong one stands for, as the engine does (a warning, never a failure that stops the site)', function () {
        $root = test_tmp().'/client-bundled-'.bin2hex(random_bytes(4));
        $bundled = new Bundled(
            ['login' => 'http://grid.example.org:8002/', 'database' => ['host' => 'db.example.org:3307', 'name' => 'robust', 'user' => 'opensim', 'password' => 'secret']],
            $root,
            fn (string $url) => '<gridinfo><gridname>Demo World</gridname><gridnick>Demo World!</gridnick></gridinfo>',
        );

        expect($bundled->nick())->toBe('demo_world')
            ->and(array_map('basename', glob("$root/etc/grids/*") ?: []))->toBe(['demo_world']);

        exec('rm -rf '.escapeshellarg($root));
    });

    test('tells the helpers of a described grid their base, when the site serves them: nothing else does', function () {
        $root = test_tmp().'/client-bundled-'.bin2hex(random_bytes(4));
        $says = fn (string $url) => '<gridinfo><gridname>Demo World</gridname><gridnick>demo</gridnick><login>http://grid.example.org:8002/</login><search>https://example.org/helpers/search</search></gridinfo>';
        $settings = ['login' => 'http://grid.example.org:8002/', 'database' => ['host' => 'db.example.org', 'name' => 'robust', 'user' => 'opensim', 'password' => 'secret']];
        $without = new Bundled($settings, "$root/a", $says);
        $with = new Bundled(['helpers' => 'https://example.org/helpers/'] + $settings, "$root/b", $says);

        expect($without->grid()?->helpersUrl())->toBeNull()
            ->and((new Bundled(['helpers' => '/helpers'] + $settings, "$root/c", $says))->grid()?->helpersUrl())->toBeNull()
            ->and($with->grid()?->helpersUrl())->toBe('https://example.org/helpers')
            ->and($with->grid()?->servedByHelpers('https://example.org/helpers/search'))->toBeTrue()
            ->and((string) file_get_contents("$root/b/etc/grids/demo/Helpers.ini"))->toContain('HelpersURL = "https://example.org/helpers"');

        exec('rm -rf '.escapeshellarg($root));
    });

    test('shows the settings of the grid it cannot change, each with why: the grid has no files here, never a page that cannot be read', function () {
        $root = test_tmp().'/client-bundled-'.bin2hex(random_bytes(4));
        $says = fn (string $url) => '<gridinfo><gridname>Demo World</gridname><gridnick>demo</gridnick><login>http://grid.example.org:8002/</login></gridinfo>';
        $bundled = new Bundled(['login' => 'http://grid.example.org:8002/', 'database' => ['host' => 'db.example.org', 'name' => 'robust', 'user' => 'opensim', 'password' => 'secret']], $root, $says);
        $read = $bundled->route('GET', '/grids/demo/settings/avatars');
        $info = $bundled->route('GET', '/grids/demo/settings/gridinfo');
        $grid = $bundled->route('GET', '/grids/demo/settings/grid');
        $write = $bundled->route('PATCH', '/grids/demo/settings/gridinfo', json_encode(['data' => ['type' => 'settings', 'id' => 'gridinfo', 'attributes' => ['registerPage' => ['way' => 'url', 'url' => 'https://join.example.org/new']]]]));
        $own = $bundled->route('PATCH', '/grids/demo/settings/avatars', json_encode(['data' => ['type' => 'settings', 'id' => 'avatars', 'attributes' => ['registration' => 'closed']]]));
        $document = json_decode($read[1], true);
        $fixed = json_decode($info[1], true)['meta']['fixed'] ?? [];
        $refused = json_decode($write[1], true);

        expect([$read[0], $info[0], $grid[0]])->toBe([200, 200, 200])
            ->and($document['data']['attributes'])->toHaveKey('registration')
            ->and($document['meta']['fixed'] ?? [])->not->toHaveKey('registration')
            // What the grid reads in the config of Robust is fixed, with the notice of a grid that has no files here
            ->and(array_unique(array_column(array_column($fixed, 'reason'), 'code')))->toBe(['setting-no-files'])
            ->and(array_keys($fixed))->toContain('registerPage', 'gridName', 'loginUri')
            // In the file of Robust of a hypergrid grid, its lines for what has no value too, to fill
            ->and(array_unique(array_column(array_intersect_key($fixed, array_flip(['gridName', 'loginUri', 'registerPage'])), 'file')))->toBe(['Robust.HG.ini'])
            ->and($fixed['gridName']['text'])->toContain('gridname = Demo World')
            ->and(trim($fixed['destinationGuide']['text'] ?? ''))->toBe("[LoginService]\n    DestinationGuide =")
            // A change of one is refused with the same reason, never done silently nor refused as a wrong request
            ->and($write[0])->toBe(503)
            ->and($refused['reason']['code'] ?? null)->toBe('setting-no-files')
            ->and($refused['code'] ?? null)->not->toBe('invalid-request')
            // What the site and its helpers alone read is the site's to change
            ->and($own[0])->toBe(200)
            ->and(json_decode($own[1], true)['data']['attributes']['registration'])->toBe('closed');

        exec('rm -rf '.escapeshellarg($root));
    });

    test('never reads a folder of config, the one the settings name or the one of the machine', function () {
        $root = test_tmp().'/client-bundled-'.bin2hex(random_bytes(4));
        mkdir("$root/etc/grids/demo", 0700, true);
        file_put_contents("$root/etc/grids/demo/demo.conf", "[Grid]\nGridName = Demo Grid\n");
        file_put_contents("$root/etc/grids/demo/Robust.HG.ini", "[Const]\n    BaseURL = \"http://grid.example.org\"\n");
        $bundled = new Bundled(['config' => "$root/etc", 'w4os_conf' => "$root/etc/w4os.conf", 'grid' => 'demo'], "$root/site", fn () => null, "$root/site/cache");

        expect($bundled->grid())->toBeNull()
            ->and(is_dir("$root/site/etc/grids/demo"))->toBeFalse();

        exec('rm -rf '.escapeshellarg($root));
    });

    test('builds its grid from the description the engine of the machine gives, its databases with the access the site gives', function () {
        $root = test_tmp().'/client-bundled-'.bin2hex(random_bytes(4));
        $bundled = new Bundled(['grid' => 'demo', 'database' => ['host' => 'db.example.org:3307', 'user' => 'site', 'password' => 'secret']], "$root/site", fn () => null, "$root/site/cache",
            describe: fn () => client_bundled_description(['Robust' => ['DatabaseService' => ['ConnectionString' => 'Data Source=;Database=demo_robust;']]]));
        $grid = $bundled->grid();
        $connection = (string) $grid?->config()?->find('DatabaseService', 'ConnectionString');

        expect($bundled->nick())->toBe('demo')
            ->and($grid?->name())->toBe('Demo Grid')
            ->and($connection)->toContain('Data Source=db.example.org', 'Database=demo_robust;', 'User ID=site;')
            // What it writes is the site's
            ->and($grid->environment()->layout->etcRoot())->toStartWith("$root/site")
            ->and($grid->environment()->layout->cacheRoot())->toBe("$root/site/cache");

        exec('rm -rf '.escapeshellarg($root));
    });


    test('answers the web only what the engine says is public (a picture), never the rest of its API', function () {
        $root = test_tmp().'/client-bundled-'.bin2hex(random_bytes(4));
        $bundled = new Bundled(
            ['login' => 'http://grid.example.org:8002/', 'database' => ['host' => 'db.example.org', 'name' => 'robust', 'user' => 'opensim', 'password' => 'secret']],
            $root,
            fn (string $url) => '<gridinfo><gridname>Demo World</gridname><gridnick>demo</gridnick><login>http://grid.example.org:8002/</login></gridinfo>',
        );

        expect($bundled->publicRoute('GET', '/openapi.json')[0])->toBe(200)
            ->and($bundled->publicRoute('GET', '/grids/demo/assets/00000000-0000-0000-0000-000000000000.jpg?default=person')[0])->not->toBe(401)
            ->and($bundled->publicRoute('GET', '/grids/demo/avatars')[0])->toBe(401)
            ->and($bundled->publicRoute('PATCH', '/grids/demo/regions/00000000-0000-0000-0000-000000000000', '{}')[0])->toBe(401)
            ->and($bundled->route('GET', '/grids/demo/avatars')[0])->not->toBe(401);

        exec('rm -rf '.escapeshellarg($root));
    });

    test('sends a picture to the external web assets service of the grid when nothing here reads JPEG 2000, as the engine says', function () {
        $root = test_tmp().'/client-bundled-'.bin2hex(random_bytes(4));
        $bundled = new Bundled(['grid' => 'demo'], "$root/site", fn () => null, "$root/site/cache",
            describe: fn () => client_bundled_description(['Helpers' => ['Helpers' => ['HelpersURL' => 'https://play.example.org/helpers', 'AssetsURL' => 'https://assets.example.org/a']]]));
        [$status, , $headers] = $bundled->publicRoute('GET', '/grids/demo/assets/cb2052ae-d161-43e9-b11b-c834217823cd.jpg');

        expect([$status, $headers['Location'] ?? null])->toBe([302, 'https://assets.example.org/a/cb2052ae-d161-43e9-b11b-c834217823cd.jpg']);

        exec('rm -rf '.escapeshellarg($root));
    })->skip(fn () => W4OS\Engine\Assets\ImagickConverter::available(), 'imagick reads JPEG 2000 here');
});
