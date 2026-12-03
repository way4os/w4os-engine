<?php

namespace W4OS\Engine\Provisioning\Import;

use W4OS\Engine\Config\GridFileService;
use W4OS\Engine\Config\ConfigReader;
use W4OS\Engine\Config\ConnectionString;
use W4OS\Engine\Models\Grid;
use W4OS\Engine\Models\Simulator;
use W4OS\Engine\Provisioning\GridOptions;
use W4OS\Engine\Provisioning\SimulatorMaster;
use W4OS\Engine\Provisioning\SimulatorPlan;
use W4OS\Engine\Provisioning\Slug;

/**
 * Ports the configuration of a simulator of a grid (an OpenSim.ini with its includes, its regions folder) the way
 * RobustImporter ports a Robust: what the setup asks is detected and goes through the generators of the kit, the
 * regions are copied (their identity, their UUID, is what the grid knows them by), the other settings that differ
 * from the defaults of the core are injected. Customizations are found by RobustImporter::customizations().
 */
final class SimulatorImporter
{
    /**
     * @param array<string,array<string,string>> $raw the original, as written, includes read
     * @return SimulatorPlan|string the plan, or what makes it impossible
     */
    public static function plan(array $raw, string $path, Grid $grid, ?string $name, string $core): SimulatorPlan|string
    {
        $ini = ConfigReader::expand($raw);
        $architecture =
            $ini['Architecture']['Include-Architecture'] ?? ($raw['Architecture']['Include-Architecture'] ?? '');
        if ($architecture !== '' && stripos($architecture, 'Standalone') !== false) {
            return 'a standalone simulator has its own services: only the simulators of a grid are ported';
        }
        if (($db = ConnectionString::parse($ini['DatabaseService']['ConnectionString'] ?? '')) === null) {
            return 'no database in [DatabaseService] ConnectionString: a simulator has its own.';
        }
        if (($why = ConnectionString::unreadable($db->password)) !== null) {
            return "$why: [DatabaseService] ConnectionString.\nGive the DB user another password";
        }
        $port = (int) ($ini['Network']['http_listener_port'] ?? 0);
        if ($port <= 0) {
            return 'no http_listener_port in [Network]';
        }

        $name = $name !== null && $name !== '' ? $name : self::name($ini, $path);
        if ($name === '') {
            return "the simulator has no name.\nGive one with --name";
        }
        if (($wrong = Simulator::validateName($name)) !== null) {
            return "the simulator name '$name' is $wrong.\nGive one with --name";
        }

        $plan = new SimulatorPlan();
        $plan->gridNick = $grid->nick();
        $plan->gridName = $grid->name();
        $plan->gridDir = $grid->directory();
        $plan->hypergrid = $grid->isHypergrid();
        $plan->baseHostname = $grid->baseHostname();
        $plan->publicPort = $grid->publicPort();
        $plan->privatePort = $grid->privatePort();
        $plan->logsDirectory = $grid->logsDirectory();
        $plan->gridHere = !$grid->isRemote();
        $plan->optionsLayer = SimulatorMaster::exists($grid->directory()) ? '' : (new GridOptions($grid))->layer();
        $plan->coreDirectory = $core;
        $plan->simulatorName = $name;
        $plan->slug = $grid->instanceOf($name);
        $plan->httpPort = $port;
        $plan->dataDirectory = "{$grid->dataDirectory()}/{$plan->slug}";
        $plan->cacheDirectory = "{$grid->cacheDirectory()}/{$plan->slug}";
        [$plan->dbHost, $plan->dbName, $plan->dbUser, $plan->dbPass] = [
            $db->source,
            $db->database,
            $db->user,
            $db->password,
        ];

        $network = $ini['Network'] ?? [];
        if (($network['ConsoleUser'] ?? '') !== '' && (int) ($network['console_port'] ?? 0) > 0) {
            $plan->consoleMode = 'rest';
            $plan->consolePort = (int) $network['console_port'];
            $plan->consoleHost = $network['ConsoleHost'] ?? '';
            $plan->consoleUser = $network['ConsoleUser'];
            $plan->consolePass = $network['ConsolePass'] ?? '';
        } else {
            $plan->consoleMode = 'screen';
        }
        $plan->estateName = $ini['Estates']['DefaultEstateName'] ?? (\W4OS\Engine\Provisioning\SimulatorPlanner::mainEstate($grid) ?? "{$grid->name()} Estate");
        $plan->estateOwner = $ini['Estates']['DefaultEstateOwnerName'] ?? '';
        $plan->createRegion = false;
        $plan->enable = false;
        $plan->start = false;

        return $plan;
    }

    /**
     * The name a simulator has in its config: `SimName` of `[Launch]` (the layout of opensim-debian), else its file, the folder
     * above its bin/ for an OpenSim.ini, as a name of the model (Simulator::normalizeName()).
     *
     * @param array<string,array<string,string>> $ini the config, expanded
     */
    public static function name(array $ini, string $path): string
    {
        $name = trim((string) ($ini['Launch']['SimName'] ?? ''), " \t\"");
        if ($name === '') {
            $name = strcasecmp(basename($path), 'OpenSim.ini') === 0 ? basename(dirname($path, 2)) : basename($path, '.ini');
        }

        return Simulator::normalizeName($name);
    }

    /**
     * The files that describe the regions of a simulator: the folder it names (`regionload_regionsdir`), else
     * Regions/ next to its bin folder, the `*.ini` files in it (a disabled region, `.ini.disabled`, is kept as it is).
     *
     * @param array<string,array<string,string>> $raw
     * @return list<string>
     */
    public static function regionFiles(array $raw, string $path): array
    {
        $dir = self::regionsDirectory($raw, $path);

        return array_values(
            array_merge(glob(rtrim($dir, '/') . '/*.ini') ?: [], glob(rtrim($dir, '/') . '/*.ini.disabled') ?: []),
        );
    }

    /**
     * The folder of the regions of a simulator, as it reads it: `regionload_regionsdir` of [Startup] with its references replaced
     * (${Const|EtcDirectory}, ${Launch|simslug}: ConfigReader::expand()), a relative one from the folder of its config.
     *
     * @param array<string,array<string,string>> $raw its config, read with its includes
     */
    public static function regionsDirectory(array $raw, string $path): string
    {
        $dir = trim((string) (ConfigReader::expand($raw)['Startup']['regionload_regionsdir'] ?? 'Regions'), " \t\"");

        return rtrim(str_starts_with($dir, '/') ? $dir : dirname($path) . "/$dir", '/');
    }

    /** The address the regions of the simulator announce, from their files (the first one that has it). */
    public static function externalHost(array $files): string
    {
        foreach ($files as $file) {
            if (preg_match('/^\s*ExternalHostName\s*=\s*"?([^"\s]+)/m', GridFileService::read($file), $m)) {
                return $m[1];
            }
        }

        return 'SYSTEMIP';
    }
}
