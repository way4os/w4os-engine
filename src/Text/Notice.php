<?php

declare(strict_types=1);

namespace W4OS\Engine\Text;

use W4OS\Engine\I18n\Catalog;

/**
 * What the engine says outside its errors (a reminder, a note of a plan, a message of the API), the way it says a problem: a stable
 * code and its values, for a site to say it in its language (Catalog::notice(), `notice_<code>` of the catalog, the values as
 * {name}), with the English text as its detail.
 *
 *     Notice::of('robust-restart-roles', ['key' => 'Region_Welcome', 'restart' => 'opensim restart demo']);
 *     // ['code' => 'robust-restart-roles', 'params' => [...], 'detail' => 'Robust reads Region_Welcome when it starts: ...']
 */
final class Notice
{
    /** The codes, with the names of their values. */
    public const CODES = [
        // The roles of a region (Region::update())
        'robust-restart-roles' => ['key', 'restart'],
        'robust-config-line' => ['file', 'section', 'line', 'restart'],
        'robust-config-remove' => ['file', 'section', 'key', 'restart'],
        'robust-config-elsewhere' => ['section', 'line'],
        // The plan of a setup file (SetupApply)
        'start-simulator' => ['slug', 'command'],
        'start-simulator-regions' => ['slug', 'command'],
        'region-roles-later' => ['region', 'roles', 'slug', 'restart', 'command'],
        'plan-reserves-nothing' => [],
        // The plan of an import (SimulatorImport)
        'import-read-access' => ['paths'],
        'import-stop-source' => ['regions'],
        'import-no-region' => ['simulator', 'folder'],
        'import-module-package' => ['section', 'key', 'module', 'package', 'name'],
        'import-module-missing' => ['section', 'key', 'module', 'folder', 'name'],
        'import-module-found' => ['section', 'key', 'module', 'folder', 'name', 'file'],
        'import-enable-start' => ['enable', 'start'],
        // What a change of the settings leaves to do (GridSettings::reminders())
        // What must restart for changes of the config to apply (restart()): after a change of the settings, and on every page of
        // an admin while Robust does not say what its config says (Health::notices())
        'restart-robust' => ['settings', 'restart'],
        'restart-grid' => ['settings', 'restart'],
        'restart-simulators' => ['settings', 'restart'],
        'restart-simulator' => ['name', 'settings', 'restart'],
        // Why the simulators cannot draw the 3D map (GridSettings, the page of the map)
        'map-package' => ['package'],
        'map-core' => [],
        'map-folder' => ['account', 'folder'],
        // The plan of the import of a grid (GridImport)
        'import-stop-grid' => ['grid', 'ports'],
        'import-switch' => ['command'],
        'in-place-enable' => ['enable', 'start'],
        'in-place-unwritable' => ['account', 'owner', 'folders'],
        'install-account' => ['account', 'web', 'conf', 'command'],
        'region-removed' => ['region', 'simulator', 'file', 'command'],
        // The plan of a restore (Archives\BackupRestore)
        'restore-start' => ['instance', 'command'],
        'restore-estate-missing' => ['regions', 'database'],
        'restore-estate-unchecked' => ['database'],
        // The messages of the API
        'mail-sent-if-known' => [],
        'mail-sent' => [],
        'registered' => ['name'],
        'registered-confirm' => ['email'],
        'registered-mail-failed' => ['email'],
        // Why a grid cannot be changed or read here (ChannelUnavailable::because(), `meta.fixed`)
        'setting-file-unwritable' => ['file'],
        'setting-file-unwritable-unkept' => ['file'],
        'setting-no-files' => [],
        'setting-no-files-unkept' => [],
        'options-no-files' => [],
        'database-unsaid' => [],
        'database-unreachable' => [],
        // A setting the grid is known by, locked while it is in service (GridSettings::locked(), `meta.locked`), and its login URI
        // changed: the old one kept as an alias
        'locked-in-service' => [],
        'login-uri-alias' => ['old', 'file', 'line', 'restart'],
    ];

    /**
     * A notice: its code, its values, its English text.
     *
     * @param array<string,string|int> $params by the names CODES gives
     * @return array{code:string,params:array<string,string|int>,detail:string}
     */
    public static function of(string $code, array $params = []): array
    {
        isset(self::CODES[$code]) || throw new \InvalidArgumentException("'$code' is not a notice");

        return ['code' => $code, 'params' => $params, 'detail' => Catalog::notice(Catalog::SOURCE, $code, $params)];
    }

    /**
     * What must restart for changes of the config to apply, said the same wherever it is said: who (`robust`: the Robust of the
     * grid alone, `grid`: Robust and the simulators, `simulators`: the simulators of the grid, `simulator`: the one named), why
     * (the settings changed), and the command that restarts just that.
     *
     * @param string $target the nick of the grid, or the name of the simulator
     * @param list<string> $settings the settings changed, as their config names them
     * @return array{code:string,params:array<string,string|int>,detail:string}
     */
    public static function restart(string $scope, string $target, array $settings): array
    {
        $option = ['robust' => ' --robust', 'grid' => ' --full', 'simulators' => ' --simulators', 'simulator' => ''][$scope]
            ?? throw new \InvalidArgumentException("'$scope' is not what a restart is of");

        return self::of("restart-$scope", ($scope === 'simulator' ? ['name' => $target] : []) + [
            'settings' => implode(', ', array_values(array_unique($settings))),
            'restart' => "opensim restart $target$option",
        ]);
    }

    /** The key of its text in the catalog. */
    public static function key(string $code): string
    {
        return 'notice_' . str_replace('-', '_', $code);
    }
}
