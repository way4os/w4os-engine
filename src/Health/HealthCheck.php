<?php

declare(strict_types=1);

namespace W4OS\Engine\Health;

use W4OS\Engine\Assets\WebAssets;
use W4OS\Engine\Config\GridConfig;
use W4OS\Engine\Data\Cache;
use W4OS\Engine\Models\Grid;
use W4OS\Engine\Provisioning\GridOptions;
use W4OS\Engine\Provisioning\Web\SitePages;
use W4OS\Engine\Runtime\Environment;

/**
 * The health of a grid checked (Health): every address its config gives and what the grid says of itself, asked, the pages for
 * people, the PHP extensions, the folders the engine writes, the options of its simulators, the files it reads; each row named,
 * what a wrong address should be. A check takes the time of the slowest address: the last one is kept with its time in the cache of
 * the grid, given again to whoever asks, checked anew on demand or by the task of the grid (`health`, SearchTasks).
 *
 *     HealthCheck::last($environment, $grid, $config);                    // the last check, null when there is none
 *     HealthCheck::refresh($environment, $grid, $config, $tasksFolder);    // check now, and keep it
 */
final class HealthCheck
{
    /** Seconds between two checks of the task of the grid. */
    public const EVERY = 900;

    /** The key of the last check of a grid in its cache, then its nick. */
    private const KEY = 'health.';

    /** The key of the mark of a last check a change of the config made untrue (stale()), then the nick of the grid. */
    private const STALE = 'health-stale.';

    /**
     * Check the health of a grid now: every line.
     *
     * @param string $tasks the folder of the state of the tasks
     * @return array{level:string,groups:list<array<string,mixed>>,checked:int}
     */
    public static function run(Environment $environment, Grid $grid, ?GridConfig $config, string $tasks): array
    {
        // What the grid says of itself is asked now (get_grid_info): a check compares its config with what it says, never with
        // what it said when it started, nor with the config itself. A grid that does not answer keeps what it said before
        try {
            $grid->refreshInfo();
        } catch (\Throwable) {
        }
        $groups = self::finish(Health::answers(self::lines($grid, $config, $tasks)), $grid, $config);
        $now = (int) $environment->clock->time();
        // Each line says when it was checked: all of them now
        foreach ($groups as $g => $group) {
            foreach ($group['rows'] as $r => $row) {
                $groups[$g]['rows'][$r]['checkedAt'] = $now;
            }
        }

        // The files it was checked against, and the engine that checked it: a write since (whatever made it), or another engine, makes
        // it untrue (current())
        return Health::shown(Health::counted(['level' => Health::level($groups), 'groups' => $groups, 'checkedAt' => $now, 'stamp' => $grid->configStamp(),
            'engine' => \W4OS\Engine\Support\Versions::engine()]));
    }

    /**
     * Check one line now, by its id, and keep it in the last check of the grid.
     *
     * @return ?array<string,mixed> the line, with when it was checked (`checked`); null for an id the health has not
     */
    public static function one(Environment $environment, Grid $grid, ?GridConfig $config, string $tasks, string $id): ?array
    {
        foreach (self::lines($grid, $config, $tasks) as $group) {
            foreach ($group['rows'] as $row) {
                if (($row['id'] ?? '') !== $id) {
                    continue;
                }
                $line = self::finish(Health::answers([['rows' => [$row]] + $group]), $grid, $config)[0]['rows'][0];
                $line['checkedAt'] = (int) $environment->clock->time();
                // What it shows, as every row of a report
                $line['cells'] = Health::cells($line);
                // The last check keeps it, the level of all of it again
                $last = self::last($environment, $grid, $config);
                if ($last !== null) {
                    foreach ($last['groups'] as $g => $kept) {
                        foreach ($kept['rows'] as $r => $was) {
                            ($was['id'] ?? '') === $id && ($last['groups'][$g]['rows'][$r] = $line);
                        }
                    }
                    $last['level'] = Health::level($last['groups']);
                    Cache::for($environment, $config)->set(self::KEY . $grid->nick(), $last, 0);
                }

                return $line;
            }
        }

        return null;
    }

    /**
     * The name (First.Last) to ask a profile with: the owner of the grid, else an avatar of it; null when its databases do not tell
     * one.
     */
    private static function owner(?GridConfig $config): ?string
    {
        try {
            $avatar = $config === null ? null : (\W4OS\Engine\Models\Avatar::gridOwner($config) ?? \W4OS\Engine\Models\Avatar::anyone($config));
        } catch (\W4OS\Engine\Exceptions\ChannelUnavailable) {
            return null;
        }

        return $avatar === null ? null : $avatar->firstName() . '.' . $avatar->lastName();
    }

    /**
     * The lines of the health of a grid, not asked yet, each with its id: what the grid says, its files, its pages, what the engine
     * needs (shown as it is).
     *
     * @return list<array<string,mixed>>
     */
    private static function lines(Grid $grid, ?GridConfig $config, string $tasks): array
    {
        $live = $grid->gridInfo();
        // Where a site sends a profile asked signed out, as the check is
        $register = (string) ($live['register'] ?? ($config?->find('GridInfoService', 'register') ?? ''));
        $groups = [
            ...Health::grid([
                'config' => $config,
                'live' => $live,
                'login' => (string) $grid->loginUrl(),
                'register' => $register,
                'owner' => self::owner($config),
                'servedByHelpers' => static fn(string $url): bool => $grid->servedByHelpers($url),
            ]),
            // The pages for people the grid declares: the helpers' under their base, the site's elsewhere
            ['file' => 'pages', 'title' => '', 'rows' => Health::pages(Health::configured(SitePages::rows($grid), self::urls($config), static fn(string $url): bool => $grid->servedByHelpers($url)), $register)],
        ];
        // The web assets service needs JPEG 2000 here, unless the grid sets an external one
        $groups[] = ['file' => 'PHP', 'title' => '', 'rows' => Health::extensions(WebAssets::external($grid), \W4OS\Engine\Config\Settings::where('assetsUrl', $config))];
        // The copy of the guide of another server, its age and the last failure of its server
        ($copy = $grid->guideCopy()) === null || ($groups[] = ['file' => 'guide', 'title' => '', 'rows' => [Health::guideCopy($copy, time())]]);
        // The pools of the suite, each reached by the web server or not
        ($pools = Health::pools()) === [] || ($groups[] = ['file' => 'PHP-FPM', 'title' => '', 'rows' => $pools]);
        $groups[] = [
            'file' => 'cache',
            'title' => '',
            'rows' => [
                Health::writable('assets', WebAssets::folder($grid)),
                // The state of the tasks: without it the search index never fills (TasksRoot)
                Health::writable('tasks', $tasks),
            ],
        ];
        // The options of the grid each simulator of this machine has in its files (profiles, groups...)
        $options = new GridOptions($grid);
        $groups[] = ['file' => 'options', 'title' => '', 'rows' => array_map(
            static function ($simulator) use ($options): array {
                $missing = $options->missingIn($simulator->settings());

                // The options of the grid a simulator has, or misses, and what repairs them
                return [
                    'label' => $simulator->slug(),
                    'kind' => 'option',
                    'missing' => $missing,
                    'level' => $missing === [] ? 'ok' : 'error',
                    'status' => $missing === [] ? Health::say('health_options_all') : Health::say('health_options_missing', [implode(', ', $missing)]),
                ] + ($missing === [] ? [] : ['fix' => 'POST /grids/{grid}/options/repair']);
            },
            $grid->simulators(),
        )];
        // The modules enabled for the install that a simulator does not set up: kept off at its start (Gloebit without its key)
        $modules = $grid->environment()->layout->enabledModules();
        $off = [];
        foreach ($grid->simulators() as $simulator) {
            foreach (\W4OS\Engine\Runtime\ModuleLinker::unconfigured($modules, \W4OS\Engine\Config\ConfigReader::expand($simulator->settings())) as $module => $missing) {
                $off[] = [
                    'label' => $simulator->slug(),
                    'kind' => 'module',
                    'module' => $module,
                    'missing' => $missing,
                    'level' => 'error',
                    'status' => Health::say('health_module_unconfigured', [$module, implode(', ', $missing)]),
                ] + (strtolower($module) === 'gloebit' ? ['fix' => 'PATCH /grids/{grid}/settings/economy'] : []);
            }
        }
        $off === [] || ($groups[] = ['file' => 'modules', 'title' => '', 'rows' => $off]);
        // The instances that run on a .NET major other than the one their core targets: their asset cache writes nothing
        $wrong = [];
        foreach ([$grid->robust(), ...array_map(static fn($simulator) => $simulator->controller(), $grid->simulators())] as $instance) {
            $found = $instance === null ? null : $grid->environment()->probe->wrongRuntime($instance);
            $found === null || $wrong[] = [
                'label' => $instance->name(),
                'kind' => 'runtime',
                'running' => $found['running'],
                'target' => $found['target'],
                'level' => 'error',
                'status' => Health::say('health_runtime_wrong', [$found['running'], $found['target'], $found['target']]),
                'fix' => "sudo opensim install-dotnet {$found['target']}",
            ];
        }
        $wrong === [] || ($groups[] = ['file' => 'runtime', 'title' => '', 'rows' => $wrong]);
        $files = Health::files($config?->files() ?? []);
        $files === [] || ($groups[] = ['file' => 'files', 'title' => '', 'rows' => $files]);
        // Each line its id: its file, its section, its setting, how it is asked
        foreach ($groups as $g => $group) {
            foreach ($group['rows'] as $r => $row) {
                $groups[$g]['rows'][$r] = ['id' => substr(sha1(implode("\n", [$group['file'] ?? '', $group['title'] ?? '', $row['label'] ?? '', $row['tag'] ?? '', $row['method'] ?? ''])), 0, 12)] + $row;
            }
        }

        // Each group its title, a text of the catalog
        return array_map(Health::titled(...), $groups);
    }

    /**
     * The addresses Robust and the simulators set: what tells whether the grid uses its helpers.
     *
     * @return list<string>
     */
    private static function urls(?GridConfig $config): array
    {
        $tree = $config?->tree() ?? [];
        $layers = [$tree['Robust'] ?? [], $tree['OpenSim'] ?? [], ...array_values($tree['simulators'] ?? [])];
        $urls = [];
        foreach ($layers as $ini) {
            foreach ((array) $ini as $keys) {
                foreach ((array) $keys as $value) {
                    is_string($value) && Health::isUrl(trim($value, '"')) && ($urls[] = trim($value, '"'));
                }
            }
        }

        return $urls;
    }

    /**
     * The lines asked, with what each is (a key of the catalog), a service that needs an application of its own, and what a wrong or
     * missing address should be.
     *
     * @param list<array<string,mixed>> $groups
     * @return list<array<string,mixed>>
     */
    private static function finish(array $groups, Grid $grid, ?GridConfig $config): array
    {
        $groups = Health::describe($groups, static fn(string $url): bool => $grid->servedByHelpers($url));

        // What a wrong or missing address should be, only an address that is served
        $groups = Health::expect($groups, (new GridOptions($grid))->expected(), $config?->section('Const') ?? []);
        $suggested = [];
        foreach ($groups as $group) {
            foreach ($group['rows'] as $row) {
                isset($row['expected']) && ($suggested[] = (string) $row['expected']);
            }
        }
        $served = $suggested === [] ? [] : Health::served($suggested);
        foreach ($groups as $g => $group) {
            foreach ($group['rows'] as $r => $row) {
                if (isset($row['expected']) && Health::isUrl((string) $row['expected']) && !($served[$row['expected']] ?? false)) {
                    unset($groups[$g]['rows'][$r]['expected'], $groups[$g]['rows'][$r]['snippet']);
                }
            }
        }

        // The texts of each line by their key, for a site to say them in its language
        return Health::withTexts($groups);
    }

    /**
     * The last check of a grid, as it was kept, each group with its title and its counts.
     *
     * @return ?array{level:string,groups:list<array<string,mixed>>,checked:int}
     */
    public static function last(Environment $environment, Grid $grid, ?GridConfig $config): ?array
    {
        $last = Cache::for($environment, $config)->get(self::KEY . $grid->nick());

        if (!is_array($last) || !isset($last['groups'], $last['checkedAt'])) {
            return null;
        }
        // A report kept before its groups had titles; its counts as its rows are now (one checked again alone changed them)
        $last['groups'] = array_map(Health::titled(...), (array) $last['groups']);

        return Health::shown(Health::counted($last));
    }

    /**
     * Mark the last check of a grid as untrue: its config changed (a setting an instance reads). The next look at it checks again
     * (current()), unless a check runs before (refresh(): once the answer of the change is sent).
     */
    public static function stale(Environment $environment, Grid $grid, ?GridConfig $config): void
    {
        Cache::for($environment, $config)->set(self::STALE . $grid->nick(), (int) $environment->clock->time(), 0);
    }

    /**
     * The last check of a grid, checked again first when its config changed since (stale(), or its files written by whatever
     * wrote them: Grid::configStamp()), or another engine made it (an upgrade checks what it now knows to check): what a page shows
     * is never a check older than the config or the engine. None for a grid never checked.
     *
     * @return ?array{level:string,groups:list<array<string,mixed>>,checked:int}
     */
    public static function current(Environment $environment, Grid $grid, ?GridConfig $config, string $tasks): ?array
    {
        $last = self::last($environment, $grid, $config);
        $stale = Cache::for($environment, $config)->get(self::STALE . $grid->nick()) !== null
            || ($last !== null && (($last['stamp'] ?? null) !== $grid->configStamp() || ($last['engine'] ?? null) !== \W4OS\Engine\Support\Versions::engine()));

        return $stale ? self::refresh($environment, $grid, $config, $tasks) : $last;
    }

    /**
     * Check the health of a grid now, and keep it.
     *
     * @return array{level:string,groups:list<array<string,mixed>>,checked:int}
     */
    public static function refresh(Environment $environment, Grid $grid, ?GridConfig $config, string $tasks): array
    {
        $check = self::run($environment, $grid, $config, $tasks);
        $cache = Cache::for($environment, $config);
        $cache->set(self::KEY . $grid->nick(), $check, 0);
        $cache->forget(self::STALE . $grid->nick());

        return $check;
    }
}
