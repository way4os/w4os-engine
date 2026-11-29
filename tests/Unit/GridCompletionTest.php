<?php

declare(strict_types=1);

/**
 * What a package that is installed or upgraded does to the grids of the machine, without anybody: the files a grid is missing, and
 * the options of a grid its simulators miss laid again (the repair of the options), so that an upgrade needs nothing by hand.
 */

use W4OS\Engine\Config\GridConfig;
use W4OS\Engine\Models\Grid;
use W4OS\Engine\Provisioning\GridCompletion;
use W4OS\Engine\Provisioning\GridOptions;
use W4OS\Engine\Testing\Machine;

describe('The completion of the grids at an upgrade', function () {
    test('lays again the options their simulators miss, once: a second run has nothing to do', function () {
        $machine = new Machine();
        $before = (new GridOptions(Grid::find($machine->environment, 'demo')))->repair(false)['simulators'];

        $first = GridCompletion::run($machine->environment, $machine->etc);
        $second = GridCompletion::run($machine->environment, $machine->etc);

        expect($before)
            ->toHaveKey('alpha')
            ->and(implode("\n", $first))
            ->toContain('demo: options laid again', 'profiles', "at their next start\nopensim restart demo")
            ->and($second)
            ->toBe([])
            ->and((string) file_get_contents(GridConfig::simulatorsDirectory($machine->grid) . '/alpha.ini'))
            ->toContain('[UserProfiles]');
    });

    test('repairs, never changes a setting: a valid choice of a grid that is not the default stays, with nothing of the default beside it', function () {
        $machine = new Machine();
        $alpha = GridConfig::simulatorsDirectory($machine->grid) . '/alpha.ini';
        // The offline messages V1, kept by another site: not the default (V2), a choice
        file_put_contents($alpha, (string) file_get_contents($alpha) . "\n[Messaging]\n    OfflineMessageModule = OfflineMessageModule\n    OfflineMessageURL = \"https://elsewhere.example.org/offline.php\"\n");

        GridCompletion::run($machine->environment, $machine->etc);
        $messaging = W4OS\Engine\Config\ConfigReader::load($alpha, expand: false)['Messaging'] ?? [];

        expect($messaging)
            ->toBe(['OfflineMessageModule' => 'OfflineMessageModule', 'OfflineMessageURL' => 'https://elsewhere.example.org/offline.php'])
            ->and((new GridOptions(Grid::find($machine->environment, 'demo')))->repair(false)['simulators']['alpha'] ?? [])
            ->not->toContain('offline-robust');
    });

    test('gives every ini of a grid, the MoneyServer.ini it adds too, mode 640 and the group of the web server when the machine has one', function () {
        $machine = new Machine();
        $alpha = GridConfig::simulatorsDirectory($machine->grid) . '/alpha.ini';
        chmod($alpha, 0o644);
        file_put_contents($machine->grid . '/Helpers.ini', "[Helpers]\n");
        chmod($machine->grid . '/Helpers.ini', 0o664);
        // The MoneyServer.ini made from an original, as the completion does when a grid with helpers has none
        $original = $machine->root . '/MoneyServer.ini.original';
        file_put_contents($original, "[MoneyServer]\n");

        GridCompletion::run($machine->environment, $machine->etc);
        W4OS\Engine\Provisioning\MoneyServerConfig::write($machine->grid, $original);
        $files = [$alpha, $machine->grid . '/Helpers.ini', $machine->grid . '/MoneyServer.ini'];
        clearstatcache();

        expect(array_map(static fn(string $file): int => fileperms($file) & 0o777, $files))->toBe([0o640, 0o640, 0o640]);
        // The group is given when this user may give it (a member of the group of the web server, as the account of the instances is)
        $gid = W4OS\Engine\Config\GridFileService::webGroup();
        if ($gid !== null && in_array($gid, posix_getgroups(), true)) {
            expect(array_map(static fn(string $file): int => filegroup($file), $files))->toBe([$gid, $gid, $gid]);
        }
    });

    test('puts in double quotes the values in single quotes of the files of a grid, once', function () {
        $machine = new Machine();
        $alpha = GridConfig::simulatorsDirectory($machine->grid) . '/alpha.ini';
        file_put_contents($alpha, (string) file_get_contents($alpha) . "\n[Groups]\n    GroupsExternalURI = '\${Const|BaseURL}:\${Const|PublicPort}'\n");

        $first = GridCompletion::run($machine->environment, $machine->etc);
        $second = GridCompletion::run($machine->environment, $machine->etc);

        expect(implode("\n", $first))->toContain('demo: 1 value in single quotes put in double quotes in ')
            ->and(implode("\n", $second))->not->toContain('single quotes')
            ->and((string) file_get_contents($alpha))->toContain('GroupsExternalURI = "${Const|BaseURL}:${Const|PublicPort}"');
    });

    test('puts the pages of a grid that has helpers right, once: its profiles and its web search, its search in the world', function () {
        $machine = new Machine();
        $robust = $machine->grid . '/Robust.HG.ini';
        $text = str_replace("[Const]\n", "[Const]\n    WebURL = \"https://demo.example.org\"\n    BaseURL = \"http://demo.example.org\"\n", (string) file_get_contents($robust));
        file_put_contents($robust, $text . "\n[GridInfoService]\n    web_profile_url = \"\${Const|BaseURL}:\${Const|PublicPort}/\"\n    search = \"https://demo.example.org/helper/query.php\"\n    welcome = \"https://demo.example.org/helper/query.php\"\n");
        file_put_contents($machine->grid . '/Helpers.ini', "[Helpers]\n");
        $alpha = GridConfig::simulatorsDirectory($machine->grid) . '/alpha.ini';
        file_put_contents($alpha, (string) file_get_contents($alpha) . "\n[Search]\n    SearchURL = \"https://demo.example.org/search\"\n");

        $first = implode("\n", GridCompletion::run($machine->environment, $machine->etc));
        $second = implode("\n", GridCompletion::run($machine->environment, $machine->etc));
        $info = W4OS\Engine\Config\ConfigReader::load($robust)['GridInfoService'] ?? [];

        expect($first)->toContain('[GridInfoService] web_profile_url is now ', 'address of Robust', '[GridInfoService] search is now ', 'It was https://demo.example.org/helper/query.php: ', '[Search] SearchURL of ')
            ->not->toContain('(restart')
            ->and($second)->not->toContain('web_profile_url is now')->not->toContain('SearchURL of')
            ->and([$info['web_profile_url'] ?? null, $info['search'] ?? null])->toBe(['https://demo.example.org/helpers/profile/[AGENT_NAME]', 'https://demo.example.org/helpers/search'])
            // Not a page it checks: as it is
            ->and($info['welcome'] ?? null)->toBe('https://demo.example.org/helper/query.php')
            ->and((string) file_get_contents($robust))->toContain('web_profile_url = "${Const|WebURL}/helpers/profile/[AGENT_NAME]"')
            ->and((string) file_get_contents($alpha))->toContain('SearchURL = "${Const|WebURL}/helpers/query.php"');
    });

    test('never replaces the page of a profile a manager gave on another server, a script or not; a script of its own site is still put right', function () {
        $completed = static function (string $profile): string {
            $machine = new Machine();
            $robust = $machine->grid . '/Robust.HG.ini';
            $text = str_replace("[Const]\n", "[Const]\n    WebURL = \"https://demo.example.org\"\n    BaseURL = \"http://demo.example.org\"\n", (string) file_get_contents($robust));
            file_put_contents($robust, $text . "\n[GridInfoService]\n    web_profile_url = \"$profile\"\n");
            file_put_contents($machine->grid . '/Helpers.ini', "[Helpers]\n");
            GridCompletion::run($machine->environment, $machine->etc);

            return (string) (W4OS\Engine\Config\ConfigReader::load($robust)['GridInfoService']['web_profile_url'] ?? '');
        };

        expect($completed('https://other.example.org/profile.php?avatar=[AGENT_NAME]'))->toBe('https://other.example.org/profile.php?avatar=[AGENT_NAME]')
            ->and($completed('https://other.example.org/profile.php?avatar=[AGENT_NAME]&grid=yourgrid.org:8002'))->toBe('https://other.example.org/profile.php?avatar=[AGENT_NAME]&grid=yourgrid.org:8002')
            ->and($completed('https://demo.example.org/helper/profile.php?name=[AGENT_NAME]'))->toBe('https://demo.example.org/helpers/profile/[AGENT_NAME]');
    });
});
