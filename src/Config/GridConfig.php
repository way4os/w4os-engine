<?php

declare(strict_types=1);

namespace W4OS\Engine\Config;

/**
 * The configuration of an OpenSimulator environment, as a nested array that follows the structure of the ini files: whichever the
 * application that asks (the helpers, a WordPress plugin, a command), it finds a setting where OpenSimulator has it.
 *
 *     $config->get('Robust.GridInfoService.SearchURL')     // a setting of a file
 *     $config->find('GridInfoService', 'SearchURL')        // the first file that says it
 *     $config->section('GridInfoService')                  // all its settings, whatever the files
 *     $config->tree()['Robust']['GridInfoService']         // the array itself
 *
 * The files are read by ConfigReader, the way the OpenSimulator executables read them. Nothing is converted here (constants,
 * variables, defaults of an application are made by the application, at the last moment), nothing is created, nothing is written.
 *
 * The files of a grid folder (`/etc/opensim/grids/<grid>/` with the kit) are the roles of the tree, in the order of their
 * authority: Robust (Robust.HG.ini or Robust.ini), OpenSim (OpenSim.ini), simulators (one entry each),
 * MoneyServer (MoneyServer.ini), then the extra files an application names (the helpers have Helpers.ini). A grid joined by a
 * preset has no OpenSim.ini of its own: its simulators come first, then the OpenSim.ini of the preset as the master gives it to
 * them, a layer with no file (the preset is never written).
 */
class GridConfig
{
    /** The folder of a grid that holds its simulators: the config of each (`<slug>.ini`) and its regions (`<slug>/regions`). */
    public const SIMULATORS = 'sims';

    /** The files that hold the Robust config, the first that exists is the one. */
    public const ROBUST_FILES = ['Robust.HG.ini', 'Robust.ini'];

    /** The sections of Robust that store in a database: each takes its own StorageProvider and ConnectionString, else those of [DatabaseService]. */
    public const ROBUST_DATABASE_SECTIONS = [
        'AgentPreferencesService',
        'AssetService',
        'AuthenticationService',
        'AuthorizationService',
        'AvatarService',
        'FriendsService',
        'GridService',
        'GridUserService',
        'InventoryService',
        'MuteListService',
        'PresenceService',
        'UserAccountService',
        'UserAgentService',
        'UserProfilesService',
    ];

    /** The folder of the simulators of the grid in this folder. */
    public static function simulatorsDirectory(string $gridDirectory): string
    {
        return "$gridDirectory/" . self::SIMULATORS;
    }

    /**
     * @param array<string,mixed> $tree role => section => key => value, in the order of authority
     * @param array<string,string> $files role => path
     */
    public function __construct(private array $tree = [], private array $files = []) {}

    /**
     * The config of a grid folder: the files it has, each with the files it includes. The constants of Robust serve the files that
     * follow (the web address). A file that is not there is not a role.
     *
     * @param string $dir the folder of the grid
     * @param array<string,string> $extra role => file name, files of an application, read last (['Helpers' => 'Helpers.ini'])
     */
    public static function fromFolder(string $dir, array $extra = []): static
    {
        $dir = rtrim($dir, '/');
        $tree = [];
        $files = [];
        $constants = [];
        $add = static function (string $role, string $path) use (&$tree, &$files, &$constants): void {
            $ini = ConfigReader::load($path, $constants);
            if ($role === 'Robust') {
                $constants = $ini['Const'] ?? [];
            }
            $files[$role] = $path;
            if (str_starts_with($role, 'simulators/')) {
                $tree['simulators'][substr($role, 11)] = $ini;
            } else {
                $tree[$role] = $ini;
            }
        };
        foreach (self::ROBUST_FILES as $name) {
            if (is_file("$dir/$name")) {
                $add('Robust', "$dir/$name");

                break;
            }
        }
        // A grid joined by a preset: its simulators read the OpenSim.ini of the preset through the master, after their own file
        $preset = \W4OS\Engine\Provisioning\SimulatorMaster::presetDir($dir);
        if ($preset === null && is_file("$dir/OpenSim.ini")) {
            $add('OpenSim', "$dir/OpenSim.ini");
        }
        // The simulators: each reads its own file, and the files it includes; joined by a preset, with the constants of the master
        // they start with (EtcDirectory: the Gloebit.ini of the grid they include)
        if ($preset !== null && is_file($master = \W4OS\Engine\Provisioning\SimulatorMaster::path($dir))) {
            $constants += array_map(static fn(string $v): string => trim($v, '"'), ConfigReader::file($master)['Const'] ?? []);
        }
        $simulators = glob(self::simulatorsDirectory($dir) . '/*.ini') ?: [];
        sort($simulators);
        foreach ($simulators as $path) {
            $add('simulators/' . basename($path, '.ini'), $path);
        }
        // The preset is read, never written: a layer of the tree after the simulators, not a file of the grid
        if ($preset !== null && is_file("$preset/OpenSim.ini")) {
            $tree['OpenSim'] = self::asSimulatorsRead($dir, "$preset/OpenSim.ini", $tree['Robust']['Const'] ?? [], $simulators[0] ?? null);
        }
        // The MoneyServer reads only its own file, beside Robust.ini and OpenSim.ini
        if (is_file("$dir/MoneyServer.ini")) {
            $add('MoneyServer', "$dir/MoneyServer.ini");
        }
        foreach ($extra as $role => $name) {
            if (is_file("$dir/$name")) {
                $add($role, "$dir/$name");
            }
        }
        isset($files['OpenSim']) && ($tree['OpenSim'] = self::asSimulatorsRead($dir, $files['OpenSim'], $tree['Robust']['Const'] ?? [], $simulators[0] ?? null));

        return new static($tree, $files);
    }

    /**
     * The OpenSim.ini of a grid as its simulators read it: OpenSimulator loads it (or the master of the grid, which carries it,
     * SimulatorMaster), then the file of the simulator, and replaces the constants at the end, so the constants of the simulator
     * replace its own (the ones of the core template, 127.0.0.1 and 9000).
     *
     * @param string $dir the folder of the grid, where its master is
     * @param string $path its OpenSim.ini, the one of its preset for a grid joined by one
     * @param array<string,string> $robust the constants of Robust
     */
    private static function asSimulatorsRead(string $dir, string $path, array $robust, ?string $simulator): array
    {
        $master = \W4OS\Engine\Provisioning\SimulatorMaster::path($dir);
        $raw = ConfigReader::load(is_file($master) ? $master : $path, $robust, false);
        if (is_file($master)) {
            // The simulators start with the master: what the OpenSim.ini of the grid decides since it was made, laid over it as the
            // next one will have it; its constants are the master's
            $bin = trim((string) ($raw['Const']['BinDirectory'] ?? ''), " \t\"");
            foreach (ConfigReader::parse(\W4OS\Engine\Provisioning\SimulatorMaster::decisions(dirname($path), $bin)) as $section => $values) {
                $section === 'Const' || ($raw[$section] = array_merge($raw[$section] ?? [], $values));
            }
        }
        $theirs = $simulator !== null && is_file($simulator) ? ConfigReader::load($simulator, $robust, false)['Const'] ?? [] : [];
        // Its own constants, the simulator's value where it has one; the ones of Robust only resolve what neither defines
        $raw['Const'] = array_merge($raw['Const'] ?? [], array_intersect_key($theirs, $raw['Const'] ?? []));

        return ConfigReader::expand($raw, array_merge($robust, $theirs));
    }

    /**
     * The config of the files named, each a role (Robust, OpenSim, simulators/<name>, MoneyServer...), read in that order: the
     * constants of Robust serve the files after it. The files of a grid in place, where they are.
     *
     * @param array<string,string> $files role => path; a file that is not there is not a role
     */
    public static function fromFiles(array $files): static
    {
        $tree = [];
        $paths = [];
        $constants = [];
        foreach ($files as $role => $path) {
            if ($path === '' || !is_file($path)) {
                continue;
            }
            $ini = ConfigReader::load($path, $constants);
            $role === 'Robust' && ($constants = $ini['Const'] ?? []);
            $paths[$role] = $path;
            str_starts_with($role, 'simulators/') ? ($tree['simulators'][substr($role, 11)] = $ini) : ($tree[$role] = $ini);
        }

        return new static($tree, $paths);
    }

    /**
     * The config of a grid this install does not manage, from its Robust config where it is (and the files it includes): nothing is
     * copied nor written, the databases are the ones it names.
     */
    public static function fromRobust(string $file): static
    {
        $file = (string) (realpath($file) ?: $file);

        return new static(['Robust' => ConfigReader::load($file)], ['Robust' => $file]);
    }

    /**
     * The same config with the access to the databases an application gives (DatabaseAccess): every connection string of every
     * file (a key that ends with ConnectionString: EstateConnectionString, MuteConnectionString...) on its server, as its user,
     * each keeping its database.
     */
    public function withDatabaseAccess(\W4OS\Engine\Data\DatabaseAccess $access): static
    {
        $apply = static function (array $ini) use ($access): array {
            foreach ($ini as $section => $keys) {
                if (!is_array($keys)) {
                    continue;
                }
                foreach ($keys as $key => $value) {
                    is_string($value) && preg_match('/ConnectionString$/i', (string) $key) === 1 && ($ini[$section][$key] = $access->applyTo($value));
                }
            }

            return $ini;
        };
        $tree = $this->tree;
        foreach ($tree as $role => $ini) {
            if ($role === 'simulators') {
                $tree[$role] = array_map(static fn($simulator): array => is_array($simulator) ? $apply($simulator) : [], (array) $ini);
            } elseif (is_array($ini)) {
                $tree[$role] = $apply($ini);
            }
        }

        return new static($tree, $this->files);
    }

    /** The same config with the settings an application keeps read first (`Application`, before the files of the grid). */
    public function withSettings(array $settings): static
    {
        return $settings === [] ? $this : new static(['Application' => $settings] + $this->tree, $this->files);
    }

    /**
     * The same config with the database settings OpenSimulator takes from [DatabaseService] when a section does not give its own.
     *
     * Robust: StorageProvider and ConnectionString of the services (AssetService, UserAccountService, UserProfilesService...) that
     * have a section. Simulators (OpenSim and the simulators): DatabaseService.EstateConnectionString, and StorageProvider and
     * ConnectionString of SimulationDataStore and EstateDataStore.
     */
    public function withDatabaseDefaults(): static
    {
        $tree = $this->tree;
        if (isset($tree['Robust'])) {
            $tree['Robust'] = self::robustDatabases($tree['Robust']);
        }
        if (isset($tree['OpenSim'])) {
            $tree['OpenSim'] = self::simulatorDatabases($tree['OpenSim']);
        }
        foreach ($tree['simulators'] ?? [] as $name => $ini) {
            $tree['simulators'][$name] = self::simulatorDatabases($ini);
        }

        return new static($tree, $this->files);
    }

    /**
     * @param array<string,array<string,string>> $ini
     * @return array<string,array<string,string>>
     */
    private static function robustDatabases(array $ini): array
    {
        foreach (self::ROBUST_DATABASE_SECTIONS as $section) {
            if (isset($ini[$section])) {
                $ini[$section] = self::inherit($ini[$section], $ini['DatabaseService'] ?? [], [
                    'StorageProvider',
                    'ConnectionString',
                ]);
            }
        }

        return $ini;
    }

    /**
     * @param array<string,array<string,string>> $ini
     * @return array<string,array<string,string>>
     */
    private static function simulatorDatabases(array $ini): array
    {
        $database = $ini['DatabaseService'] ?? [];
        if (($database['ConnectionString'] ?? '') === '') {
            return $ini;
        }
        $ini['DatabaseService']['EstateConnectionString'] = $estate =
            $database['EstateConnectionString'] ?? '' ?: $database['ConnectionString'];
        $ini['SimulationDataStore'] = self::inherit($ini['SimulationDataStore'] ?? [], $database, [
            'StorageProvider',
            'ConnectionString',
        ]);
        $ini['EstateDataStore'] = self::inherit(
            $ini['EstateDataStore'] ?? [],
            ['StorageProvider' => $database['StorageProvider'] ?? '', 'ConnectionString' => $estate],
            ['StorageProvider', 'ConnectionString'],
        );

        return $ini;
    }

    /**
     * @param array<string,string> $section
     * @param array<string,string> $parent
     * @param list<string> $keys
     * @return array<string,string>
     */
    private static function inherit(array $section, array $parent, array $keys): array
    {
        foreach ($keys as $key) {
            if (($section[$key] ?? '') === '' && ($parent[$key] ?? '') !== '') {
                $section[$key] = $parent[$key];
            }
        }

        return $section;
    }

    /**
     * The whole config, as an array that follows the structure of the ini files.
     *
     * @return array<string,mixed> role => section => key => value (simulators => name => section => key => value)
     */
    public function tree(): array
    {
        return $this->tree;
    }

    /**
     * A part of the tree, by its path: `Robust.GridInfoService.SearchURL` is a setting, `Robust.GridInfoService` all the settings of
     * a section, `Robust` a whole file.
     *
     * @param mixed $default what is given when there is nothing at this path
     */
    public function get(string $path, mixed $default = null): mixed
    {
        $node = $this->tree;
        foreach (explode('.', $path) as $part) {
            if (!is_array($node) || !array_key_exists($part, $node)) {
                return $default;
            }
            $node = $node[$part];
        }

        return $node;
    }

    /**
     * Whether a role (a file of the environment) is part of the config.
     *
     * @param string $role Robust, OpenSim, MoneyServer, simulators/<name>, an extra file
     */
    public function has(string $role): bool
    {
        return str_starts_with($role, 'simulators/')
            ? isset($this->tree['simulators'][substr($role, 11)])
            : isset($this->tree[$role]);
    }

    /** The file a role was read from, null for a role that is not made of a file. */
    public function file(string $role): ?string
    {
        return $this->files[$role] ?? null;
    }

    /**
     * The files read, in the order of their authority.
     *
     * @return list<string>
     */
    public function files(): array
    {
        return array_values($this->files);
    }

    /**
     * The address of the grid (`host:port`) as the avatars of other grids name it: the gatekeeper, else the base URL with the
     * public port. Null when the config says neither.
     */
    public function gridUri(): ?string
    {
        $url = $this->find('Hypergrid', 'GatekeeperURI');
        if ($url === null) {
            $base = $this->find('Const', 'BaseURL');
            $port = $this->find('Const', 'PublicPort');
            $url = $base !== null ? $base . ($port !== null ? ":$port" : '') : null;
        }
        $parts = $url === null ? [] : parse_url($url);
        if (!is_array($parts) || ($parts['host'] ?? '') === '') {
            return null;
        }

        return strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /** The value of a setting: the first file that says it (an empty value is not saying it). */
    public function find(string $section, string $key): ?string
    {
        foreach ($this->layers() as $ini) {
            if (isset($ini[$section][$key]) && $ini[$section][$key] !== '') {
                return $ini[$section][$key];
            }
        }

        return null;
    }

    /**
     * Every setting of a section, whatever the file: the first file that has a key gives its value.
     *
     * @return array<string,string> empty when no file has such a section
     */
    public function section(string $name): array
    {
        $section = [];
        foreach ($this->layers() as $ini) {
            $section += $ini[$name] ?? [];
        }

        return $section;
    }

    /**
     * Every section of the config, whatever the file: the first file that has a key gives its value.
     *
     * @return array<string,array<string,string>> section => key => value
     */
    public function all(): array
    {
        $all = [];
        foreach ($this->layers() as $ini) {
            foreach ($ini as $section => $values) {
                $all[$section] = ($all[$section] ?? []) + $values;
            }
        }

        return $all;
    }

    /**
     * The settings of a section whose key matches (DATA_SRV_<Grid> of [DataSnapshot]), with their keys.
     *
     * @param string $pattern a regular expression for the keys
     * @return array<string,string> key => value
     */
    public function keys(string $section, string $pattern): array
    {
        $found = [];
        foreach ($this->section($section) as $key => $value) {
            if ($value !== '' && preg_match($pattern, $key)) {
                $found[$key] = $value;
            }
        }

        return $found;
    }

    /**
     * The files in the order of their authority, as arrays: Robust, OpenSim, each simulator, the rest.
     *
     * @return list<array<string,array<string,string>>>
     */
    private function layers(): array
    {
        $layers = [];
        foreach ($this->tree as $role => $ini) {
            if ($role === 'simulators') {
                array_push($layers, ...array_values($ini));
            } else {
                $layers[] = $ini;
            }
        }

        return $layers;
    }
}
