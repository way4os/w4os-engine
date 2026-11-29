<?php

declare(strict_types=1);

namespace W4OS\Engine\Provisioning;

use W4OS\Engine\Config\GridFileService;
use W4OS\Engine\Models\Grid;
use W4OS\Engine\Runtime\Environment;

/**
 * What a package that is installed or upgraded adds to the grids of the machine, without the setup and without anybody: the files
 * a grid is missing (the MoneyServer.ini the helpers need), the values in single quotes in double quotes, its ini files readable by the web server and nobody else (mode 640),
 * `SslMode=None;` in the connection strings to a database of this machine (ConnectionString::withLocalTls()), and the options of a
 * grid its simulators miss, laid again in their files
 * (GridOptions::repair(), planned then applied: a simulator made before an option became standard, or by an older engine). What is
 * there is left as it is, a second run does nothing; the simulators take what was laid at their next start.
 *
 *     GridCompletion::run($environment, $layout->etcRoot());   // the postinst of the packages (opensim-complete-grids)
 */
final class GridCompletion
{
    /**
     * @return list<string> what was done, one line each, then what takes it (a line, then its command on the next); nothing when there was nothing to do
     */
    public static function run(Environment $environment, string $etcRoot): array
    {
        $done = [];
        // The grids whose instances take what was done at their next start
        $restart = [];
        foreach (glob(rtrim($etcRoot, '/') . '/grids/*', GLOB_ONLYDIR) ?: [] as $dir) {
            // A grid with helpers has a Helpers.ini, and its helpers need the key
            if (is_file("$dir/Helpers.ini") && ($made = MoneyServerConfig::ensure($dir)) !== null) {
                $done[] = "wrote $made";
            }
            // A database of this machine takes no TLS: without SslMode=None, a Robust on Mono starts without it
            foreach (self::localTls($dir) as $file => $count) {
                $done[] = basename($dir) . ": SslMode=None added to $count connection string" . ($count > 1 ? 's' : '') . ' of a local database in ' . substr($file, strlen($dir) + 1);
                $restart[basename($dir)] = true;
            }
            // OpenSimulator reads double quotes only: a value in single quotes keeps them (a broken address)
            foreach (self::quotes($dir) as $file => $count) {
                $done[] = basename($dir) . ": $count value" . ($count > 1 ? 's' : '') . ' in single quotes put in double quotes in ' . substr($file, strlen($dir) + 1);
                $restart[basename($dir)] = true;
            }
            // A page at a wrong address (a web search at query.php or at Robust, a profile at Robust or a script, a search in the world
            // at a page), or the profiles without their page: the right one of the grid in its place
            foreach (self::pages($environment, $dir) as $line) {
                $done[] = basename($dir) . ": $line";
                $restart[basename($dir)] = true;
            }
            // What stops a simulator of its core (an older config: Warp3DImageModule on 0.9.3), commented with why
            foreach (self::retired($environment, $dir) as $file => $count) {
                $done[] = basename($dir) . ": $count setting" . ($count > 1 ? 's' : '') . ' that stop a simulator of its core commented in ' . substr($file, strlen($dir) + 1);
                $restart[basename($dir)] = true;
            }
            // The tables of the search, with the columns the helpers read now (a grid made or moved from an older version)
            foreach (self::searchColumns($environment, $dir) as $line) {
                $done[] = basename($dir) . ": $line";
            }
            // Every ini may hold a password and the web server reads them (the helpers): theirs, and nobody else's
            if (!GridFileService::protect($dir, GridFileService::canGiveWebGroup())) {
                $done[] = basename($dir) . ': some ini files could not be given to the group of the web server';
            }
            try {
                $repair = (new GridOptions(Grid::at($environment, $dir)))->repair(true);
            } catch (\Throwable $e) {
                $done[] = basename($dir) . ': the options could not be repaired: ' . $e->getMessage();

                continue;
            }
            if ($repair['applied'] === []) {
                continue;
            }
            $simulators = implode(', ', array_keys($repair['simulators']));
            $done[] = basename($dir) . ': options laid again in its simulators ' . $simulators . ': ' . implode(', ', $repair['applied']);
            $restart[basename($dir)] = true;
            // The restart is said once, after all of them
            array_push($done, ...array_map(static fn(string $note): string => basename($dir) . ": $note", array_filter($repair['notes'], static fn(string $note): bool => !str_ends_with($note, "\nopensim restart"))));
        }
        // Said once, with its command: of the grid when there is one only
        $restart === [] || ($done[] = "what was changed is taken at their next start\nopensim restart" . (count($restart) === 1 ? ' ' . array_key_first($restart) : ''));

        return $done;
    }

    /**
     * The settings of the ini files of a grid that stop a simulator of its core, commented (RetiredSettings).
     *
     * @return array<string,int> the files changed, with how many lines
     */
    private static function retired(Environment $environment, string $dir): array
    {
        try {
            $grid = Grid::at($environment, $dir);
            $core = $grid->coreDirectory() ?: $environment->layout->coreDirectory();
        } catch (\Throwable) {
            return [];
        }
        // The folder of the map tiles the grid gives its simulators, and the account they run as (MapRenderer)
        $context = ['folder' => trim((string) $grid->config()?->find('Map', 'MapTilesDirectory'), " \t\""), 'account' => $environment->layout->systemUser()];
        $changed = [];
        foreach ([...(glob("$dir/*.ini") ?: []), ...(glob("$dir/*/*.ini") ?: [])] as $file) {
            ($count = RetiredSettings::repair($file, $core, $context)) > 0 && ($changed[$file] = $count);
        }

        return $changed;
    }

    /**
     * The columns later versions read, added to the tables of the search of a grid (SearchTables::upgrade()); nothing when its
     * search database is not reachable from here.
     *
     * @return list<string>
     */
    private static function searchColumns(Environment $environment, string $dir): array
    {
        try {
            $config = Grid::at($environment, $dir)->config();
            $db = $config === null ? null : \W4OS\Engine\Data\Connections::pdo($config, \W4OS\Engine\Data\Database::Search);
            // Never the search another install keeps (MaintainSearch = false)
            $added = $db !== null && $db->connected && \W4OS\Engine\Services\SearchTasks::maintains($config) ? \W4OS\Engine\Services\SearchTables::upgrade($db) : [];
        } catch (\Throwable) {
            return [];
        }

        return $added === [] ? [] : ['search tables: added ' . implode(', ', $added)];
    }

    /**
     * The addresses of the pages of a grid that has helpers put right (PageAddress): the web search, the search page of the login and
     * the profiles in its Robust, the page the site declared else the helpers' one; the search in the world in the files of its
     * simulators, the script of the helpers. The profiles a grid has (ProfileServiceURL) without their page get it. A right
     * address stays; one the grid cannot replace stays too, the health says it.
     *
     * @return list<string> what was put right
     */
    private static function pages(Environment $environment, string $dir): array
    {
        try {
            $grid = Grid::at($environment, $dir);
            if ($grid->helpersUrl() === null || ($file = $grid->isStandalone() ? null : $grid->robustIni()) === null || !is_file($file)) {
                return [];
            }
            $config = $grid->config();
        } catch (\Throwable) {
            return [];
        }
        $done = [];
        $constants = array_map(static fn($v): string => trim((string) $v, " \t\""), $config?->section('Const') ?? []);
        $robust = array_map(static fn(string $a): string => rtrim(\W4OS\Engine\Config\ConfigReader::replaceConstants($a, $constants), '/'), ['${Const|BaseURL}:${Const|PublicPort}', '${Const|PrivURL}:${Const|PrivatePort}']);
        $site = rtrim((string) $grid->site(), '/');
        $written = static fn(string $url): string => '"' . ($site !== '' && str_starts_with($url, "$site/") ? '${Const|WebURL}' . substr($url, strlen($site)) : $url) . '"';
        $declared = \W4OS\Engine\Provisioning\Web\SitePages::declared($grid);
        $own = array_values(array_filter([$site, (string) $grid->helpersUrl()]));
        $profiles = trim((string) $config?->find('UserProfiles', 'ProfileServiceURL')) !== '';
        $pages = [
            ['GridInfoService', 'web_profile_url', $declared['profile'] ?? rtrim($grid->helperUrl('profile'), '/') . '/[AGENT_NAME]', $profiles],
            ['GridInfoService', 'search', $declared['search'] ?? $grid->helperUrl('search'), false],
            ['LoginService', 'SearchURL', $declared['search'] ?? $grid->helperUrl('search'), false],
        ];
        \W4OS\Engine\Models\AddressHistory::around($grid, static function () use ($file, $pages, $robust, $own, $written, &$done, $grid): void {
            $read = \W4OS\Engine\Config\ConfigReader::load($file);
            $ini = \W4OS\Engine\Config\IniEditor::load($file);
            foreach ($pages as [$section, $key, $right, $needed]) {
                $now = trim((string) ($read[$section][$key] ?? ''), " \t\"");
                // The page of another server is the one a manager gave: never replaced
                $why = $now === '' ? ($needed ? 'the profiles of the grid have no page' : null) : \W4OS\Engine\Provisioning\Web\PageAddress::invalid($section, $key, $now, $robust, $own);
                if ($why === null || $right === '' || \W4OS\Engine\Provisioning\Web\PageAddress::invalid($section, $key, $right, $robust) !== null) {
                    continue;
                }
                $ini->set($section, $key, $written($right));
                $done[] = "[$section] $key is now $right. It was " . ($now === '' ? 'empty' : $now) . ": $why.";
            }
            $done === [] || $ini->save($file);
        });
        // The search in the world, in the files of its simulators that say it
        $query = $grid->helperUrl('query');
        foreach ($query === '' ? [] : [...(glob("$dir/*.ini") ?: []), ...(glob("$dir/*/*.ini") ?: [])] as $path) {
            $ini = \W4OS\Engine\Config\IniEditor::load($path);
            $now = \W4OS\Engine\Config\ConfigReader::replaceConstants(trim((string) $ini->get('Search', 'SearchURL'), " \t\""), $constants);
            $why = $now === '' ? null : \W4OS\Engine\Provisioning\Web\PageAddress::invalid('Search', 'SearchURL', $now);
            if ($why === null) {
                continue;
            }
            $ini->set('Search', 'SearchURL', $written($query));
            $ini->save($path);
            $done[] = '[Search] SearchURL of ' . substr($path, strlen($dir) + 1) . " is now $query. It was $now: $why.";
        }

        return $done;
    }

    /**
     * The values of the ini files of a grid (its folder, its simulators, its includes) in single quotes, put in double quotes
     * (IniEditor::doubleQuoted()); the owner and the mode of a file left as they are.
     *
     * @return array<string,int> the files changed, with how many lines
     */
    private static function quotes(string $dir): array
    {
        $changed = [];
        foreach ([...(glob("$dir/*.ini") ?: []), ...(glob("$dir/*/*.ini") ?: []), ...(glob("$dir/*/*/*.ini") ?: [])] as $file) {
            $text = (string) @file_get_contents($file);
            $count = 0;
            $new = \W4OS\Engine\Config\IniEditor::doubleQuoted($text, $count);
            if ($count > 0 && $new !== $text && ($handle = @fopen($file, 'c')) !== false) {
                ftruncate($handle, 0);
                fwrite($handle, $new);
                fclose($handle);
                $changed[$file] = $count;
            }
        }

        return $changed;
    }

    /**
     * The connection strings of the ini files of a grid (its folder, its simulators, its includes) to a database of this machine,
     * `SslMode=None;` added where they say no SslMode; the commented lines, the other hosts and the form of each line left as they
     * are, the owner and the mode of a file too.
     *
     * @return array<string,int> the files changed, with how many lines
     */
    private static function localTls(string $dir): array
    {
        $changed = [];
        $files = [...(glob("$dir/*.ini") ?: []), ...(glob("$dir/*/*.ini") ?: []), ...(glob("$dir/*/*/*.ini") ?: [])];
        foreach ($files as $file) {
            $text = (string) @file_get_contents($file);
            $count = 0;
            $new = (string) preg_replace_callback(
                '/^([ \t]*[A-Za-z_]*ConnectionString[ \t]*=[ \t]*)("?)([^"\r\n]*)("?)([ \t]*)$/mi',
                static function (array $m) use (&$count): string {
                    $fixed = \W4OS\Engine\Config\ConnectionString::withLocalTls($m[3]);
                    if ($fixed === null) {
                        return $m[0];
                    }
                    $count++;

                    return $m[1] . $m[2] . $fixed . $m[4] . $m[5];
                },
                $text,
            );
            if ($count > 0 && $new !== $text && ($handle = @fopen($file, 'c')) !== false) {
                ftruncate($handle, 0);
                fwrite($handle, $new);
                fclose($handle);
                $changed[$file] = $count;
            }
        }

        return $changed;
    }
}
