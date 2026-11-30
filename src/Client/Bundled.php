<?php

namespace W4OS\Engine\Client;

use W4OS\Engine\Api\Api;
use W4OS\Engine\Api\Router;
use W4OS\Engine\Config\ConnectionString;
use W4OS\Engine\Config\Layout;
use W4OS\Engine\Config\SettingsStore;
use W4OS\Engine\Models\Grid;
use W4OS\Engine\Models\SiteDescription;
use W4OS\Engine\Provisioning\GridConf;
use W4OS\Engine\Provisioning\Presets;
use W4OS\Engine\Provisioning\RemoteGridPlanner;
use W4OS\Engine\Runtime\Environment;

/**
 * The engine a site bundles, used as a library, the same for every bridge: no package of the system, nothing read from the install
 * of the server, no folder of config. Its grid is made of what the engine of the grid's machine says of it for a site (its API:
 * GET /grids/{grid}/site-description), or described from its login address and the database of its Robust, written in a folder
 * of the site. Its databases are reached with the access the site gives (`database`), each with its own name; what it writes is
 * in the site's folders. The helpers a site bundles with it are theirs to serve (the helpers' Embedded).
 *
 *     $bundled = new Bundled(['login' => 'http://yourgrid.org:8002', 'database' => [...]], $folder, $fetch);
 *     [$status, $body, $headers] = $bundled->route('GET', '/grids/' . $bundled->nick() . '/info');
 */
final class Bundled
{
    private ?Environment $environment = null;

    private ?Router $router = null;

    private ?Router $public = null;

    private ?string $nick = null;

    /**
     * @param array<string,mixed> $settings login (the address of a grid it describes), database (host, port, name, user, password),
     *     grid, helpers (the address the site serves the helpers of a described grid at: their base, which nothing else tells them)
     * @param string $root the folder of the site where a described grid is written (etc/grids/<nick>)
     * @param \Closure(string $url): ?string $fetch the body at an address (get_grid_info of a described grid)
     * @param string $cache the folder of the caches of the engine for this site (the pictures it converts...), one the site writes to
     * @param ?SettingsStore $store the settings the site keeps for the engine, read before the files of the grid
     * @param ?\Closure(): ?array<string,mixed> $describe what the engine of the grid's machine says of it for a site
     *     (GET /grids/{grid}/site-description), null when it cannot tell
     */
    public function __construct(private array $settings, private string $root, private \Closure $fetch, private string $cache = '', private ?SettingsStore $store = null, private ?\Closure $describe = null) {}

    /** The grid, once made. */
    private ?Grid $grid = null;

    /** The nick of the grid, as the engine knows it. */
    public function nick(): string
    {
        $this->grid();

        return (string) $this->nick;
    }

    /**
     * A call to the engine API, as the API answers it.
     *
     * @return array{int, string, array<string,string>} the status, the body, the headers
     */
    public function route(string $method, string $path, ?string $body = null): array
    {
        $this->router ??= new Router($this->api());
        parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
        $response = $this->router->route($method, (string) parse_url($path, PHP_URL_PATH), $query, (string) $body);

        return [$response->status, $response->body(), $response->headers];
    }

    /**
     * A request of the web to the engine (a picture of the grid): locked, the engine answers only what it says is public
     * (Router::PUBLIC), never the rest of its API, which the site asks in-process (route()).
     *
     * @return array{int, string, array<string,string>} the status, the body, the headers
     */
    public function publicRoute(string $method, string $path, ?string $body = null): array
    {
        $this->public ??= new Router($this->api(), authenticator: new \W4OS\Engine\Security\Locked());
        parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
        $response = $this->public->route($method, (string) parse_url($path, PHP_URL_PATH), $query, (string) $body);

        return [$response->status, $response->body(), $response->headers];
    }

    /**
     * The grid: made of what the engine of its machine says of it for a site (`describe`), else described from its login address
     * (`login`); never read from a folder of config. Null when neither tells it.
     */
    public function grid(): ?Grid
    {
        if ($this->grid !== null) {
            return $this->grid;
        }
        $description = $this->describe !== null ? ($this->describe)() : null;
        if (is_array($description) && trim((string) ($description['grid']['nick'] ?? '')) !== '') {
            $this->grid = SiteDescription::grid($this->environment(), $description);
            $this->nick = $this->grid->nick();

            return $this->grid;
        }
        $login = rtrim(trim((string) ($this->settings['login'] ?? '')), '/');
        if ($login === '') {
            return null;
        }
        $this->nick ??= $this->describe($login, $this->environment());

        return $this->grid = Grid::find($this->environment(), $this->nick);
    }

    /** The API of the engine for the grid of the site, whatever folder it would look in. */
    /**
     * What the engine leaves for after its answer (a health checked again after a change of the config, a simulator that
     * registered): the site calls it once its page is sent and its visitor freed.
     */
    public function finish(): void
    {
        $this->router?->terminate();
        $this->public?->terminate();
    }

    private function api(): Api
    {
        return new Api($this->environment(), config: static fn (Grid $grid) => $grid->config(), grids: fn (string $nick) => $nick === $this->nick() ? $this->grid() : null);
    }

    /**
     * The engine of the grid, from the site's own settings, never the install of the server: what it writes in the site's folders
     * (a described grid in its own etc), its databases with the access the site gives (`database`, DatabaseAccess), the settings it
     * keeps (`store`).
     */
    private function environment(): Environment
    {
        return $this->environment ??= Environment::system(new Layout([
            'EtcRoot' => "$this->root/etc",
            'VarRoot' => "$this->root/var",
            'DataRoot' => "$this->root/var/data",
            'TasksRoot' => "$this->root/var/cron",
            'CacheRoot' => $this->cache !== '' ? $this->cache : "$this->root/cache",
            'LogsRoot' => "$this->root/logs",
            'BackupRoot' => "$this->root/backups",
        ]), databases: $this->databaseAccess(), settings: $this->store);
    }

    /**
     * The access to the databases of the grid the site gives (its setting `database`: host, with its port or not, port, user,
     * password), applied to every database of the grid, each its own name; null when it gives none.
     */
    private function databaseAccess(): ?\W4OS\Engine\Data\DatabaseAccess
    {
        $db = (array) ($this->settings['database'] ?? []);
        $host = trim((string) ($db['host'] ?? ''));
        $port = isset($db['port']) && (string) $db['port'] !== '' ? (int) $db['port'] : null;
        if (preg_match('/^(.+):(\d+)$/', $host, $m) === 1) {
            [$host, $port] = [$m[1], (int) $m[2]];
        }
        $user = trim((string) ($db['user'] ?? ''));
        if ($host === '' && $user === '') {
            return null;
        }

        return new \W4OS\Engine\Data\DatabaseAccess($host, $port, $user, (string) ($db['password'] ?? ''));
    }

    /**
     * Writes the description of a grid that runs elsewhere, as the engine plans it from its login address (RemoteGridPlanner: what
     * the grid says of itself, its nick checked, never changed): `<nick>.conf` (a remote grid, GridConf) and `Helpers.ini` (the
     * database of its Robust and its grid info, for the engine and the helpers).
     *
     * @return string the nick of the grid
     * @throws EngineException when the engine refuses the grid (a nick that is not one, the one of a grid of this machine)
     */
    private function describe(string $login, Environment $environment): string
    {
        $scheme = (string) (parse_url($login, PHP_URL_SCHEME) ?: 'http');
        $said = [];
        $plan = function () use ($environment, $login, $scheme, &$said): array {
            return RemoteGridPlanner::with([
                'environment' => $environment,
                'says' => function (string $host, int $port) use ($scheme, &$said): array {
                    return $said = $this->says("$scheme://$host:$port");
                },
            ])->plan(['address' => $login] + (trim((string) ($this->settings['grid'] ?? '')) === '' ? [] : ['nick' => trim((string) $this->settings['grid'])]));
        };
        $planned = $plan();
        // A grid described from another login address (changed in the settings): described again, its cache dropped
        if ($planned['grid'] !== null && $this->forgetsOther($planned['grid'], rtrim($login, '/').'/')) {
            $planned = $plan();
        }
        if ($planned['error'] !== null || $planned['grid'] === null) {
            throw new EngineException(503, (string) ($planned['error'] ?? 'The grid cannot be described.'), ['code' => 'channel-unavailable']);
        }
        $grid = $planned['grid']->describe();
        (new GridConf())->writeRemote($grid, new Presets([], $environment->layout->etcRoot()));
        $directory = (string) $grid['directory'];
        $db = (array) ($this->settings['database'] ?? []);
        $port = (int) ($db['port'] ?? 3306);
        $source = (string) ($db['host'] ?? 'localhost').($port === 3306 ? '' : ":$port");
        $connection = (string) ConnectionString::for($source, (string) ($db['name'] ?? ''), (string) ($db['user'] ?? ''), (string) ($db['password'] ?? ''));
        // The base of the helpers the site serves: a grid described from its login address has no web site to tell it
        $helpers = rtrim(trim((string) ($this->settings['helpers'] ?? '')), '/');
        $files = [
            'Helpers.ini' => self::ini((preg_match('#^https?://#i', $helpers) ? ['Helpers' => ['HelpersURL' => $helpers]] : []) + [
                'DatabaseService' => ['StorageProvider' => 'OpenSim.Data.MySQL.dll', 'ConnectionString' => $connection],
                'GridInfoService' => $said + ['login' => rtrim($login, '/').'/'],
            ]),
        ];
        is_dir($directory) || mkdir($directory, 0750, true);
        foreach ($files as $name => $content) {
            $file = "$directory/$name";
            if (! is_file($file) || file_get_contents($file) !== $content) {
                file_put_contents($file, $content);
                chmod($file, 0640);
            }
        }

        return (string) $grid['nick'];
    }

    /**
     * Whether the description of a grid was made here from another login address than this one (the login its Helpers.ini keeps),
     * then forgotten: its description and its cache, the folders of the site only. One made from this login, or never made here,
     * stays.
     */
    private function forgetsOther(Grid $grid, string $login): bool
    {
        $helpers = $grid->directory().'/Helpers.ini';
        $made = is_file($helpers) ? (string) (parse_ini_file($helpers, true, INI_SCANNER_RAW)['GridInfoService']['login'] ?? '') : '';
        if ($made === '' || $made === $login) {
            return false;
        }
        $ours = fn (string $path) => array_filter([$this->root, $this->cache], fn (string $base) => $base !== '' && str_starts_with($path, rtrim($base, '/').'/')) !== [];
        $description = $grid->directory().'/'.$grid->nick().'.conf';
        $ours($description) && is_file($description) && unlink($description);
        $cache = $grid->cacheDirectory();
        if ($cache !== '' && $ours($cache) && is_dir($cache)) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($cache, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                $file->isDir() && ! $file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($cache);
        }

        return true;
    }

    /**
     * What a grid says of itself (get_grid_info at its address), empty when it does not answer.
     *
     * @return array<string,string>
     */
    private function says(string $address): array
    {
        $xml = ($this->fetch)(rtrim($address, '/').'/get_grid_info');
        $info = [];
        if (is_string($xml) && ($doc = @simplexml_load_string($xml)) !== false) {
            foreach ($doc->children() as $element) {
                $info[$element->getName()] = trim((string) $element);
            }
        }

        return $info;
    }

    /** @param array<string,array<string,string>> $sections */
    private static function ini(array $sections): string
    {
        $out = "; Written by the site from its settings: changed there, not here\n";
        foreach ($sections as $section => $values) {
            $out .= "\n[$section]\n";
            foreach ($values as $key => $value) {
                $out .= "$key = \"".str_replace('"', '', (string) $value)."\"\n";
            }
        }

        return $out;
    }
}
