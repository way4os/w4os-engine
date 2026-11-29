<?php

declare(strict_types=1);

namespace W4OS\Engine;

use W4OS\Engine\Config\Layout;
use W4OS\Engine\Models\Grid;
use W4OS\Engine\Models\Simulator;
use W4OS\Engine\Controllers\AbstractController;
use W4OS\Engine\Controllers\OpenSimController;
use W4OS\Engine\Controllers\RobustController;
use W4OS\Engine\Runtime\Environment;
use W4OS\Engine\Runtime\ReporterInterface;
use W4OS\Engine\Exceptions\InstanceFailed;
use W4OS\Engine\Runtime\Outcome;
use W4OS\Engine\Runtime\Status;

/**
 * The entry point of the front-ends (the command line, the administration, WordPress): what they ask of this machine, by the
 * name of what they mean. A target is a grid (`vonda`: the services of the grid, its Robust), a simulator (`vonda.welcome`), an
 * address (`vonda.example.org:9000`), a config file; none means every enabled instance. Restarting the services of a grid does not need its simulators to restart:
 * they are included when `simulators` is asked.
 *
 *     OpenSim::start('vonda');                          // the Robust of the grid
 *     OpenSim::restart('vonda', simulators: true);      // and the simulators that depend on it
 *     OpenSim::stop('vonda.welcome', now: true);
 *     OpenSim::status()->up();
 *
 * Whatever is done is done by the models (`Grid`, `Simulator`) and their controllers, which this finds from the name.
 */
final class OpenSim
{
    /** The environment of this machine, the install found in its usual place. */
    public static function environment(?ReporterInterface $reporter = null, ?Layout $layout = null): Environment
    {
        // The layout the setup wrote in: the environment (OPENSIM_CONF, OPENSIM_<ROOT>), then w4os.conf; nothing it does not say
        return Environment::system($layout ?? Layout::resolve(defaults: false), $reporter);
    }

    /**
     * Start what the targets name, Robust first. An instance that runs is left alone.
     *
     * @param string|list<string>|null $targets none for every enabled instance
     * @param bool $simulators the enabled simulators of the grids named are started too
     * @param bool $robust false: the simulators of the grids named alone, their Robust left as it is
     * @return array<string,Outcome|InstanceFailed> what became of each instance, by its name
     */
    public static function start(
        string|array|null $targets = null,
        ?Environment $environment = null,
        bool $simulators = false,
        bool $robust = true,
    ): array {
        $environment ??= self::environment();
        $results = [];
        $instances = self::resolve($environment, $targets, $results, $simulators, $robust);

        // One after another, the Robusts first: each started before the next is launched
        return $results + (new \W4OS\Engine\Runtime\StartService($environment))->all($instances);
    }

    /**
     * Stop what the targets name, the simulators first.
     *
     * @param string|list<string>|null $targets none for every enabled instance
     * @param bool $now stop without warning the users
     * @param bool $simulators the enabled simulators of the grids named are stopped too
     * @param bool $robust false: the simulators of the grids named alone, their Robust left as it is
     * @return array<string,Outcome|InstanceFailed> what became of each instance, by its name
     */
    public static function stop(
        string|array|null $targets = null,
        bool $now = false,
        ?Environment $environment = null,
        bool $simulators = false,
        bool $robust = true,
    ): array {
        $environment ??= self::environment();
        $results = [];
        foreach (self::stopOrder(self::resolve($environment, $targets, $results, $simulators, $robust)) as $instance) {
            $results[$instance->name()] = self::attempt(static fn(): Outcome => $instance->stop($now));
        }

        return $results;
    }

    /**
     * Restart what the targets name: everything stops, then everything starts.
     *
     * @param string|list<string>|null $targets none for every enabled instance
     * @param bool $now stop without warning the users
     * @param bool $simulators the enabled simulators of the grids named restart too
     * @param bool $robust false: the simulators of the grids named alone, their Robust left as it is
     * @return array<string,Outcome|InstanceFailed> what became of each instance, by its name
     */
    public static function restart(
        string|array|null $targets = null,
        bool $now = false,
        ?Environment $environment = null,
        bool $simulators = false,
        bool $robust = true,
    ): array {
        $environment ??= self::environment();
        $results = [];
        $instances = self::resolve($environment, $targets, $results, $simulators, $robust);
        foreach (self::stopOrder($instances) as $instance) {
            $stopped = self::attempt(static fn(): Outcome => $instance->stop($now));
            // One that did not stop is not started again
            $stopped instanceof InstanceFailed && ($results[$instance->name()] = $stopped);
        }
        foreach ($instances as $instance) {
            isset($results[$instance->name()]) ||
                ($results[$instance->name()] = self::attempt(static fn(): Outcome => $instance->start()));
        }

        return $results;
    }

    /** The enabled instances of this machine, running or not, and what the OpenSimulator processes use. */
    public static function status(?Environment $environment = null): Status
    {
        $environment ??= self::environment();
        $processes = $environment->processes->all();

        return new Status(self::enabled($environment), $processes);
    }

    /**
     * The enabled instances of this machine: the configs linked in `robust.d` and `opensim.d`, the Robusts first.
     *
     * @return list<AbstractController>
     */
    public static function enabled(Environment $environment): array
    {
        $etc = rtrim($environment->layout->etcRoot(), '/');
        $instances = [];
        $seen = [];
        foreach (
            [
                RobustController::class => ['robust.d', 'robust-enabled'],
                OpenSimController::class => ['opensim.d', 'simulators-enabled'],
            ]
            as $class => $folders
        ) {
            foreach ($folders as $folder) {
                $files = glob("$etc/$folder/*.ini") ?: [];
                sort($files);
                foreach ($files as $file) {
                    $real = realpath($file) ?: $file;
                    if (!isset($seen[$real])) {
                        $seen[$real] = true;
                        $instances[] = new $class($environment, $file);
                    }
                }
            }
        }
        // The grids in place, enabled in their section of the config of the suite: run from their own files
        foreach ($environment->layout->grids() as $nick => $section) {
            $section = \W4OS\Engine\Config\InPlaceGrids::section((string) $environment->layout->file(), (string) $nick) ?: $section;
            $robust = $section['RobustIni'] ?? '';
            if ($robust !== '' && \W4OS\Engine\Config\InPlaceGrids::robustEnabled($section) && !isset($seen[realpath($robust) ?: $robust])) {
                $seen[realpath($robust) ?: $robust] = true;
                array_unshift($instances, new RobustController($environment, $robust, (string) $nick));
            }
            foreach (\W4OS\Engine\Config\InPlaceGrids::simulators((string) $nick, $section) as $simulator) {
                if (in_array($simulator['short'], \W4OS\Engine\Config\InPlaceGrids::enabledSimulators($section), true) && !isset($seen[realpath($simulator['ini']) ?: $simulator['ini']])) {
                    $seen[realpath($simulator['ini']) ?: $simulator['ini']] = true;
                    $instances[] = new OpenSimController($environment, $simulator['ini'], $simulator['name']);
                }
            }
        }

        return $instances;
    }

    /**
     * One instance by what names it: a config file, the address it answers at (`host:port`), or the name of an enabled instance (the
     * one of a grid is its Robust).
     */
    public static function instance(Environment $environment, string $target): ?AbstractController
    {
        $target = trim($target);
        if ($target === '') {
            return null;
        }
        // A config file
        if (str_ends_with($target, '.ini') && is_file($target)) {
            $real = realpath($target) ?: $target;

            return str_contains(strtolower($target), 'robust')
                ? new RobustController($environment, $real)
                : new OpenSimController($environment, $real);
        }
        // An address: the Robust of the grid that answers there, or the simulator
        if (preg_match('/^[^\s\/]+:\d+$/', $target) === 1) {
            $simulator = Simulator::find($environment, $target);
            $simulator?->isElsewhere() && ($simulator = null);
            foreach (self::enabled($environment) as $instance) {
                if (
                    $instance instanceof RobustController
                        ? strcasecmp((string) $instance->uri(), $target) === 0
                        : $instance->name() === $simulator?->controller()->name()
                ) {
                    return $instance;
                }
            }

            return null;
        }
        $name = AbstractController::cleanName($target);
        foreach (self::enabled($environment) as $instance) {
            if ($instance->name() === $name) {
                return $instance;
            }
        }

        return null;
    }

    /** What an operation on an instance became: its outcome, or why it failed. */
    private static function attempt(\Closure $operation): Outcome|InstanceFailed
    {
        try {
            return $operation();
        } catch (InstanceFailed $failed) {
            return $failed;
        }
    }

    /**
     * The instances to act on: what the targets name, or every enabled instance. A target that names nothing is a failed result.
     *
     * @param string|list<string>|null $targets
     * @param array<string,Outcome|InstanceFailed> $results where the targets that name nothing are told
     * @param bool $simulators the enabled simulators of the grids named come after their Robust
     * @param bool $robust false: the simulators of a grid named without its Robust
     * @return list<AbstractController>
     */
    private static function resolve(
        Environment $environment,
        string|array|null $targets,
        array &$results,
        bool $simulators = false,
        bool $robust = true,
    ): array {
        $targets = array_values(array_filter((array) $targets, static fn($t): bool => trim((string) $t) !== ''));
        if ($targets === []) {
            return self::enabled($environment);
        }
        $instances = [];
        $seen = [];
        $add = static function (AbstractController $instance) use (&$instances, &$seen): void {
            if (!isset($seen[$instance->name()])) {
                $seen[$instance->name()] = true;
                $instances[] = $instance;
            }
        };
        foreach ($targets as $target) {
            $found = self::instance($environment, (string) $target);
            // A standalone has no Robust of its name: the grid is its simulator
            $standalone = $found === null ? Grid::find($environment, (string) $target) : null;
            if ($standalone?->isStandalone() === true) {
                $own = $standalone->instances();
                array_map($add, $own);
                if ($own === []) {
                    $message = "the standalone $target has no simulator enabled";
                    $environment->reporter->error($message);
                    $results[(string) $target] = new InstanceFailed((string) $target, $message);
                }

                continue;
            }
            if ($found === null) {
                $message = 'no ini file found for ' . $target;
                $environment->reporter->error($message);
                $results[(string) $target] = new InstanceFailed((string) $target, $message);

                continue;
            }
            // The Robust of a grid named, unless its simulators alone are asked
            if ($robust || !$simulators || !($found instanceof RobustController)) {
                $add($found);
            }
            if ($simulators && $found instanceof RobustController) {
                $enabled = $found->grid()?->enabledSimulators() ?? [];
                // Said, so that a start of its Robust alone is not taken for one of the grid
                $enabled !== [] || $environment->reporter->info("the grid $target has no simulator enabled: opensim enable <simulator> enables one");
                foreach ($enabled as $simulator) {
                    $add($simulator->controller());
                }
            }
        }

        return $instances;
    }

    /**
     * The order to stop instances in: the simulators, then the Robusts they depend on.
     *
     * @param list<AbstractController> $instances
     * @return list<AbstractController>
     */
    private static function stopOrder(array $instances): array
    {
        return [
            ...array_filter($instances, static fn(AbstractController $i): bool => !($i instanceof RobustController)),
            ...array_filter($instances, static fn(AbstractController $i): bool => $i instanceof RobustController),
        ];
    }
}
