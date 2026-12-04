<?php

declare(strict_types=1);

namespace W4OS\Engine\Provisioning;

use W4OS\Engine\Exceptions\SetupFailedException;
use W4OS\Engine\Config\GridFileService;
use W4OS\Engine\Config\IniEditor;
use W4OS\Engine\Models\Grid;
use W4OS\Engine\Provisioning\Web\HelpersConfig;
use W4OS\Engine\Provisioning\Web\Snippets;
use W4OS\Engine\Runtime\Environment;
use W4OS\Engine\Runtime\ShellService;
use W4OS\Engine\Config\GridConfig;

/**
 * The writing of the part of a setup that makes things: the files, the accounts, the instances. Run as the system user of the
 * install, root, or the user of an install without one. What it says goes to the interface it is given.
 */
final class GridProvisioner
{
    /** The machine, for the options the master holds (writeMaster()). */
    private ?Environment $environment = null;

    public function __construct(private UiInterface $ui) {}

    /** The writing itself: run as the system user of the install, root, or the user of an install without one. */
    public function apply(GridPlan $plan, Environment $environment): void
    {
        $this->makeDirs($plan, $environment->layout->systemUser());
        $this->copyCoreData($plan);
        // A standalone has no Robust: its simulator serves the grid
        $plan->standalone || $this->writeRobust($plan);
        $this->writeHelpers($plan);
        $this->copyConfigInclude($plan);
        $this->applyOptions($plan, $environment);
        $this->environment = $environment;
        $this->writeMaster($plan);

        // What was asked is kept, to make the same grid again from a file (opensim import)
        SetupFile::record($plan->gridDir, static fn(array $data): array => SetupFile::withGrid($data, $plan));
        // The port of its engine API, one of its block, kept with it
        \W4OS\Engine\Network\ApiPort::of($environment, "{$plan->gridDir}/{$plan->gridNick}.conf", 'Grid', $plan->gridNick, $plan->publicPort, $plan->privatePort);
        // The address of its Quick Start website, for the step that installs it and for whoever asks the grid
        $plan->webSite === 'website' && \W4OS\Engine\Models\Grid::keepSiteAddress("{$plan->gridDir}/{$plan->gridNick}.conf", rtrim($plan->webUrl, '/') . Web\Services::normalize($plan->sitePath));

        $systemUser = $environment->layout->systemUser();
        $this->giveToSystemUser($systemUser, [$plan->etcDirectory, $plan->dataDirectory, $plan->cacheDirectory], true);
        // Every ini file may hold a password, and the web server reads them: 640, the group of the web server
        if (!GridFileService::protect($plan->gridDir) && $plan->helpers) {
            // The command that gives them, as protect() does it: every ini file of the folder, the mode being theirs already
            $group = posix_getgrgid((int) GridFileService::webGroup())['name'] ?? '';
            $this->ui->warn(
                sprintf(
                    _("The ini files of %s may hold passwords and the web server must read them.\nsudo find %s -type f -iname '*.ini' -exec chgrp %s {} +"),
                    $plan->gridDir,
                    escapeshellarg($plan->gridDir),
                    $group,
                ),
            );
        }

        // A standalone is enabled and started with its simulator
        if ($plan->enable && !$plan->standalone) {
            $grid = Grid::at($environment, $plan->gridDir);
            if ($grid->enable()) {
                $link = (string) $grid->robust()?->link();
                $this->giveToSystemUser($systemUser, [$link], false);
                $this->ui->note(sprintf(_('Enabled: %s'), $link));
                if ($plan->start) {
                    $this->startGrid($plan);
                }
            } else {
                $this->ui->warn(_('Could not enable the grid: its Robust config is missing.'));
            }
        }

        $this->ui->note(sprintf(_("Grid '%s' configured."), $plan->gridName));
        if ($plan->helpers) {
            NullUi::report($this->ui, $this->webReport($plan, $environment));
        }
    }

    /** For the final report: the address of the site and where the configs of the web servers are (each says in its header what to add). */
    /**
     * The commands that put the Quick Start website under its own folder of the site (`/opensim`), as root: its package when it is
     * not there, the site connected to the grid, its web server config, which never changes the block of the host. None at the root
     * of the site, which the options of the grid serve (webroot-website).
     *
     * @param bool $installed w4os-site is installed on this machine
     * @return list<string>
     */
    public static function siteSteps(GridPlan $plan, bool $installed): array
    {
        if ($plan->webSite !== 'website' || Web\Services::normalize($plan->sitePath) === '/') {
            return [];
        }

        return [
            ...($installed ? [] : ['apt install w4os-site']),
            "w4os-site setup --grid {$plan->gridNick}",
            'w4os-site web ' . $plan->webServer . ' --prefix ' . Web\Services::normalize($plan->sitePath) . ' --install',
        ];
    }

    private function webReport(GridPlan $plan, Environment $environment): string
    {
        $steps = self::siteSteps($plan, \W4OS\Engine\Config\Components::root($environment->layout, 'site') !== '');
        $site = $steps === [] ? '' : sprintf("\nThe Quick Start website under %s, as root:\n    %s", Web\Services::normalize($plan->sitePath), implode("\n    ", $steps));

        return $site === '' ? $this->webConfigs($plan) : $this->webConfigs($plan) . $site;
    }

    private function webConfigs(GridPlan $plan): string
    {
        return sprintf(
            'Web URL:     %1$s/
Configs in %2$s/web/
caddy:
    import %2$s/web/%3$s.caddyfile
nginx:
    include %2$s/web/%3$s-nginx.conf;
apache:
    Include %2$s/web/%3$s-apache.conf',
            rtrim(HelpersConfig::webUrl($plan->gridDir), '/'),
            $plan->gridDir,
            $plan->gridNick,
        );
    }

    /**
     * Start the grid and report whether it came up, by the result of the
     * launcher (a screen session is per user: the setup may not be the one
     * running the instances). A grid that does not start ends the setup.
     */
    private function startGrid(GridPlan $plan): void
    {
        $nick = $plan->gridNick;

        [$code, $said] = InstanceControl::run($this->ui, 'restart', $nick);
        // The launcher waits for the ready signal in the console. After its
        // delay it says the instance is still starting, and succeeds: a
        // healthy Robust is ready within a minute, so that is a failure too.
        $pending = $code === 0 && str_contains($said, 'still starting');
        if ($code === 0 && !$pending) {
            $this->ui->note(sprintf(_("Grid '%s' is running."), $nick));

            return;
        }

        // The error once, with where its log is: never the log itself, which the start already told the last errors of
        $log = $plan->logsDirectory . '/' . Slug::snake($plan->gridSlug) . '_robust.log';
        $this->ui->error(
            ($pending ? sprintf(_("Grid '%s' is configured but was not ready after two minutes."), $nick) : sprintf(_("Grid '%s' is configured but did not start."), $nick)) .
                (is_file($log) ? ' ' . sprintf(_('Log: %s'), $log) : ''),
        );

        throw new SetupFailedException("Grid '$nick' did not start.");
    }
    /**
     * When the setup runs as root for an install with a system user (the
     * packages), what it creates belongs to that user, who runs the
     * instances. Nothing to do otherwise.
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
    /**
     * The assets and the library of the core, for the grid: copied into its data folder when it has none or when they are empty (what
     * it has is its own and stays), where the config of Robust and of the simulators reads them. The library the users share is added
     * to this copy, the core stays untouched.
     */
    private function copyCoreData(GridPlan $plan): void
    {
        foreach (['assets', 'inventory'] as $name) {
            $to = "{$plan->dataDirectory}/$name";
            $from = "{$plan->binDir}/$name";
            if (!is_dir($from) || (($has = glob("$to/*")) !== false && $has !== [])) {
                continue;
            }
            is_dir($to) || @mkdir($to, 0o755, true);
            GridFileService::copyTree($from, $to, false);
            $this->ui->note(sprintf(_('Copied %s from the core to %s.'), $name, $to));
        }
    }

    private function copyConfigInclude(GridPlan $plan): void
    {
        // The distribution, over it what the grid has set: a setting new in the distribution is there, what was chosen stays
        // (the same procedure as the folder of a preset), ready for the simulators that will join the grid
        $shared = new GridShared($plan->dataDirectory, $plan->dbDriver);
        $shared->merge($plan->etcDirectory, $plan->binDir, $plan->enableHypergrid, standalone: $plan->standalone);
        $shared->prepare($plan->etcDirectory, $plan->binDir, $plan->enableHypergrid, $plan->standalone);
        $this->ui->note(_('Copied config-include defaults.'));
    }
    /** The options of the grid (see GridOptions): each one the setup chose is laid over the files. */
    private function applyOptions(GridPlan $plan, Environment $environment): void
    {
        $options = new GridOptions(Grid::planned($environment, $plan), layered: true, extra: $plan->variables());
        $report = function (string $name, array $result): void {
            $result['error'] === null ||
                $this->ui->warn(sprintf(_('The option %s was not applied: %s'), $name, $result['error']));
            foreach ($result['files'] as $file) {
                $this->ui->note(sprintf(_('Wrote %s'), $file));
            }
            foreach ($result['notes'] as $note) {
                $this->ui->note($note);
            }
        };
        foreach ($plan->options as $name) {
            $report($name, $options->enable($name));
        }
    }

    /**
     * The master of the simulators of the grid, made from the core, the model of the toolset, the grid and the options it has. The
     * simulators say only what makes them their own.
     */
    private function writeMaster(GridPlan $plan): void
    {
        if (!is_file("{$plan->etcDirectory}/OpenSim.ini")) {
            return;
        }
        $master = (new SimulatorMaster($this->environment))->ensure($plan->etcDirectory, $plan->binDir);
        $master !== null && $this->ui->note(sprintf(_('Wrote %s'), $master));
    }

    /**
     * The web side of the grid: the file of the helpers (`Helpers.ini`) and the configuration of the web server are options (see
     * GridOptions). What is left is the name of the file of the helpers in the case a system that does not tell them apart holds.
     */
    private function writeHelpers(GridPlan $plan): void
    {
        foreach (HelpersConfig::unifyCase($plan->gridDir) as [$from, $to]) {
            $this->ui->note(
                sprintf(_('Renamed %s to %s: the file of the helpers is %s.'), $from, $to, HelpersConfig::FILE),
            );
        }
        if (!$plan->helpers) {
            return;
        }
        // The MoneyServer.ini, the original whole, with the key the currency helpers share with the MoneyServer (made at random once):
        // for a currency that runs a MoneyServer, which none of the ones the setup offers does (beta, gloebit)
        if ($plan->economy === 'moneyserver') {
            if (MoneyServerConfig::original() === null) {
                $this->ui->warn(
                    _(
                        'MoneyServer.ini is not in this install: the grid has none. The helpers tie the quotes with their default key.',
                    ),
                );
            } elseif (($money = MoneyServerConfig::write($plan->gridDir)) !== null) {
                $this->ui->note(sprintf(_('Wrote %s'), $money));
            }
        }
    }
    /** The Robust config of the grid starts as the example of the core: the presets say the rest. */
    private function writeRobust(GridPlan $plan): void
    {
        $example = $plan->binDir . '/' . ($plan->enableHypergrid ? 'Robust.HG.ini.example' : 'Robust.ini.example');
        IniEditor::load($example)->save($plan->robustIni());
        $this->ui->note(sprintf(_('Wrote %s'), $plan->robustIni()));
    }
    private function makeDirs(GridPlan $plan, string $user): void
    {
        $dirs = [
            $plan->dataDirectory,
            "{$plan->dataDirectory}/fsassets",
            "{$plan->dataDirectory}/fsassets/data",
            "{$plan->dataDirectory}/maptiles",
            "{$plan->dataDirectory}/registry",
            $plan->cacheDirectory,
            "{$plan->cacheDirectory}/bakes",
            "{$plan->cacheDirectory}/fsassets",
            "{$plan->cacheDirectory}/fsassets/tmp",
            "{$plan->cacheDirectory}/maptiles",
            $plan->etcDirectory,
            "{$plan->etcDirectory}/config-include",
            GridConfig::simulatorsDirectory($plan->etcDirectory),
            "{$plan->etcDirectory}/robust-include",
            $plan->logsDirectory,
        ];
        foreach ($dirs as $dir) {
            $dir !== '' && \W4OS\Engine\Support\Folders::make($dir, $user);
        }
    }
}
