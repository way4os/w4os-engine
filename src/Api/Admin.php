<?php

declare(strict_types=1);

namespace W4OS\Engine\Api;

/**
 * The admin of a site, said once for every bridge (`x-admin` of the contract): the pages of its menu in their order, what each
 * page or tab shows, and the form of the settings a site has of its own. A bridge draws it with its own pages and widgets; it
 * decides none of this, so that a setting moved here moves in every bridge.
 *
 *     Admin::document()['pages'];   // [{name, label, parts}, {name, label, tabs: [{name, label, parts}]}, {name, label, pages}]
 *     Admin::document()['site'];    // the form of the settings of a site: {title, submit, saved, groups, fields}
 *
 * A page shows parts, or has tabs that show parts, or is a heading over other pages. A part is one thing the contract has, by
 * its kind (KINDS): the dashboard; a list (`type`: the list of that type, its `x-list`); the form of a group of settings
 * (`group`: its `x-form` of /grids/{grid}/settings/<group>; `sections`: these sections of it only, in this order); a section of
 * the settings of the site (`section`: the fields of that group of `site`); the health report; the shortcodes. The labels are
 * keys of the catalog. Who may see a part is said by what it shows (`x-access` of its operation, `x-site` for the site's own).
 */
final class Admin
{
    /** The kinds of parts. */
    public const KINDS = ['dashboard', 'list', 'settings', 'site', 'health', 'shortcodes'];

    /** The pages, in the order of the menu. */
    private const PAGES = [
        ['name' => 'dashboard', 'label' => 'dashboard_title', 'parts' => [['kind' => 'dashboard']]],
        // What the site is connected to, and the grid itself: its Robust with the connection, the address of its helpers with its services
        ['name' => 'settings', 'label' => 'admin_settings', 'tabs' => [
            ['name' => 'grid', 'label' => 'settings_menu_grid', 'parts' => [['kind' => 'settings', 'group' => 'grid', 'sections' => ['grid', 'links']]]],
            ['name' => 'connection', 'label' => 'admin_connection', 'parts' => [['kind' => 'site', 'section' => 'connection'], ['kind' => 'settings', 'group' => 'grid', 'sections' => ['robust']]]],
            ['name' => 'services', 'label' => 'group_services', 'parts' => [['kind' => 'site', 'section' => 'helpers'], ['kind' => 'settings', 'group' => 'grid', 'sections' => ['services']]]],
        ]],
        // The avatars, and all that is set about them: of the grid, and of the site
        ['name' => 'avatars', 'label' => 'manage_title', 'tabs' => [
            ['name' => 'list', 'label' => 'admin_tab_list', 'parts' => [['kind' => 'list', 'type' => 'avatars']]],
            ['name' => 'models', 'label' => 'settings_models', 'parts' => [['kind' => 'settings', 'group' => 'models']]],
            ['name' => 'settings', 'label' => 'settings_avatars', 'parts' => [['kind' => 'settings', 'group' => 'avatars'], ['kind' => 'settings', 'group' => 'grid', 'sections' => ['avatars']], ['kind' => 'site', 'section' => 'avatars']]],
            ['name' => 'posts', 'label' => 'flux_menu', 'parts' => [['kind' => 'list', 'type' => 'posts']]],
        ]],
        ['name' => 'regions', 'label' => 'regions_title', 'tabs' => [
            ['name' => 'list', 'label' => 'admin_tab_list', 'parts' => [['kind' => 'list', 'type' => 'regions']]],
            ['name' => 'map', 'label' => 'settings_menu_map', 'parts' => [['kind' => 'settings', 'group' => 'map']]],
        ]],
        ['name' => 'simulators', 'label' => 'simulators_title', 'parts' => [['kind' => 'list', 'type' => 'simulators']]],
        // The services of the helpers, each a page of its own
        ['name' => 'services', 'label' => 'group_services', 'pages' => [
            ['name' => 'search', 'label' => 'settings_menu_search', 'parts' => [['kind' => 'settings', 'group' => 'search']]],
            ['name' => 'guide', 'label' => 'settings_menu_guide', 'parts' => [['kind' => 'settings', 'group' => 'guide']]],
            ['name' => 'economy', 'label' => 'settings_menu_economy', 'parts' => [['kind' => 'settings', 'group' => 'economy']]],
            ['name' => 'offline', 'label' => 'settings_menu_offline', 'parts' => [['kind' => 'settings', 'group' => 'offline']]],
            ['name' => 'assets', 'label' => 'settings_menu_assets', 'parts' => [['kind' => 'settings', 'group' => 'assets']]],
        ]],
        ['name' => 'shortcodes', 'label' => 'admin_shortcodes', 'parts' => [['kind' => 'shortcodes']]],
        ['name' => 'health', 'label' => 'admin_health', 'parts' => [['kind' => 'health']]],
    ];

    /**
     * The form of the settings a site has of its own, as any form of the contract (`x-form`): the bridge stores the values, under
     * the names it has for them. A default is the value really used when none is given; an example is an address as one writes
     * it (a site at example.org, the server of a grid at yourgrid.org).
     */
    private const SITE = [
        'title' => 'admin_settings',
        'submit' => 'action_save_changes',
        'saved' => 'settings_saved',
        'groups' => [
            ['name' => 'connection', 'label' => 'admin_connection'],
            ['name' => 'helpers', 'label' => 'site_helpers'],
            ['name' => 'avatars', 'label' => 'group_avatars'],
        ],
        'fields' => [
            [
                'group' => 'connection', 'name' => 'engine', 'type' => 'select', 'widget' => 'radio', 'label' => 'site_engine', 'required' => true,
                'options' => ['bundled' => 'site_engine_bundled', 'remote' => 'site_engine_remote'],
                'optionDescriptions' => ['bundled' => 'site_engine_bundled_help', 'remote' => 'site_engine_remote_help'],
            ],
            ['group' => 'connection', 'name' => 'loginUri', 'type' => 'string', 'label' => 'setting_login', 'example' => 'yourgrid.org:8002', 'condition' => ['engine' => ['bundled']]],
            [
                'group' => 'connection', 'name' => 'database', 'type' => 'connection-string', 'label' => 'site_database', 'condition' => ['engine' => ['bundled']],
                'fields' => [
                    ['name' => 'host', 'label' => 'db_host', 'type' => 'string', 'default' => 'localhost'],
                    ['name' => 'port', 'label' => 'db_port', 'type' => 'integer', 'default' => 3306],
                    ['name' => 'database', 'label' => 'db_name', 'type' => 'string'],
                    ['name' => 'user', 'label' => 'db_user', 'type' => 'string'],
                    ['name' => 'password', 'label' => 'db_password', 'type' => 'secret'],
                ],
            ],
            ['group' => 'connection', 'name' => 'apiUrl', 'type' => 'url', 'label' => 'site_api_url', 'description' => 'site_api_url_help', 'example' => 'https://yourgrid.org/api', 'condition' => ['engine' => ['remote']]],
            ['group' => 'connection', 'name' => 'apiKey', 'type' => 'secret', 'label' => 'site_api_key', 'description' => 'site_api_key_help', 'condition' => ['engine' => ['remote']]],
            ['group' => 'connection', 'name' => 'grid', 'type' => 'string', 'label' => 'site_grid', 'description' => 'site_grid_help'],
            ['group' => 'helpers', 'name' => 'helpersUrl', 'type' => 'url', 'label' => 'site_helpers_url', 'description' => 'site_helpers_url_help', 'example' => 'https://yourgrid.org/helpers'],
            ['group' => 'avatars', 'name' => 'adminLevel', 'type' => 'integer', 'label' => 'site_admin_level', 'description' => 'site_admin_level_help', 'default' => 100, 'minimum' => 1, 'maximum' => 250],
            ['group' => 'avatars', 'name' => 'sendMail', 'type' => 'boolean', 'widget' => 'switch', 'label' => 'site_send_mail', 'description' => 'site_send_mail_help', 'default' => true],
        ],
    ];

    /**
     * The admin as the contract has it.
     *
     * @return array{pages: list<array<string,mixed>>, site: array<string,mixed>}
     */
    public static function document(): array
    {
        return ['pages' => self::PAGES, 'site' => self::SITE];
    }
}
