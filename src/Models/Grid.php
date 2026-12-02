<?php

declare(strict_types=1);

namespace W4OS\Engine\Models;

use W4OS\Engine\Data\Listing;
use W4OS\Engine\Config\ConfigReader;
use W4OS\Engine\Config\ConnectionString;
use W4OS\Engine\Config\GridConfig;
use W4OS\Engine\I18n\Catalog;
use W4OS\Engine\Controllers\AbstractController;
use W4OS\Engine\Controllers\RobustController;
use W4OS\Engine\Data\Collection;
use W4OS\Engine\Data\Connections;
use W4OS\Engine\Data\Database;
use W4OS\Engine\Services\DefaultDestinations;
use W4OS\Engine\Provisioning\GridPlan;
use W4OS\Engine\Provisioning\LocationFinder;
use W4OS\Engine\Provisioning\Slug;
use W4OS\Engine\Hypergrid\Destination;
use W4OS\Engine\Network\GridInfoCache;
use W4OS\Engine\Text\DestinationList;
use W4OS\Engine\Runtime\Environment;
use W4OS\Engine\Result;
use W4OS\Engine\Exceptions\InstanceFailed;
use W4OS\Engine\Runtime\Outcome;

/**
 * A grid: the folder `<etc>/grids/<nick>` that holds its Robust config, its description (`<nick>.conf`) and the configs of
 * its simulators (`<name>.ini` in the folder of the simulators). A grid is run from this machine (its Robust, its simulators) or only described here, its
 * Robust being elsewhere.
 *
 * The services of a grid (its Robust) start, stop and restart on their own: its simulators do not need to restart with them.
 * They are included when asked, and then stop first and start last.
 *
 * It is the same object whatever it is read from, and it owns what is known of the grid. Where it comes from (`sources()`, `in()`):
 *
 *  - its folder on this machine (`at()`, `find()`, `all()`): the Robust config and the description;
 *  - a plan, a grid that is not made yet (`planned()`);
 *  - a description given (`described()`): what the setup asks of a grid run elsewhere, a test;
 *  - what the grid says of itself at its public port, /get_grid_info (`announced()`).
 *
 * What a source does not tell has the value of a grid by the book (DEFAULTS). The xmlrpc calls of the hypergrid, the tables of
 * OpenSimSearch, the console and the database give the same properties when they are read.
 */
final class Grid extends InstalledModel implements \W4OS\Engine\Hypergrid\Reachable
{
    use \W4OS\Engine\Hypergrid\TeleportLinks;

    use HasName {
        validateName as private validateGridName;
    }

    /** The rule of the name of a grid: letters, digits, space, dot, hyphen and apostrophe (Olivier's grid). */
    private const NAME = ['punctuation' => ".'-"];

    /** The files that hold the Robust config, the first that exists is the one. */
    private const ROBUST_FILES = ['Robust.HG.ini', 'Robust.ini'];

    /** The `WelcomeMessage` of the examples of OpenSimulator's files: no message of the grid's own. */
    private const STOCK_WELCOME = 'Welcome, Avatar!';

    /** Where a grid is known from. */
    public const FOLDER = 'folder';
    public const PLAN = 'plan';
    public const DESCRIBED = 'described';
    public const ANNOUNCED = 'announced';
    /** A grid of an existing install run where it is: its [Grid <nick>] section in the config of the suite says where its files are */
    public const IN_PLACE = 'in-place';

    /** What a grid is when its sources do not say. */
    private const DEFAULTS = [
        'nick' => '',
        'name' => '',
        'slug' => '',
        'hypergrid' => true,
        'regionSpacing' => 0,
        'center' => '',
        'regionFlags' => [],
        'directory' => '',
        'robustIni' => '',
        'coreDirectory' => '',
        'baseHostname' => 'localhost',
        'publicPort' => 8002,
        'privatePort' => 8003,
        'databaseHost' => 'localhost',
        'databaseName' => '',
        'databaseUser' => 'opensim',
        'databasePassword' => '',
        'dataDirectory' => '',
        'cacheDirectory' => '',
        'logsDirectory' => '',
        'remote' => false,
        'standalone' => false,
        'preset' => '',
        'planned' => false,
        'connectors' => [],
        // The text of its list of destinations a description gives (SiteDescription)
        'destinationsText' => '',
        'webUrl' => '',
        'helpers' => false,
        'helpersPath' => '/helpers',
        'search' => 'internal',
        'offline' => '',
        'options' => null,
    ];

    /** @var array{0:array<string,string>,1:bool}|null what the grid said of itself, asked once */
    private ?array $info = null;

    /** @var array<string,array{members:int,visitors:int}>|false|null who is in its regions, read once (false until read) */
    private array|false|null $presence = false;

    /** Its web map, made once */
    private ?\W4OS\Engine\Services\WebMap $webMap = null;

    /**
     * @param ?array<string,mixed> $values what the sources say, by the names of DEFAULTS; null for a grid of this machine, read
     *        from its folder when asked
     * @param list<string> $sources
     */
    /** The config an application gives the grid (a site that has the engine in its own folder), in place of its files */
    private ?GridConfig $given = null;

    private function __construct(
        Environment $environment,
        private readonly string $directory,
        private ?array $values = null,
        private readonly array $sources = [self::FOLDER],
        private readonly ?string $placed = null,
    ) {
        parent::__construct($environment);
    }

    /** A grid in place: its files where they are, its folder the one of its Robust config (InPlaceGrids). */
    public static function inPlace(Environment $environment, string $nick): ?self
    {
        $robust = $environment->layout->grids()[$nick]['RobustIni'] ?? '';

        if ($robust === '') {
            return null;
        }
        // What its helpers keep that OpenSimulator has no place for: in its section, never in a file of the install
        $kept = $environment->settings ?? new \W4OS\Engine\Config\InPlaceSettings((string) $environment->layout->file(), $nick);

        return new self($environment->withSettings($kept), dirname($robust), null, [self::FOLDER, self::IN_PLACE], $nick);
    }

    /** @return array<string,string> its section in the config of the suite, as the file says it now (empty for another grid) */
    public function placement(): array
    {
        if ($this->placed === null) {
            return [];
        }

        return \W4OS\Engine\Config\InPlaceGrids::section((string) $this->environment->layout->file(), $this->placed)
            ?: ($this->environment->layout->grids()[$this->placed] ?? []);
    }

    /**
     * Its config: the one an application gives it (Grid::described()), else the files of its folder on this machine (Robust,
     * OpenSim.ini, its simulators, Helpers.ini); null when it has neither. Every setting of a grid is read here.
     */
    public function config(): ?GridConfig
    {
        // Made once while its files do not change (a page asks it again and again; a setup that writes them is read anew)
        $key = $this->configKey();
        if ($this->config !== null && $this->config[0] === $key) {
            return $this->config[1];
        }
        $this->config = [$key, $this->makeConfig()];

        return $this->config[1];
    }

    /** @var ?array{0:string,1:?GridConfig} the config made (config()), with the files it was made from */
    private ?array $config = null;

    /** What config() is made from: the files of the folder of the grid and of its simulators (time, size, inode), its settings. */
    private function configKey(): string
    {
        $parts = [];
        if ($this->directory !== '') {
            // The folder of its preset too: the OpenSim.ini its simulators read is there
            $preset = \W4OS\Engine\Provisioning\SimulatorMaster::presetDir($this->directory);
            $more = $preset === null ? [] : (glob("$preset/*") ?: []);
            foreach ([...(glob("$this->directory/*") ?: []), ...(glob("$this->directory/*/*") ?: []), ...(glob("$this->directory/sims/*/*") ?: []), ...$more] as $file) {
                $stat = @stat($file);
                $stat !== false && ($parts[] = "$file:{$stat['mtime']}:{$stat['size']}:{$stat['ino']}");
            }
        }

        return hash('xxh128', implode('|', $parts) . '|' . json_encode($this->environment->settings?->all() ?? []) . '|' . spl_object_id($this->environment));
    }

    private function makeConfig(): ?GridConfig
    {
        $config = $this->given ?? ($this->placed !== null ? $this->placedConfig() : ($this->directory !== '' && is_dir($this->directory) ? GridConfig::fromFolder($this->directory, ['Helpers' => 'Helpers.ini']) : null));
        // The settings the application keeps, read first
        $kept = $this->environment->settings?->all() ?? [];
        $kept !== [] && ($config = ($config ?? new GridConfig())->withSettings($kept));
        // The access to the databases the application gives: its server and its credentials, for every database of the grid
        $access = $this->environment->databases;

        return $config !== null && $access !== null ? $config->withDatabaseAccess($access) : $config;
    }

    /** The config of a grid in place: its Robust and its simulators, from their files where they are. */
    private function placedConfig(): GridConfig
    {
        $files = ['Robust' => (string) ($this->placement()['RobustIni'] ?? '')];
        foreach (\W4OS\Engine\Config\InPlaceGrids::simulators((string) $this->placed, $this->placement()) as $simulator) {
            $files['simulators/' . $simulator['name']] = $simulator['ini'];
        }

        return GridConfig::fromFiles($files);
    }

    /** Where the settings of its helpers are read: the config given, else its folder. */
    private function helpersSource(): string|GridConfig
    {
        // No folder: never a file of the root of the machine
        return $this->given ?? ($this->directory !== '' ? $this->directory : new GridConfig());
    }

    /**
     * The fields of a grid, in the standard format of the forms (see Forms\FieldSet): what the setup asks to make or to change one,
     * and what any other form about a grid (administration) shows. The groups are the screens of the setup.
     *
     * @param array{cores?:array<string,string>,modify?:bool} $options the cores to run it (folder => name; with one there is no
     *        question) and whether the grid exists (its nick is not changed)
     * @return list<array<string,mixed>>
     */
    public static function fields(array $options = []): array
    {
        $cores = $options['cores'] ?? [];

        return [
            [
                'name' => 'name',
                'group' => 'grid',
                'type' => 'string',
                'required' => true,
                'label' => _('Grid name'),
                'callback' => [self::class, 'validateName'],
                'normalize' => [self::class, 'normalizeName'],
                // Its grid info sends it, ASCII only (GridInfoText)
                'transliterated' => _("transliterated: OpenSim's grid info cannot send non-ASCII characters"),
            ],
            [
                // The nick names the folder, the database and the instances: it is not changed afterwards
                'name' => 'nick',
                'follows' => ['name'],
                'group' => 'grid',
                'type' => 'string',
                'required' => true,
                'label' => _('Grid nick (snake_case, hyphens kept)'),
                'callback' => [self::class, 'validateNick'],
                'description' => _('Names its folder, its database and its instances'),
                'enable' => !($options['modify'] ?? false),
            ],
            ['name' => 'hypergrid', 'group' => 'grid', 'type' => 'boolean', 'label' => _('Enable Hypergrid?')],
            [
                'name' => 'standalone',
                'group' => 'grid',
                'type' => 'boolean',
                'label' => _('Standalone? (one simulator is the whole grid, no Robust, no other simulator)'),
                'enable' => !($options['modify'] ?? false),
            ],
            [
                'name' => 'spacing',
                'group' => 'grid',
                'type' => 'integer',
                'required' => true,
                'label' => _('Free blocks between regions (0: side by side)'),
                'callback' => [self::class, 'validateSpacing'],
            ],
            [
                'name' => 'core',
                'group' => 'grid',
                'type' => 'select',
                'label' => _('OpenSim core to run this grid'),
                'options' => $cores,
                'enable' => count($cores) > 1,
            ],
            [
                'name' => 'hostname',
                'group' => 'network',
                'type' => 'string',
                'required' => true,
                'label' => _('Base hostname'),
                'callback' => [self::class, 'validateHostname'],
            ],
            [
                'name' => 'public_port',
                'group' => 'network',
                'type' => 'integer',
                'required' => true,
                'label' => _('Public port'),
                'callback' => [self::class, 'validatePort'],
            ],
            [
                'name' => 'private_port',
                'follows' => ['public_port'],
                'group' => 'network',
                'type' => 'integer',
                'required' => true,
                'label' => _('Private port'),
                'callback' => [self::class, 'validatePort'],
                // A standalone answers on one port
                'condition' => ['standalone' => false],
            ],
            [
                'name' => 'center',
                'group' => 'network',
                'type' => 'string',
                'required' => false,
                'label' => _('Center of the grid (x,y)'),
                'description' => _('Where new regions are searched from, kept; none: the place of its default region'),
                'callback' => [self::class, 'validateCenter'],
            ],
            [
                'name' => 'console',
                'group' => 'network',
                'type' => 'select',
                'label' => _('Console of the grid'),
                'options' => [
                    'rest' => _('Remote REST console (recommended)'),
                    'screen' => _('Screen session (on this machine)'),
                ],
                // The console of a standalone is the one of its simulator
                'condition' => ['standalone' => false],
            ],
            [
                'name' => 'console_port',
                'follows' => ['public_port', 'private_port'],
                'group' => 'network',
                'type' => 'integer',
                'required' => true,
                'label' => _('Console port'),
                'callback' => [self::class, 'validatePort'],
                'condition' => ['console' => 'rest', 'standalone' => false],
            ],
            [
                'name' => 'web_url',
                'follows' => ['hostname'],
                'group' => 'network',
                'type' => 'string',
                'required' => true,
                'label' => _('Web URL'),
                'callback' => [self::class, 'validateWebUrl'],
            ],
            [
                'name' => 'helpers',
                'group' => 'network',
                'type' => 'boolean',
                'label' => _('Serve the economy and the search of the grid with w4os-helpers?'),
            ],
            [
                'name' => 'helpers_path',
                'group' => 'network',
                'type' => 'string',
                'required' => true,
                'label' => _('Helpers path'),
                'description' => _('After the Web URL: the viewers add the name of the script'),
                'callback' => [self::class, 'validateHelpersPath'],
                'condition' => ['helpers' => true],
            ],
            ...self::optionFields($options),
            [
                'name' => 'database_host',
                'group' => 'database',
                'type' => 'string',
                'required' => true,
                'label' => _('Database host'),
            ],
            [
                'name' => 'database_name',
                'follows' => ['nick'],
                'group' => 'database',
                'type' => 'string',
                'required' => true,
                'label' => _('Database name'),
            ],
            [
                'name' => 'database_user',
                'group' => 'database',
                'type' => 'string',
                'required' => true,
                'label' => _('Database user'),
            ],
            [
                'name' => 'database_password',
                'group' => 'database',
                'type' => 'string',
                'required' => true,
                'label' => _('Database password'),
            ],
        ];
    }

    /** The shared search provider a grid can use instead of its own: the one of 2do.directory. */
    public const SHARED_SEARCH = 'https://2do.directory/helpers';

    /** The web search page of the shared search provider: empty while it has none, and the setup offers it no more. */
    public const SHARED_WEB_SEARCH = 'https://2do.directory/charm/search';

    /**
     * The options of a new grid, each with its default: what the setup offers to enable or not. They are decided when the grid is made;
     * after that `opensim enable|disable` and the files of the grid decide.
     *
     * @param array{modify?:bool} $options
     * @return list<array<string,mixed>>
     */
    private static function optionFields(array $options): array
    {
        $new = !($options['modify'] ?? false);

        return [
            [
                'name' => 'search',
                'group' => 'options',
                'type' => 'select',
                'label' => _('Search of the grid'),
                'options' => [
                    'internal' => _('Provided by this grid (w4os-helpers)'),
                    'shared' => _('Shared provider (2do.directory)'),
                    'disabled' => _('No search'),
                ],
                'callback' => static fn(mixed $value, array $answers): ?string => $value === 'internal' &&
                !($answers['helpers'] ?? true)
                    ? _('The search of this grid is served by w4os-helpers.')
                    : null,
                'enable' => $new,
            ],
            [
                'name' => 'offline',
                'group' => 'options',
                'type' => 'select',
                'label' => _('Offline messages'),
                'description' => _(
                    'The messages sent to an avatar who is not there wait for them. With the helpers (module V1) they are also mailed to the avatars who ask for it (Send IM to email in their viewer) and there is no limit; it needs the helpers running. With Robust (module V2) there is nothing more to run, but no mail, and 25 messages are kept per avatar (MaxOfflineIMs of Robust.ini).',
                ),
                'options' => [
                    'helpers' => _('Helpers (module V1): mailed on request, no limit'),
                    'robust' => _('The grid itself (module V2): nothing to run, no mail, 25 messages per avatar'),
                ],
                'callback' => static fn(mixed $value, array $answers): ?string => $value === 'helpers' &&
                !($answers['helpers'] ?? true)
                    ? _('The module V1 keeps its messages with w4os-helpers.')
                    : null,
                'enable' => $new,
            ],
            [
                'name' => 'economy',
                'group' => 'options',
                'type' => 'select',
                'label' => _('Currency'),
                'options' => ['beta' => _('BetaGridLikeMoneyModule (no real money)'), 'gloebit' => _('Gloebit')],
                'enable' => $new,
            ],
            [
                'name' => 'ossl',
                'group' => 'options',
                'type' => 'boolean',
                'label' => _('Allow more OSSL functions to parcel owners (NPC, animations, drawing...)?'),
                'enable' => $new,
            ],
            [
                'name' => 'web_server',
                'group' => 'options',
                'type' => 'select',
                'label' => _('Web server'),
                'options' => ['caddy' => 'Caddy', 'apache' => 'Apache', 'nginx' => 'nginx'],
                'condition' => ['helpers' => true],
                'enable' => $new,
            ],
            [
                'name' => 'web_site',
                'group' => 'options',
                'type' => 'select',
                'label' => _('Web site'),
                'options' => [
                    'helpers' => _('The helpers only'),
                    'website' => _('The helpers and the light website (w4os-site)'),
                ],
                'condition' => ['helpers' => true],
                'enable' => $new,
            ],
        ];
    }

    /**
     * The fields to join a grid whose Robust runs on another machine (or in another container): what a simulator needs of it, which
     * is kept for the next ones. Its name and its nick are the grid's own when they are left out.
     *
     * @return list<array<string,mixed>>
     */
    public static function remoteFields(): array
    {
        return [
            [
                'name' => 'address',
                'group' => 'remote',
                'type' => 'string',
                'required' => true,
                'label' => _('Address of the grid (host:port)'),
                'description' => _('Its public port, the one its viewers log in to'),
            ],
            [
                'name' => 'name',
                'group' => 'remote',
                'type' => 'string',
                'required' => false,
                'label' => _('Grid name'),
                'description' => _('Empty: the grid tells it'),
            ],
            [
                'name' => 'nick',
                'group' => 'remote',
                'type' => 'string',
                'required' => false,
                'label' => _('Grid nick (snake_case, hyphens kept)'),
                'description' => _('Empty: the grid tells it'),
            ],
            [
                'name' => 'private_port',
                'group' => 'remote',
                'type' => 'integer',
                'required' => false,
                'label' => _('Private port of the grid (only for its simulators, and this machine is one)'),
                'description' => _('Empty: the public port plus one'),
                'callback' => [self::class, 'validatePort'],
            ],
            [
                'name' => 'hypergrid',
                'group' => 'remote',
                'type' => 'boolean',
                'label' => _('Does the grid use Hypergrid?'),
            ],
        ];
    }

    /**
     * The name of a grid, typed. The grid of a standalone is its simulator and its region, which have its name (see
     * standaloneRegionName()).
     *
     * @param array<string,mixed> $answers
     */
    public static function validateName(mixed $value, array $answers = []): ?string
    {
        return Result::isTrue($answers['standalone'] ?? false)
            ? Region::validateName(self::standaloneRegionName((string) $value))
            : self::validateGridName($value);
    }

    /** The name a standalone gives to its simulator and its region: the name of the grid, a region has no dot (it becomes a space). */
    public static function standaloneRegionName(string $name): string
    {
        return trim((string) preg_replace('/ +/', ' ', str_replace('.', ' ', $name)));
    }

    /** The nick of a grid, as Slug::nick() makes it: small letters and digits, words joined by _ or -. */
    public static function validateNick(mixed $value): ?string
    {
        return Slug::isNick(trim((string) $value))
            ? null
            : _('invalid: small letters and digits, the words joined by _ or -, like friendly_fowl or mary-jane_world');
    }

    /** A host name or an IPv6 address in brackets: labels of ASCII letters, digits and hyphens (the viewers refuse any other character). */
    private const HOST = '[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?)*|\[[0-9A-Fa-f:.]+\]';

    /** The host name of a grid. */
    public static function validateHostname(mixed $value): ?string
    {
        return preg_match('~^(?:' . self::HOST . ')$~', trim((string) $value)) === 1 ? null : _('invalid (host name)');
    }

    /** The web address of a grid: http or https, the host, a port and a path if any. */
    public static function validateWebUrl(mixed $value): ?string
    {
        return preg_match('~^https?://(?:' . self::HOST . ')(?::\d{1,5})?(?:/\S*)?$~i', trim((string) $value)) === 1
            ? null
            : _('invalid (https://host)');
    }

    /** A host name is lower case. */
    public static function normalizeHostname(string $host): string
    {
        return strtolower(trim($host));
    }

    /**
     * The host and the port a login address says, with or without the scheme (host, host:port, http://host:port/); nothing for what it
     * does not say. http is the only scheme handled for now: https is told, anything else is not an address.
     *
     * @return array{0:array{hostname?:string,public_port?:int},1:?string} what the address says, the problem
     */
    public static function parseLoginUri(string $uri): array
    {
        $uri = trim($uri);
        if ($uri === '') {
            return [[], null];
        }
        $pattern = '~^(?:(?P<scheme>[A-Za-z][A-Za-z0-9+.-]*)://)?(?P<host>' . self::HOST . ')(?::(?P<port>\d{1,5}))?/?$~';
        if (
            preg_match($pattern, $uri, $m) !== 1 ||
            (($m['port'] ?? '') !== '' && self::validatePort($m['port']) !== null) ||
            (($m['scheme'] ?? '') !== '' && !in_array(strtolower($m['scheme']), ['http', 'https'], true))
        ) {
            return [[], _('invalid (host:port)')];
        }
        $found = ['hostname' => self::normalizeHostname($m['host'])];
        ($m['port'] ?? '') !== '' && ($found['public_port'] = (int) $m['port']);

        return [$found, (strtolower($m['scheme'] ?? '') ?: 'http') === 'http' ? null : _('https not supported')];
    }

    /** A port number. */
    public static function validatePort(mixed $value): ?string
    {
        $port = trim((string) $value);

        return ctype_digit($port) && (int) $port >= 1 && (int) $port <= 65535 ? null : _('Enter a port number.');
    }

    /** A number of free blocks between regions. */
    public static function validateSpacing(mixed $value): ?string
    {
        return ctype_digit(trim((string) $value)) && (int) $value <= 50 ? null : _('A number of blocks, 0 to 50.');
    }

    /** A place of the map, x,y. */
    public static function validateCenter(mixed $value): ?string
    {
        // None: the grid takes the place of its regions (centerPlace())
        return trim((string) $value) === '' || LocationFinder::parse((string) $value) !== null ? null : _('Use x,y (e.g. 4300,7100).');
    }

    /** The path of the helpers on the web site. */
    public static function validateHelpersPath(mixed $value): ?string
    {
        return preg_match('#^/?[A-Za-z0-9._/-]*$#', trim((string) $value)) === 1 ? null : _('A path such as /helpers.');
    }

    /** The grid whose folder is given. */
    public static function at(Environment $environment, string $directory): self
    {
        return new self($environment, rtrim($directory, '/'));
    }

    /**
     * The grid a command or a request names: by its nick (find()), else the only one whose nick or name has the same letters and
     * digits, whatever its capitals and its spaces ("Kimbe Test", kimbetest for kimbe_test). Null when none is.
     *
     * @throws \W4OS\Engine\Exceptions\InvalidValue when several grids have that name: they are said by their nicks
     */
    public static function called(Environment $environment, string $given): ?static
    {
        $given = trim($given);
        if (($grid = self::find($environment, $given)) !== null) {
            return $grid;
        }
        $letters = static fn(string $text): string => (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($text));
        if ($letters($given) === '') {
            return null;
        }
        $same = array_values(array_filter(
            self::all($environment)->items(),
            static fn(Grid $grid): bool => in_array($letters($given), [$letters($grid->nick()), $letters($grid->name())], true),
        ));
        if (count($same) > 1) {
            $nicks = array_map(static fn(Grid $grid): string => $grid->nick(), $same);
            sort($nicks);
            throw \W4OS\Engine\Exceptions\InvalidValue::because('invalid-request', sprintf("several grids are called '%s': %s.\nGive the nick of one", $given, implode(', ', $nicks)));
        }

        return $same[0] ?? null;
    }

    /** The grid of this nick on this machine, null when there is none: a Robust config or the description of a remote grid. */
    public static function find(Environment $environment, string $nick): ?static
    {
        if ($nick === '' || preg_match('/^[A-Za-z0-9._-]+$/', $nick) !== 1) {
            return null;
        }
        $root = rtrim($environment->layout->etcRoot(), '/') . '/grids';
        // A nick is in small letters: the same in capitals finds the grid, by the name of its folder (whatever the file system)
        $names = is_dir($root) ? (scandir($root) ?: []) : [];
        if (!in_array($nick, $names, true)) {
            foreach ($names as $name) {
                if (strcasecmp($name, $nick) === 0) {
                    $nick = $name;
                    break;
                }
            }
        }
        $directory = "$root/$nick";
        if (!in_array($nick, $names, true) || !is_dir($directory)) {
            return self::inPlace($environment, $nick) ?? ($nick !== strtolower($nick) ? self::inPlace($environment, strtolower($nick)) : null);
        }
        $grid = new self($environment, $directory);

        return $grid->isKnown() ? $grid : null;
    }

    /**
     * The grids of this machine.
     *
     * Options: `search` (words of the nick, the name or the address), `sort` ("name", "nick", "port desc"), `filters` (`remote`,
     * `enabled`, `hypergrid`: yes or no), `page` and `perPage`.
     */
    public static function all(Environment $environment, array $options = []): Collection
    {
        $grids = [];
        foreach (glob(rtrim($environment->layout->etcRoot(), '/') . '/grids/*', GLOB_ONLYDIR) ?: [] as $directory) {
            $grid = new self($environment, $directory);
            $grid->isKnown() && ($grids[] = $grid);
        }
        $nicks = array_map(static fn(self $grid): string => $grid->nick(), $grids);
        foreach (array_keys($environment->layout->grids()) as $nick) {
            !in_array((string) $nick, $nicks, true) && ($placed = self::inPlace($environment, (string) $nick)) !== null && ($grids[] = $placed);
        }
        $yesNo = static fn(\Closure $is): \Closure => static fn(self $grid, string $value): bool => $is($grid) ===
            ($value === 'yes');

        return self::paged(
            $grids,
            $options,
            static fn(self $grid): string => "{$grid->nick()} {$grid->name()} {$grid->hostPort()}",
            [
                'name' => static fn(self $grid): string => $grid->name(),
                'nick' => static fn(self $grid): string => $grid->nick(),
                'port' => static fn(self $grid): int => $grid->publicPort(),
            ],
            [
                'remote' => $yesNo(static fn(self $grid): bool => $grid->isRemote()),
                'enabled' => $yesNo(static fn(self $grid): bool => $grid->isEnabled()),
                'hypergrid' => $yesNo(static fn(self $grid): bool => $grid->isHypergrid()),
            ],
            self::listing(),
        );
    }

    /** What the list of the grids shows (Listing). */
    public static function listing(): Listing
    {
        return new Listing(
            [
                // Its address under its name
                Listing::column('name', 'column_name', sort: 'name', more: ['subtitle' => ['uri']]),
                Listing::column('nick', 'column_nick', sort: 'nick'),
                // Enabled, the button that changes it
                Listing::column('status', 'column_status', 'indicators', more: ['indicators' => [
                    Listing::indicator('enabled', 'power', 'column_enabled', [[true, 'state_enabled', 'ok'], [false, 'state_disabled', 'off']], ['enable', 'disable']),
                ]]),
            ],
            [
                Listing::filter('remote', 'filter_remote'),
                Listing::filter('enabled', 'column_enabled'),
                Listing::filter('hypergrid', 'filter_hypergrid'),
            ],
            ['nick', 'name', 'uri'],
            [
                Listing::action('enable', 'action_enable', 'PATCH', '/grids/{id}', ['enabled' => true], ['enabled' => [false]]),
                Listing::action('disable', 'action_disable', 'PATCH', '/grids/{id}', ['enabled' => false], ['enabled' => [true]]),
            ],
            moreSorts: ['port'],
            priorities: ['nick' => 2],
        );
    }

    /** What identifies it on a machine: its nick. */
    public function id(): string
    {
        return $this->nick();
    }

    /** Where it is reached from other grids: `host:port` of its login. */
    public function uri(): ?string
    {
        // A grid that runs elsewhere is what it says, not the address it was reached at
        if ($this->isRemote() || $this->in(self::ANNOUNCED)) {
            $parts = Destination::loginParts((string) $this->loginUrl());

            return $parts === null ? null : $parts['host'] . ($parts['port'] !== null ? ':' . $parts['port'] : '');
        }

        return $this->hostPort();
    }

    /** The host and the port the grid is described at, without asking it. */
    private function hostPort(): ?string
    {
        return $this->baseHostname() !== '' ? $this->baseHostname() . ':' . $this->publicPort() : null;
    }

    /**
     * The login URL of the grid: the one it says, whatever address it was reached at (a grid that changed its domain name says the
     * new one, and the new one is its login). A grid of this machine says it in its config (what the running grid answers is only
     * compared with it); a grid known by its address alone says it at get_grid_info. A grid that runs elsewhere and does not answer
     * has none: it is a failure, the address it was described at is not tried in its place and no old one is given.
     */
    public function loginUrl(): ?string
    {
        $configured = $this->isRemote() || $this->in(self::ANNOUNCED) ? null : Destination::loginUrl($this->configuredInfo()['login'] ?? '');
        $said = $configured ?? Destination::loginUrl($this->gridInfo()['login'] ?? '');
        if ($said !== null || $this->isRemote() || $this->in(self::ANNOUNCED)) {
            return $said;
        }

        return $this->hostPort() !== null ? Destination::loginUrl((string) $this->hostPort()) : null;
    }

    /** The login URI of the grid, `host:port` as people give it to a viewer (Destination::loginUri()); null when it has none. */
    public function loginUri(): ?string
    {
        return ($login = $this->loginUrl()) !== null ? Destination::loginUri($login) : null;
    }

    /**
     * The links that add the grid to a viewer (Destination::addGrid()), from its login URL; null when it has none.
     *
     * @return array{hop:string,secondlife:string}|null
     */
    public function addGrid(): ?array
    {
        return ($login = $this->loginUrl()) !== null ? Destination::addGrid($login) : null;
    }

    /** The label of a destination, as a card shows it under its title (Destination::LABEL): its own places by their region and point. */
    public function label(string $destination): string
    {
        return Destination::label($destination, $this->loginUrl());
    }

    /**
     * What the card of a destination shows: its `title` (the name of the list on this grid, the region on another one), its
     * `label` (its region and point here, the grid elsewhere) and `gridName`, the name its grid gives itself (this one's, or what
     * another grid said of itself when the scheduler asked it: nothing is asked here), null when it is not known.
     *
     * @return array{title:string,label:string,gridName:?string}
     */
    public function card(string $destination, string $name, ?GridConfig $config = null): array
    {
        $login = $this->loginUrl();
        $parsed = Destination::parse($destination, $login);
        $here = Destination::isHere($destination, $login);
        $said = $here ? null : (new \W4OS\Engine\Network\GridInfoCache($this->environment, cache: \W4OS\Engine\Data\Cache::for($this->environment, $config)))->saved((string) $parsed['gatekeeper']);
        $gridName = $here ? $this->name() : trim((string) ($said['gridname'] ?? ''));

        return [
            'title' => Destination::title($destination, $name, $login),
            'label' => Destination::label($destination, $login),
            'gridName' => $gridName === '' ? null : $gridName,
        ];
    }

    /**
     * The popular places of the search of the grid, for their cards: the most visited first, of every grid the search serves, with
     * their address (`url`), their picture (an asset UUID, else the image of their title: TitleImage), their visits (`dwell`) and what their card shows
     * (card(): `title`, `label`, `gridName`).
     *
     * The options of w4os-wp 2.x and its defaults: the places of this grid only, unless `$hypergrid`; the land for sale left out,
     * unless `$landSales`.
     *
     * @return list<array{name:string,url:string,picture:string,dwell:int,title:string,label:string,gridName:?string}> empty without a search
     */
    public function popularPlaces(int $count = \W4OS\Engine\Services\DefaultDestinations::LIMIT, ?GridConfig $config = null, bool $hypergrid = false, bool $landSales = false): array
    {
        $config ??= $this->config();

        return array_map(function (SearchPlace $place) use ($config): array {
            $url = (string) $place->tpUri();
            $card = ['name' => $place->name(), 'url' => $url, 'dwell' => (int) ($place->detail()['traffic'] ?? 0)];
            $card += $this->card($url, $place->name(), $config);

            // Its picture, its model's (realPicture()), else the image of its title
            return ['picture' => \W4OS\Engine\Assets\TitleImage::pick($place->realPicture(), (string) ($card['title'] ?? $card['name']))] + $card;
        }, $this->popularModels($count, $config, $hypergrid, $landSales));
    }

    /**
     * The popular places of the search as its models (SearchPlace) on this grid, the most visited first: what popularPlaces() shows,
     * their pictures theirs.
     *
     * @return list<SearchPlace> empty without a search
     */
    public function popularModels(int $count = \W4OS\Engine\Services\DefaultDestinations::LIMIT, ?GridConfig $config = null, bool $hypergrid = false, bool $landSales = false): array
    {
        $config ??= $this->config();
        $search = self::searchDatabase($config, 'read the popular places');
        if ($search === null || $config === null) {
            return [];
        }
        $own = $hypergrid ? null : (string) $this->loginUrl();
        $rows = (new \W4OS\Engine\Services\DefaultDestinations($search, Region::searchTable($search), (string) $this->uri(), $own === '' ? null : $own))->popular($count, $landSales);

        return array_map(fn(array $row): SearchPlace => (new SearchPlace($config, [
            'parcelUUID' => $row['parcel'],
            'parcelname' => $row['name'],
            'region' => $row['region'],
            'landingpoint' => $row['landing'],
            'gatekeeperURL' => $row['gatekeeper'],
            'imageUUID' => $row['picture'],
            'dwell' => $row['dwell'],
        ]))->on($this), $rows);
    }

    /**
     * The database of the search: null when the grid sets none, the reason it cannot be had when it sets one that does not answer.
     *
     * @throws \W4OS\Engine\Exceptions\ChannelUnavailable
     */
    private static function searchDatabase(?GridConfig $config, string $action): ?\W4OS\Engine\Data\OSPDO
    {
        $search = $config === null ? null : Connections::pdo($config, Database::Search);
        if ($search !== null || $config === null || Connections::key($config, Database::Search) === null) {
            return $search;
        }

        throw \W4OS\Engine\Exceptions\ChannelUnavailable::because($action, 'database-unreachable', [], Connections::reason($config, Database::Search));
    }

    /**
     * Where the grid is: its login URI (host:port), the grid itself; its link (tpLink()) is the grid alone, its default region for
     * the viewer. A place of the grid is place().
     */
    public function tpUri(): ?string
    {
        return $this->loginUri();
    }

    protected function tpLogin(): ?string
    {
        return $this->loginUrl();
    }

    /** Its links land on the region its gatekeeper gives (landing()), its address (tpUri()) staying its login. */
    protected function tpTarget(): ?string
    {
        $uri = $this->tpUri();

        return $uri === null || trim($uri) === '' ? $uri : $this->landing($uri);
    }

    protected function tpFormats(): array
    {
        return \W4OS\Engine\Hypergrid\Destination::linkFormats($this->config());
    }

    /** A grid is a grid alone: its links offer to add it to the viewer. */
    protected function tpGrid(): ?string
    {
        return $this->loginUrl();
    }

    /**
     * A destination of this grid or another one (host:port/Region/x/y/z, host:port:Region, hop://..., a region of the grid by its
     * name), as a place whose link is asked of it: `$grid->place($url)->tpLink(Destination::AUTO, ['client' => 'viewer'])`.
     */
    public function place(string $destination): \W4OS\Engine\Hypergrid\Place
    {
        // A grid alone (host:port): its links offer to add it to the viewer too
        $at = \W4OS\Engine\Hypergrid\Destination::parse($destination);
        $grid = ($at['host'] ?? '') !== '' && ($at['region'] ?? '') === '' ? \W4OS\Engine\Hypergrid\Destination::loginUri($destination) : null;

        return new \W4OS\Engine\Hypergrid\Place($this->landing($destination), $this->loginUrl(), $this->tpFormats(), $grid);
    }

    /**
     * A grid alone (`host:port`, no region; this grid itself too, whose files a site may not have) at the region its gatekeeper
     * lands on: a link needs a region. Kept by the task of
     * the guide, else asked now, within a second or two, and kept (RemotePictures::resolveLanding()). Any other destination, or one
     * whose gatekeeper does not answer, as it is.
     */
    private function landing(string $destination): string
    {
        $at = \W4OS\Engine\Hypergrid\Destination::parse($destination);
        if (($at['host'] ?? '') === '' || ($at['region'] ?? '') !== '') {
            return $destination;
        }
        $region = \W4OS\Engine\Services\RemotePictures::resolveLanding(
            \W4OS\Engine\Data\Cache::for($this->environment, $this->config()),
            (string) $at['region_uri'],
            (int) $this->environment->clock->time(),
            \W4OS\Engine\Services\RemotePictures::PAGE_TIMEOUT,
        );

        return $region === null ? $destination : $at['region_uri'] . '/' . $region;
    }

    /**
     * The place of a region at a landing point, of this grid or of the one a gatekeeper names (Place::at()): what the search and
     * the profiles keep of a place; null without a region.
     */
    public function placeAt(string $region, string $landing = '', string $gatekeeper = ''): ?\W4OS\Engine\Hypergrid\Place
    {
        return \W4OS\Engine\Hypergrid\Place::at($gatekeeper, $region, $landing, $this->loginUrl(), $this->tpFormats());
    }

    /** The address of a region of the grid, from where the grid says its login is: `host:port/Region Name[/x/y/z]`. */
    public function regionUri(string $region, string $position = ''): ?string
    {
        $uri = $this->uri();

        $position = Destination::position(ltrim($position, '/'));

        return $uri === null ? null : $uri . '/' . $region . ($position !== '' ? '/' . $position : '');
    }

    /**
     * What the engine reaches of the grid, for a site to offer what it can (`needs` of the operations, `x-access`): `files` its
     * config on this machine (its folder), `settings` where its settings are changed (its files, or what the application keeps),
     * `databases` the databases its config sets, `http` an address of its own to ask.
     *
     * @return list<string>
     */
    public function access(): array
    {
        $config = $this->config();

        return array_values(array_filter([
            $this->in(self::FOLDER) && $this->directory !== '' && is_dir($this->directory) ? 'files' : null,
            // Its settings changed: in its files, or kept by the application
            ($this->in(self::FOLDER) && $this->directory !== '' && is_dir($this->directory)) || ($this->environment->settings?->writable() ?? false) ? 'settings' : null,
            $config !== null && \W4OS\Engine\Data\Connections::key($config, \W4OS\Engine\Data\Database::Robust) !== null ? 'databases' : null,
            $this->hostPort() !== null ? 'http' : null,
        ]));
    }

    /** The channels a write can go through: the config of its Robust. */
    public function channels(): array
    {
        return $this->robust()?->channels() ?? [];
    }

    /**
     * A grid that is planned, to plan its simulator before it is made: nothing of it is on disk or in the database yet.
     */
    public static function planned(Environment $environment, GridPlan $plan): self
    {
        $robustIni = $plan->robustIni();

        return new self(
            $environment,
            $plan->gridDir,
            [
                'planned' => true,
                'nick' => $plan->gridNick,
                'name' => $plan->gridName,
                'slug' => $plan->gridSlug,
                'directory' => $plan->gridDir,
                'robustIni' => $robustIni,
                'hypergrid' => $plan->enableHypergrid,
                'standalone' => $plan->standalone,
                'regionSpacing' => $plan->regionSpacing,
                'center' => $plan->center,
                'coreDirectory' => $plan->coreDirectory,
                'baseHostname' => $plan->baseHostname,
                'publicPort' => $plan->publicPort,
                'privatePort' => $plan->privatePort,
                'databaseHost' => $plan->dbHost,
                'databaseName' => $plan->dbName,
                'databaseUser' => $plan->dbUser,
                'databasePassword' => $plan->dbPass,
                'dataDirectory' => $plan->dataDirectory,
                'cacheDirectory' => $plan->cacheDirectory,
                'logsDirectory' => $plan->logsDirectory,
                // What its Robust serves: as written when it is, else as the setup will write it
                'connectors' => !$plan->standalone && is_file($robustIni) ? RobustController::connectorsIn($robustIni) : [],
                'search' => $plan->search,
                'offline' => $plan->offline,
                'options' => $plan->options === [] ? null : $plan->options,
                'helpers' => $plan->helpers,
                'webUrl' => $plan->webUrl,
                'helpersPath' => $plan->helpersPath,
            ],
            [self::PLAN],
        );
    }

    /**
     * A grid from what is known of it: the answers of the setup about a grid run elsewhere, a description kept, a test.
     *
     * @param array<string,mixed> $values by the names of the properties (nick, name, slug, directory, baseHostname, publicPort,
     *        privatePort, hypergrid, preset, remote...); what is not given is what a grid is by the book
     */
    public static function described(Environment $environment, array $values, ?GridConfig $config = null): self
    {
        $grid = new self($environment, rtrim((string) ($values['directory'] ?? ''), '/'), $values, [self::DESCRIBED]);
        $grid->given = $config;

        return $grid;
    }

    /**
     * A grid from what it says of itself at its public port, null when it does not answer.
     */
    public static function announced(Environment $environment, string $host, int $port): ?self
    {
        $said = self::announcement($environment, $host, $port);
        if ($said === []) {
            return null;
        }

        // The address it was asked at is not the grid: its login address is, the one it says
        $login = Destination::loginParts((string) ($said['login'] ?? '')) ?? Destination::loginParts("$host:$port");

        return new self(
            $environment,
            '',
            [
                'nick' => $said['gridnick'] ?? '',
                'name' => $said['gridname'] ?? '',
                'baseHostname' => $login['host'],
                'publicPort' => $login['port'] ?? ($login['scheme'] === 'https' ? 443 : 80),
                'announcement' => $said,
            ],
            [self::ANNOUNCED],
        );
    }

    /**
     * What a grid says of itself at its public port (get_grid_info), as it says it.
     *
     * @return array<string,string> gridname, gridnick, login... by the name of the element; empty when it does not answer
     */
    public static function announcement(Environment $environment, string $host, int $port): array
    {
        return (new GridInfoCache($environment))->verify("http://$host:$port") ?? [];
    }

    /**
     * The same grid with these properties, by their names (nick, name, databaseHost, publicPort...).
     *
     * @param array<string,mixed> $values
     */
    public function with(array $values): self
    {
        $grid = new self($this->environment, $this->directory, $values + $this->values(), $this->sources);
        $grid->given = $this->given;

        return $grid;
    }

    /** @return list<string> the sources that know it: folder, plan, described, announced */
    public function sources(): array
    {
        return $this->sources;
    }

    public function in(string $source): bool
    {
        return in_array($source, $this->sources, true);
    }

    /** What the grid said of itself when it was asked (get_grid_info), empty when it was not. */
    public function said(): array
    {
        return (array) ($this->values()['announcement'] ?? []);
    }

    /**
     * What the grid says of itself, the keys of its `[GridInfoService]` (gridname, login, economy, welcome, search...), every one it
     * said, the free ones included: as it said them at `/get_grid_info` the last time it was verified (refreshInfo(), joining a grid,
     * starting it), which is the truth for whoever answers a request, a config changed since it started included. A grid of this
     * machine that was never verified says what its config says (gridInfoIsLive() tells which). Nothing is asked here.
     *
     * @return array<string,string>
     */
    public function gridInfo(): array
    {
        return $this->info()[0];
    }

    /** Whether gridInfo() is what the grid said when it was verified, not what its config says. */
    public function gridInfoIsLive(): bool
    {
        return $this->info()[1];
    }

    /** @return array{0:array<string,string>,1:bool} the elements, and whether the grid said them */
    private function info(): array
    {
        if ($this->info !== null) {
            return $this->info;
        }
        if ($this->in(self::ANNOUNCED)) {
            return $this->info = [array_map('strval', $this->said()), true];
        }
        if ($this->isPlanned()) {
            return $this->info = [[], false];
        }
        // What the grid said when it was verified, at the address it is known at; no other address is tried. A grid on another
        // machine, known by its address alone, is asked when nothing is kept of it
        $cache = new GridInfoCache($this->environment);
        $saved = $this->isRemote() ? $cache->known($this->infoAddress()) : $cache->saved($this->infoAddress());
        if ($saved !== null) {
            return $this->info = [$saved, true];
        }
        return $this->info = [$this->configuredInfo(), false];
    }

    /**
     * What its config makes it say at get_grid_info, never what it said when it was verified (gridInfo()): what it advertises now.
     *
     * @return array<string,string>
     */
    public function configuredInfo(): array
    {
        $controller = $this->isStandalone() ? ($this->simulators()[0] ?? null)?->controller() : $this->robust();
        // A grid without its instance here (described by an application): the config it was given, its [GridInfoService] where
        // the application keeps it (Helpers.ini) when Robust's says none
        $tree = $this->config()?->tree() ?? [];
        $ini = $controller?->settings() ?? ($tree[$this->isStandalone() ? 'OpenSim' : 'Robust'] ?? []);
        isset($ini['GridInfoService']) || !isset($tree['Helpers']['GridInfoService']) || ($ini['GridInfoService'] = $tree['Helpers']['GridInfoService']);

        return self::infoOf($ini);
    }

    /**
     * What Robust says at get_grid_info for a config (GridInfoHandlers of OpenSimulator): `platform` OpenSim, the keys of
     * [GridInfoService], then `home` and `gatekeeper` from HomeURI and GatekeeperURI of [Startup] then [Hypergrid] (else
     * SRV_HomeURI of [LoginService] for the home), and their aliases.
     *
     * @param array<string,mixed> $ini section => key => value
     * @return array<string,string>
     */
    private static function infoOf(array $ini): array
    {
        $info = ['platform' => 'OpenSim'];
        foreach ((array) ($ini['GridInfoService'] ?? []) as $key => $value) {
            is_string($value) && ($info[$key] = $value);
        }
        // The latter section says it over the former, as Util.GetConfigVarFromSections()
        $from = static function (string $key, ?string $value) use ($ini): ?string {
            foreach (['Startup', 'Hypergrid'] as $section) {
                isset($ini[$section][$key]) && is_string($ini[$section][$key]) && ($value = $ini[$section][$key]);
            }

            return $value;
        };
        $home = $from('HomeURI', $info['home'] ?? null);
        ($home ?? '') === '' && ($home = is_string($ini['LoginService']['SRV_HomeURI'] ?? null) ? $ini['LoginService']['SRV_HomeURI'] : $home);
        ($home ?? '') !== '' && ($info['home'] = $home);
        ($alias = $from('HomeURIAlias', '')) !== '' && ($info['homealias'] = $alias);
        ($gatekeeper = $from('GatekeeperURI', $info['gatekeeper'] ?? null)) !== null && $gatekeeper !== '' && ($info['gatekeeper'] = $gatekeeper);
        ($alias = $from('GatekeeperURIAlias', '')) !== '' && ($info['gatekeeperalias'] = $alias);

        return $info;
    }

    /**
     * Ask the grid what it says of itself and keep it: this is the verification, the one moment the grid is asked. What it said before
     * is kept as it is when it does not answer.
     *
     * @return bool whether the grid answered
     */
    public function refreshInfo(): bool
    {
        $said = (new GridInfoCache($this->environment))->verify($this->infoAddress());
        $this->info = null;

        return $said !== null;
    }

    /** Where the grid is asked what it says: its Robust, or the address it is known at. */
    private function infoAddress(): string
    {
        return $this->service('get-grid-info')?->url() ?? "http://{$this->baseHostname()}:{$this->publicPort()}";
    }

    /**
     * The message of the day the viewers show at login: `WelcomeMessage` of `[LoginService]`, else a welcome to the grid; `<USERNAME>`
     * stands for the name of the avatar, replaced when it is given.
     */
    public function motd(string $username = '', ?string $locale = null): string
    {
        // In a language (a page), the word for a visitor when the name is not known; for the viewers, <USERNAME>, Robust's
        $texts = $locale === null ? Catalog::MESSAGES : Catalog::messages($locale) + Catalog::MESSAGES;
        $username = $username !== '' ? $username : ($locale === null ? '<USERNAME>' : $texts['motd_visitor']);
        $own = $this->setting('LoginService', 'WelcomeMessage');

        return $own !== null ? str_replace('<USERNAME>', $username, $own) : sprintf($texts['motd_welcome'], $this->name(), $username);
    }

    /**
     * The welcome of a page: `WelcomeMessage` of `[LoginService]` when the grid has its own (not the example of OpenSimulator's
     * files), the name of the avatar signed in or the word for a visitor in place of `<USERNAME>`; else "Welcome, <avatar>", else
     * "Welcome, Avatar".
     */
    public function welcome(string $avatar = '', ?string $locale = null): string
    {
        $texts = $locale === null ? Catalog::MESSAGES : Catalog::messages($locale) + Catalog::MESSAGES;
        $name = trim($avatar) !== '' ? trim($avatar) : $texts['motd_avatar_visitor'];
        $own = trim((string) $this->setting('LoginService', 'WelcomeMessage'));

        return $own !== '' && $own !== self::STOCK_WELCOME ? str_replace('<USERNAME>', $name, $own) : sprintf($texts['motd_avatar'], $name);
    }

    /**
     * The destinations of the guide of the grid, by category: the file or the URL `GuideSource` of `[Helpers]` gives, "Name|Region URL"
     * lines; the guide of 2do.directory when it gives none (the default of the setting). When the list cannot be read, the places its
     * search knows: the popular places and the places shown in search, ten of each.
     *
     * @param ?GridConfig $config the config of the grid, to find its search database (default: its folder)
     * @param bool $layout for the boards: the place in its own column and their layout hints kept (DestinationList::parse())
     * @return array<string,list<array<string,string>>> empty when the grid has no guide, or it cannot be read
     */
    /**
     * The copy of the guide of another server this grid keeps (destinations()), for the diagnostics; null when its guide is its own.
     *
     * @return ?array{source:string,fetched:?int,failed:?int}
     */
    public function guideCopy(): ?array
    {
        $source = trim((string) $this->setting('Helpers', 'GuideSource'));
        $source === '' && ($source = (string) \W4OS\Engine\Config\Settings::named('guideSource')['default']);

        return preg_match('#^https?://#i', $source) === 1 ? DestinationList::state($source, \W4OS\Engine\Assets\WebAssets::folder($this) . '/guide') : null;
    }

    public function destinations(?GridConfig $config = null, bool $layout = false): array
    {
        // The text a description gives (SiteDescription), else the list its source gives, the default one when it gives none
        $text = $this->get('destinationsText');
        $source = trim((string) $this->setting('Helpers', 'GuideSource'));
        $source === '' && ($source = (string) \W4OS\Engine\Config\Settings::named('guideSource')['default']);
        // A list of another server kept a while in the cache of the grid (the web user writes it): a page never waits on it each time
        $remote = preg_match('#^https?://#i', $source) === 1;
        $listed = DestinationList::parse(
            is_string($text) && $text !== '' ? $text : (string) ($remote
                ? DestinationList::cached($source, \W4OS\Engine\Assets\WebAssets::folder($this) . '/guide', $this->environment->http)
                : DestinationList::read($source, $this->directory !== '' ? $this->directory : null, $this->environment->http)),
            null,
            $layout,
        );
        if ($listed !== []) {
            return $listed;
        }
        // No list of its own: the places the search knows
        $config ??= $this->config();
        $search = self::searchDatabase($config, 'read the destinations');
        if ($search === null) {
            return [];
        }

        return (new DefaultDestinations(
            $search,
            Region::searchTable($search),
            (string) $this->uri(),
            $this->loginUrl(),
        ))->lists();
    }

    /**
     * The guide of the grid with its pictures, the engine's to find (DestinationPictures): each section with the picture of its first
     * destination that has one, each destination with the picture of its parcel; the image of its title where none is known
     * (TitleImage). `local`: this grid's destinations alone (a block without the hypergrid ones, on the splash page: they do not work
     * from the login screen), a category without any left out.
     *
     * @return array<string,array{picture:string,destinations:list<array{name:string,url:string,picture:string}>}>
     */
    public function guide(?GridConfig $config = null, bool $local = false): array
    {
        $config ??= $this->config();
        $guide = [];
        $login = $this->loginUrl();
        // What the card of each destination shows: its title, its label, the name of its grid; its picture, its model's
        // (Place::realPicture()), else the image of its title; a section the first of its destinations that has one
        foreach ($this->destinations($config) as $name => $destinations) {
            // This grid's own alone, a category left without any left out
            $local && ($destinations = array_values(array_filter($destinations, static fn(array $d): bool => Destination::isHere((string) $d['url'], $login))));
            if ($destinations === []) {
                continue;
            }
            $first = null;
            $cards = [];
            foreach ($destinations as $destination) {
                $card = $destination + $this->card($destination['url'], $destination['name'], $config);
                $picture = $this->place($destination['url'])->named($destination['name'])->on($this)->realPicture();
                $first ??= $picture;
                $cards[] = ['picture' => \W4OS\Engine\Assets\TitleImage::pick($picture, (string) ($card['title'] ?? $card['name']))] + $card;
            }
            $guide[$name] = ['picture' => \W4OS\Engine\Assets\TitleImage::pick($first, (string) $name), 'destinations' => $cards];
        }

        return $guide;
    }

    /**
     * The guide as models of its places on this grid (Place, named and on the grid), by section: their pictures theirs.
     *
     * @return array<string,list<\W4OS\Engine\Hypergrid\Place>>
     */
    public function guideModels(?GridConfig $config = null): array
    {
        $config ??= $this->config();

        return array_map(
            fn(array $destinations): array => array_map(fn(array $d): \W4OS\Engine\Hypergrid\Place => $this->place($d['url'])->named($d['name'])->on($this), $destinations),
            $this->destinations($config),
        );
    }

    /**
     * The picture of a result shown in full (a place, land for sale, a classified, an event), as the cards have theirs: its own (its
     * snapshot), else the one of the parcel of its place (DestinationPictures: the search, else what its grid gave), shown when this
     * host can show it (RemotePictures::shown()), else the image of its title (TitleImage) for a card; none for a detail.
     *
     * @param string $url its place (host:port/Region/x/y/z)
     * @param string $name its name, the text of the image of its title
     * @param bool $title the image of its title when it has no picture (a card), else null (a detail)
     */
    public function shownPicture(string $url, string $name, ?string $picture = null, ?GridConfig $config = null, bool $title = true): ?string
    {
        $config ??= $this->config();
        $cache = \W4OS\Engine\Data\Cache::for($this->environment, $config);
        $login = (string) $this->loginUrl();
        // None of its own (an image of its title is none): the one of the parcel of its place
        if ($picture === null || !\W4OS\Engine\Text\Uuid::isValid($picture) || \W4OS\Engine\Text\Uuid::isNullKey($picture)) {
            $search = $config === null ? null : Connections::pdo($config, Database::Search);
            $picture = (new \W4OS\Engine\Services\DestinationPictures($search, $login, $cache))->picture($url, $name);
        }
        $shown = \W4OS\Engine\Services\RemotePictures::shown($cache, $login, $url, $picture);
        // The one of the search not kept here: what the grid of its place gave, by its address
        $shown ??= \W4OS\Engine\Services\RemotePictures::shown($cache, $login, $url, \W4OS\Engine\Services\RemotePictures::lookup($cache, $url, $name));

        return $title ? \W4OS\Engine\Assets\TitleImage::pick($shown, $name) : $shown;
    }

    /** The section of the places of the events among the ones of the guide whose pictures are asked: never the name of a category. */
    private const EVENT_PICTURES_SECTION = "\0events";

    /** How many events to come the task of the pictures asks the places of, the soonest first. */
    public const EVENT_PICTURES = 50;

    /** The section of the popular places among the ones of the guide whose pictures are asked: never the name of a category. */
    private const POPULAR_PICTURES = "\0popular";


    /**
     * Ask the grids of the hypergrid destinations of the guide for the pictures the search has none of, and keep them (a task of
     * the scheduler: RemotePictures). The guide then shows them without asking anything.
     *
     * @return array{found:int,missed:array<string,string>} how many pictures were found, and the destinations asked that gave none,
     *         each with the step that gave nothing
     */
    public function refreshGuidePictures(?GridConfig $config = null): array
    {
        $config ??= $this->config();
        $pictures = new \W4OS\Engine\Services\RemotePictures(
            \W4OS\Engine\Data\Cache::for($this->environment, $config),
            $this->environment->http ?? \W4OS\Engine\Network\GridInfoReader::get(...),
            $config ?? new GridConfig(),
            (string) $this->loginUrl(),
            $this->environment->clock,
            new \W4OS\Engine\Network\GridInfoCache($this->environment, cache: \W4OS\Engine\Data\Cache::for($this->environment, $config)),
        );

        // The destinations without a picture are asked: the guide before the images of their titles; and the popular places of the
        // other grids, whose assets this grid has not (a host without a grid has none)
        // The destinations of the guide by their models' addresses, the ones they read their pictures with (Place::realPicture());
        // a grid alone by its own, for the region it lands on
        $guide = [];
        foreach ($this->destinations($config) as $name => $destinations) {
            $guide[$name] = ['picture' => null, 'destinations' => array_map(function (array $d): array {
                $alone = (\W4OS\Engine\Hypergrid\Destination::parse($d['url'])['region'] ?? '') === '';

                return ['name' => $d['name'], 'url' => $alone ? $d['url'] : ((string) $this->place($d['url'])->tpUri() ?: $d['url']), 'picture' => null];
            }, $destinations)];
        }
        $search = $config === null ? null : Connections::pdo($config, Database::Search);
        if ($search !== null) {
            // By their models' addresses, the ones they read their pictures with (SearchResult::realPicture())
            $guide[self::POPULAR_PICTURES] = ['picture' => null, 'destinations' => array_values(array_filter(array_map(
                static fn(SearchPlace $place): array => ['name' => $place->name(), 'url' => (string) $place->tpUri(), 'picture' => null],
                $this->popularModels(config: $config, hypergrid: true),
            ), static fn(array $destination): bool => $destination['url'] !== ''))];
        }
        // The places of the events to come, the soonest first: their details show what their grid gave
        if ($config !== null && $search !== null) {
            try {
                $events = \W4OS\Engine\Models\Event::all($config, ['filters' => ['day' => 'u'], 'sort' => 'date asc', 'perPage' => self::EVENT_PICTURES])->items();
            } catch (\W4OS\Engine\Exceptions\ChannelUnavailable) {
                $events = [];
            }
            $guide[self::EVENT_PICTURES_SECTION] = ['picture' => null, 'destinations' => array_values(array_filter(array_map(
                static fn(\W4OS\Engine\Models\Event $event): array => ['name' => $event->name(), 'url' => (string) $event->tpUri(), 'picture' => null],
                $events,
            ), static fn(array $destination): bool => $destination['url'] !== ''))];
        }
        $found = $pictures->refresh($guide);

        return ['found' => $found, 'missed' => $pictures->missed()];
    }

    /**
     * Whether its avatars may give a web address in their profile (AllowUserProfileWebURLs of `[UserProfiles]`, Avatar::profileWebUrls()):
     * true when its OpenSim.ini says nothing, as OpenSimulator.
     */
    public function allowUserProfileWebUrls(): bool
    {
        $config = $this->config();

        return $config === null || Avatar::profileWebUrls($config);
    }

    /** The address of the logo of the grid, for the top bar of its sites: `LogoURL` of `[Helpers]` (Helpers.ini). */
    public function logoUrl(): ?string
    {
        $logo = trim((string) $this->setting('Helpers', 'LogoURL'));

        return $logo === '' ? null : $logo;
    }

    /**
     * The brand of the grid for the pages of its helpers, from `[Helpers]`: its icon (`IconURL`, an address of the site's own file),
     * its accent color (`AccentColor`, `#rgb` or `#rrggbb`: the links), its font (`Font`, a family name) and the stylesheet that
     * loads it (`FontURL`). Null for what it does not say, or says in a form a page cannot take as it is.
     *
     * @return array{icon:?string,accent:?string,font:?string,fontUrl:?string}
     */
    public function brand(): array
    {
        $value = fn(string $key, string $pattern): ?string => preg_match($pattern, $said = trim((string) $this->setting('Helpers', $key), " \t\"")) === 1 ? $said : null;
        $url = '#^(https?://[^\s"<>]+|/[^\s"<>]*)$#i';

        return [
            'icon' => $value('IconURL', $url),
            'accent' => $value('AccentColor', '/^#([0-9a-f]{3}|[0-9a-f]{6})$/i'),
            'font' => $value('Font', '/^[\\p{L}\\p{N} ,-]+$/u'),
            'fontUrl' => $value('FontURL', $url),
        ];
    }

    /** A setting of the files of the grid (Robust, OpenSim.ini, Helpers.ini), the first that says it. */
    private function setting(string $section, string $key): ?string
    {
        return $this->config()?->find($section, $key);
    }

    /** Whether the grid is there: a Robust config, or the description of a remote grid. */
    public function isKnown(): bool
    {
        return !$this->in(self::FOLDER) || $this->robustIni() !== null || $this->isRemote() || $this->isStandalone();
    }

    /** One property, from the sources, else what a grid is by the book. */
    private function get(string $key): mixed
    {
        return $this->values()[$key] ?? self::DEFAULTS[$key];
    }

    /**
     * What the sources say. A grid of this machine reads its folder the first time it is asked.
     *
     * @return array<string,mixed>
     */
    private function values(): array
    {
        return $this->values ??= $this->fromFolder();
    }

    /** @return array<string,mixed> */
    private function fromFolder(): array
    {
        $layout = $this->environment->layout;
        $nick = $this->placed ?? basename($this->directory);
        $conf = $this->settings();
        $values = [
            'nick' => $nick,
            'directory' => $this->directory,
            'coreDirectory' => $conf['CoreDirectory'] ?? $layout->get('CoreDirectory'),
            'dataDirectory' => $conf['DataDirectory'] ?? $layout->dataRoot() . "/$nick",
            'cacheDirectory' => $conf['CacheDirectory'] ?? $layout->cacheRoot() . "/$nick",
            'logsDirectory' => $conf['LogsDirectory'] ?? $layout->logsRoot(),
            'offline' => strtolower($conf['OfflineMessages'] ?? ''),
            'options' => isset($conf['Options'])
                ? array_values(array_filter(array_map('trim', explode(',', strtolower($conf['Options']))), 'strlen'))
                : null,
        ];
        $robustIni = $this->robustFile();
        if ($robustIni === null && $this->hasStandaloneDescription()) {
            $hypergrid = !in_array(strtolower($conf['Hypergrid'] ?? 'true'), ['false', '0', 'no'], true);
            $simulator = $this->simulators()[0] ?? null;
            $port = (int) ($conf['PublicPort'] ?? ($simulator?->httpPort() ?: 9000));

            // One process serves the grid: its login, its services and its region are on the same port
            return $values + [
                'standalone' => true,
                'name' => $conf['GridName'] ?? Slug::nameOf($nick),
                'slug' => $conf['slug'] ?? Slug::slug($conf['GridName'] ?? Slug::nameOf($nick)),
                'hypergrid' => $hypergrid,
                'baseHostname' => $conf['BaseHostname'] ?? 'localhost',
                'publicPort' => $port,
                'privatePort' => $port,
                // Its database is the one of its simulator, which the setup names in the description
                'databaseHost' => $conf['DatabaseHost'] ?? 'localhost',
                'databaseName' => $conf['DatabaseName'] ?? Slug::snake($nick),
                'databaseUser' => $conf['DatabaseUser'] ?? 'opensim',
                'databasePassword' => $conf['DatabasePassword'] ?? '',
            ];
        }
        if ($robustIni === null) {
            if (!$this->hasRemoteDescription()) {
                return $values;
            }

            return $values + [
                'remote' => true,
                'name' => $conf['GridName'] ?? Slug::nameOf($nick),
                'slug' => $conf['slug'] ?? Slug::slug($conf['GridName'] ?? Slug::nameOf($nick)),
                'hypergrid' => !in_array(strtolower($conf['Hypergrid'] ?? 'true'), ['false', '0', 'no'], true),
                'preset' => $conf['Preset'] ?? '',
                'baseHostname' => $conf['BaseHostname'] ?? 'localhost',
                'publicPort' => (int) ($conf['PublicPort'] ?? 8002),
                'privatePort' => (int) ($conf['PrivatePort'] ?? 8003),
            ];
        }

        $robust = new RobustController($this->environment, $robustIni, $nick);
        $name = $robust->gridName() ?? ($conf['GridName'] ?? Slug::nameOf($nick));

        return $values + [
            'robustIni' => $robustIni,
            'hypergrid' => str_contains(basename($robustIni), '.HG.'),
            'name' => $name,
            'slug' => $conf['slug'] ?? Slug::slug($name),
            'regionSpacing' => ctype_digit($conf['RegionSpacing'] ?? '') ? (int) $conf['RegionSpacing'] : 0,
            'center' => $conf['Center'] ?? '',
            'regionFlags' => $robust->regionFlags(),
            'connectors' => $robust->connectors(),
            'baseHostname' => $robust->baseHostname() ?? 'localhost',
            'publicPort' => $robust->publicPort() ?? 8002,
            'privatePort' => $robust->privatePort() ?? 8003,
            'databaseHost' => $robust->databaseHost() ?? 'localhost',
            'databaseName' => $robust->databaseName() ?? '',
            'databaseUser' => $robust->databaseUser() ?? 'opensim',
            'databasePassword' => $robust->databasePassword() ?? '',
        ];
    }

    public function nick(): string
    {
        return (string) $this->get('nick');
    }

    /** The name the grid gives itself. */
    public function name(): string
    {
        return (string) $this->get('name');
    }

    public function slug(): string
    {
        return (string) $this->get('slug');
    }

    public function directory(): string
    {
        return $this->directory;
    }

    public function isHypergrid(): bool
    {
        return (bool) $this->get('hypergrid');
    }

    /** Free blocks the regions leave between them, the rule of the grid (a grid only described here follows the default one). */
    public function regionSpacing(): int
    {
        return (int) $this->get('regionSpacing');
    }

    /** The center of the grid, "x,y", empty when it has none (the one its port gives). */
    public function center(): string
    {
        return (string) $this->get('center');
    }

    /**
     * The centre of the grid, where its new regions are placed around: the one it was given; else the place of its default region
     * (DefaultRegion in its Robust config), else of its first region; else one drawn (LocationFinder::proposedCenter()) and kept as
     * its centre, so that it stays the same. Never its port on both axes.
     *
     * @return array{0:int,1:int}
     */
    public function centerPlace(): array
    {
        $given = LocationFinder::parse($this->center());
        if ($given !== null) {
            return $given;
        }
        $places = [];
        foreach ($this->simulators() as $simulator) {
            $directory = $simulator->regionsDirectory();
            foreach ($directory !== '' ? Region::inDirectory($directory) : [] as $region) {
                $region->hasPlace() && ($places[$region->name()] ??= [$region->x(), $region->y()]);
            }
        }
        foreach ($this->robust()?->settings()['GridService'] ?? [] as $key => $value) {
            if (str_starts_with($key, 'Region_') && in_array('DefaultRegion', array_map('trim', explode(',', (string) $value)), true)) {
                $name = str_replace('_', ' ', substr($key, 7));
                if (isset($places[$name])) {
                    return $places[$name];
                }
            }
        }
        if ($places !== []) {
            return array_values($places)[0];
        }
        // No region yet: one drawn, kept as its centre
        $others = array_values(array_filter(array_map(static fn(self $grid): string => $grid->center(), self::all($this->environment)->items())));
        $center = LocationFinder::proposedCenter($others);
        [$file, $section] = $this->apiPortPlace();
        if (is_file($file) ? is_writable($file) : is_dir(dirname($file)) && is_writable(dirname($file))) {
            $ini = is_file($file) ? \W4OS\Engine\Config\IniEditor::load($file) : new \W4OS\Engine\Config\IniEditor('');
            $ini->set($section, 'Center', $center);
            $ini->save($file);
            $this->values = null;
        }

        return LocationFinder::parse($center) ?? [5000, 5000];
    }

    /**
     * The roles the regions of the Robust config have (see Region::flagNames()); empty for a grid described only.
     *
     * @return list<string>
     */
    public function regionFlags(): array
    {
        return (array) $this->get('regionFlags');
    }

    public function coreDirectory(): string
    {
        return (string) $this->get('coreDirectory');
    }

    public function baseHostname(): string
    {
        return (string) $this->get('baseHostname');
    }

    public function publicPort(): int
    {
        return (int) $this->get('publicPort');
    }

    public function privatePort(): int
    {
        return (int) $this->get('privatePort');
    }

    /**
     * The port its engine API answers at on this machine, 127.0.0.1 only (opensim web GRID api): its own, else the one a web server
     * here serves, else the first free one of its block (Network\ApiPort), kept for it.
     */
    public function apiPort(): int
    {
        [$conf, $section] = $this->apiPortPlace();

        return \W4OS\Engine\Network\ApiPort::of($this->environment, $conf, $section, $this->nick(), $this->publicPort(), $this->privatePort());
    }

    /** The port of its engine API as it is known now, nothing allocated (a list of the ports): null when it has none yet. */
    public function knownApiPort(): ?int
    {
        [$conf, $section] = $this->apiPortPlace();

        return \W4OS\Engine\Network\ApiPort::known($conf, $section, $this->nick());
    }

    /** @return array{0:string,1:string} the file that keeps the port of its engine API and its section there */
    private function apiPortPlace(): array
    {
        return $this->placed !== null
            ? [(string) $this->environment->layout->file(), "Grid {$this->placed}"]
            : ["{$this->directory}/" . basename($this->directory) . '.conf', 'Grid'];
    }

    public function databaseHost(): string
    {
        return (string) $this->get('databaseHost');
    }

    public function databaseName(): string
    {
        return (string) $this->get('databaseName');
    }

    public function databaseUser(): string
    {
        return (string) $this->get('databaseUser');
    }

    public function databasePassword(): string
    {
        return (string) $this->get('databasePassword');
    }

    public function dataDirectory(): string
    {
        return (string) $this->get('dataDirectory');
    }

    public function cacheDirectory(): string
    {
        return (string) $this->get('cacheDirectory');
    }

    public function logsDirectory(): string
    {
        return (string) $this->get('logsDirectory');
    }

    /** The preset of a remote grid (see Presets): the settings its simulators need, kept as an ini in its folder. */
    public function preset(): string
    {
        return (string) $this->get('preset');
    }

    /** A grid that is only planned, not made yet (the quick setup plans its first simulator before making anything). */
    public function isPlanned(): bool
    {
        return (bool) $this->get('planned');
    }

    /**
     * The connectors Robust serves (BakedTextureService, EstateDataService, GroupsServiceConnector...).
     *
     * @return list<string>
     */
    public function connectors(): array
    {
        return (array) $this->get('connectors');
    }

    /**
     * How the grid keeps the messages for the avatars who are not there: `helpers` (the module V1 of the simulators and the helpers: mailed
     * to the avatar who asks, no limit), `robust` (the module V2 and the offline service of Robust: nothing else to run, no mail, 25
     * messages per avatar unless Robust says more). Empty when the grid does not say.
     */
    public function offlineMode(): string
    {
        return (string) $this->get('offline');
    }

    /**
     * The module of offline messages its simulators use: `helpers` (V1) or `robust` (V2), empty when the grid keeps none. A grid
     * that does not say how (made before the choice existed) follows its helpers.
     */
    public function offlineModule(): string
    {
        return $this->offlineMode() === 'robust' ? 'robust' : ($this->helperUrl('offline') !== '' ? 'helpers' : '');
    }

    /**
     * The options the grid has (see GridOptions), null when it does not say.
     *
     * @return ?list<string>
     */
    public function options(): ?array
    {
        return $this->get('options');
    }

    /** Whether Robust serves a connector of [ServiceList] (the keys the distribution comments). */
    public function serves(string $connector): bool
    {
        return in_array($connector, $this->connectors(), true);
    }

    /** The web site of the grid's helpers, when it has some (see helperUrl()). */
    public function webUrl(): string
    {
        return (string) $this->get('webUrl');
    }

    /**
     * Whether its config gives the database of the grid (Robust's: its accounts, its groups, its regions): a web host without
     * OpenSimulator may have its search alone.
     */
    public function hasDatabase(): bool
    {
        $config = $this->config();

        return $config !== null && Connections::key($config, Database::Robust) !== null;
    }

    /** The key of `[Grid]` of `<nick>.conf` that keeps the address of its Quick Start website. */
    public const SITE_ADDRESS = 'SiteAddress';

    /** The address of its Quick Start website (w4os-site), ending with a slash; nothing when it has none. */
    public function siteAddress(): string
    {
        $conf = $this->directory() !== '' ? $this->directory() . '/' . $this->nick() . '.conf' : '';

        return $conf !== '' && is_file($conf) ? trim((string) (ConfigReader::file($conf)['Grid'][self::SITE_ADDRESS] ?? ''), " \t\"") : '';
    }

    /** An address of a Quick Start website as it is kept (http or https, ending with a slash); '' for none. */
    public static function validWebsite(string $address): string
    {
        $address = trim($address);
        if ($address === '') {
            return '';
        }
        $scheme = strtolower((string) parse_url($address, PHP_URL_SCHEME));
        filter_var($address, FILTER_VALIDATE_URL) !== false && in_array($scheme, ['http', 'https'], true) ||
            throw \W4OS\Engine\Exceptions\InvalidValue::because('invalid-request', "not an address of a website: $address");

        return rtrim($address, '/') . '/';
    }

    /** Where its Quick Start website stands: '' (none chosen), chosen (its address kept, not installed), installed. */
    public function siteState(): string
    {
        $site = $this->siteAddress();

        return $site === '' ? '' : (self::websiteInstalled($this->nick()) ? 'installed' : 'chosen');
    }

    /** Whether the Quick Start website of a grid is installed: the site connected to it, its file in the web server. */
    public static function websiteInstalled(string $nick): bool
    {
        $file = (getenv('W4OS_SITE_ROOT') ?: '/var/lib/w4os/www') . '/user/config/plugins/w4os.yaml';
        $yaml = is_readable($file) ? (string) file_get_contents($file) : '';

        return preg_match('/^grid:\s*[\'"]?' . preg_quote($nick, '/') . '[\'"]?\s*$/m', $yaml) === 1
            && ((glob('/etc/caddy/sites/*.w4os.*') ?: []) !== [] || (glob('/etc/apache2/w4os/*.conf') ?: []) !== [] || is_file('/etc/apache2/conf-enabled/w4os-site.conf'));
    }

    /** The address of its Quick Start website kept in its conf, ending with a slash (written when the conf can be written). */
    public static function keepSiteAddress(string $conf, string $address): void
    {
        $address = trim($address) === '' ? '' : rtrim($address, '/') . '/';
        if (is_file($conf) ? is_writable($conf) : is_writable(dirname($conf))) {
            $ini = is_file($conf) ? \W4OS\Engine\Config\IniEditor::load($conf) : new \W4OS\Engine\Config\IniEditor('');
            $ini->set('Grid', self::SITE_ADDRESS, $address);
            $ini->save($conf);
        }
    }

    public function hasHelpers(): bool
    {
        return (bool) $this->get('helpers');
    }

    public function helpersPath(): string
    {
        return (string) $this->get('helpersPath');
    }

    /** Where the search of a grid that is planned is: internal (its helpers), shared (see SHARED_SEARCH) or disabled. */
    public function search(): string
    {
        return (string) $this->get('search');
    }

    /**
     * The address of a service of the helpers (offline, register, query...), empty when the grid has none: under the economy
     * the grid gives its viewers, on its web site.
     */
    public function helperUrl(string $service): string
    {
        if ($this->isPlanned()) {
            // The search of the simulators (query, register) is the helpers' own, another provider's or nobody's
            if (in_array($service, ['query', 'register'], true) && $this->search() !== 'internal') {
                return $this->search() === 'shared' ? self::SHARED_SEARCH . "/$service.php" : '';
            }

            return $this->hasHelpers()
                ? (new \W4OS\Engine\Provisioning\Web\Services($this->helpersPath()))->url($this->webUrl(), $service)
                : '';
        }
        // The site of the helpers: the one of their base when Helpers.ini gives it, else the web site of the grid
        $configured = \W4OS\Engine\Provisioning\Web\HelpersConfig::configuredUrl($this->helpersSource());
        $webUrl = $configured !== ''
            ? \W4OS\Engine\Provisioning\Web\Services::originOf($configured)
            : \W4OS\Engine\Provisioning\Web\HelpersConfig::webUrl($this->helpersSource());
        if ($webUrl === '') {
            return '';
        }

        return \W4OS\Engine\Provisioning\Web\HelpersConfig::services($this->helpersSource())->url($webUrl, $service);
    }

    /**
     * The roles a region of this grid can have: all of them, a grid can have several regions with the same role.
     *
     * @return list<string>
     */
    public function roles(): array
    {
        if ($this->isRemote()) {
            return [];
        }
        $flags = [
            Region::DEFAULT_REGION,
            ...$this->isHypergrid() ? [Region::DEFAULT_HGREGION] : [],
            Region::FALLBACK_REGION,
        ];

        return array_map(Region::flagName(...), $flags);
    }

    /**
     * The roles no region of a grid run from this machine has yet (see roles()), to offer them to the next region.
     *
     * @return list<string>
     */
    public function missingRoles(): array
    {
        return $this->isRemote() ? [] : array_values(array_diff($this->roles(), $this->regionFlags()));
    }

    /**
     * Whether a grid run from this machine still needs its default region (the one visitors arrive in), which comes first: until
     * it exists nobody can log in.
     */
    public function needsLandingRegion(): bool
    {
        return array_intersect($this->missingRoles(), [
            Region::flagName(Region::DEFAULT_REGION),
            Region::flagName(Region::DEFAULT_HGREGION),
        ]) !== [];
    }

    /** The description of a remote grid, to keep it: what a simulator needs to join it. */
    public function describe(): array
    {
        return [
            'nick' => $this->nick(),
            'name' => $this->name(),
            'slug' => $this->slug(),
            'baseHostname' => $this->baseHostname(),
            'publicPort' => $this->publicPort(),
            'privatePort' => $this->privatePort(),
            'hypergrid' => $this->isHypergrid(),
            'preset' => $this->preset(),
            'dataDirectory' => $this->dataDirectory(),
            'cacheDirectory' => $this->cacheDirectory(),
            'logsDirectory' => $this->logsDirectory(),
            'directory' => $this->directory(),
        ];
    }

    /**
     * Every fact about it, whatever the source, the password of its database left out.
     *
     * @return array<string,mixed>
     */
    public function detail(): array
    {
        $folder = $this->in(self::FOLDER);

        return [
            'nick' => $this->nick(),
            'name' => $this->name(),
            'slug' => $this->slug(),
            'sources' => $this->sources(),
            'access' => $this->access(),
            'directory' => $this->directory() ?: null,
            'remote' => $this->isRemote(),
            'standalone' => $this->isStandalone(),
            'planned' => $this->isPlanned(),
            'enabled' => $folder ? $this->isEnabled() : null,
            'hypergrid' => $this->isHypergrid(),
            'uri' => $this->uri(),
            'baseHostname' => $this->baseHostname(),
            'publicPort' => $this->publicPort(),
            'privatePort' => $this->privatePort(),
            'center' => $this->center() ?: null,
            'regionSpacing' => $this->regionSpacing(),
            'preset' => $this->preset() ?: null,
            'coreDirectory' => $this->coreDirectory() ?: null,
            'robustIni' => $this->robustIni(),
            'connectors' => $this->connectors(),
            'regionFlags' => $this->regionFlags(),
            'roles' => $this->roles(),
            'missingRoles' => $this->missingRoles(),
            'databaseHost' => $this->databaseHost(),
            'databaseName' => $this->databaseName(),
            'databaseUser' => $this->databaseUser(),
            'webUrl' => $this->webUrl() ?: null,
            'site' => $this->siteAddress() ?: null,
            'siteState' => $this->siteState() ?: null,
            'logoUrl' => $this->logoUrl(),
            'allowUserProfileWebUrls' => $this->allowUserProfileWebUrls(),
            'helpers' => $this->hasHelpers(),
            'simulators' => $folder ? $this->simulatorNames() : null,
            'announcement' => $this->said() ?: null,
            'avatars' => $folder ? $this->avatars() : null,
        ];
    }

    /**
     * Who is in its regions, by region (its UUID in lower case): the members of the grid and the visitors of other grids, never a NPC
     * (Stats::presence()); null when its databases cannot be read.
     *
     * @return ?array<string,array{members:int,visitors:int}>
     */
    public function presence(): ?array
    {
        if ($this->presence === false) {
            $config = $this->config();
            $rows = $config === null ? null : \W4OS\Engine\Data\Stats::presence(static fn(string $service): ?\W4OS\Engine\Data\OSPDO => Connections::pdo($config, $service));
            $this->presence = $rows === null ? null : $this->withoutStopped($rows);
        }

        return $this->presence;
    }

    /**
     * Who is in its regions without the regions of its simulators of this machine that are down: nobody is there, whatever a row
     * Presence kept says (a simulator that crashed leaves its rows until its regions start again).
     *
     * @param array<string,array{members:int,visitors:int}> $rows by region (its UUID in lower case)
     * @return array<string,array{members:int,visitors:int}>
     */
    public function withoutStopped(array $rows): array
    {
        foreach ($this->in(self::FOLDER) ? $this->simulators() : [] as $simulator) {
            $simulator->isRunning() || ($rows = array_diff_key($rows, array_flip($simulator->regionUuids())));
        }

        return $rows;
    }

    /** The people in its world, never a NPC; null when it is not known. */
    public function avatars(): ?int
    {
        $presence = $this->presence();

        return $presence === null ? null : array_sum(array_map('array_sum', $presence));
    }

    /** The name of the instance running its Robust: what the launcher makes of the config file name, its nick. */
    public function robustInstance(): string
    {
        return AbstractController::cleanName($this->nick());
    }

    /**
     * A database of the grid, as OpenSimulator chooses it from the files of the grid: a Database, or the section of a service of
     * Robust (UserAccountService, GridService...), the setting of the service when it has one, else [DatabaseService]. A grid with no
     * files (planned, described) has the database it is given for all.
     *
     * @param ?string $simulator for the databases of a simulator
     */
    public function connection(Database|string $which = Database::Robust, ?string $simulator = null): ?ConnectionString
    {
        if ($this->given !== null || ($this->in(self::FOLDER) && $this->directory !== '')) {
            $config = $this->config() ?? new GridConfig();

            return $which instanceof Database
                ? $which->connection($config, $simulator)
                : Database::service($config, $which);
        }

        return $this->databaseName() !== ''
            ? ConnectionString::for(
                $this->databaseHost(),
                $this->databaseName(),
                $this->databaseUser(),
                $this->databasePassword(),
            )
            : null;
    }

    /**
     * The databases of its Robust, once each: the default one, the services that have their own, the assets, the profiles, the
     * offline messages, the economy, the estates when Robust serves them. None for a grid whose Robust runs elsewhere.
     *
     * @return list<ConnectionString>
     */
    public function ownConnections(): array
    {
        if ($this->isRemote()) {
            return [];
        }
        $found = [];
        $add = static function (?ConnectionString $connection) use (&$found): void {
            $connection !== null && $connection->database !== '' && ($found[$connection->key()] ??= $connection);
        };
        $config = $this->config() ?? new GridConfig();
        foreach ([Database::Robust, Database::Assets, Database::Profiles, Database::Offline, Database::Economy] as $database) {
            $add($database->connection($config));
        }
        foreach ($config->tree()['Robust'] ?? [] as $section => $settings) {
            is_array($settings) && isset($settings['ConnectionString']) && $add(Database::service($config, (string) $section));
        }
        Database::centralEstates($config) && $add(Database::Estate->connection($config));

        return array_values($found);
    }

    /**
     * Every database the grid keeps data in, once each: the ones of its Robust (the default one, the services that have their own,
     * the assets, the profiles, the offline messages, the economy, the estates when Robust serves them) and the ones of its
     * simulators (their regions and their estates). The search is not the grid's: it is made again from the simulators.
     *
     * @param ?string $simulator only the databases of this simulator (the file name of its config), none of Robust's
     * @return list<ConnectionString>
     */
    public function connections(?string $simulator = null): array
    {
        $found = [];
        $add = static function (?ConnectionString $connection) use (&$found): void {
            $connection !== null && $connection->database !== '' && ($found[$connection->key()] ??= $connection);
        };
        $config = $this->config() ?? new GridConfig();
        if ($simulator === null) {
            array_map($add, $this->ownConnections());
        }
        foreach ($simulator !== null ? [$simulator] : array_keys($config->tree()['simulators'] ?? []) as $name) {
            foreach ([Database::Simulator, Database::Estate] as $database) {
                $add($database->connection($config, (string) $name));
            }
        }

        return array_values($found);
    }

    /**
     * The estates of the grid: its own when its Robust serves them, else those of each simulator (see Estate::all() for the options).
     * A ban on the whole grid is a ban in each of them.
     *
     * @throws \W4OS\Engine\Exceptions\ChannelUnavailable when no database of estates can be reached
     */
    public function estates(array $options = []): \W4OS\Engine\Data\Collection
    {
        return Estate::all($this->config() ?? new GridConfig(), $options);
    }

    /**
     * The settings of a database of the grid, to ask questions of it: the database of a service (a Database, or the section of a
     * service of Robust), else the default one of the grid.
     */
    public function databasePlan(Database|string|null $which = null): GridPlan
    {
        $connection = $which === null ? null : $this->connection($which);
        $plan = new GridPlan();
        $plan->dbHost = $connection?->source ?? $this->databaseHost();
        $plan->dbName = $connection?->database ?? $this->databaseName();
        $plan->dbUser = $connection?->user ?? $this->databaseUser();
        $plan->dbPass = $connection?->password ?? $this->databasePassword();

        return $plan;
    }

    /**
     * The settings of its description, `[Grid]` of `<nick>.conf`.
     *
     * @return array<string,string>
     */
    public function settings(): array
    {
        if ($this->placed !== null) {
            return $this->placement();
        }

        return ConfigReader::load($this->directory . '/' . basename($this->directory) . '.conf')['Grid'] ?? [];
    }

    /** Whether its Robust is on another machine: the grid is only described here. */
    public function isRemote(): bool
    {
        return $this->in(self::FOLDER)
            ? $this->robustFile() === null && $this->hasRemoteDescription()
            : (bool) $this->get('remote');
    }

    /**
     * Whether the grid is a standalone: one simulator serves the grid itself (its login, its services, its region), no Robust runs.
     */
    public function isStandalone(): bool
    {
        return $this->in(self::FOLDER)
            ? $this->robustFile() === null && $this->hasStandaloneDescription()
            : (bool) $this->get('standalone');
    }

    /** Whether the description of its folder says it is a standalone. */
    private function hasStandaloneDescription(): bool
    {
        return in_array(strtolower(trim($this->settings()['Standalone'] ?? '')), ['true', '1', 'yes'], true);
    }

    /** Whether the description of its folder says its Robust is elsewhere. */
    private function hasRemoteDescription(): bool
    {
        return in_array(strtolower(trim($this->settings()['Remote'] ?? '')), ['true', '1', 'yes'], true);
    }

    /** The config file of its Robust in its folder. */
    private function robustFile(): ?string
    {
        if ($this->placed !== null) {
            $file = $this->placement()['RobustIni'] ?? '';

            return $file !== '' && is_file($file) ? $file : null;
        }
        foreach (self::ROBUST_FILES as $file) {
            if (is_file("{$this->directory}/$file")) {
                return "{$this->directory}/$file";
            }
        }

        return null;
    }

    /**
     * The config file of its Robust: the one of its folder, the one a plan will write. Null for a grid that has none (a remote grid).
     */
    /**
     * The state of the files that say what the grid announces (its Robust config, the OpenSim.ini of its folder, its Helpers.ini):
     * another once any of them is written, by whatever writes it (the settings, a command, an import, a hand).
     */
    public function configStamp(): string
    {
        $files = array_filter([$this->robustIni(), $this->directory !== '' ? "$this->directory/OpenSim.ini" : null,
            $this->directory !== '' ? \W4OS\Engine\Provisioning\Web\HelpersConfig::path($this->directory) : null]);
        $parts = [];
        clearstatcache();
        foreach (array_unique($files) as $file) {
            is_file((string) $file) && ($stat = stat((string) $file)) !== false && ($parts[] = "$file:{$stat['mtime']}:{$stat['size']}");
        }

        return hash('xxh128', implode('|', $parts));
    }

    public function robustIni(): ?string
    {
        if ($this->in(self::FOLDER)) {
            return $this->robustFile();
        }
        $ini = (string) $this->get('robustIni');

        return $ini !== '' ? $ini : null;
    }

    /** Its Robust on this machine, null for a remote grid. Run with the link that enables it when it is enabled. */
    public function robust(): ?RobustController
    {
        // Made once for the grid: its services ask it again and again
        if ($this->robust !== false) {
            return $this->robust;
        }

        return $this->robust = $this->makeRobust();
    }

    /** @var RobustController|null|false the one made (robust()), false before */
    private RobustController|null|false $robust = false;

    private function makeRobust(): ?RobustController
    {
        $file = $this->robustIni();
        if ($file === null || !is_file($file)) {
            return null;
        }
        $robust = new RobustController($this->environment, $file, $this->nick());
        // A grid in place runs from its own file, never a link
        if ($this->placed !== null) {
            return $robust;
        }

        return $robust->isEnabled()
            ? new RobustController($this->environment, $robust->link(), $this->nick())
            : $robust;
    }

    /**
     * The Robust instances of the grid on this machine. A grid has one or several, each serving some of its services.
     *
     * @return list<RobustController>
     */
    public function robusts(): array
    {
        $robust = $this->robust();

        return $robust !== null ? [$robust] : [];
    }

    /**
     * The services the grid has, served by its Robust instances or declared for its simulators (see Service::of() for the options).
     */
    public function services(array $options = []): Collection
    {
        return Service::of($this, null, $options);
    }

    /**
     * The addresses of the grid, by the key of the service: its currency, its search, its map, its messages of the day... wherever the
     * grid says them: its config (Robust, OpenSim, Helpers.ini), what a grid known by its address alone answers (`get_grid_info`),
     * then where its helpers answer when it says nothing. Never what a running grid of this machine answers: a site serves and links
     * to what the config says, the diagnostic compares it with what the grid answers. Whoever asks does not need to know which.
     *
     * @param bool $web only the web services (the helpers' and the viewers'), not the ports of Robust
     * @return array<string,string> key => address; `$grid->service($key)->source()` says where one comes from
     */
    public function addresses(bool $web = false): array
    {
        $addresses = [];
        foreach (Service::of($this)->items() as $service) {
            $url = $service->url();
            $url !== null && (!$web || $service->isWeb()) && ($addresses[$service->key()] = $url);
        }

        return $addresses;
    }

    /** The address of one of the services of the grid (see addresses()), null when it has none. */
    public function address(string $key): ?string
    {
        return $this->service($key)?->url();
    }

    /**
     * The address the grid gives its viewers for its economy: the one `currency.php` and `landtool.php` are under, as its config
     * says it (addresses()), else it is where its helpers are.
     */
    public function economy(): ?string
    {
        $currency = $this->address('currency');

        return $currency !== null ? (string) preg_replace('#/currency\.php$#', '', $currency) : null;
    }

    /**
     * Where the helpers are: the base of the pages and the services they serve. `HelpersURL` of `[Helpers]` (Helpers.ini) when it
     * is set, else the web site and `/helpers` for a grid that has helpers (Helpers.ini, an economy on its site; the economy follows
     * the helpers, never the reverse). A base at
     * the root of the site (`https://example.org/`) has no path: the helpers serve every page of the grid. Null for a grid without a
     * web site.
     */
    public function helpersUrl(): ?string
    {
        return $this->helpersBase()[0];
    }

    /** The web site of the grid (`WebURL` of the `[Const]` of its Robust), without its last slash; null when it has none. */
    public function site(): ?string
    {
        $site = rtrim(\W4OS\Engine\Provisioning\Web\HelpersConfig::webUrl($this->helpersSource()) ?: $this->webUrl(), '/');

        return $site === '' ? null : $site;
    }

    /** Where the base of the helpers comes from: `config` (HelpersURL), `default` (the web site and /helpers); null without a site. */
    public function helpersUrlSource(): ?string
    {
        return $this->helpersBase()[1];
    }

    /**
     * Whether an address of a page is served by the helpers: it is under their base (Services::isUnder()). Any other is the site's.
     * The one place this is decided, for the helpers and the bridges alike.
     */
    public function servedByHelpers(string $url): bool
    {
        $base = $this->helpersUrl();
        if (trim($url) === '') {
            return false;
        }
        // The economy another application serves is never the helpers', even under their base
        $economy = $this->economyProvided() === false ? $this->economy() : null;
        if ($economy !== null && preg_match('#^' . preg_quote(rtrim($economy, '/'), '#') . '/(currency|landtool)\.php(/|$)#i', $url) === 1) {
            return false;
        }
        if ($base !== null && \W4OS\Engine\Provisioning\Web\Services::isUnder($url, $base)) {
            return true;
        }
        // An address its config names on its site, wherever it is (the paths of an install of before), and what follows it
        $site = $this->site();
        if ($site === null || strcasecmp((string) parse_url($url, PHP_URL_HOST), (string) parse_url($site, PHP_URL_HOST)) !== 0) {
            return false;
        }
        $path = '/' . trim((string) parse_url($url, PHP_URL_PATH), '/');
        foreach (array_keys($this->helperPaths()) as $known) {
            if ($path === $known || str_starts_with($path, "$known/")) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether its helpers serve its economy, as it says it (`EconomyProvided` of Helpers.ini, Provide of the page of the economy);
     * null when it does not say (a grid of before: the address decides then).
     */
    public function economyProvided(): ?bool
    {
        $said = strtolower(\W4OS\Engine\Provisioning\Web\HelpersConfig::value($this->helpersSource(), 'EconomyProvided'));

        return match ($said) {
            'true', '1', 'yes' => true,
            'false', '0', 'no' => false,
            default => null,
        };
    }

    /** @var ?array<string,string> helperPaths(), read once */
    private ?array $helperPaths = null;

    /**
     * The paths of its site its helpers answer, and the service each is: the addresses its config names on its own site (the host of
     * its web site), wherever they are (the paths an install of before kept, a service at several), never one of another host, nor
     * a path it does not name. An address of the site whose script is one of the helpers' (`query.php`, `offline.php`) is that service.
     *
     * @return array<string,string> its path on the site (`/helper/query.php`) => the service (`query`)
     */
    public function helperPaths(): array
    {
        if ($this->helperPaths !== null) {
            return $this->helperPaths;
        }
        $site = $this->site();
        if ($site === null) {
            return $this->helperPaths = [];
        }
        $economy = $this->economy();
        $provided = $this->economyProvided() !== false;
        $urls = [
            ['query', $this->searchApi()],
            ['register', $this->registerUrl()],
            ['offline', $this->offlineUrl()],
            ['motd', $this->motdUrl()],
            // The economy, unless the grid says another application serves it (whatever its address)
            ['currency', $economy === null || !$provided ? null : "$economy/currency.php"],
            ['landtool', $economy === null || !$provided ? null : "$economy/landtool.php"],
            // The web assets of the grid, when the helpers serve them (the pictures under it): the address it sets, else theirs
            ['assets', $this->assetsUrl() ?? ($this->helperUrl('assets') ?: null)],
        ];
        // Each register of the simulators (DATA_SRV_* of [DataSnapshot]), not only the first: 2do.directory's may come before its own
        foreach ($this->config()?->keys('DataSnapshot', '/^DATA_SRV_/i') ?? [] as $url) {
            $urls[] = ['register', trim((string) $url, " \t\"")];
        }
        // Any other address it gives on its site whose script is one of the helpers' (the search of the viewers at query.php)
        $scripts = array_flip(\W4OS\Engine\Provisioning\Web\Services::SCRIPTS);
        foreach ([...array_values($this->addresses(true)), ...$this->robustAddresses()] as $url) {
            $service = $scripts[strtolower(basename((string) parse_url($url, PHP_URL_PATH)))] ?? null;
            ($service === null || (!$provided && in_array($service, ['currency', 'landtool'], true))) || ($urls[] = [$service, $url]);
        }
        $host = (string) parse_url($site, PHP_URL_HOST);
        $paths = [];
        foreach ($urls as [$service, $url]) {
            if ($url === null || strcasecmp((string) parse_url($url, PHP_URL_HOST), $host) !== 0) {
                continue;
            }
            $path = '/' . trim((string) parse_url($url, PHP_URL_PATH), '/');
            $path === '/' || isset($paths[$path]) || ($paths[$path] = $service);
        }

        return $this->helperPaths = $paths;
    }

    /**
     * The addresses its Robust config names, whatever the setting ([Search] SearchURL of Robust), through its constants.
     *
     * @return list<string>
     */
    private function robustAddresses(): array
    {
        $robust = $this->config()?->get('Robust');
        $urls = [];
        foreach (is_array($robust) ? \W4OS\Engine\Config\ConfigReader::expand($robust) : [] as $section => $values) {
            foreach (is_array($values) && $section !== 'Const' ? $values : [] as $value) {
                $value = trim((string) $value, " \t\"");
                preg_match('#^https?://#i', $value) === 1 && ($urls[] = $value);
            }
        }

        return $urls;
    }

    /** Whether the grid has the file of its helpers (Helpers.ini), here or in the config a site gives. */
    private function hasHelpersFile(): bool
    {
        if ($this->given !== null) {
            return $this->given->has('Helpers');
        }

        return $this->directory !== '' && is_file(\W4OS\Engine\Provisioning\Web\HelpersConfig::path($this->directory));
    }

    /** @return array{0:?string,1:?string} the base of the helpers and where it comes from */
    private function helpersBase(): array
    {
        if (!$this->isPlanned()) {
            $configured = \W4OS\Engine\Provisioning\Web\HelpersConfig::configuredUrl($this->helpersSource());
            if ($configured !== '') {
                return [$configured, 'config'];
            }
        }
        $web = $this->isPlanned() ? $this->webUrl() : \W4OS\Engine\Provisioning\Web\HelpersConfig::webUrl($this->helpersSource());
        if ($web === '') {
            return [null, null];
        }
        // A grid that has helpers (their Helpers.ini, an economy on its site): the path the setup gives them, else the default one,
        // never the economy, which follows the helpers and not the reverse; a grid that has none has no base (never a guess)
        $economy = $this->isPlanned() ? null : $this->economy();
        $has = $this->isPlanned() || $this->hasHelpersFile()
            || ($economy !== null && strcasecmp((string) parse_url($economy, PHP_URL_HOST), (string) parse_url($web, PHP_URL_HOST)) === 0);
        if (!$has) {
            return [null, null];
        }
        $path = \W4OS\Engine\Provisioning\Web\Services::normalize(($this->isPlanned() ? $this->helpersPath() : '') ?: \W4OS\Engine\Provisioning\Web\HelpersConfig::DEFAULT_PATH);

        return [rtrim($web, '/') . ($path === '/' ? '' : $path), 'default'];
    }

    /** The web page of the search of the grid. */
    public function searchUrl(): ?string
    {
        return $this->address('search');
    }

    /** The search API the simulators query (`query.php`). */
    public function searchApi(): ?string
    {
        return $this->address('query');
    }

    /** Where the simulators register for the search. */
    public function registerUrl(): ?string
    {
        return $this->address('register');
    }

    /** Where the offline messages are kept. */
    public function offlineUrl(): ?string
    {
        return $this->address('offline');
    }

    /** The message of the day the viewers show when they log in. */
    public function motdUrl(): ?string
    {
        return $this->address('motd');
    }

    /** The destination guide. */
    public function guideUrl(): ?string
    {
        return $this->address('guide');
    }

    /** The welcome page the viewers show. */
    public function welcomeUrl(): ?string
    {
        return $this->address('welcome');
    }

    /** The map tiles of the grid, on the public port of Robust. */
    public function mapUrl(): ?string
    {
        // What the viewers are given at login (MapTileURL of [LoginService]), when the config says it
        $given = $this->setting('LoginService', 'MapTileURL');
        $given = $given === null ? '' : trim(ConfigReader::replaceConstants($given, $this->config()?->section('Const') ?? []), " \t\"");
        if ($given !== '' && !str_contains($given, '${')) {
            return $given;
        }
        $address = $this->address('map');
        if ($address !== null || ($this->in(self::FOLDER) && !$this->isRemote())) {
            return $address;
        }
        // A grid only described here: its Robust serves the tiles where it logs in, its public port (the default MapTileURL)
        $parts = parse_url((string) $this->loginUrl());

        return is_array($parts) && ($parts['host'] ?? '') !== ''
            ? ($parts['scheme'] ?? 'http') . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '')
            : null;
    }

    /** Whether the grid has a web map: its Robust serves the tiles, or their folder is here (WebMap). */
    public function hasMap(): bool
    {
        return $this->webMap()->has();
    }

    /**
     * A tile of its web map as a JPEG, as Robust names them (zoom 1 to 8, x and y in regions): read from its folder, else asked of
     * Robust once and kept a day; water where it has no region. Null without a map, or off it (WebMap::tile()).
     */
    public function mapTile(int $z, int $x, int $y): ?string
    {
        $tile = $this->webMap()->tile($z, $x, $y);

        return $tile === null || $tile['data'] === '' ? null : $tile['data'];
    }

    /**
     * The regions of its web map, the links to other grids left out, with the bounds of the grid and its centre; null when it has no
     * map (WebMap::regions()).
     *
     * @return ?array{regions:list<array<string,mixed>>,bounds:?array{minX:int,minY:int,maxX:int,maxY:int},center:?array{x:float,y:float}}
     */
    public function mapRegions(): ?array
    {
        return $this->webMap()->regions();
    }

    /** Its web map: the tiles with how long they are kept, its regions. */
    public function webMap(): \W4OS\Engine\Services\WebMap
    {
        return $this->webMap ??= new \W4OS\Engine\Services\WebMap($this);
    }

    /** The page of the status of the grid. */
    public function gridStatusUrl(): ?string
    {
        return $this->address('grid-status');
    }

    /** The feed of the status of the grid. */
    public function gridStatusRss(): ?string
    {
        return $this->address('grid-status-rss');
    }

    /** The web assets server: the address of the assets as pictures. */
    public function assetsUrl(): ?string
    {
        return $this->address('assets');
    }

    /** A service of the grid by its key (`asset`, `profile`), null when the grid does not have it. */
    public function service(string $key): ?Service
    {
        if (!in_array($key, Service::keys(), true)) {
            return null;
        }
        $service = new Service($this->environment, $this, $key);

        return $service->exists() ? $service : null;
    }

    /**
     * Its simulators, enabled or not, by name.
     *
     * @return list<Simulator>
     */
    public function simulators(): array
    {
        if ($this->placed !== null) {
            return array_map(
                fn(array $simulator): Simulator => new Simulator($this->environment, $simulator['ini'], $simulator['name']),
                \W4OS\Engine\Config\InPlaceGrids::simulators($this->placed, $this->placement()),
            );
        }
        $files = glob(GridConfig::simulatorsDirectory($this->directory) . '/*.ini') ?: [];
        sort($files);
        $simulators = [];
        foreach ($files as $file) {
            $simulator = new Simulator($this->environment, $file);
            $simulators[] = $simulator->isEnabled()
                ? new Simulator($this->environment, $simulator->link())
                : $simulator;
        }

        return $simulators;
    }

    /**
     * The names of the config files of its simulators, enabled or not: what their links and their logs are named after.
     *
     * @return list<string>
     */
    public function simulatorNames(): array
    {
        if ($this->placed !== null) {
            return array_column(\W4OS\Engine\Config\InPlaceGrids::simulators($this->placed, $this->placement()), 'name');
        }
        $names = array_map(
            static fn(string $file): string => basename($file, '.ini'),
            glob(GridConfig::simulatorsDirectory($this->directory) . '/*.ini') ?: [],
        );
        sort($names);

        return $names;
    }

    /** The link that enables a simulator, by the name of its config file: where the launcher finds it. */
    public function simulatorLink(string $name): string
    {
        return (new Simulator(
            $this->environment,
            GridConfig::simulatorsDirectory($this->directory) . "/$name.ini",
        ))->link();
    }

    /** @return list<Simulator> the simulators that start with the others */
    public function enabledSimulators(): array
    {
        return array_values(array_filter($this->simulators(), static fn(Simulator $s): bool => $s->isEnabled()));
    }

    /**
     * One of its simulators by name: its own, else the one it would be made as snake_case before (wonderful_green_field for
     * wonderful_green-field), else the only one whose own name has the same letters and digits (sandbox093 for sandbox_093).
     */
    public function simulator(string $name): ?Simulator
    {
        foreach ($this->simulators() as $simulator) {
            if ($simulator->name() === AbstractController::cleanName($name)) {
                return $simulator;
            }
        }
        foreach ($this->simulators() as $simulator) {
            if (Slug::snake($simulator->name()) === Slug::snake($name)) {
                return $simulator;
            }
        }
        // By its own name, without its grid
        foreach (Slug::simulatorCandidates($this->nick(), $name) as $candidate) {
            foreach ($this->simulators() as $simulator) {
                if ($simulator->name() === $candidate) {
                    return $simulator;
                }
            }
        }
        // Written another way (a space, a hyphen, a capital more or less): the only one it can be, never one of two
        $letters = fn(string $text): string => (string) preg_replace('/[^a-z0-9]+/', '', strtolower(Slug::simulatorOf($text, $this->nick())));
        $same = $letters($name) === '' ? [] : array_values(array_filter($this->simulators(), static fn(Simulator $simulator): bool => $letters($simulator->name()) === $letters($name)));

        return count($same) === 1 ? $same[0] : null;
    }

    /**
     * The name of the instance of a simulator of this grid called so: the one it has when it is made, else the one it will have
     * (`wonderful-green.field`, see Slug::simulator()). A simulator made before, with an underscore after its grid, keeps its name.
     */
    public function instanceOf(string $name): string
    {
        $candidates = Slug::simulatorCandidates($this->nick(), $name);
        foreach ($candidates as $candidate) {
            if (is_file(GridConfig::simulatorsDirectory($this->directory) . "/$candidate.ini")) {
                return $candidate;
            }
        }

        return $candidates[0];
    }

    /** Whether the grid is run from this machine: its Robust is enabled. */
    public function isEnabled(): bool
    {
        if ($this->isStandalone()) {
            return $this->enabledSimulators() !== [];
        }

        return $this->robust()?->isEnabled() ?? false;
    }

    /** Enable its Robust, or its simulator when it is a standalone. */
    public function enable(): bool
    {
        if ($this->isStandalone()) {
            return ($this->simulators()[0] ?? null)?->enable() ?? false;
        }

        return $this->robust()?->enable() ?? false;
    }

    public function disable(): void
    {
        if ($this->isStandalone()) {
            foreach ($this->simulators() as $simulator) {
                $simulator->disable();
            }

            return;
        }
        $this->robust()?->disable();
    }

    /**
     * The instances to run, in the order they start: its Robust, then, when asked, its enabled simulators.
     *
     * @return list<AbstractController>
     */
    public function instances(bool $simulators = false): array
    {
        // The simulator of a standalone is the grid: it has no Robust to start before it
        if ($this->isStandalone()) {
            return array_map(static fn(Simulator $s): AbstractController => $s->controller(), $this->enabledSimulators());
        }
        $robust = $this->robust();

        return [
            ...$robust !== null && $robust->isEnabled() ? [$robust] : [],
            ...$simulators
                ? array_map(static fn(Simulator $s): AbstractController => $s->controller(), $this->enabledSimulators())
                : [],
        ];
    }

    /**
     * Start the services of the grid, then its simulators when asked. A simulator is not started when Robust did not come up.
     *
     * @return array<string,Outcome|InstanceFailed> what became of each instance, by its name
     */
    public function start(bool $simulators = false): array
    {
        $results = [];
        $instances = $this->instances($simulators);
        $robust = array_values(array_filter($instances, static fn(AbstractController $instance): bool => $instance instanceof RobustController));
        $start = new \W4OS\Engine\Runtime\StartService($this->environment);
        $results = $start->all($robust);
        $failed = array_filter($results, static fn($result): bool => $result instanceof InstanceFailed) !== [];
        // Its simulators one after another, once its Robust is up
        $failed || ($results += $start->all(array_values(array_filter($instances, static fn(AbstractController $instance): bool => !$instance instanceof RobustController))));
        $serving = !$failed && array_filter($results, static fn($result): bool => !$result instanceof InstanceFailed) !== [] && ($robust !== [] || $this->isStandalone());
        // What the grid says is what it says since it started: verified now, kept
        $serving && $this->refreshInfo();

        return $results;
    }

    /**
     * Stop the services of the grid, its simulators first when asked.
     *
     * @return array<string,Outcome|InstanceFailed> what became of each instance, by its name
     */
    public function stop(bool $now = false, bool $simulators = false): array
    {
        $results = [];
        foreach (array_reverse($this->instances($simulators)) as $instance) {
            try {
                $results[$instance->name()] = $instance->stop($now);
            } catch (InstanceFailed $failed) {
                $results[$instance->name()] = $failed;
            }
        }

        return $results;
    }

    /**
     * Restart the services of the grid, and its simulators when asked: everything stops, then everything starts.
     *
     * @return array<string,Outcome|InstanceFailed> what became of each instance, by its name
     */
    public function restart(bool $now = false, bool $simulators = false): array
    {
        $stopped = array_filter($this->stop($now, $simulators), static fn($r): bool => $r instanceof InstanceFailed);

        // One that did not stop keeps its failure
        return $stopped + $this->start($simulators);
    }
}
