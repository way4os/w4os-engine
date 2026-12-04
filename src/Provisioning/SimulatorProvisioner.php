<?php

declare(strict_types=1);

namespace W4OS\Engine\Provisioning;

use W4OS\Engine\Archives\ArchiveRunner;
use W4OS\Engine\Exceptions\SetupFailedException;
use W4OS\Engine\Config\GridConfig;
use W4OS\Engine\Config\GridFileService;
use W4OS\Engine\Console\InstanceConsoleService;
use W4OS\Engine\Models\Grid;
use W4OS\Engine\Models\Region;
use W4OS\Engine\Models\Simulator;
use W4OS\Engine\Runtime\Environment;
use W4OS\Engine\Runtime\ShellService;

/**
 * The writing of the part of a setup that makes things: the files, the accounts, the instances. Run as the system user of the
 * install, root, or the user of an install without one. What it says goes to the interface it is given.
 */
final class SimulatorProvisioner
{
    public function __construct(private UiInterface $ui) {}

    /**
     * The writing itself: run as the system user of the install, root, or the
     * user of an install without one.
     */
    public function apply(SimulatorPlan $plan, Environment $environment): void
    {
        if ($plan->existingRegionConfig !== '') {
            $conflict = is_file($plan->regionIni()) && GridFileService::read($plan->regionIni()) !== RegionAdoption::render($plan)
                ? $plan->regionIni() : null;
            foreach (Region::inDirectory($plan->regionsDir()) as $existing) {
                if (($existing->name() === $plan->regionName || strcasecmp($existing->uuid() ?? '', $plan->regionUuid) === 0) && $existing->file() !== $plan->regionIni()) {
                    $conflict = $existing->file();
                }
            }
            if ($conflict !== null) {
                $message = sprintf(_('The target region differs from the imported configuration: %s'), $conflict);
                $this->ui->error($message);
                throw new SetupFailedException($message);
            }
        }
        if ($plan->remoteGrid !== null) {
            $this->ui->note(sprintf(_('Wrote %s'), (new GridConf())->writeRemote($plan->remoteGrid, new Presets([], $environment->layout->etcRoot()))));
        }
        $grid = Grid::find($environment, $plan->gridNick);
        if ($grid === null) {
            $this->ui->error(sprintf(_("Grid '%s' not found."), $plan->gridNick));

            throw new SetupFailedException('grid');
        }

        if ($plan->regionOnly) {
            $this->applyRegion($plan, $environment, $grid);
            SetupFile::record($plan->gridDir, static fn(array $data): array => SetupFile::withSimulator($data, $plan));

            return;
        }

        // First, while nothing is written: the account the estate needs (a standalone makes it itself when it starts)
        if ($plan->createOwner && !$plan->standalone) {
            $accounts = new GridAccounts(new DatabaseService($this->ui), $this->ui);
            // The first account of a grid is the one of its administrator
            $level = GridAccounts::levelFor($accounts->names($grid));
            if (!$accounts->create($grid, $plan->estateOwner, $plan->ownerPassword, $plan->ownerEmail, $level)) {
                throw new SetupFailedException('account');
            }
            $this->ui->note(sprintf(_("Account %s created in the grid '%s'."), $plan->estateOwner, $grid->nick()));
        }

        foreach (
            [
                $plan->dataDirectory,
                "{$plan->dataDirectory}/registry",
                $plan->cacheDirectory,
                "{$plan->cacheDirectory}/maptiles",
                $plan->regionsDir(),
                $plan->logsDirectory,
            ]
            as $dir
        ) {
            $dir !== '' && \W4OS\Engine\Support\Folders::make($dir, $environment->layout->systemUser());
        }

        if ($plan->preset !== '') {
            // A grid joined by a preset: its folder in presets/ is made complete, the same way every time (the distribution
            // merged with the preset), and the simulator reads it there
            $presets = new Presets([], $environment->layout->etcRoot());
            foreach ($presets->install($plan->preset, $plan->binDir(), $plan->hypergrid) as $file) {
                $this->ui->note(sprintf(_('Wrote %s'), $file));
            }
            $plan->presetSettings = $presets->settings($plan->preset, $plan->binDir());
            // What applies to all its simulators is in the preset: the master of the simulators is made from it, as a grid's is made
            // from its own OpenSim.ini. The simulators say only what makes them their own
            $master = (new SimulatorMaster($environment))->ensure($plan->gridDir, $plan->binDir());
            $master !== null && $this->ui->note(sprintf(_('Wrote %s'), $master));
        } else {
            $shared = new GridShared($grid->dataDirectory() !== '' ? $grid->dataDirectory() : null);
            foreach ($shared->prepare($plan->gridDir, $plan->binDir(), $plan->hypergrid, $plan->standalone) as $file) {
                $this->ui->note(sprintf(_('Wrote %s'), $file));
            }
        }
        $this->ui->note(sprintf(_('Wrote %s'), (new SimulatorConfig())->write($plan, new Presets([], $environment->layout->etcRoot()))));
        if ($plan->createRegion || $plan->existingRegionConfig !== '') {
            $region = (new SimulatorConfig())->writeRegion($plan, new Presets([], $environment->layout->etcRoot()));
            $this->ui->note(
                $region !== null
                    ? sprintf(_('Wrote %s'), $region)
                    : sprintf(_('Region %s already described, left as it is.'), $plan->regionName),
            );
        }

        if ($plan->createRegion) {
            $this->giveRoles($plan, $grid);
        }

        SetupFile::record($plan->gridDir, static fn(array $data): array => SetupFile::withSimulator($data, $plan));

        $systemUser = $environment->layout->systemUser();
        $this->giveToSystemUser(
            $systemUser,
            array_filter([
                $plan->gridDir,
                $plan->preset !== '' ? $plan->configDir : '',
                $plan->dataDirectory,
                $plan->cacheDirectory,
            ]),
            true,
        );
        // The ini files may hold passwords and the web server reads them (the helpers): 640, the group of the web server
        GridFileService::protect($plan->gridDir);

        if ($plan->enable) {
            $simulator = new Simulator($environment, $plan->iniPath());
            if ($simulator->enable()) {
                $this->giveToSystemUser($systemUser, [$simulator->link()], false);
                $this->ui->note(sprintf(_('Enabled: %s'), $simulator->link()));
                if ($plan->start) {
                    $this->startSimulator($plan, $grid, $environment);
                }
            } else {
                $this->ui->warn(_('Could not enable the simulator: its config is missing.'));
            }
        }

        $this->ui->note(sprintf(_("Simulator '%s' configured."), $plan->simulatorName));
    }
    /**
     * Start the simulator and report whether it came up: the launcher's
     * answer, then, for a new region, its registration in the grid.
     */
    /** Whether the roles given to the region were written while its Robust ran: it starts again to read them (giveRoles()). */
    private bool $robustToRestart = false;

    /**
     * Start the simulator written by apply() with `start` off: the grid first when it is ours (once, its roles written before it
     * started), then the simulator, and say whether it came up (the setup of a grid writes everything, then starts each once).
     */
    public function start(SimulatorPlan $plan, Environment $environment): void
    {
        $grid = Grid::find($environment, $plan->gridNick) ?? throw new SetupFailedException('grid');
        $this->startSimulator($plan, $grid, $environment);
    }

    private function startSimulator(SimulatorPlan $plan, Grid $grid, Environment $environment): void
    {
        // A region registers with the grid when it starts: the grid has to run (when
        // it is ours: a Robust on another machine is its administrator's). A standalone is the grid: it starts with it
        if (!$grid->isRemote() && !$plan->standalone) {
            // Robust reads the roles of its regions when it starts: it starts again when they were written while it ran
            [$code] = InstanceControl::run(
                $this->ui,
                $this->robustToRestart ? 'restart' : 'start',
                $grid->nick(),
                true,
            );
            if ($code !== 0) {
                $this->failed(
                    $plan,
                    sprintf(
                        _(
                            "The grid '%s' is not running: a simulator cannot start without it.\n%s -v start %s",
                        ),
                        $grid->nick(),
                        'opensim',
                        $grid->nick(),
                    ),
                );
            }
        }

        // The simulator restarts at once, unless its users are to be warned first (see opensim restart)
        $now = $plan->warnUsers ? '' : 'now ';
        [$code, $said] = InstanceControl::run($this->ui, 'restart', $plan->slug, $now !== '');
        $pending = $code === 0 && str_contains($said, 'still starting');
        if ($code === 0 && !$pending) {
            // The account is made: its password does not stay in the config
            if ($plan->standalone && $plan->createOwner) {
                (new SimulatorConfig())->forgetOwnerPassword($plan->iniPath());
                // The account of a standalone is its first: the one of its administrator, its profile public as any new one
                $accounts = new GridAccounts(new DatabaseService($this->ui), $this->ui);
                $accounts->setLevel($grid, $plan->estateOwner, GridAccounts::FIRST_LEVEL);
                $accounts->publish($grid, $plan->estateOwner);
            }
            if ($plan->createRegion && !$grid->isRemote() && !$this->registered($plan, $grid)) {
                $this->failed(
                    $plan,
                    sprintf(
                        _("Simulator '%s' runs, but the region %s did not register in the grid '%s'."),
                        $plan->simulatorName,
                        $plan->regionName,
                        $grid->nick(),
                    ),
                );
            }
            if ($plan->createRegion) {
                $this->giveHome($plan, $grid);
                $this->initRegion($plan, $environment);
            }
            $this->ui->note(
                !$plan->createRegion
                    ? sprintf(_("Simulator '%s' is running."), $plan->simulatorName)
                    : ($grid->isRemote()
                        ? sprintf(
                            _(
                                "Simulator '%s' is running, region %s started: see the grid, on its map, for its registration.",
                            ),
                            $plan->simulatorName,
                            $plan->regionName,
                        )
                        : sprintf(
                            _("Simulator '%s' is running, region %s is online."),
                            $plan->simulatorName,
                            $plan->regionName,
                        )),
            );

            return;
        }

        $this->failed(
            $plan,
            $pending
                ? "Simulator '{$plan->simulatorName}' is configured but was not ready after two minutes."
                : "Simulator '{$plan->simulatorName}' is configured but did not start.",
        );
    }
    private function failed(SimulatorPlan $plan, string $message): never
    {
        // The error once, with where its log is: never the log itself, which the start already told the last errors of
        $log = $plan->logsDirectory . '/' . $plan->slug . '.log';
        $this->ui->error($message . (is_file($log) ? ' ' . sprintf(_('Log: %s'), $log) : ''));

        throw new SetupFailedException($message);
    }
    /**
     * What a new region gets once it runs: the object of share/ossl-scripts, loaded through the console of the
     * simulator, its script names the parcel after the region. --merge leaves the terrain, the parcels and the
     * objects of the region alone; the objects of the archive go to the estate owner, and to the middle of the
     * region (the archive was saved with the object in the middle of a 256 m one).
     *
     * Not fatal: a region without it is a region whose parcel is named "Your Parcel".
     */
    private function initRegion(SimulatorPlan $plan, Environment $environment): void
    {
        if ($plan->regionArchive !== '') {
            $this->loadArchive($plan, $environment);

            return;
        }
        // A region that comes with its own content (a database made from its dump, or one the grid has, taken over) gets nothing more
        if ($plan->regionDump !== '' || $plan->regionTakenOver) {
            return;
        }
        $archive = $this->initArchive();
        if ($archive === null || Region::validateName($plan->regionName) !== null) {
            return;
        }
        $shift = (int) ($plan->regionSize / 2) - 128;
        $sent = InstanceConsoleService::send(
            $plan->slug,
            "change region \"{$plan->regionName}\"\n" .
                "load oar --merge --default-user \"{$plan->estateOwner}\" --displacement \"<$shift,$shift,0>\" $archive\n",
        );
        if (!$sent) {
            $this->ui->warn(
                sprintf(_('The simulator did not take the initialization of region %s.'), $plan->regionName),
            );

            return;
        }

        // The database of the simulator, as its config says (a region added to a simulator knows no more)
        $own = new Simulator($environment, $plan->iniPath());
        $db = new GridPlan();
        $db->dbHost = (string) ($own->databaseHost() ?? $plan->dbHost);
        $db->dbName = (string) ($own->databaseName() ?? $plan->dbName);
        $db->dbUser = (string) ($own->databaseUser() ?? $plan->dbUser);
        $db->dbPass = (string) ($own->databasePassword() ?? $plan->dbPass);
        $database = new DatabaseService($this->ui);
        $uuid = $plan->regionUuid;
        for ($try = 0; $try < 30; $try++) {
            $names = $database->select($db, "SELECT Name FROM land WHERE RegionUUID = '$uuid'") ?? [];
            if ($names !== [] && !in_array('Your Parcel', $names, true)) {
                $this->ui->note(
                    sprintf(_('Parcel of region %s is named %s.'), $plan->regionName, implode(', ', $names)),
                );

                return;
            }
            sleep(1);
        }
        $this->ui->warn(
            sprintf(
                _('The parcel of region %s is not named yet: its initialization object may still be starting.'),
                $plan->regionName,
            ),
        );
    }
    /**
     * The archive of the initialization object: the one the package has, else (a checkout of the
     * repository) made from its sources, which the simulator, running as another user, must read.
     */
    /** The archive of the region (OAR) loaded into it, all it holds in place of what the region has, and the end of it waited for. */
    private function loadArchive(SimulatorPlan $plan, Environment $environment): void
    {
        $runner = new ArchiveRunner(
            $environment,
            static fn(string $instance, string $lines): bool => InstanceConsoleService::send($instance, $lines),
            static fn(string $ini): bool => InstanceConsoleService::running($ini),
            fn(string $message) => $this->ui->note($message),
        );
        [$code] = $runner->run('load', ['oar', $plan->gridNick, $plan->slug, "--region={$plan->regionName}", $plan->regionArchive]);
        if ($code !== 0) {
            $this->failed($plan, sprintf(
                _("The region %s runs, but its archive %s was not loaded.\nopensim load oar %s %s --region=\"%s\" %s"),
                $plan->regionName,
                $plan->regionArchive,
                $plan->gridNick,
                $plan->slug,
                $plan->regionName,
                $plan->regionArchive,
            ));
        }
    }

    private function initArchive(): ?string
    {
        $source = null;
        foreach (ResourceRegistry::directories('share/ossl-scripts') as $dir) {
            if (is_file("$dir/fix-parcel-name.oar")) {
                return "$dir/fix-parcel-name.oar";
            }
            if ($source === null && is_file("$dir/fix-parcel-name-src/archive.xml")) {
                $source = "$dir/fix-parcel-name-src";
            }
        }
        if ($source === null) {
            return null;
        }
        defined('OPENSIM_ENGINE') || define('OPENSIM_ENGINE', true);
        // One archive for whoever provisions, made again each time and put in place whole (a simulator may be loading the last
        // one): never a file of its own for each process, which nothing removes once the simulator has read it
        $archive = sys_get_temp_dir() . '/opensim-kit-fix-parcel-name' . (function_exists('posix_geteuid') ? '-' . posix_geteuid() : '') . '.oar';
        $made = $archive . '.' . getmypid();
        try {
            \W4OS\Engine\Archives\Oar::pack($source, $made);
        } catch (\RuntimeException $e) {
            @unlink($made);
            $this->ui->warn($e->getMessage());

            return null;
        }
        chmod($made, 0o644);
        rename($made, $archive);

        return $archive;
    }
    /**
     * The owner of the estate gets the default region as home: Robust sets the home of an account
     * when it is made, and the default region did not exist yet for this one.
     */
    private function giveHome(SimulatorPlan $plan, Grid $grid): void
    {
        if ($grid->isRemote() || !in_array(Region::flagName(Region::DEFAULT_REGION), $plan->regionRoles, true)) {
            return;
        }
        $owner =
            $plan->estateOwner !== ''
                ? $plan->estateOwner
                : (string) ($grid->simulator($plan->slug)?->estateOwner() ?? '');
        if ($owner === '') {
            return;
        }
        $done = (new GridAccounts(new DatabaseService($this->ui), $this->ui))->setHome(
            $grid,
            $owner,
            $plan->regionUuid,
        );
        if ($done !== true) {
            $this->ui->warn(
                sprintf(
                    _("Could not set the home of %s: its first login would end with an error.\nSet its home from the viewer"),
                    $owner,
                ),
            );
        }
    }
    /** Whether the grid knows the region, waiting a little for it to tell. */
    private function registered(SimulatorPlan $plan, Grid $grid): bool
    {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._-]*$/', $plan->regionName) || $grid->isStandalone()) {
            return true; // cannot be looked for, or kept by the simulator itself (a standalone has no table of regions)
        }
        $database = new DatabaseService($this->ui);
        for ($i = 0; $i < 60; $i++) {
            $rows = $database->select(
                $grid->databasePlan('GridService'),
                "SELECT 1 FROM regions WHERE regionName = '{$plan->regionName}'",
            );
            if ($rows === null) {
                return true; // the grid database cannot be read: not a reason to call it a failure
            }
            if ($rows !== []) {
                return true;
            }
            sleep(1);
        }

        return false;
    }
    /**
     * When the setup runs as root for an install with a system user (the
     * packages), what it creates belongs to that user, who runs the instances.
     *
     * @param list<string> $paths
     */
    private function giveToSystemUser(string $user, array $paths, bool $recursive): void
    {
        if (
            $user === '' ||
            !function_exists('posix_geteuid') ||
            posix_geteuid() !== 0 ||
            posix_getpwnam($user) === false
        ) {
            return;
        }
        foreach ($paths as $path) {
            if (is_link($path) || file_exists($path)) {
                ShellService::run(
                    'chown -h' .
                        ($recursive ? 'R' : '') .
                        ' ' .
                        ShellService::arg($user) .
                        ': ' .
                        ShellService::arg($path),
                );
            }
        }
    }
    /** Give the roles asked to the region in the Robust config of the grid. */
    private function giveRoles(SimulatorPlan $plan, Grid $grid): void
    {
        // The roles of a standalone are given in its own config, where its [GridService] is
        $ini = $plan->standalone ? $plan->iniPath() : $grid->robustIni();
        if ($plan->regionRoles === [] || $grid->isRemote() || $ini === null) {
            return;
        }
        // Robust reads them when it starts: one that runs already starts again to read them, one that does not reads them at its start
        $this->robustToRestart = !$plan->standalone && (bool) $grid->robust()?->isRunning();
        Region::giveRoles($ini, $plan->regionName, $plan->regionRoles);
        $this->ui->note(
            sprintf(_('Updated %s: %s is %s.'), $ini, $plan->regionName, implode(', ', $plan->regionRoles)),
        );
    }
    /**
     * Write the region, and load it in the simulator through its console, which does not restart
     * it. The simulator is started when it is not running.
     */
    private function applyRegion(SimulatorPlan $plan, Environment $environment, Grid $grid): void
    {
        \W4OS\Engine\Support\Folders::make($plan->regionsDir(), $environment->layout->systemUser());
        $region = (new SimulatorConfig())->writeRegion($plan, new Presets([], $environment->layout->etcRoot()));
        $this->ui->note(
            $region !== null
                ? sprintf(_('Wrote %s'), $region)
                : sprintf(_('Region %s already described, left as it is.'), $plan->regionName),
        );
        $this->giveToSystemUser($environment->layout->systemUser(), [$plan->regionsDir()], true);
        GridFileService::protect($plan->gridDir);
        $this->giveRoles($plan, $grid);
        if ($plan->overwriteRegion) {
            $this->needRestart($environment, $plan, 'changed');
        }
        if (!$plan->start) {
            return;
        }

        if (!InstanceConsoleService::running(Grid::at($environment, $plan->gridDir)->simulatorLink($plan->slug))) {
            $this->startSimulator($plan, $grid, $environment);

            return;
        }

        // The questions of a region with no estate are answered with their default (the estate it has)
        $file = basename($plan->regionIni());
        if (!InstanceConsoleService::send($plan->slug, "create region \"{$plan->regionName}\" $file\n\n\n")) {
            $this->failed(
                $plan,
                sprintf(
                    _(
                        "The simulator '%s' did not take the region %s through its console: it is described, and loaded at its next start.\nopensim restart %s",
                    ),
                    $plan->simulatorName,
                    $plan->regionName,
                    $plan->slug,
                ),
            );
        }
        if (!$this->registered($plan, $grid)) {
            $this->failed(
                $plan,
                sprintf(_("Region %s did not register in the grid '%s'."), $plan->regionName, $grid->nick()),
            );
        }
        $this->giveHome($plan, $grid);
        $this->rolesNow($plan, $grid);
        $this->initRegion($plan, $environment);
        $this->ui->note(sprintf(_('Region %s is online.'), $plan->regionName));
    }
    /**
     * The roles of a region that registered, given now (Region::update(), through the console of Robust): Robust gives the ones of
     * its config only to a region that registers once it has read them, when it starts. The regions table keeps them.
     */
    private function rolesNow(SimulatorPlan $plan, Grid $grid): void
    {
        if ($plan->regionRoles === []) {
            return;
        }
        try {
            $region = Region::find(GridConfig::fromFolder($grid->directory()), $plan->regionName);
            $region?->update(['roles' => array_values(array_unique([...$region->roles(), ...$plan->regionRoles]))]);
            $region === null || $this->ui->note(sprintf(_('Region %s is %s.'), $plan->regionName, implode(', ', $plan->regionRoles)));
        } catch (\Throwable $error) {
            $this->ui->warn(
                sprintf(
                    _("The roles of %s are not given yet: %s.\nopensim region set %s \"%s\" --roles %s"),
                    $plan->regionName,
                    $error->getMessage(),
                    $grid->nick(),
                    $plan->regionName,
                    implode(',', $plan->regionRoles),
                ),
            );
        }
    }
    /** The simulator has to restart to take the region into account (its parcel is named then, see Actions). */
    private function needRestart(Environment $environment, SimulatorPlan $plan, string $why): void
    {
        PendingRestarts::add($environment, $plan->slug, "region {$plan->regionName} $why");
    }
}
