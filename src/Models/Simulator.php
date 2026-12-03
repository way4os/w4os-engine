<?php

declare(strict_types=1);

namespace W4OS\Engine\Models;

use W4OS\Engine\Data\Listing;
use W4OS\Engine\Config\IniEditor;
use W4OS\Engine\Config\Settings;
use W4OS\Engine\Exceptions\InvalidValue;
use W4OS\Engine\Forms\ItemForm;
use W4OS\Engine\Provisioning\Slug;
use W4OS\Engine\Config\ConnectionString;
use W4OS\Engine\Console\ConsoleInterface;
use W4OS\Engine\Controllers\OpenSimController;
use W4OS\Engine\Data\Collection;
use W4OS\Engine\Runtime\Core;
use W4OS\Engine\Runtime\Environment;
use W4OS\Engine\Runtime\LogFile;
use W4OS\Engine\Runtime\Process;
use W4OS\Engine\Runtime\Outcome;

/**
 * A simulator: what runs one or several regions of a grid, with the config it is made of (its `<name>.ini`). Its identity, its
 * regions, its estate and its database are here; the program that runs it, started, stopped and talked to, is its controller
 * (OpenSimController), which it starts and stops for whoever asks.
 *
 * Its services are the ones of its grid, as its config says them (see Service).
 */
final class Simulator extends InstalledModel
{
    use HasName;

    /** The icon of each way to it in the list (Listing::ICONS). */
    private const ICONS = ['console' => 'terminal-2', 'screen' => 'device-desktop', 'config' => 'file-text', 'regions' => 'files', 'mysql' => 'database', 'sqlite' => 'database'];

    /** The rule of the name of a simulator: letters, digits, space and hyphen, no dot. */
    private const NAME = ['punctuation' => '-'];

    /** The ways the engine reaches a simulator, in the order a site shows them (connections()). */
    public const CONNECTIONS = ['console', 'screen', 'config', 'regions', 'mysql', 'sqlite'];

    /** The states of a way: none (the engine has no such way to it), configured (named, not tried), ok, failed (tried, not reached). */
    public const CONNECTION_STATES = ['none', 'configured', 'ok', 'failed'];

    private readonly OpenSimController $controller;

    /** @var ?array{uri:string,grid:Grid,online:bool,regions:int,area:int} a simulator of another machine, known through the regions of its grid */
    private ?array $elsewhere = null;

    /** @var ?list<Process> the processes of the machine, read once for a list (all()); null: read when asked */
    private ?array $processes = null;

    /** @var ?array<string,array{members:int,visitors:int}> who is in each region of its grid (Stats::presence()), read once for a list */
    private ?array $present = null;

    /** @var ?array<string,array{prims:int,scripts:int}> what the regions of the grid hold (Stats::content()), read once for a list */
    private ?array $content = null;

    /** @var ?array{key:string,label:string} the machine it runs on, once resolved (server()) */
    private ?array $server = null;

    /** Whether connections() tries each way rather than saying it is configured (probe()). */
    private bool $probed = false;

    /** @var ?list<int> the ports bound on the machine, read once for a list (all()); null: not read */
    private ?array $bound = null;

    /** Its process runs and answers. */
    public const RUNNING = 'running';

    /** It does not run. */
    public const STOPPED = 'stopped';

    /** Its process runs and does not answer: its HTTP port not bound (a list), or no answer at /simstatus/ (alone). */
    public const UNRESPONSIVE = 'unresponsive';

    /** Its screen session is there without its process: the program ended in it. */
    public const CRASHED = 'crashed';

    public function __construct(Environment $environment, string $ini, ?string $name = null)
    {
        parent::__construct($environment);
        $this->controller = new OpenSimController($environment, $ini, $name);
    }

    /**
     * A simulator of another machine that runs regions of a grid of this one (registered with its Robust): known by its address
     * only, the engine has no way to it.
     */
    public static function elsewhere(Environment $environment, Grid $grid, string $uri, bool $online, int $regions = 0, int $area = 0, array $uuids = [], array $names = []): self
    {
        $simulator = new self($environment, '', $uri);
        $simulator->elsewhere = ['uri' => $uri, 'grid' => $grid, 'online' => $online, 'regions' => $regions, 'area' => $area, 'uuids' => $uuids, 'names' => $names];

        return $simulator;
    }

    /** Whether it runs on another machine (elsewhere()). */
    public function isElsewhere(): bool
    {
        return $this->elsewhere !== null;
    }

    /** Try each way to it when it is asked alone (connections()): a list only says what is configured, trying is slow. */
    public function probe(): void
    {
        $this->probed = true;
    }

    /**
     * The ways the engine reaches it (CONNECTIONS), each in a state of CONNECTION_STATES: `console` its REST console, `screen` the
     * screen session it runs in, `config` its ini, `regions` the files of its regions, `mysql` or `sqlite` its database (the config
     * of the Robust is the grid's). Configured unless probe() asked to try them.
     *
     * @return array<string,string>
     */
    public function connections(): array
    {
        $states = array_fill_keys(self::CONNECTIONS, 'none');
        if ($this->elsewhere !== null) {
            // Its console only, when the grid keeps it: tried by signing in to it, while it runs
            $console = $this->remoteConsole();
            $states['console'] = match (true) {
                $console === null => 'none',
                !$this->probed || !$this->elsewhere['online'] => 'configured',
                default => (new \W4OS\Engine\Console\RestConsole($console['port'], $console['user'], $console['password'], $console['host']))->available() ? 'ok' : 'failed',
            };

            return $states;
        }
        $state = fn(bool $configured, \Closure $reached): string => !$configured
            ? 'none'
            : (!$this->probed ? 'configured' : ($reached() ? 'ok' : 'failed'));
        $console = $this->remoteConsole();
        $regions = $this->regionsDirectory();
        $database = $this->database();
        $sqlite = $database?->driver === 'sqlite';

        // What costs nothing is checked in a list too: its files, the ports bound; a console or a screen is only there while it runs
        $running = $this->process() !== null;
        $host = (string) ($this->consoleHost() ?: '127.0.0.1');
        $checked = fn(bool $configured, \Closure $reached): string => !$configured ? 'none' : ($reached() ? 'ok' : 'failed');

        return [
            'console' => match (true) {
                $console === null => 'none',
                !$running => 'configured',
                $this->probed => $state(true, fn(): bool => self::listens($host, (int) $console['port'])),
                $this->bound !== null => in_array((int) $console['port'], $this->bound, true) ? 'ok' : 'failed',
                default => 'configured',
            },
            'screen' => $console !== null ? 'none' : ($running ? 'ok' : ($this->environment->consoles->sessionExists($this->name()) ? 'failed' : 'configured')),
            'config' => $checked(is_file($this->ini()), fn(): bool => is_readable($this->ini())),
            'regions' => $checked($regions !== '' && is_dir($regions), fn(): bool => is_readable($regions) && $this->hasRegion()),
            'mysql' => $state($database !== null && !$sqlite, fn(): bool => self::reaches($database)),
            // A file: read, never made by trying it
            'sqlite' => $checked($sqlite, fn(): bool => is_readable((string) $database?->database)),
        ];
    }

    /**
     * Whether it runs and answers (RUNNING, STOPPED, UNRESPONSIVE, CRASHED), from what costs nothing in a list (its process, its
     * screen session, the ports bound on the machine), its /simstatus/ asked when it is alone (probe()). A simulator of another
     * machine runs while it answers (answering()).
     */
    public function state(): string
    {
        if ($this->elsewhere !== null) {
            return $this->elsewhere['online'] ? self::RUNNING : self::STOPPED;
        }
        $process = $this->process();
        if ($process === null) {
            return $this->environment->consoles->sessionExists($this->name()) ? self::CRASHED : self::STOPPED;
        }
        $port = (int) $this->httpPort();
        $answers = match (true) {
            $port <= 0 => true,
            $this->probed => trim((string) ($this->environment->http ?? self::fetch(...))("http://127.0.0.1:$port/simstatus/")) === 'OK',
            $this->bound !== null => in_array($port, $this->bound, true),
            default => true,
        };

        return $answers ? self::RUNNING : self::UNRESPONSIVE;
    }

    /**
     * Whether the simulators at these addresses (the serverURI of their regions) answer OK at /simstatus/, asked at once, each answer
     * kept a minute: a simulator that stopped without saying it leaves its regions online in the table of the grid.
     *
     * @param list<string> $uris
     * @return array<string,bool>
     */
    public static function answering(Environment $environment, array $uris): array
    {
        $cache = \W4OS\Engine\Data\Cache::for($environment);
        $now = (int) $environment->clock->time();
        $key = static fn(string $uri): string => 'simulator-answers.' . md5(strtolower(rtrim($uri, '/')));
        $answers = [];
        $ask = [];
        foreach ($uris as $uri) {
            $kept = $cache->get($key($uri));
            if (is_array($kept) && is_bool($kept['answers'] ?? null) && $now - (int) ($kept['at'] ?? 0) < \W4OS\Engine\Runtime\GridMonitor::ANSWER_TTL) {
                $answers[$uri] = $kept['answers'];
            } elseif (preg_match('#^https?://#i', $uri)) {
                $ask[$uri] = rtrim($uri, '/') . '/simstatus/';
            } else {
                $answers[$uri] = false;
            }
        }
        $bodies = $environment->http !== null
            ? array_map(static fn(string $url): ?string => ($environment->http)($url), array_values($ask))
            : array_values(\W4OS\Engine\Network\Http::many(array_values($ask)));
        foreach (array_keys($ask) as $i => $uri) {
            $answers[$uri] = trim((string) ($bodies[$i] ?? '')) === 'OK';
            $cache->set($key($uri), ['answers' => $answers[$uri], 'at' => $now], 86400);
        }

        return $answers;
    }

    /** The body of a local address, null when it does not answer within two seconds. */
    private static function fetch(string $url): ?string
    {
        $handle = curl_init($url);
        if ($handle === false) {
            return null;
        }
        // Whatever its status, as the simulator says it
        curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 2]);
        $body = curl_exec($handle);

        return is_string($body) ? $body : null;
    }

    /** Whether something listens at an address (a TCP connection opens within a second). */
    private static function listens(string $host, int $port): bool
    {
        // A refused connection is an answer, not an error: what the stream would warn is kept out
        set_error_handler(static fn(): bool => true);
        try {
            $socket = $port > 0 ? fsockopen($host, $port, $code, $message, 1.0) : false;
        } finally {
            restore_error_handler();
        }
        $socket === false || fclose($socket);

        return $socket !== false;
    }

    /** Whether a MySQL database answers with the credentials of a connection string. */
    private static function reaches(?\W4OS\Engine\Config\ConnectionString $connection): bool
    {
        if ($connection === null) {
            return false;
        }
        $pdo = new \W4OS\Engine\Data\OSPDO(['host' => $connection->source, 'name' => $connection->database, 'user' => $connection->user, 'pass' => $connection->password, 'log' => false]);

        return $pdo->connected;
    }

    /** What runs it. */
    public function controller(): OpenSimController
    {
        return $this->controller;
    }

    /**
     * The fields of a simulator, in the standard format of the forms (see Forms\FieldSet): what the setup asks to make or to change
     * one, and what any other form about a simulator shows. The groups are the screens of the setup.
     *
     * @param array{cores?:array<string,string>,modify?:bool,accounts?:?list<string>} $options the cores to run it (folder => name; with
     *        one there is no question), whether the simulator exists (its name stays), and the accounts of its grid that can own its
     *        estate (null: they are not known here, the owner is typed and has to exist; none: the owner is the first to create)
     * @return list<array<string,mixed>>
     */
    public static function fields(array $options = []): array
    {
        $cores = $options['cores'] ?? [];
        $accounts = $options['accounts'] ?? null;
        $fresh = static fn(array $field): array => $field + ['required' => true, 'type' => 'string'];
        // The simulator of a standalone is the grid: it has its port and its database, which are not asked again
        $own = ($options['standalone'] ?? false) ? ['enable' => false] : [];

        $fields = [
            $fresh([
                'name' => 'name',
                'group' => 'simulator',
                'label' => _('Simulator name'),
                'callback' => [self::class, 'validateName'],
                'normalize' => [self::class, 'normalizeName'],
                'enable' => !($options['modify'] ?? false),
            ]),
            [
                'name' => 'core',
                'group' => 'simulator',
                'type' => 'select',
                'label' => _('OpenSim core to run this simulator'),
                'options' => $cores,
                'enable' => count($cores) > 1,
            ],
            $fresh([
                'name' => 'http_port',
                'group' => 'simulator',
                'type' => 'integer',
                'label' => _('Simulator HTTP port'),
                'callback' => [Grid::class, 'validatePort'],
            ] + $own),
            $fresh([
                'name' => 'external_host',
                'group' => 'simulator',
                'label' => _('Public address of this machine'),
                'description' => _('What the regions announce to the viewers (SYSTEMIP: the first interface)'),
            ]),
            [
                'name' => 'console',
                'group' => 'simulator',
                'type' => 'select',
                'label' => _('Console of the simulator'),
                'options' => [
                    'rest' => _('Remote REST console (recommended)'),
                    'screen' => _('Screen session (on this machine)'),
                ],
            ],
            $fresh([
                'name' => 'console_port',
                'follows' => ['http_port'],
                'group' => 'simulator',
                'type' => 'integer',
                'label' => _('Console port'),
                'callback' => [Grid::class, 'validatePort'],
                'condition' => ['console' => 'rest'],
            ]),
            [
                'name' => 'database_driver',
                'group' => 'database',
                'type' => 'select',
                'label' => _('Simulator database driver'),
                'options' => ['mysql' => _('MySQL or MariaDB'), 'sqlite' => _('SQLite')],
                'required' => true,
                'enable' => !($options['standalone'] ?? false),
            ],
            $fresh(['name' => 'database_host', 'group' => 'database', 'label' => _('Database host'), 'condition' => ['database_driver' => 'mysql']] + $own),
            $fresh(['name' => 'database_name', 'group' => 'database', 'label' => _('Database name'), 'condition' => ['database_driver' => 'mysql']] + $own),
            $fresh(['name' => 'database_user', 'group' => 'database', 'label' => _('Database user'), 'condition' => ['database_driver' => 'mysql']] + $own),
            $fresh(['name' => 'database_password', 'group' => 'database', 'label' => _('Database password'), 'condition' => ['database_driver' => 'mysql']] + $own),
            $fresh(['name' => 'estate_name', 'group' => 'estate', 'label' => _('Estate name')]),
        ];

        // The owner of the estate is an account of the grid, which OpenSimulator cannot make: it is chosen among the grid's, typed
        // when they are not known here, or made first
        if ($accounts === null) {
            $fields[] = $fresh([
                'name' => 'estate_owner',
                'group' => 'estate',
                'label' => _('Estate owner (an account of the grid)'),
                'callback' => [Avatar::class, 'validateName'],
            ]);
        } elseif ($accounts !== []) {
            $fields[] = [
                'name' => 'estate_owner',
                'group' => 'estate',
                'type' => 'select',
                'label' => _('Estate owner'),
                'options' => array_combine($accounts, $accounts) + ['+' => _('Create a new account in the grid')],
            ];
        }
        $new =
            $accounts === null
                ? ['enable' => false]
                : ($accounts === []
                    ? []
                    : ['condition' => ['estate_owner' => '+']]);
        $fields[] = $fresh(
            [
                'name' => 'new_name',
                'group' => 'estate',
                'label' => _('Name of the new account (First Last)'),
                'callback' => [Avatar::class, 'validateName'],
                'normalize' => [Avatar::class, 'normalizeName'],
            ] + $new,
        );
        $fields[] = $fresh(
            [
                'name' => 'new_password',
                'group' => 'estate',
                'type' => 'secret',
                'label' => _('Password of the new account'),
                'callback' => [Avatar::class, 'validatePassword'],
            ] + $new,
        );
        $fields[] =
            [
                // OpenSimulator does not need one, no more than the setup
                'name' => 'new_email',
                'group' => 'estate',
                'type' => 'string',
                'required' => false,
                'label' => _('Email of the new account (optional)'),
                'callback' => [Avatar::class, 'validateEmail'],
            ] + $new;

        return $fields;
    }

    /**
     * Where it is reached, `host:port`: what identifies it. The port is the one it listens on, the host the one its regions announce
     * (this machine's own when they say SYSTEMIP or when it has no region yet). Null when its config does not say its port.
     */
    public function uri(): ?string
    {
        if ($this->elsewhere !== null) {
            return $this->elsewhere['uri'];
        }
        $port = $this->httpPort();
        if ($port === null) {
            return null;
        }
        $host = '';
        foreach ($this->regionsDirectory() !== '' ? Region::inDirectory($this->regionsDirectory()) : [] as $region) {
            $host = (string) $region->externalHost();
            if ($host !== '') {
                break;
            }
        }
        if ($host === '' || strcasecmp($host, 'SYSTEMIP') === 0) {
            $host = (string) gethostname();
        }

        return $host !== '' ? "$host:$port" : null;
    }

    /**
     * The simulators of the machine, those of every grid.
     *
     * Options: `search` (words of the slug, the address or the grid), `sort` ("name", "port", "grid"), `filters` (`grid`: a nick;
     * `enabled`, `running`: yes or no), `page` and `perPage`.
     */
    public static function all(Environment $environment, array $options = []): Collection
    {
        $simulators = [];
        // The ports bound, read once for the list: whether each simulator answers, and its console
        $bound = $environment->occupiedPorts ?? $environment->processes->listening();
        // The processes too: whether each runs, and what it takes
        $processes = $environment->processes->all();
        foreach (Grid::all($environment)->items() as $grid) {
            $here = $grid->simulators();
            foreach ($here as $simulator) {
                $simulator->bound = $bound;
                $simulator->processes = $processes;
            }
            $all = [...$here, ...self::ofOthers($environment, $grid, $here)];
            // Who is in the regions of the grid, read once for its simulators
            $directory = $grid->directory();
            $config = $directory !== '' && is_dir($directory) ? \W4OS\Engine\Config\GridConfig::fromFolder($directory, ['Helpers' => 'Helpers.ini']) : null;
            $present = $config === null ? null : \W4OS\Engine\Data\Stats::presence(static fn(string $service): ?\W4OS\Engine\Data\OSPDO => \W4OS\Engine\Data\Connections::pdo($config, $service));
            $content = $config === null ? null : \W4OS\Engine\Data\Stats::content(Parcel::simulatorDatabases($config));
            foreach ($all as $simulator) {
                $simulator->present = $present;
                $simulator->content = $content;
            }
            array_push($simulators, ...$all);
        }
        $yesNo = static fn(\Closure $is): \Closure => static fn(self $simulator, string $value): bool => $is($simulator) ===
            ($value === 'yes');
        // The servers there are, by their key, named
        $servers = [];
        foreach ($simulators as $simulator) {
            $server = $simulator->server();
            $servers[$server['key']] = ['value' => $server['key'], 'label' => $server['label']];
        }
        uasort($servers, static fn(array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));

        return self::paged(
            $simulators,
            $options,
            static fn(
                self $simulator,
            ): string => "{$simulator->instance()} {$simulator->uri()} {$simulator->grid()?->name()}",
            [
                'name' => static fn(self $simulator): string => (string) ($simulator->instance() ?: $simulator->uri()),
                'port' => static fn(self $simulator): int => (int) $simulator->httpPort(),
                'regions' => static fn(self $simulator): int => $simulator->regionsAndArea()[0],
                'area' => static fn(self $simulator): int => $simulator->regionsAndArea()[1],
                'avatars' => static fn(self $simulator): int => array_sum($simulator->present() ?? []),
                'prims' => static fn(self $simulator): int => (int) $simulator->prims(),
                'cpu' => static fn(self $simulator): float => (float) $simulator->process()?->cpu,
                'memory' => static fn(self $simulator): float => (float) $simulator->process()?->memory,
                'grid' => static fn(self $simulator): string => (string) $simulator->grid()?->nick(),
                'server' => static fn(self $simulator): string => $simulator->server()['label'] . ' ' . $simulator->server()['key'],
            ],
            [
                'grid' => static fn(self $simulator, string $nick): bool => $simulator->grid()?->nick() === $nick,
                'server' => static fn(self $simulator, string $key): bool => $simulator->server()['key'] === strtolower($key),
                'enabled' => $yesNo(static fn(self $simulator): bool => $simulator->isEnabled()),
                'running' => $yesNo(static fn(self $simulator): bool => $simulator->isRunning()),
            ],
            self::listing(),
            ['server' => array_values($servers)],
        );
    }

    /**
     * The machine it runs on, however its address writes it (ServerNames): `key` the address it resolves to, `label` its real name.
     *
     * @return array{key:string,label:string}
     */
    public function server(): array
    {
        $uri = (string) $this->uri();
        $host = $uri === '' ? '' : (string) parse_url("http://$uri", PHP_URL_HOST);

        return $this->server ??= \W4OS\Engine\Network\ServerNames::of($this->environment, $host);
    }

    /**
     * The simulators of other machines that run regions of a grid, the ones of this machine left out; none when the database of its
     * regions cannot be read.
     *
     * @param list<self> $here
     * @return list<self>
     */
    private static function ofOthers(Environment $environment, Grid $grid, array $here): array
    {
        $directory = $grid->directory();
        if ($directory === '' || !is_dir($directory)) {
            return [];
        }
        $local = array_map('strtolower', array_filter(array_map(static fn(self $simulator): ?string => $simulator->uri(), $here)));
        try {
            $servers = Region::elsewhere(\W4OS\Engine\Config\GridConfig::fromFolder($directory, ['Helpers' => 'Helpers.ini']));
        } catch (\W4OS\Engine\Exceptions\ChannelUnavailable) {
            return [];
        }

        $servers = array_values(array_filter($servers, static fn(array $server): bool => !in_array(strtolower($server['id']), $local, true)));
        // It runs when it answers: its regions stay online in the table when it stopped without saying it
        $answering = self::answering($environment, array_map(static fn(array $server): string => (string) ($server['uri'] ?? $server['id']), $servers));

        return array_map(
            static fn(array $server): self => self::elsewhere($environment, $grid, $server['id'], $answering[(string) ($server['uri'] ?? $server['id'])] ?? false, $server['regions'], $server['area'], $server['uuids'], $server['names'] ?? []),
            $servers,
        );
    }

    /** What the list of the simulators shows (Listing). */
    public static function listing(): Listing
    {
        [$method, $path] = ['PATCH', '/simulators/{id}'];

        return new Listing(
            [
                // Its address under its name, else its slug
                Listing::column('name', 'column_name', sort: 'name', more: ['subtitle' => ['uri', 'slug']]),
                Listing::column('grid', 'column_grid', sort: 'grid'),
                Listing::column('server', 'column_server', sort: 'server'),
                Listing::column('regions', 'column_regions', 'number', 'regions'),
                Listing::column('area', 'column_area', 'area', 'area'),
                // What it holds, each sorted on: the avatars in its regions, their prims; folded, 0 av., 3 prims
                Listing::column('avatars', 'column_presence_short', 'number', 'avatars', ['count' => 'count_avatars_short']),
                Listing::column('prims', 'column_prims_short', 'number', 'prims', ['count' => 'count_prims']),
                // What its process takes, in percents of the machine, while it runs
                Listing::column('cpu', 'column_cpu', 'usage', 'cpu', more: ['usage' => Listing::USAGE]),
                Listing::column('memory', 'column_memory', 'usage', 'memory', more: ['usage' => Listing::USAGE + ['used' => 'memoryUsed', 'total' => 'memoryTotal', 'unit' => 'unit_mb']]),
                // Enabled and running, each the button that changes it, then the ways the engine reaches it
                Listing::column('status', 'column_status', 'indicators', more: ['indicators' => [
                    Listing::indicator('enabled', 'power', 'column_enabled', [[true, 'state_enabled', 'ok'], [false, 'state_disabled', 'off']], ['enable', 'disable']),
                    // Play while it runs, pause while it does not, red when it should answer and does not
                    Listing::indicator('state', 'player-play', 'column_running', [
                        [self::RUNNING, 'state_running', 'ok', 'player-play'],
                        [self::STOPPED, 'state_stopped', 'off', 'player-pause'],
                        [self::UNRESPONSIVE, 'state_unresponsive', 'failed', 'player-play'],
                        [self::CRASHED, 'state_crashed', 'failed', 'player-pause'],
                    ], ['start', 'stop']),
                    ...array_map(
                        // Each state says it all: the thing alone while it is there (configured, or tried and reached), with what is wrong
                        // when it was tried and not reached; none shows no icon
                        static fn(string $way): array => Listing::indicator("connections.$way", self::ICONS[$way], "connection_$way", [
                            ['configured', "connection_$way", 'off'],
                            ['ok', "connection_$way", 'ok'],
                            ['failed', "connection_{$way}_failed", 'failed'],
                        ]),
                        self::CONNECTIONS,
                    ),
                ]]),
            ],
            [
                Listing::filter('grid', 'column_grid', [], 'grid'),
                // The machines there are: meta.available.server, each by its key, named
                Listing::filter('server', 'column_server', [], 'server', ['dynamic' => true]),
                Listing::filter('enabled', 'column_enabled'),
                Listing::filter('running', 'column_running'),
            ],
            ['slug', 'uri', 'grid'],
            [
                Listing::action('enable', 'action_enable', $method, $path, ['enabled' => true], ['enabled' => [false]]),
                Listing::action('disable', 'action_disable', $method, $path, ['enabled' => false], ['enabled' => [true]]),
                // At its instance (its slug, the name opensim start takes); stopping sends the avatars of its regions away: asked first
                Listing::action('start', 'action_start', 'POST', '/instances/{slug}/start', when: ['running' => [false], 'enabled' => [true]], requires: ['slug']),
                Listing::action('stop', 'action_stop', 'POST', '/instances/{slug}/stop', when: ['running' => [true]], requires: ['slug'], more: ['ask' => 'ask_stop_instance']),
                Listing::action('restart', 'action_restart', 'POST', '/instances/{slug}/restart', when: ['running' => [true]], requires: ['slug'], more: ['ask' => 'ask_restart_instance', 'choices' => Listing::RESTART_CHOICES, 'choicesHelp' => Listing::RESTART_HELP]),
            ],
            // The port, on the page of a simulator, still sorts the list
            moreSorts: ['port'],
            priorities: ['avatars' => 3, 'prims' => 3, 'regions' => 2, 'cpu' => 2, 'memory' => 2, 'grid' => 3, 'server' => 3, 'area' => 3],
            texts: ['title' => 'simulators_title', 'menu' => 'simulators_title', 'placeholder' => 'simulators_search', 'empty' => 'list_empty', 'count' => 'simulators_count', 'item' => 'group_simulator'],
            pages: ['edit' => Listing::page('action_edit', $method, $path, 'updateSimulator', 'back', 'list', 'back_to_simulators', 'group_simulator')],
        );
    }

    /** A simulator by its address (`host:port`) or its slug (`vonda.welcome`). */
    public static function find(Environment $environment, string $id): ?static
    {
        foreach (self::all($environment)->items() as $simulator) {
            if (strcasecmp((string) $simulator->uri(), $id) === 0 || strcasecmp($simulator->slug(), $id) === 0) {
                return $simulator;
            }
        }

        return null;
    }

    /** What identifies it: its address, else its name. */
    public function id(): string
    {
        return $this->uri() ?? $this->name();
    }

    /**
     * Every fact about it, the password of its database and of its console left out.
     *
     * @return array<string,mixed>
     */
    public function detail(): array
    {
        if ($this->elsewhere !== null) {
            $console = $this->remoteConsole();
            return [
                'id' => $this->id(),
                'uri' => $this->uri(),
                'name' => $this->displayName(),
                'slug' => null,
                // Its instance on its machine, as it gave it with its console
                'instance' => $this->instance(),
                'grid' => $this->grid()?->nick(),
                'ini' => null,
                'link' => null,
                'enabled' => null,
                'running' => $this->isRunning(),
                'state' => $this->state(),
                'local' => false,
                'missingOptions' => [],
                'connections' => $this->connections(),
                'httpPort' => $this->httpPort(),
                'regions' => $this->regionsAndArea()[0],
                'area' => $this->regionsAndArea()[1],
                'server' => $this->server()['label'],
                'serverKey' => $this->server()['key'],
                'avatars' => $this->present() === null ? null : array_sum($this->present()),
                'prims' => $this->prims(),
                'members' => $this->present()['members'] ?? null,
                'visitors' => $this->present()['visitors'] ?? null,
                'cpu' => null,
                'memory' => null,
                'memoryUsed' => null,
                'memoryTotal' => null,
                // Its console as the grid keeps it (SimulatorConsoles), its password masked
                'consolePort' => $console['port'] ?? null,
                'consoleUser' => $console['user'] ?? null,
                'consolePass' => $console !== null ? Settings::MASK : null,
                'console' => $console !== null ? 'rest' : null,
            ] + array_fill_keys(['database', 'databaseHost', 'databaseName', 'databaseUser', 'estateDatabaseName', 'estateName', 'estateOwner', 'regionsDirectory', 'core'], null);
        }

        return [
            'id' => $this->id(),
            'uri' => $this->uri(),
            'name' => $this->displayName(),
            'slug' => $this->slug(),
            'instance' => $this->slug(),
            'grid' => $this->grid()?->nick(),
            'ini' => $this->ini(),
            'link' => $this->link(),
            'enabled' => $this->isEnabled(),
            'running' => $this->isRunning(),
            'state' => $this->state(),
            'local' => true,
            // The options of its grid its config does not have (profiles, groups...): made again with its master when it starts
            'missingOptions' => $this->missingOptions(),
            'connections' => $this->connections(),
            'httpPort' => $this->httpPort(),
            'regions' => $this->regionsAndArea()[0],
            'area' => $this->regionsAndArea()[1],
            // The machine it runs on, by its real name, and what its aliases and addresses resolve to
            'server' => $this->server()['label'],
            'serverKey' => $this->server()['key'],
            // The people in its regions, members and visitors of other grids, never a NPC
            'avatars' => $this->present() === null ? null : array_sum($this->present()),
            'prims' => $this->prims(),
            'members' => $this->present()['members'] ?? null,
            'visitors' => $this->present()['visitors'] ?? null,
            // What its process takes while it runs: the share of all the CPUs of the machine (ps gives it of one), the share of its
            // memory, and that memory in MB of the total
            ...$this->load(),
            'consolePort' => $this->consolePort(),
            'consoleUser' => $this->consoleUser(),
            // Its password masked, as a secret of a form: sent back, it keeps it
            'consolePass' => (string) $this->consolePassword() !== '' ? Settings::MASK : null,
            'database' => $this->ownDatabase(),
            'console' => $this->remoteConsole() !== null ? 'rest' : 'screen',
            'databaseHost' => $this->databaseHost(),
            'databaseName' => $this->databaseName(),
            'databaseUser' => $this->databaseUser(),
            'estateDatabaseName' => $this->estateDatabase()?->database,
            'estateName' => $this->estateName(),
            'estateOwner' => $this->estateOwner(),
            'regionsDirectory' => $this->regionsDirectory() ?: null,
            'core' => $this->core()?->directory(),
        ];
    }

    public function name(): string
    {
        return $this->controller->name();
    }

    /** The page of a simulator: its address, its console, its database (Use default: the default of its grid). */
    public static function itemForm(): ItemForm
    {
        $database = Settings::type('connection-string');

        return new ItemForm(
            [
                ItemForm::shown('uri', 'setting_simulator_uri', 'text', 'simulator'),
                ItemForm::field('httpPort', 'setting_http_port', 'integer', 'simulator'),
                ItemForm::field('consoleUser', 'setting_console_user', 'string', 'console'),
                ItemForm::field('consolePass', 'setting_console_pass', 'secret', 'console'),
                ItemForm::field('consolePort', 'setting_console_port', 'integer', 'console'),
                ItemForm::field('database', 'setting_simulator_database', 'connection-string', 'database', more: ['fallback' => 'db_use_default', 'description' => ['db_default_opensim'], 'fields' => $database?->fields() ?? []]),
            ],
            [ItemForm::group('simulator', 'group_simulator'), ItemForm::group('console', 'group_console'), ItemForm::group('database', 'group_database')],
        );
    }

    /** The keys of [Network] of its file, by attribute. */
    private const NETWORK = ['httpPort' => 'http_listener_port', 'consoleUser' => 'ConsoleUser', 'consolePass' => 'ConsolePass', 'consolePort' => 'console_port'];

    /**
     * Change what its page changes, in its own file: its HTTP port and its console ([Network]), its database ([DatabaseService]); the
     * mask of a secret sent back keeps it, `useDefault` true gives it the default database (defaultDatabase()). It takes effect when
     * it starts again.
     *
     * @param array<string,mixed> $values
     * @throws InvalidValue for an attribute it does not change, a port that is not one
     */
    public function update(array $values): void
    {
        if ($this->elsewhere !== null) {
            $this->updateConsoleElsewhere($values);

            return;
        }
        $ini = IniEditor::load($this->ini());
        foreach ($values as $name => $value) {
            if ($name === 'database') {
                $this->writeDatabase($ini, $value);
                continue;
            }
            $key = self::NETWORK[$name] ?? throw InvalidValue::because('field-unknown', "a simulator has no changeable '$name'");
            if ($value === null || ($name === 'consolePass' && $value === Settings::MASK)) {
                continue;
            }
            $text = trim((string) $value);
            in_array($name, ['httpPort', 'consolePort'], true) && !(ctype_digit($text) && (int) $text > 0 && (int) $text < 65536)
                && throw InvalidValue::because('invalid-request', "'$text' is not a port ($name)");
            $ini->set('Network', $key, in_array($name, ['consoleUser', 'consolePass'], true) ? '"' . $text . '"' : $text);
        }
        $ini->save($this->ini());
    }

    /**
     * The console of a simulator of another machine, kept by its grid (SimulatorConsoles): the rest of it is changed there.
     *
     * @param array<string,mixed> $values
     * @throws InvalidValue for anything else than its console
     */
    private function updateConsoleElsewhere(array $values): void
    {
        $values = array_filter($values, static fn(mixed $value): bool => $value !== null);
        $other = array_diff(array_keys($values), ['consoleUser', 'consolePass', 'consolePort']);
        $other === [] || throw InvalidValue::because('invalid-request', 'a simulator of another machine is changed there, its console only here (' . implode(', ', $other) . ')');
        if ($values === []) {
            return;
        }
        $this->consoles()->put($this->elsewhere['uri'], [
            'port' => $values['consolePort'] ?? null,
            'user' => $values['consoleUser'] ?? null,
            'password' => $values['consolePass'] ?? null,
        ], (int) $this->environment->clock->time());
    }

    /** The consoles its grid keeps of its simulators of other machines. */
    private function consoles(): \W4OS\Engine\Console\SimulatorConsoles
    {
        $directory = (string) $this->grid()?->directory();
        $directory !== '' || throw \W4OS\Engine\Exceptions\ChannelUnavailable::for('keep the console of the simulator', 'its grid has no folder on this machine');

        return \W4OS\Engine\Console\SimulatorConsoles::in($directory);
    }

    /** Its own database written in its file, or the default one when `useDefault` is sent. */
    private function writeDatabase(IniEditor $ini, mixed $value): void
    {
        is_array($value) || throw InvalidValue::because('invalid-request', 'a database is given by its parts or by useDefault. Its parts: host, port, database, user, password');
        $codec = Settings::type('connection-string');
        if (filter_var($value['useDefault'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            // The database of the OpenSim.ini of the grid is read with it; without one, the main database is written in its file
            $grid = $this->grid()?->config()?->get('OpenSim.DatabaseService.ConnectionString');
            $default = $this->defaultDatabase();
            is_string($grid) && trim($grid) !== '' ? $ini->remove('DatabaseService', 'ConnectionString')
                : ($default !== null ? $ini->set('DatabaseService', 'ConnectionString', '"' . $codec->encode(self::partsOf($default)) . '"')
                    : throw InvalidValue::because('invalid-request', 'the grid says no database for its simulators to use'));

            return;
        }
        $current = $ini->get('DatabaseService', 'ConnectionString');
        $ini->set('DatabaseService', 'ConnectionString', '"' . $codec->encode($value, $current === null ? null : trim($current, " \t\"")) . '"');
    }

    /**
     * The database it uses when it has none of its own: the one of the OpenSim.ini of its grid, else the main database of the grid,
     * whose localhost is the machine of Robust (onRobustHost()) when Robust runs elsewhere. Null when the grid says none.
     */
    public function defaultDatabase(): ?ConnectionString
    {
        $grid = $this->grid();
        $config = $grid?->config();
        if ($config === null) {
            return null;
        }
        $opensim = ConnectionString::parse(trim((string) $config->get('OpenSim.DatabaseService.ConnectionString', ''), " \t\""));
        if ($opensim !== null) {
            return $opensim;
        }
        $main = \W4OS\Engine\Data\Database::Robust->connection($config);
        $host = (string) (parse_url((string) $grid->loginUrl(), PHP_URL_HOST) ?: $grid->baseHostname());

        return $main === null || $grid->robust() !== null || $host === '' ? $main : self::onRobustHost($main, $host);
    }

    /** The parts of a database, as a form gives them. */
    private static function partsOf(ConnectionString $database): array
    {
        return ['host' => $database->host ?: $database->source, 'port' => $database->port, 'database' => $database->database, 'user' => $database->user, 'password' => $database->password];
    }

    /** A database of Robust as a simulator elsewhere reaches it: its localhost (localhost, 127.0.0.1, ::1) is the host of Robust. */
    public static function onRobustHost(ConnectionString $database, string $robustHost): ConnectionString
    {
        if (!in_array(strtolower($database->source), ['localhost', '127.0.0.1', '::1'], true)) {
            return $database;
        }

        return new ConnectionString($robustHost, $database->database, $database->user, $database->password, $robustHost, $database->port, $database->driver);
    }

    /** Its own database, its parts with the password masked; null when it uses the default (none of its own, or the same). */
    private function ownDatabase(): ?array
    {
        $codec = Settings::type('connection-string');
        $own = is_file($this->ini()) ? IniEditor::load($this->ini())->get('DatabaseService', 'ConnectionString') : null;
        $own = $own === null ? '' : trim($own, " \t\"");
        if ($own === '' || $codec === null) {
            return null;
        }
        $default = $this->defaultDatabase();
        if ($default !== null && ConnectionString::parse($own)?->key() === $default->key() && ConnectionString::parse($own)?->password === $default->password) {
            return null;
        }

        return $codec->mask($codec->decode($own));
    }

    /**
     * The name to show: the one given to it, without its grid ("Test North" for friendly_fowl.test_north); of a simulator of
     * another machine, the one of its instance there when it gave it (instance()), else the one of its regions (nameOfRegions()),
     * else its address.
     */
    public function displayName(): string
    {
        if ($this->elsewhere !== null) {
            $instance = $this->instance();
            if ($instance !== null) {
                return self::displayNameOf($instance, $this->grid()?->nick());
            }

            return self::nameOfRegions($this->elsewhere['names'] ?? []) ?: $this->elsewhere['uri'];
        }

        return self::displayNameOf($this->slug(), $this->grid()?->nick());
    }

    /**
     * The name of a simulator by its regions, in their order: its region, its first two and how many more ("Grand Place,
     * Marché +2"); empty for none.
     *
     * @param list<string> $names
     */
    public static function nameOfRegions(array $names): string
    {
        $names = array_values(array_filter(array_map('trim', $names), static fn(string $name): bool => $name !== ''));
        usort($names, 'strnatcasecmp');
        $more = count($names) - 2;

        return implode(', ', array_slice($names, 0, 2)) . ($more > 0 ? " +$more" : '');
    }

    /** The name to show of the instance of a simulator (grid.simulator): its own part, its words in capitals. */
    public static function displayNameOf(string $instance, ?string $nick = null): string
    {
        $own = $nick !== null && $nick !== ''
            ? Slug::simulatorOf($instance, $nick)
            : (str_contains($instance, Slug::SEPARATOR) ? substr($instance, strpos($instance, Slug::SEPARATOR) + 1) : $instance);

        return Slug::nameOf($own);
    }

    /**
     * The name of its instance: its slug here; of a simulator of another machine, the one it gave with its console (`speculoos.lab`),
     * null when it gave none.
     */
    public function instance(): ?string
    {
        if ($this->elsewhere === null) {
            return $this->slug();
        }
        $directory = (string) $this->grid()?->directory();
        $kept = $directory !== '' ? \W4OS\Engine\Console\SimulatorConsoles::in($directory)->get($this->elsewhere['uri']) : null;

        return isset($kept['instance']) && $kept['instance'] !== '' ? (string) $kept['instance'] : null;
    }

    /** The name for a path or a command: its own, which has its grid in it (`vonda.welcome`, not `welcome`: every grid has one). */
    public function slug(): string
    {
        return $this->elsewhere !== null ? '' : $this->controller->name();
    }

    /** The config file it runs with: its link when it is enabled. */
    public function ini(): string
    {
        return $this->controller->ini();
    }

    public function link(): string
    {
        return $this->controller->link();
    }

    /** Whether its config is there. */
    public function exists(): bool
    {
        return $this->controller->exists();
    }

    public function isEnabled(): bool
    {
        return $this->elsewhere === null && $this->controller->isEnabled();
    }

    public function enable(): bool
    {
        return $this->here('enable')->enable();
    }

    public function disable(): void
    {
        $this->here('disable')->disable();
    }

    public function channels(): array
    {
        return $this->elsewhere === null && $this->controller->canBeEnabled() ? ['ini'] : [];
    }

    public function start(): Outcome
    {
        return $this->here('start')->start();
    }

    public function stop(bool $now = false): Outcome
    {
        return $this->here('stop')->stop($now);
    }

    public function restart(bool $now = false): Outcome
    {
        return $this->here('restart')->restart($now);
    }

    /** A simulator of another machine is running while it answers (answering()). */
    public function isRunning(): bool
    {
        return match (true) {
            $this->elsewhere !== null => $this->elsewhere['online'],
            $this->processes !== null => $this->environment->consoles->sessionExists($this->name()) || $this->process() !== null,
            default => $this->controller->isRunning(),
        };
    }

    /** Its controller, for what only a simulator of this machine does. */
    private function here(string $what): OpenSimController
    {
        $this->elsewhere === null || throw \W4OS\Engine\Exceptions\ChannelUnavailable::for("$what the simulator {$this->elsewhere['uri']}, which runs on another machine");

        return $this->controller;
    }

    /**
     * The options of its grid (GridOptions) its config does not have, the master of its grid and its own file read: a simulator
     * made before them gets them when its master is made again (it starts). None for a simulator of another machine.
     *
     * @return list<string>
     */
    public function missingOptions(): array
    {
        $grid = $this->grid();

        return $this->elsewhere !== null || $grid === null ? [] : (new \W4OS\Engine\Provisioning\GridOptions($grid))->missingIn($this->settings());
    }

    /**
     * What its process takes while it runs, null when it does not.
     *
     * @return array{cpu:?float,memory:?float,memoryUsed:?int,memoryTotal:?int}
     */
    private function load(): array
    {
        $process = $this->process();
        if ($process === null) {
            return ['cpu' => null, 'memory' => null, 'memoryUsed' => null, 'memoryTotal' => null];
        }
        $total = $this->environment->processes->memory();

        return [
            'cpu' => round($process->cpu / max(1, $this->environment->processes->cpus()), 1),
            'memory' => $process->memory,
            'memoryUsed' => intdiv($process->rss, 1024),
            'memoryTotal' => $total > 0 ? intdiv($total, 1024) : null,
        ];
    }

    /** Its process, null when it does not run: in the processes read for the list, else asked of the machine. */
    public function process(): ?Process
    {
        if ($this->processes === null) {
            return $this->controller->process();
        }
        $real = realpath($this->ini()) ?: $this->ini();
        foreach ($this->processes as $process) {
            if ($process->runs($this->ini()) || $process->runs($real)) {
                return $process;
            }
        }

        return null;
    }

    /** The prims of its regions, in the databases of the simulators; null when it is not known. */
    public function prims(): ?int
    {
        if ($this->content === null || $this->content === []) {
            return null;
        }

        return array_sum(array_map(fn(string $uuid): int => $this->content[$uuid]['prims'] ?? 0, $this->regionUuids()));
    }

    /** @return list<string> the UUIDs of its regions, in lower case */
    public function regionUuids(): array
    {
        return $this->elsewhere !== null ? $this->elsewhere['uuids'] : array_values(array_map(
            static fn(Region $region): string => strtolower((string) $region->uuid()),
            array_filter($this->regionsDirectory() !== '' ? Region::inDirectory($this->regionsDirectory()) : [], static fn(Region $region): bool => $region->isEnabled()),
        ));
    }

    /**
     * The people in its regions: the members of the grid and the visitors of other grids, never a NPC; null when it is not known.
     *
     * @return ?array{members:int,visitors:int}
     */
    public function present(): ?array
    {
        if ($this->present === null) {
            return null;
        }
        $uuids = $this->regionUuids();
        $sum = ['members' => 0, 'visitors' => 0];
        foreach ($uuids as $uuid) {
            $sum['members'] += $this->present[$uuid]['members'] ?? 0;
            $sum['visitors'] += $this->present[$uuid]['visitors'] ?? 0;
        }

        return $sum;
    }

    /**
     * How many regions it loads (its region files that are enabled; for a simulator of another machine, its regions in the table
     * of the grid) and their area in square meters.
     *
     * @return array{0:int,1:int}
     */
    public function regionsAndArea(): array
    {
        if ($this->elsewhere !== null) {
            return [$this->elsewhere['regions'], $this->elsewhere['area']];
        }
        $directory = $this->regionsDirectory();
        $regions = array_filter($directory !== '' ? Region::inDirectory($directory) : [], static fn(Region $region): bool => $region->isEnabled());

        return [count($regions), (int) array_sum(array_map(static fn(Region $region): int => $region->width() * $region->height(), $regions))];
    }

    public function console(): ConsoleInterface
    {
        return $this->controller->console();
    }

    public function logFile(): LogFile
    {
        return $this->controller->logFile();
    }

    /** The ports it listens on. */
    public function ports(): array
    {
        return $this->controller->ports();
    }

    /** The core it runs from. */
    public function core(): ?Core
    {
        return $this->controller->core();
    }

    /**
     * Its remote console, null when it runs in a screen session; for a simulator of another machine, the one its grid keeps, with
     * its host.
     *
     * @return ?array{port:int,user:string,password:string,host?:string}
     */
    public function remoteConsole(): ?array
    {
        if ($this->elsewhere !== null) {
            $directory = (string) $this->grid()?->directory();
            $kept = $directory !== '' ? \W4OS\Engine\Console\SimulatorConsoles::in($directory)->get($this->elsewhere['uri']) : null;

            return $kept === null ? null : ['port' => $kept['port'], 'user' => $kept['user'], 'password' => $kept['password'], 'host' => $kept['host']];
        }

        return $this->controller->remoteConsole();
    }

    /** One setting of its config, as written, empty when it does not say it. */
    public function setting(string $section, string $key): string
    {
        return $this->controller->setting($section, $key);
    }

    /**
     * The settings of its config, the files it includes read the way OpenSimulator reads them.
     *
     * @return array<string,array<string,string>>
     */
    public function settings(): array
    {
        return $this->controller->settings();
    }

    public function launchSetting(string ...$names): string
    {
        return $this->controller->launchSetting(...$names);
    }

    /** The grid it belongs to, null for a config that is not in the folder of one. */
    public function grid(): ?Grid
    {
        return $this->elsewhere !== null ? $this->elsewhere['grid'] : $this->controller->grid();
    }

    /**
     * The services the simulator uses, as it reaches them: its grid's, each at the address its own config says when it says one
     * (see Service::of() for the options).
     */
    public function services(array $options = []): Collection
    {
        return Service::of($this->grid(), $this, $options);
    }

    /** A service as the simulator reaches it (`$simulator->service('profile')->uri()`), null when it has none. */
    public function service(string $key): ?Service
    {
        $grid = $this->grid();
        if ($grid === null || !in_array($key, Service::keys(), true)) {
            return null;
        }
        $service = new Service($this->environment, $grid, $key, $this);

        return $service->exists() ? $service : null;
    }

    public function gridDirectory(): ?string
    {
        return $this->controller->gridDirectory();
    }

    /** The master of its grid, made again when the core or the grid changed. */
    public function master(string $binDir): ?string
    {
        return $this->controller->master($binDir);
    }

    /** A database it connects to, as OpenSimulator chooses it from its config (see Controller::connection()). */
    public function connection(\W4OS\Engine\Data\Database|string $which): ?ConnectionString
    {
        return $this->controller->connection($which);
    }

    /** The database of its regions: [SimulationDataStore], else [DatabaseService]. */
    public function database(): ?ConnectionString
    {
        return $this->controller->database();
    }

    /** The database of its estates: [EstateDataStore], else EstateConnectionString of [DatabaseService], else the database of its regions. */
    public function estateDatabase(): ?ConnectionString
    {
        return $this->controller->estateDatabase();
    }

    public function databaseHost(): ?string
    {
        return $this->controller->databaseHost();
    }

    public function databaseName(): ?string
    {
        return $this->controller->databaseName();
    }

    public function databaseUser(): ?string
    {
        return $this->controller->databaseUser();
    }

    public function databasePassword(): ?string
    {
        return $this->controller->databasePassword();
    }

    public function consolePort(): ?int
    {
        return $this->controller->consolePort();
    }

    public function consoleHost(): ?string
    {
        return $this->controller->consoleHost();
    }

    public function consoleUser(): ?string
    {
        return $this->controller->consoleUser();
    }

    public function consolePassword(): ?string
    {
        return $this->controller->consolePassword();
    }

    /** The port it listens on, null when its config does not say it. */
    public function httpPort(): ?int
    {
        if ($this->elsewhere !== null) {
            return (int) substr($this->elsewhere['uri'], strrpos($this->elsewhere['uri'], ':') + 1);
        }

        return $this->controller->httpPort();
    }

    public function estateName(): ?string
    {
        return $this->controller->estateName();
    }

    public function estateOwner(): ?string
    {
        return $this->controller->estateOwner();
    }

    /** The folder of the descriptions of its regions, empty when its config does not say where they are. */
    public function regionsDirectory(): string
    {
        return $this->controller->regionsDirectory();
    }

    /** Whether it has a region to load: a region file in its regions folder. One without waits for the answers of a region to create. */
    public function hasRegion(): bool
    {
        return $this->controller->hasRegion();
    }
}
