<?php

declare(strict_types=1);

namespace W4OS\Engine\Api;

/**
 * The admin of a site, said once for every client (`x-admin` of the contract): the pages of its menu in their order, what each
 * shows, and the form of the settings a site has of its own. A client draws it its own way (a web bridge with its pages and
 * widgets, a command with its prompts); it decides none of this, so that a setting moved here moves everywhere.
 *
 *     Admin::document()['pages'];   // [{name, label, own?, parts?, children?}, ...]
 *     Admin::document()['site'];    // the form of the settings of a site: {title, submit, saved, groups, fields}
 *
 * The words, Olivier's: a page › its sections (its tabs) › its headings (inside a tab, a plain title over its fields).
 *
 * A page shows `parts`, has pages under it (`children`), or both; one without parts is a heading of the menu over its children.
 * Its children are its sections, tabs beside it (or entries of a menu, the client's own); among them, the page's own entry is named by `own`, its
 * list's name when it has none. A part is one thing the contract has, by its kind
 * (KINDS): the dashboard (its `notices` and its `cards`, CARDS, the same for every client); a list (`type`: the list of that type, its `x-list`); the form of a group of settings (`group`: its
 * `x-form` of /grids/{grid}/settings/<group>; `sections`: these groups of it only, in this order, each a heading of that tab); a group of the settings
 * of the site (`section`: the fields of that group of `site`); the settings of the bridge itself (`bridge`: what a client has of
 * its own, a WordPress plugin's accounts and their synchronization), in the one form of the site's parts of that page, one submit;
 * the health report; the shortcodes. A part of settings may have a `label`: the name of its section on that page, in place of the
 * one its form gives it. The labels are keys of the catalog. Who may see a part is said by what it shows (`x-access` of its
 * operation, `x-site` for the site's own).
 *
 * Every tab shows its headings the same way (`headings`: `titles`): each group of its parts (the groups of their forms) under a
 * plain title, in their order, all in the one tab; a group named as the tab itself (its label the tab's, the first one most often)
 * has no title of its own. Never a tab inside a tab. A tab may instead list its headings as links under the line of the tabs
 * (`headings`: `links` on the page); none does. A field `searchable` (the page of the site an address is) is chosen by typing a
 * part of the name of its choices, each choice shown with its address (pages may have one name), its empty choice said by the key
 * its `empty` names (value_none: None); a web address shows under it
 * the whole address it gives, as it is chosen, whatever its way.
 *
 * The layout: the grid in Grid (Grid Info, every address it announces chosen there, a link beside one whose service has more
 * settings on a page of its own; the connection; its Robust), the site's in Site, the avatars' own with the avatars (the
 * registration, several avatars for an email, the names forbidden, what the statistics leave out), the address of the helpers
 * with the services.
 */
final class Admin
{
    /** The kinds of parts. */
    public const KINDS = ['dashboard', 'list', 'settings', 'site', 'bridge', 'health', 'shortcodes'];

    /** What a card of the dashboard is: a block of the helpers, a count of a list, several counts of one, its first rows. */
    public const CARDS = ['block', 'count', 'counts', 'rows'];

    /** What a notice of the dashboard is about. */
    public const NOTICES = ['health'];

    /**
     * What every page of the admin shows above its content, in the place the site has for its notices: the notices an operation
     * gives now (each its `kind`, its `level`, and its text as any notice: `code`, `params`, `detail`).
     */
    public const NOTICES_OF_EVERY_PAGE = ['operation' => 'listNotices', 'method' => 'GET', 'path' => '/grids/{grid}/notices'];

    /**
     * The icons every page of the admin shares, by their names in Tabler Icons: the level of a row of the health (Health), and
     * the links and buttons of an item (view, edit, create the button above a list, more the menu of its other actions, unlock
     * the padlock of a locked setting, check the health checked again).
     */
    public const ICONS = [
        'health' => ['ok' => 'circle-check', 'error' => 'circle-x', 'warning' => 'alert-triangle', 'slow' => 'clock', 'unset' => 'circle-dashed', 'none' => 'point'],
        'actions' => ['view' => 'eye', 'edit' => 'pencil', 'create' => 'plus', 'more' => 'dots-vertical', 'unlock' => 'lock', 'check' => 'refresh'],
    ];

    /** The pages, in the order of the menu, each its icon by its name in Tabler Icons (a heading has none). */
    private const PAGES = [
        ['name' => 'dashboard', 'icon' => 'layout-dashboard', 'label' => 'dashboard_title', 'parts' => [[
            'kind' => 'dashboard',
            // What needs the manager, above the cards: how many issues the last health report found (its errors and its warnings
            // together), in one sentence with a link to its page, which has each of them (admin_health_issues_one, _other)
            'notices' => [['kind' => 'health', 'link' => 'admin_health_link']],
            // The cards, in their order: a block of the helpers; how many of a list its filter keeps, of all it has (`text`: both
            // numbers); the counts of a list, one by filter, each named as the value of its filter; the first rows of a list as
            // it sorts them
            'cards' => [
                ['kind' => 'block', 'block' => 'grid-info', 'title' => 'dashboard_grid_info'],
                ['kind' => 'block', 'block' => 'grid-status', 'title' => 'dashboard_grid_status'],
                ['kind' => 'count', 'type' => 'regions', 'title' => 'regions_title', 'filter' => ['status' => 'online'], 'text' => 'regions_online'],
                ['kind' => 'count', 'type' => 'simulators', 'title' => 'simulators_title', 'filter' => ['running' => 'yes'], 'text' => 'simulators_running'],
                ['kind' => 'counts', 'type' => 'avatars', 'title' => 'manage_title', 'filters' => [['online' => 'online'], ['status' => 'pending'], ['type' => 'model'], ['type' => 'service']]],
                ['kind' => 'rows', 'type' => 'avatars', 'title' => 'recent_avatars', 'rows' => 5],
            ],
        ]]],
        // The grid, the first page of settings: what it is called
        // The grid, the first page of settings: what it is and every address it announces (Grid Info, each chosen there); the
        // connection of the site to it and its Robust, a page of their own beside it
        ['name' => 'grid', 'icon' => 'world-cog', 'label' => 'settings_menu_grid', 'own' => 'group_grid_info', 'parts' => [['kind' => 'settings', 'group' => 'gridinfo']], 'children' => [
            // The connection to the grid: the site's, its Robust, the services of Robust the simulators call at an address of their own
            ['name' => 'connection', 'icon' => 'plug-connected', 'label' => 'admin_connection', 'parts' => [['kind' => 'site', 'section' => 'connection'], ['kind' => 'settings', 'group' => 'grid', 'sections' => ['robust', 'services']]]],
            // The addresses the login service gives the viewers, each service its own
            ['name' => 'login-service', 'icon' => 'login', 'label' => 'group_login_service', 'parts' => [['kind' => 'settings', 'group' => 'grid', 'sections' => ['login']]]],
        ]],
        ['name' => 'simulators', 'icon' => 'server', 'label' => 'simulators_title', 'parts' => [['kind' => 'list', 'type' => 'simulators']]],
        ['name' => 'regions', 'icon' => 'map', 'label' => 'regions_title', 'parts' => [['kind' => 'list', 'type' => 'regions']], 'children' => [
            ['name' => 'map', 'icon' => 'map-2', 'label' => 'settings_menu_map', 'parts' => [['kind' => 'settings', 'group' => 'map']]],
        ]],
        // The avatars, and their own settings
        ['name' => 'avatars', 'icon' => 'users', 'label' => 'manage_title', 'parts' => [['kind' => 'list', 'type' => 'avatars']], 'children' => [
            ['name' => 'models', 'icon' => 'shirt', 'label' => 'settings_models', 'parts' => [['kind' => 'settings', 'group' => 'models']]],
            ['name' => 'posts', 'icon' => 'message-circle', 'label' => 'flux_menu', 'parts' => [['kind' => 'list', 'type' => 'posts']]],
            ['name' => 'settings', 'icon' => 'user-cog', 'label' => 'admin_settings', 'parts' => [['kind' => 'settings', 'group' => 'avatars']]],
        ]],
        // The services of the helpers: their address first, then each of them
        ['name' => 'services', 'label' => 'group_services', 'children' => [
            ['name' => 'helpers', 'icon' => 'apps', 'label' => 'site_helpers', 'parts' => [['kind' => 'site', 'section' => 'helpers']]],
            ['name' => 'search', 'icon' => 'search', 'label' => 'settings_menu_search', 'parts' => [['kind' => 'settings', 'group' => 'search']]],
            ['name' => 'guide', 'icon' => 'map-pin', 'label' => 'settings_menu_guide', 'parts' => [['kind' => 'settings', 'group' => 'guide']]],
            ['name' => 'webmap', 'icon' => 'map-search', 'label' => 'settings_menu_map', 'parts' => [['kind' => 'settings', 'group' => 'webmap']]],
            ['name' => 'splash', 'icon' => 'app-window', 'label' => 'settings_splash', 'parts' => [['kind' => 'settings', 'group' => 'splash']]],
            ['name' => 'economy', 'icon' => 'coin', 'label' => 'settings_menu_economy', 'parts' => [['kind' => 'settings', 'group' => 'economy']]],
            ['name' => 'offline', 'icon' => 'mail', 'label' => 'settings_menu_offline', 'parts' => [['kind' => 'settings', 'group' => 'offline']]],
            ['name' => 'assets', 'icon' => 'photo', 'label' => 'settings_menu_assets', 'parts' => [['kind' => 'settings', 'group' => 'assets']]],
        ]],
        // What belongs to the site itself: its settings (its pages of the avatars, its emails); a client adds its own pages under it
        // (its appearance, its pages)
        // Its settings named as its own page (no section of their own: they are the site's, not the avatars'); the bridge's own (a
        // WordPress plugin's accounts) a page beside them, which a client names after its platform
        ['name' => 'site', 'icon' => 'world-www', 'label' => 'admin_site', 'own' => 'admin_settings', 'parts' => [['kind' => 'site', 'section' => 'avatars', 'label' => 'admin_settings']], 'children' => [
            ['name' => 'platform', 'icon' => 'settings', 'label' => 'admin_platform', 'parts' => [['kind' => 'bridge']]],
            // How the links to the places of the grid are written on the site: a setting of the site, kept with the ones of the grid
            ['name' => 'links', 'icon' => 'link', 'label' => 'group_links', 'parts' => [['kind' => 'settings', 'group' => 'grid', 'sections' => ['links']]]],
            ['name' => 'shortcodes', 'icon' => 'code', 'label' => 'admin_shortcodes', 'parts' => [['kind' => 'site', 'section' => 'shortcodes'], ['kind' => 'shortcodes']]],
        ]],
        ['name' => 'health', 'icon' => 'heartbeat', 'label' => 'admin_health', 'parts' => [['kind' => 'health']]],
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
            ['name' => 'shortcodes', 'label' => 'admin_shortcodes'],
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
            // Where a visitor signs in: a page of the site, chosen with the chooser of the site; none chosen, the page of its profiles
            ['group' => 'avatars', 'name' => 'loginPage', 'type' => 'page', 'searchable' => true, 'empty' => 'value_none', 'purpose' => 'login', 'override' => ['label' => 'web_address_override', 'default' => true], 'label' => 'site_login_page', 'description' => 'site_login_page_help', 'default' => 'profile'],
            // A level of OpenSimulator, never one in between: the setting opens the admin, each page still asks its own level
            // The page a visitor agrees to before registering (the terms of the site, x-account register `site: terms`); none: no terms
            ['group' => 'avatars', 'name' => 'termsPage', 'type' => 'page', 'searchable' => true, 'empty' => 'value_none', 'label' => 'site_terms_page', 'description' => 'site_terms_page_help'],
            ['group' => 'avatars', 'name' => 'adminLevel', 'type' => 'select', 'label' => 'site_admin_level', 'description' => 'site_admin_level_help', 'default' => '100',
                // Avatar::ROLES by their level, each the key of its role (Catalog::roleKey())
                'options' => ['0' => 'role_resident', '1' => 'role_god_like', '100' => 'role_customer_service', '150' => 'role_liaison', '200' => 'role_god', '250' => 'role_maintenance']],
            // Whether an email is confirmed by the link mailed to it: a registration, a new email of one's own (pages.mine `sends`)
            ['group' => 'avatars', 'name' => 'confirmEmail', 'type' => 'boolean', 'widget' => 'switch', 'label' => 'site_confirm_email', 'description' => 'site_confirm_email_help', 'default' => true],
            ['group' => 'avatars', 'name' => 'sendMail', 'type' => 'boolean', 'widget' => 'switch', 'label' => 'site_send_mail', 'description' => 'site_send_mail_help', 'default' => true],
            // The grids an avatar may come from, a few named each day by the visit from another grid ([hypergrid-visit]); 0: all of them
            ['group' => 'shortcodes', 'name' => 'hypergridExamples', 'type' => 'string', 'multiple' => true, 'label' => 'site_hypergrid_examples', 'description' => 'site_hypergrid_examples_help',
                'default' => ['Wolf Territories', 'Groovy Verse', 'GBG World', 'Alternate Metaverse', 'DigiWorldz', 'New Life Italy', 'Neverworld', "Darkheart's Playground", 'Cave Grid', 'Kitely']],
            ['group' => 'shortcodes', 'name' => 'hypergridCount', 'type' => 'integer', 'label' => 'site_hypergrid_count', 'description' => 'site_hypergrid_count_help', 'default' => 3, 'minimum' => 0],
        ],
    ];

    /**
     * The admin as the contract has it.
     *
     * @return array{pages: list<array<string,mixed>>, site: array<string,mixed>, icons: array<string,array<string,string>>}
     */
    public static function document(): array
    {
        return ['pages' => self::PAGES, 'headings' => 'titles', 'site' => self::SITE, 'notices' => self::NOTICES_OF_EVERY_PAGE, 'icons' => self::ICONS];
    }
}
