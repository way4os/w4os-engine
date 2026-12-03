<?php

namespace W4OS\Engine\Archives;

use W4OS\Engine\Config\ConnectionString;
use W4OS\Engine\Models\Grid;
use W4OS\Engine\Models\Simulator;
use W4OS\Engine\Provisioning\Slug;
use W4OS\Engine\Runtime\Environment;
use W4OS\Engine\Config\GridConfig;

/**
 * The backup of the administrator: what it takes to install a grid again as it is, on another machine or after a crash.
 * One archive (gridnick[-simulator]-stamp[-logs][-archives].tar.gz) per grid, or for one of its simulators, holds
 *
 *   manifest.json     what it is, when, of which host and install
 *   etc/              the configuration: the folder of the grid (its simulators, their regions, the web examples), the
 *                     links that enable them, w4os.conf
 *   var/              the persistent data: what the grid and its simulators keep in the data folder, without the archives
 *                     saved there before (backups/iar and oar, with --archives) which are backups already
 *   db/               a dump of each database, of Robust and of the simulators
 *   logs/             the logs of the grid and its simulators (with --logs)
 *
 * The archive holds the passwords of the databases and of the consoles: it is for its owner only (mode 600).
 */
final class BackupService
{
    /**
     * @param \Closure(array{host:string,name:string,user:string,pass:string},string):void $dump writes the dump of a
     *        database, compressed, to a file; throws \RuntimeException when it cannot
     * @param \Closure(string):void $say what the person is told
     */
    public function __construct(
        private Environment $environment,
        private \Closure $dump,
        private \Closure $say,
        private string $stamp = '',
    ) {
        $this->stamp = $stamp !== '' ? $stamp : Archives::stamp();
    }

    /** Where the backups go when nothing says: the backup root of the install (BackupRoot), never the data */
    public function defaultOutput(): string
    {
        return $this->environment->layout->backupRoot();
    }

    /**
     * Back up what the words name: every grid of the install (none), a grid, or one simulator.
     *
     * @param list<string> $refs
     * @param array{output?:string,logs?:bool,archives?:bool,keep?:int} $options keep: how many backups of each series to keep
     * @return list<string> the files made
     * @throws \RuntimeException
     */
    public function run(array $refs, array $options = []): array
    {
        $etc = $this->environment->layout->etcRoot();
        $targets = [];
        if ($refs === []) {
            foreach (Instances::grids($etc) as $nick) {
                $targets[] = [$nick, null];
            }
            if ($targets === []) {
                throw new \RuntimeException('no grid here');
            }
        } else {
            $targets[] = Instances::resolve($this->environment, $refs);
        }

        $files = [];
        foreach ($targets as [$nick, $slug]) {
            $files[] = $this->backup($nick, $slug, $options);
        }

        return $files;
    }

    /**
     * @param array{output?:string,logs?:bool,archives?:bool} $options
     */
    private function backup(string $nick, ?string $slug, array $options): string
    {
        $etc = rtrim($this->environment->layout->etcRoot(), '/');
        $grid = Grid::called($this->environment, $nick) ?? throw new \RuntimeException("grid '$nick' is not known here");
        $model = Grid::at($this->environment, $grid->directory());
        // The backup root has a folder per grid, and one per simulator in it; an output asked for is used as it is
        $output = isset($options['output'])
            ? rtrim($options['output'], '/')
            : $this->defaultOutput() . "/$nick" . ($slug !== null ? '/' . $this->simulatorName($nick, $slug) : '');
        if (!isset($options['output']) && !is_dir($root = $this->defaultOutput())) {
            throw new \RuntimeException("the backup root $root does not exist (is the storage mounted?)");
        }
        if (!is_dir($output) && !@mkdir($output, 0o750, true) && !is_dir($output)) {
            throw new \RuntimeException("cannot make the folder $output");
        }

        $name =
            $nick .
            ($slug !== null ? '-' . $this->simulatorName($nick, $slug) : '') .
            "-{$this->stamp}" .
            ($options['logs'] ?? false ? '-logs' : '') .
            ($options['archives'] ?? false ? '-archives' : '');
        $file = "$output/$name.tar.gz";
        if (file_exists($file)) {
            throw new \RuntimeException("$file exists already");
        }
        $tar = "$output/$name.tar";
        $stage = "$output/.$name.stage";
        @mkdir($stage, 0700, true);

        try {
            ($this->say)('backing up ' . ($slug ?? "grid $nick") . '...');
            $databases = $this->databases($grid, $slug);
            @mkdir("$stage/db", 0700, true);
            foreach ($databases as $db) {
                ($this->say)("  database {$db['name']}");
                ($this->dump)($db, "$stage/db/{$db['name']}.sql.gz");
            }
            file_put_contents(
                "$stage/manifest.json",
                json_encode(
                    [
                        'kit' => 'opensim-kit',
                        'date' => date('c'),
                        'host' => gethostname(),
                        'grid' => $nick,
                        'simulator' => $slug,
                        'databases' => array_map(
                            static fn(array $db): array => [
                                'host' => $db['host'],
                                'name' => $db['name'],
                                'user' => $db['user'],
                            ],
                            $databases,
                        ),
                        'etc' => $etc,
                        'data' => $grid->dataDirectory(),
                        'logs' => (bool) ($options['logs'] ?? false),
                        'archives' => (bool) ($options['archives'] ?? false),
                    ],
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
                ) . "\n",
            );

            $this->tar(['-cf', $tar, '-C', $stage, 'manifest.json', 'db']);
            // The configuration
            $paths = $slug === null ? ["grids/$nick"] : [];
            $excludes = [];
            if ($slug !== null) {
                // The simulator, with what it shares with the others (the files of the grid, not their simulators)
                foreach ($model->simulatorNames() as $other) {
                    if ($other !== $slug) {
                        $excludes[] = "grids/$nick/" . GridConfig::SIMULATORS . "/$other";
                        $excludes[] = "grids/$nick/" . GridConfig::SIMULATORS . "/$other.ini";
                    }
                }
                $paths = ["grids/$nick"];
            }
            $links =
                $slug === null
                    ? [
                        ...array_filter([$model->robust()?->link()]),
                        ...array_map($model->simulatorLink(...), $model->simulatorNames()),
                    ]
                    : [$model->simulatorLink($slug)];
            foreach ($links as $link) {
                if (is_link($link) && str_starts_with($link, "$etc/")) {
                    $paths[] = substr($link, strlen($etc) + 1);
                }
            }
            $this->append($tar, 'etc', $etc, $paths, $excludes);
            // The config of the suite, wherever the install keeps it, next to the folder of the grid
            $conf = $this->environment->layout->file();
            if ($conf !== null && is_file($conf)) {
                $this->append($tar, 'etc', dirname($conf), [basename($conf)], []);
            }

            // The data: the folder of the grid, without the archives of the users unless asked
            $data = rtrim($grid->dataDirectory(), '/');
            if (is_dir($data)) {
                $excludes = $options['archives'] ?? false ? [] : [basename($data) . '/backups'];
                $root = dirname($data);
                if ($slug !== null) {
                    $this->append(
                        $tar,
                        'var',
                        $root,
                        array_filter([basename($data) . "/$slug"], static fn(string $p): bool => is_dir("$root/$p")),
                        [],
                    );
                } else {
                    $this->append($tar, 'var', $root, [basename($data)], $excludes);
                }
            }
            if ($options['logs'] ?? false) {
                $logs = rtrim($grid->logsDirectory(), '/');
                $names =
                    $slug !== null
                        ? ["$slug.log*"]
                        : array_merge(
                            ["{$grid->robustInstance()}.log*"],
                            array_map(static fn(string $s): string => "$s.log*", $model->simulatorNames()),
                        );
                $found = [];
                foreach ($names as $pattern) {
                    foreach (glob("$logs/$pattern") ?: [] as $log) {
                        $found[] = basename($log);
                    }
                }
                $this->append($tar, 'logs', $logs, $found, []);
            }

            $this->run2(['gzip', '-f', $tar]);
            chmod($file, 0o640);
        } catch (\Throwable $e) {
            foreach ([$tar, $file] as $partial) {
                is_file($partial) && unlink($partial);
            }
            throw $e instanceof \RuntimeException ? $e : new \RuntimeException($e->getMessage(), 0, $e);
        } finally {
            $this->remove($stage);
        }
        ($this->say)("  $file");
        if (isset($options['keep']) && ($removed = Rotation::keep($file, $options['keep'])) !== []) {
            ($this->say)('  removed ' . count($removed) . ' older backup' . (count($removed) > 1 ? 's' : ''));
        }

        return $file;
    }

    /** The name of a simulator without the grid's: the part of its instance after the nick */
    private function simulatorName(string $nick, string $slug): string
    {
        return Archives::part(Slug::simulatorOf($slug, $nick));
    }

    /**
     * The databases to dump: all those of the grid (its Robust, its services that have a database of their own, its simulators and
     * their estates), or those of one simulator.
     *
     * @return list<array{host:string,name:string,user:string,pass:string}>
     */
    private function databases(Grid $grid, ?string $slug): array
    {
        $model = Grid::at($this->environment, $grid->directory());

        return array_map(
            static fn(ConnectionString $db): array => [
                'host' => $db->source,
                'name' => $db->database,
                'user' => $db->user,
                'pass' => $db->password,
            ],
            $model->connections($slug),
        );
    }

    /**
     * Add paths of a folder to the archive, under a name of its own.
     *
     * @param list<string> $paths relative to $root
     * @param list<string> $excludes relative to $root
     */
    private function append(string $tar, string $under, string $root, array $paths, array $excludes): void
    {
        if ($paths === []) {
            return;
        }
        // GNU tar renames what it adds with --transform, the tar of macOS and the BSDs (libarchive) with -s; neither the targets of
        // the links (S in both): they point where the files are
        $command = self::gnuTar()
            ? ['-rf', $tar, '--transform', 's,^,' . $under . '/,S', '--ignore-failed-read']
            : ['-rf', $tar, '-s', ',^,' . $under . '/,S'];
        foreach ($excludes as $exclude) {
            $command[] = '--exclude=' . $exclude;
        }
        $this->tar([...$command, '-C', $root, ...$paths]);
    }

    private static function gnuTar(): bool
    {
        static $gnu = null;

        return $gnu ??= str_contains((string) shell_exec('tar --version 2>/dev/null'), 'GNU tar');
    }

    private function tar(array $arguments): void
    {
        $this->run2(['tar', ...$arguments]);
    }

    private function run2(array $command): void
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException("cannot run {$command[0]}");
        }
        stream_get_contents($pipes[1]);
        $error = trim((string) stream_get_contents($pipes[2]));
        if (proc_close($process) !== 0) {
            throw new \RuntimeException("{$command[0]} failed" . ($error !== '' ? ": $error" : ''));
        }
    }

    private function remove(string $directory): void
    {
        foreach (scandir($directory) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $entry = "$directory/$name";
            is_dir($entry) && !is_link($entry) ? $this->remove($entry) : @unlink($entry);
        }
        @rmdir($directory);
    }
}
