<?php

namespace W4OS\Engine\Provisioning;

use W4OS\Engine\Models\Region;

use W4OS\Engine\Config\ConnectionString;
use W4OS\Engine\Config\GridConfig;

/**
 * Everything gathered to create (or reconfigure) one simulator of a grid,
 * with its first region, before anything is written.
 */
final class SimulatorPlan
{
    use PlanVariables;

    // The grid it joins.
    public string $gridNick = '';
    public string $gridName = '';
    public string $gridDir = '';
    public bool $hypergrid = true;
    /** The grid is a standalone: this simulator serves it (no Robust), and is its only one. */
    public bool $standalone = false;
    public string $baseHostname = 'localhost';
    public int $publicPort = 8002;
    public int $privatePort = 8003;
    /** The description of the grid when it is a remote one not kept yet (Grid::describe()). */
    public ?array $remoteGrid = null;
    /** The grid runs on this machine (its Robust is here), not at another host. */
    public bool $gridHere = true;
    /** The preset the grid is joined by (see Presets), empty for a grid of this machine. */
    public string $preset = '';
    /** What the preset gives to the simulators themselves, a text laid over its config (Presets::settings()). */
    public string $presetSettings = '';
    /** The folder that holds the config-include of the simulator: the folder of its preset, else the one of its grid. */
    public string $configDir = '';

    /** Where its architecture files are (config-include). */
    public function configDir(): string
    {
        return $this->configDir !== '' ? $this->configDir : $this->gridDir;
    }
    /** What the regions announce as their address: a name or an address, or SYSTEMIP (the one of the machine). */
    public string $externalHost = 'SYSTEMIP';
    /** The core it runs from. */
    public string $coreDirectory = '';

    // The simulator.
    public string $simulatorName = '';
    /** Name of the instance, of its config file and of its database. */
    public string $slug = '';
    public int $httpPort = 9000;
    /** 'rest' (remote console through its port) or 'screen' (a session to attach on this machine). */
    public string $consoleMode = 'rest';
    /** Its port, in the block of the simulator (x4); kept even when the console is a screen one. 0: no block. */
    public int $consolePort = 0;
    /** The name clients use to reach the console (ConsoleHost, read by the helpers); empty when it is not known (SYSTEMIP). */
    public string $consoleHost = '';
    public string $consoleUser = '';
    public string $consolePass = '';

    // Its own database.
    public string $dbHost = 'localhost';
    public string $dbName = '';
    public string $dbUser = 'opensim';
    public string $dbPass = '';
    /** mysql or sqlite; SQLite is supported by OpenSim.exe, including simulators joined to a grid. */
    public string $dbDriver = 'mysql';

    // Its folders.
    public string $dataDirectory = '';
    public string $cacheDirectory = '';
    public string $logsDirectory = '';

    // Its estate, whose owner is an account of the grid.
    /** What the options of the grid say for its simulators, as the text of an ini (see GridOptions::layer()); empty when the grid has a master. */
    public string $optionsLayer = '';

    public string $estateName = '';
    public string $estateOwner = '';
    /** The owner does not exist yet: the account to create in the grid. */
    public bool $createOwner = false;
    public string $ownerPassword = '';
    public string $ownerEmail = '';
    /** The identity of the account to create, when the simulator makes it itself (a standalone). */
    public string $ownerUuid = '';

    // Its first region.
    /** Original configuration of an adopted region; its data and ownership are not initialized again. */
    public string $existingRegionConfig = '';
    public bool $createRegion = true;
    /** A region the grid has, taken over: its UUID, name, place and size are the ones the grid keeps. */
    public bool $regionTakenOver = false;
    /** An archive of the region (OAR) loaded into it once it runs, in place of what a new region gets. */
    public string $regionArchive = '';
    /** The dump of the database of the simulator the region comes from: the new database of this simulator is made from it. */
    public string $regionDump = '';
    public string $regionName = '';
    public string $regionUuid = '';
    public string $regionLocation = '';
    public int $regionPort = 9001;
    public int $regionSize = 256;

    /** @var list<string> The roles it takes in the grid, given in the Robust config (see Region::flagNames()). */
    public array $regionRoles = [];

    /** Only a region is added to a simulator already configured. */
    public bool $regionOnly = false;
    /** Write the region file again, to change a region that exists (its UUID is kept). */
    public bool $overwriteRegion = false;

    // What to do once written, asked before anything is written.
    public bool $enable = true;
    public bool $start = true;
    /** A simulator that runs warns its users and waits before it restarts; else it restarts at once. */
    public bool $warnUsers = false;

    public function binDir(): string
    {
        return $this->coreDirectory . '/bin';
    }

    /** The config of the simulator. */
    public function iniPath(): string
    {
        return GridConfig::simulatorsDirectory($this->gridDir) . "/{$this->slug}.ini";
    }

    /** Where its regions are described, one file each. */
    public function regionsDir(): string
    {
        return GridConfig::simulatorsDirectory($this->gridDir) . "/{$this->slug}/regions";
    }

    public function regionIni(): string
    {
        return "{$this->regionsDir()}/" . Region::fileName($this->regionName) . '.ini';
    }

    public function connectionString(): string
    {
        if ($this->dbDriver === 'sqlite') {
            return 'URI=file:${Const|DataDirectory}/OpenSim.db,version=3,UseUTF16Encoding=True';
        }

        return (string) ConnectionString::for($this->dbHost, $this->dbName, $this->dbUser, $this->dbPass);
    }

    /** The database settings, to ask questions of the database. */
    public function databasePlan(): GridPlan
    {
        $plan = new GridPlan();
        $plan->dbHost = $this->dbHost;
        $plan->dbName = $this->dbName;
        $plan->dbUser = $this->dbUser;
        $plan->dbPass = $this->dbPass;
        $plan->dbDriver = $this->dbDriver;
        $plan->standalone = $this->standalone;

        return $plan;
    }

    protected function derived(): array
    {
        return [
            'connection_string' => $this->connectionString(),
            'bin_dir' => $this->binDir(),
            'config_dir' => $this->configDir(),
            'regions_dir' => $this->regionsDir(),
            'region_file' => Region::fileName($this->regionName),
            'architecture_file' => $this->configDir() . '/config-include/' . ($this->standalone ? 'Standalone' : 'Grid') . ($this->hypergrid ? 'Hypergrid' : '') . '.ini',
            // A grid with a master (SimulatorMaster) has the rest: its simulators say only what makes them their own
            'master' => SimulatorMaster::exists($this->gridDir) ? 'true' : '',
            'console_rest' => $this->consolePort > 0 && $this->consoleMode === 'rest' ? 'true' : '',
            'console_screen' => $this->consolePort > 0 && $this->consoleMode !== 'rest' ? 'true' : '',
            'standalone_owner' => $this->standalone && $this->createOwner ? 'true' : '',
            'lsl_host' => SimulatorConfig::lslHost($this),
            // Robust on this machine: its private port reached here, whatever its public address leads to (a container, NAT)
            'priv_url' => $this->robustHere() ? 'http://127.0.0.1' : '${Const|BaseURL}',
            'master_robust_here' => SimulatorMaster::exists($this->gridDir) && $this->robustHere() ? 'true' : '',
        ];
    }

    /** The Robust of the grid runs on this machine: the grid is here, neither a standalone nor joined by a preset. */
    public function robustHere(): bool
    {
        return $this->gridHere && !$this->standalone && $this->preset === '';
    }

    /** The plan as plain values, to hand it to the process that writes it. */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /** @param array<string,mixed> $values */
    public static function fromArray(array $values): self
    {
        $plan = new self();
        foreach ($values as $name => $value) {
            if (property_exists($plan, $name)) {
                $plan->$name = $value;
            }
        }

        return $plan;
    }
}
