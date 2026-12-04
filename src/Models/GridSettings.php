<?php

declare(strict_types=1);

namespace W4OS\Engine\Models;

use W4OS\Engine\Provisioning\MapRenderer;
use W4OS\Engine\Config\ConfigReader;
use W4OS\Engine\Config\GridConfig;
use W4OS\Engine\Config\IniEditor;
use W4OS\Engine\Config\Settings;
use W4OS\Engine\Exceptions\InvalidValue;
use W4OS\Engine\Exceptions\NotFound;
use W4OS\Engine\Hypergrid\Destination;
use W4OS\Engine\Provisioning\Web\HelpersConfig;
use W4OS\Engine\Provisioning\Web\SitePages;
use W4OS\Engine\Text\Notice;
use W4OS\Engine\Text\Uuid;

/**
 * The settings of a grid a site shows and changes, by page, each a form (`x-form` of the contract): the settings of the registry
 * (Settings) whose `admin` is that page, in their order, in the standard field format, by their clean name. A setting is written in
 * the file of the grid that says it already (Robust, OpenSim.ini, Helpers.ini, MoneyServer.ini, in the order the grid reads them),
 * else in the file of its instance; for a grid without files here, in the settings the application keeps (SettingsStore); what a site sends is checked against its field. What the options of the grid set is shown, not
 * changed here (`readOnly`); a secret is never given back (Settings::MASK when it is set), and the mask sent back keeps it.
 *
 *     $settings = new GridSettings($grid);
 *     $settings->read('models');                        // ['match' => 'any', 'pattern' => 'Default', 'list' => []]
 *     $settings->write('models', ['match' => 'uuid', 'list' => ['<uuid>']]);
 *
 * Pages: `models` (the rule of the avatar models, the keys of w4os), `economy`, `search`, `guide`, `offline`, `assets` (the pages
 * of the services of w4os-wp).
 */
final class GridSettings
{
    /**
     * The pages, their title, their short label in a menu (`menu`), their help (`description`: the keys of its points, in order) and the list a form shows of what its
     * settings pick (`preview`: its title, what it says when empty, the list, the fields given as its filters). The words are those
     * of w4os-wp, with its translations.
     */
    private const PAGES = [
        // The ways to reach its Robust in one place: its address, its database, its console
        'grid' => [
            'title' => 'settings_grid',
            'menu' => 'settings_menu_grid',
            'groups' => [['name' => 'robust', 'label' => 'group_robust'], ['name' => 'services', 'label' => 'group_grid_services'], ['name' => 'login', 'label' => 'group_login_service', 'description' => 'login_service_help'], ['name' => 'links', 'label' => 'group_links']],
        ],
        'models' => [
            'title' => 'settings_models',
            'menu' => 'settings_models',
            'description' => ['models_help_choice', 'models_help_create', 'models_help_not_users', 'models_help_outfit', 'models_help_rule'],
            'preview' => ['label' => 'models_preview', 'empty' => 'models_none', 'path' => '/grids/{grid}/avatar-models', 'filters' => ['match', 'pattern', 'list']],
        ],
        'avatars' => ['title' => 'settings_avatars', 'menu' => 'settings_avatars'],
        // A page of a service says what it is in one sentence (`intro`, at its top); the points of its help (`description`) are
        // for the side of the page
        'economy' => ['title' => 'settings_economy', 'menu' => 'settings_menu_economy', 'intro' => 'economy_help_helpers', 'description' => ['economy_help_scripts', 'economy_help_module', 'economy_help_modules', 'economy_help_binaries']],
        'search' => ['title' => 'settings_search', 'menu' => 'settings_menu_search', 'intro' => 'search_intro', 'description' => ['search_help_local', 'search_help_external', 'search_help_both', 'search_help_module', 'search_help_binary']],
        // The format of its source is told with its example (examples())
        'guide' => ['title' => 'settings_guide', 'menu' => 'settings_menu_guide', 'intro' => 'guide_help_feature', 'description' => ['guide_help_places']],
        'offline' => ['title' => 'settings_offline', 'menu' => 'settings_menu_offline', 'intro' => 'offline_intro', 'description' => ['provide_offline_help', 'provide_offline_help_core']],
        'assets' => ['title' => 'settings_assets', 'menu' => 'settings_menu_assets', 'intro' => 'provide_assets_help'],
        // The splash page: the one a viewer shows with its login form, a page for people as the search and the guide
        'splash' => ['title' => 'settings_splash', 'menu' => 'settings_splash', 'intro' => 'setting_welcome_help'],
        // What the grid announces to the viewers (their grid manager), each address set here or on a page of its own
        'gridinfo' => ['title' => 'group_grid_info', 'menu' => 'group_grid_info', 'intro' => 'grid_info_intro'],
        // How the simulators draw the map, in the menu of the regions of a site (`parent`)
        'map' => ['title' => 'settings_map', 'menu' => 'settings_menu_map', 'parent' => 'regions'],
        // The web map of the site, among the services
        'webmap' => ['title' => 'settings_web_map', 'menu' => 'settings_menu_map', 'intro' => 'web_map_intro'],
    ];

    /**
     * The pages of the services of the helpers, as w4os-wp has them: what Provide is the address of (the setting, the service of the
     * helpers it is), its label and help, the block a page of the site shows when the site handles it, and whether the address is
     * a prefix (`prefix`: the economy, currency.php and landtool.php fixed under it), what the path is under (`base`: the site, or
     * the helpers for what the viewers and the simulators call) and the setting that keeps the address of another server
     * (`external`), so that it is not lost when Provide is switched. `ways`: the address is given as the one of a page for
     * people is (a `web-address` field in place of Provide and its path: the destination guide, the web assets): the helpers at a
     * path under their base, a page of the site where it has one, the whole address of another server.
     */
    private const PROVIDE = [
        'economy' => ['setting' => 'economyUrl', 'service' => 'currency', 'label' => 'provide_economy', 'prefix' => true, 'url' => 'economy_helper_uri'],
        'search' => ['setting' => 'searchUrl', 'service' => 'query', 'base' => 'helpers', 'external' => 'searchExternalUrl', 'label' => 'provide_search', 'after' => 'searchDatabase', 'url' => 'search_engine_url', 'help' => ['search_url_help_viewer']],
        'guide' => ['setting' => 'destinationGuide', 'service' => 'guide', 'label' => 'provide_guide', 'block' => 'destination_guide', 'after' => 'guideSource', 'url' => 'guide_url', 'ways' => ['helpers', 'page', 'url']],
        'offline' => ['setting' => 'offlineMessageUrl', 'service' => 'offline', 'base' => 'helpers', 'label' => 'provide_offline', 'after' => 'offlineModule', 'url' => 'offline_helper'],
        // A tool of its own, not a page of the site: anywhere under the site, routed apart to the engine
        'assets' => ['setting' => 'assetsUrl', 'service' => 'assets', 'label' => 'provide_assets', 'url' => 'assets_url', 'help' => ['assets_path_help'], 'urlHelp' => ['assets_external_help'], 'example' => 'https://example.org/assets', 'required' => true, 'ways' => ['helpers', 'url']],
    ];

    /**
     * The settings that are the address of a page of the grid for people (a page of SitePages), set in three ways: a page of the
     * site, the helpers and a path under their base, the whole address of another server (`web-address`).
     */
    private const WEB_PAGES = ['webProfileUrl' => 'profile', 'welcomePage' => 'welcome', 'webSearchUrl' => 'search', 'registerPage' => 'register',
        'aboutPage' => 'about', 'helpPage' => 'help', 'passwordPage' => 'password', 'gridStatusPage' => 'status', 'destinationGuide' => 'guide'];

    /** The pages a site may also put in place of the ones of its platform (its registration, its lost password, its profiles). */
    public const OVERRIDABLE = ['register', 'password', 'profile'];

    /** The label of each way of the address of a page. */
    private const WAYS = ['page' => 'web_address_page', 'helpers' => 'web_address_helpers', 'url' => 'web_address_url'];

    /** The tip of a field, under its label where the label is not enough: a few words, the details being its description. */
    private const TIPS = [
        'models' => ['match' => 'tip_models_match', 'pattern' => 'tip_models_pattern'],
        'economy' => [
            'path' => 'tip_economy_url', 'economyUrl' => 'tip_economy_url',
            'gloebitEnvironment' => 'tip_gloebit_environment', 'gloebitKey' => 'tip_gloebit_keys',
            'gloebitSecret' => 'tip_gloebit_keys',
            'podexMessage' => 'tip_podex_message', 'podexUrl' => 'tip_podex_url',
        ],
        'search' => [
            'path' => 'tip_search_url', 'searchExternalUrl' => 'tip_search_url',
        ],
        'offline' => ['path' => 'tip_offline_url', 'offlineMessageUrl' => 'tip_offline_url'],
    ];

    /** The fields of a page in the order w4os-wp shows them, the address of the service and Provide aside. */
    private const ORDER = [
        'economy' => ['economyModule', 'currencySymbol', 'moneyDatabase', 'moneyBanker', 'gloebitEnvironment', 'gloebitKey', 'gloebitSecret', 'gloebitOwnerName', 'gloebitOwnerEmail', 'gloebitDatabase', 'currencyRate', 'moneyScriptKey', 'podexMessage', 'podexUrl'],
        'search' => ['searchDatabase', 'webSearchUrl', 'eventsUrl'],
        'splash' => ['welcomePage', 'splashBlocks'],
        'guide' => ['destinationGuide', 'guideSource'],
        'avatars' => ['registration', 'registerPage', 'allowMultipleAvatars', 'reservedNames', 'excludeFromStats'],
        'map' => ['mapImageModule', 'textureOnMapTile', 'drawPrimOnMapTile', 'texturePrims', 'renderMeshes', 'maptileRefresh'],
        'grid' => ['gridServerUri', 'database', 'consoleUser', 'consolePass', 'consolePort', 'assetServerUri', 'profileServiceUrl', 'srvHomeUri', 'srvInventoryServerUri', 'srvAssetServerUri', 'srvProfileServerUri', 'srvFriendsServerUri', 'srvImServerUri', 'srvGroupsServerUri', 'linkFormatBrowser', 'linkFormatViewer'],
    ];

    /**
     * What w4os-wp shows of a field on a page that its setting does not say (its label there, its help in points,
     * what it requires, when it is shown), and the notes it shows (`note`: a text, no value), by page and field.
     */
    private const SHOWN_AS = [
        // The registration page, while the grid takes new avatars: empty, the site shows the registration where its profiles are
        'avatars' => ['registerPage' => ['condition' => ['registration' => ['open']], 'description' => ['setting_register_default']]],
        // What the splash page is is said by its page, which names its field; its blocks are the ones of the page of the helpers
        'splash' => ['welcomePage' => ['label' => 'settings_splash', 'description' => []], 'splashBlocks' => ['condition' => ['welcomePage.way' => ['helpers']]]],
        'grid' => [
            'gridServerUri' => ['group' => 'robust', 'label' => 'setting_robust_uri', 'description' => 'setting_robust_uri_help'],
            'database' => ['group' => 'robust', 'label' => 'setting_robust_database'],
            'consoleUser' => ['group' => 'robust'],
            'consolePass' => ['group' => 'robust'],
            'consolePort' => ['group' => 'robust'],
            // The services that may be in Robust instances of their own
            'assetServerUri' => ['group' => 'services', 'label' => 'setting_assets_service_uri', 'description' => ['uri_default_robust']],
            'profileServiceUrl' => ['group' => 'services', 'label' => 'setting_profile_service_uri', 'description' => ['uri_default_login']],
            // The addresses the login gives the viewers, each its service where it runs apart, else the login URI: said once by their group
            'srvHomeUri' => ['group' => 'login', 'description' => []],
            'srvInventoryServerUri' => ['group' => 'login', 'description' => []],
            'srvAssetServerUri' => ['group' => 'login', 'description' => []],
            'srvProfileServerUri' => ['group' => 'login', 'description' => []],
            'srvFriendsServerUri' => ['group' => 'login', 'description' => []],
            'srvImServerUri' => ['group' => 'login', 'description' => []],
            'srvGroupsServerUri' => ['group' => 'login', 'description' => []],
            'linkFormatBrowser' => ['group' => 'links'],
            'linkFormatViewer' => ['group' => 'links'],
        ],
        'gridinfo' => [
            'webProfileUrl' => ['label' => 'setting_profile_page', 'description' => ['web_profile_tags_help']],
            'registerPage' => ['description' => ['setting_register_default']],
            // A feed a platform has of its own (its posts) offered as its source, as a page of its own is
            'gridStatusRss' => ['purpose' => 'status_feed'],
            'webSearchUrl' => ['label' => 'web_search_url', 'description' => ['web_search_help'], 'example' => Grid::SHARED_WEB_SEARCH],
            'welcomePage' => ['label' => 'settings_splash'],
        ],
        'economy' => [
            'currencyRate' => ['condition' => ['economyModule' => ['BetaGridLikeMoneyModule', 'DTLNSLMoneyModule', 'Podex']]],
            'gloebitConfiguration' => ['note' => true, 'after' => 'currencyRate', 'label' => 'gloebit_configuration', 'description' => ['gloebit_help_crash', 'gloebit_help_linux', 'gloebit_help_register', 'gloebit_help_config', 'gloebit_help_dll'], 'condition' => ['economyModule' => ['Gloebit']]],
            'moneyScriptKey' => ['label' => 'money_script_access_key', 'description' => ['money_script_access_key_help']],
            // A money server can create money: offered as a convenience, not as a recommendation
            'moneyServerWarning' => ['note' => true, 'after' => 'economyModule', 'label' => 'money_server_warning_title', 'description' => ['money_server_warning'], 'condition' => ['economyModule' => ['DTLNSLMoneyModule', 'Podex']]],
            'moneyBanker' => ['description' => ['money_banker_help', 'money_banker_podex_help']],
            'gloebitOwnerName' => ['description' => ['gloebit_banker_help']],
            'currencySymbol' => ['description' => ['currency_symbol_help']],
            'moneyDatabase' => ['description' => ['db_default_main']],
            'gloebitDatabase' => ['description' => ['db_default_simulator']],
        ],
        'search' => [
            // Whatever Provide: the page the viewers open is not the engine the simulators call. The one of 2do.directory is
            // suggested, and written when the page is saved without one while the search is not provided (written())
            'searchDatabase' => ['description' => ['db_default_main']],
            'eventsUrl' => ['description' => ['events_help_fetch']],
        ],
        'guide' => [
            'guideSource' => ['description' => ['guide_source_help_where', 'guide_source_help_name']],
        ],
        'offline' => [
            'mailSender' => ['required' => true],
            'offlineDatabase' => ['description' => ['db_default_main']],
        ],
    ];
    /** The type of a field of the standard format, by type of setting. */
    private const FIELD_TYPES = [
        'text' => 'string',
        'hostname' => 'string',
        // host:port, as a viewer takes it
        'login-uri' => 'string',
        'float' => 'number',
        'bool' => 'boolean',
        'password' => 'secret',
    ];

    /** What a field says of its setting, beside its name and its type. */
    private const SHOWN = ['label', 'options', 'choices', 'widget', 'default', 'example', 'placeholder', 'condition', 'multiple', 'description', 'readOnly', 'required', 'fallback'];

    /** The roles of the files of the grid, in the order it reads a setting from them (GridConfig::find()). */
    private const FILES = ['Robust', 'OpenSim', 'Helpers', 'MoneyServer'];

    public function __construct(private readonly Grid $grid) {}

    /** What a page of settings is, for the contract. */
    public static function description(string $page): string
    {
        return match ($page) {
            'models' => 'The rule the avatar models are picked by (`[Models]`, the keys of w4os): `match` first (the first name is the pattern), last (the last name), any (either), uuid (the list); `pattern`, the name; `list`, the UUIDs of the models for uuid. The models it picks are the list of `/grids/{grid}/avatar-models`.',
            'grid' => 'What the grid is (its login URI, its name, its nick), the ways to reach its Robust in one place (its address, the private one of the services, its database, its remote console: `[Network]` of Robust), the services that may be in Robust instances of their own (the assets, the profiles: null, Use default, the address of Robust, the login URI), the web page of a profile, and what the numbers of the grid leave out (`excludeFromStats`: models, nomail, the accounts without email, hypergrid, the visitors of other grids; the models and nomail by default, as w4os-wp).',
            'avatars' => 'Whether the grid takes new avatars (`registration`: open, the default, or closed: the grid announces no registration page, `register` of `[GridInfoService]` taken off and kept, given back when it opens again, none when it had none; Robust restarts to say it), and what is checked when an avatar is made (`[Avatars]` of Helpers.ini): `allowMultipleAvatars`, more than one avatar for an email (true by default; false refuses a new avatar whose email an avatar has, `email-taken`); `reservedNames`, the names no new avatar may have as its first or last name (`name-reserved`): the list the grid set and no other, else Default, Test, Admin and each word of the name of the grid, which is then its value.',
            'economy' => 'The economy of the grid, as w4os-wp has it: the address of its helpers (`economy` of `[GridInfoService]`), its module chosen as w4os-wp chooses its provider (the free economy, the generic money server, Gloebit and its settings, or Podex: the generic money server, `[Helpers] CurrencyProvider = podex`), its database, the key of the money server, the rate and the settings of Podex the helpers use.',
            'search' => 'The search of the grid, as w4os-wp has it: what the simulators call and where they register (set by the options of the grid), the database of the search, the calendar of the events.',
            'guide' => 'The destinations guide of the grid, as w4os-wp has it: its address (`DestinationGuide` of `[LoginService]`) and its source (`GuideSource` of `[Helpers]`).',
            'offline' => 'The offline messages of the grid: kept or not (`offline`, on by default: none is the module None), then the version, V2 kept by Robust (the default), or V1 kept by the helpers, which forward them by mail; for V1, provided (the helpers of the site serve it and keep the messages in their database, the sender of their mails) or the address of another service.',
            'assets' => 'The web assets server of the grid (`AssetsURL` of `[Helpers]`): set when it is not the one of the helpers, as when this machine does not read JPEG 2000.',
            'gridinfo' => 'What the grid is (its login URI, its name, its nickname, its welcome message) and every address it announces to the viewers at get_grid_info (their grid manager), in the order of its `[GridInfoService]`, each chosen here as a page of the site, the page of the helpers or the address of another server: its splash page, its web site (`aboutPage`, the site by default, written with the first change of this page), its registration, its help, its password recovery, its status page and feed, its profiles, its web search. Beside an address whose service has more settings on a page of its own, that page (`settings`: its part, its title); the page of the service shows the address read only, with a link back (`place`). The economy and the destination guide are what their pages provide: read only here, with where they are chosen (`place`).',
            'splash' => 'The splash page of the grid, the one a viewer shows with its login form: its address (`welcome` of `[GridInfoService]`), given as a page of the site, the page of the helpers or the address of another server; and the blocks the page of the helpers shows (`SplashBlocks` of `[Helpers]`: logo, grid-status, grid-info, popular-places, motd; all of them by default).',
            'map' => 'How the simulators draw the tiles of the map (`[Map]` of the OpenSim.ini of the grid): the simple map (MapImageModule, the default), or the regions in 3D (Warp3DImageModule) with the textures of their terrain, their objects, the textures of the objects and the meshes; how often a running region draws its tile again (`maptileRefresh`, seconds, 0: at its start). The 3D map is only taken where the simulators can write its tiles (their core reads MapTilesDirectory, written with it, or they run from a folder of their own); `meta.notices` says why it cannot (`map-package`: the package of the core, `map-core`: a newer OpenSimulator, `map-folder`: the folder of the tiles), and choosing it there is refused.',
            'webmap' => 'The web map of the site (`[WebMap]` of the helpers): the region it opens on (`mapCenter`, its UUID; empty, the default region of the grid, else the middle of the grid), chosen among the regions of the grid that `meta.choices` gives.',
            default => '',
        };
    }

    /** @return list<string> the pages of settings */
    public static function groups(): array
    {
        return array_keys(self::PAGES);
    }

    /**
     * The form of a page, as the contract gives it (`x-form`): its title, its label in a menu, its fields without where they are kept,
     * its submit, the message once it is saved.
     *
     * @return array{title:string,fields:list<array<string,mixed>>,submit:string,description?:list<string>,preview?:array<string,mixed>}
     */
    public static function form(string $page): array
    {
        $fields = array_map(
            static fn(array $entry): array => ['name' => $entry['name'], 'type' => self::fieldType($entry)]
                + array_intersect_key(array_filter($entry, static fn(mixed $value): bool => $value !== null && $value !== '' && $value !== []), array_flip(self::SHOWN))
                + (($codec = Settings::type($entry['type'])) !== null ? ['fields' => $codec->fields()] : []),
            self::entries($page),
        );
        if (isset(self::PROVIDE[$page])) {
            $fields = self::provided($page, $fields);
            $page === 'offline' && ($fields = self::offlineFields($fields));
        } else {
            // What the page shows of them, in its order
            $fields = array_map(static fn(array $field): array => (self::SHOWN_AS[$page][$field['name']] ?? []) + $field, $fields);
            // A help its page says already: none on the field
            $fields = array_map(static fn(array $field): array => ($field['description'] ?? null) === [] ? array_diff_key($field, ['description' => 1]) : $field, $fields);
            $order = array_flip(self::ORDER[$page] ?? []);
            usort($fields, static fn(array $one, array $two): int => ($order[$one['name']] ?? PHP_INT_MAX) <=> ($order[$two['name']] ?? PHP_INT_MAX));
        }
        // The tip under the label, where the label is not enough
        $fields = array_map(static fn(array $field): array => isset(self::TIPS[$page][$field['name']]) ? ['tip' => self::TIPS[$page][$field['name']]] + $field : $field, $fields);
        // The address of a page for people: its ways, the path the helpers have for it, the tag that follows it
        $fields = array_map(static fn(array $field): array => isset(self::WEB_PAGES[$field['name']]) ? self::webAddress($field) : $field, $fields);
        $page === 'gridinfo' && ($fields = self::gridInfoFields($fields));
        // The address its other settings are for, chosen in the grid info: its value only (the whole address it gives); where it is
        // set said in a sentence (the grid info is a page of everything, no page of its own)
        foreach (self::CHOSEN_IN_GRID_INFO[$page] ?? [] as $name) {
            $entry = (array) Settings::named($name);
            $field = ['type' => 'value', 'description' => ['value_set_on']] + array_diff_key(self::webAddress(['name' => $name, 'type' => 'url', 'label' => $entry['label'], 'readOnly' => true] + (isset(self::TIPS[$page][$name]) ? ['tip' => self::TIPS[$page][$name]] : [])
                + array_diff_key(self::SHOWN_AS[$page][$name] ?? [], ['always' => 1]) + (($place = self::place($entry)) === null ? [] : ['place' => $place])), array_flip(['type', 'ways', 'defaultWay', 'searchable', 'empty', 'override', 'purpose', 'tags']));
            // Where its page has it: before the field after it there, else after the one before it, else last
            $order = self::ORDER[$page] ?? [];
            $names = array_column($fields, 'name');
            $index = array_search($name, $order, true);
            $next = $index === false ? false : array_search($order[$index + 1] ?? '', $names, true);
            $previous = $index === false || $index === 0 ? false : array_search($order[$index - 1], $names, true);
            array_splice($fields, $next !== false ? $next : ($previous !== false ? $previous + 1 : count($fields)), 0, [$field]);
        }

        return ['title' => self::PAGES[$page]['title'], 'menu' => self::PAGES[$page]['menu'], 'fields' => $fields, 'submit' => 'action_save_changes', 'saved' => 'settings_saved']
            + array_intersect_key(self::PAGES[$page], ['intro' => 1, 'description' => 1, 'preview' => 1, 'groups' => 1, 'parent' => 1]);
    }

    /**
     * The field of the address of a page of the grid for people: its type, the ways it is given in (each its label), the path
     * the helpers have for it, and for a profile the tag that follows it, which the engine adds, among the tags it may have.
     *
     * @param array<string,mixed> $field
     * @return array<string,mixed>
     */
    private static function webAddress(array $field): array
    {
        $page = self::WEB_PAGES[$field['name']];
        $suffix = SitePages::PAGES[$page]['suffix'] ?? null;

        // A page the helpers have none of (the registration) has no path of theirs
        // The ways in the order they are offered: the helpers first where they have the page, the way a form offers for an
        // address the grid says nothing of (`defaultWay`); none of the others is a default
        // Its pages of the site chosen by typing a part of their name (`searchable`), its final address shown as it is chosen; what it
        // is for (`purpose`: a bridge offers its platform's own page of it, web_address_native); the pages a site may also put in
        // place of its platform's own (`override`: a box beside, the site's, on by default)
        return ['type' => 'web-address', 'searchable' => true, 'empty' => 'value_none', 'purpose' => $page]
            + (in_array($page, self::OVERRIDABLE, true) ? ['override' => ['label' => 'web_address_override', 'default' => true]] : [])
            + ['ways' => array_intersect_key(array_replace(array_flip(SitePages::ways($page)), self::WAYS), array_flip(SitePages::ways($page)))]
            + (SitePages::helpersPath($page) === '' ? [] : ['helpersPath' => SitePages::helpersPath($page), 'defaultWay' => 'helpers'])
            + ($suffix === null ? [] : ['suffix' => $suffix, 'tags' => [$suffix]]) + $field;
    }

    /**
     * The grid info: what the grid is (its login, its name, its nickname, its welcome), then every address it announces to the
     * viewers in the order of its [GridInfoService], and the destination guide it gives at login. Each address is chosen here;
     * beside one whose service has more settings on a page of its own, that page (`settings`: its part, its title). The economy
     * and the guide are what their pages provide (Provide): shown here read only, with where they are chosen (`place`).
     *
     * @param list<array<string,mixed>> $own
     * @return list<array<string,mixed>>
     */
    private static function gridInfoFields(array $own): array
    {
        $own = array_column($own, null, 'name');
        $fields = [];
        foreach (['loginUri', 'gridName', 'gridNick', 'welcomeMessage'] as $name) {
            isset($own[$name]) && ($fields[] = $own[$name]);
        }
        foreach ([...self::announced(), Settings::named('destinationGuide')] as $entry) {
            $name = (string) ($entry['name'] ?? '');
            if ($name === 'loginUri') {
                continue;
            }
            $page = self::SETTINGS_OF[$name] ?? null;
            $fields[] = isset($own[$name])
                ? $own[$name] + ($page === null ? [] : ['settings' => ['part' => ['kind' => 'settings', 'group' => $page], 'title' => self::PAGES[$page]['title']]])
                : ['name' => $name, 'type' => 'value', 'label' => $entry['label'], 'readOnly' => true] + (($place = self::place($entry)) === null ? [] : ['place' => $place]);
        }

        return $fields;
    }

    /** The addresses chosen in the grid info whose service has more settings on a page of its own: that page. */
    private const SETTINGS_OF = ['welcomePage' => 'splash', 'registerPage' => 'avatars', 'webSearchUrl' => 'search', 'destinationGuide' => 'guide'];

    /**
     * The addresses a page of a service shows read only, chosen in the grid info (its link back there): the address its other
     * settings are for (the blocks of the splash page, the registration).
     */
    private const CHOSEN_IN_GRID_INFO = ['splash' => ['welcomePage'], 'avatars' => ['registerPage'], 'search' => ['webSearchUrl'], 'guide' => ['destinationGuide']];

    /**
     * The settings the viewers, the friends and the other grids know a grid by: locked as soon as they have a value, changed only by a
     * request that unlocks them (`unlock`, their names); empty, plain fields.
     */
    public const LOCKED = ['gridinfo' => ['loginUri', 'gridName', 'gridNick']];

    /**
     * The addresses a grid announces to the viewers (the ones of [GridInfoService] that are addresses, its hypergrid services aside).
     *
     * @return list<array<string,mixed>>
     */
    private static function announced(): array
    {
        return array_values(array_filter(Settings::entries(), static fn(array $entry): bool => $entry['section'] === 'GridInfoService'
            && in_array($entry['type'], ['url', 'login-uri'], true) && empty($entry['hypergrid'])));
    }

    /**
     * Where a setting of the registry is changed in the admin: the part that shows it, as `x-admin` has them (the form of its
     * page, and for the form of the grid its section), and its field there when it has one; null for a setting no form has.
     *
     * @param array<string,mixed> $entry a setting of the registry (Settings::entries())
     * @return ?array{part: array<string,mixed>, field?: string}
     */
    public static function place(array $entry): ?array
    {
        $page = $entry['admin'] ?? null;
        // No page of its own: the one of the setting of the same service (the search the viewers get at login, with the search)
        if ($page === null && is_string($entry['service'] ?? null)) {
            foreach (Settings::entries() as $other) {
                if (($other['service'] ?? null) === $entry['service'] && isset($other['admin'])) {
                    $page = $other['admin'];
                    break;
                }
            }
        }
        if (!is_string($page) || !isset(self::PAGES[$page])) {
            return null;
        }
        $fields = array_column((self::$forms[$page] ??= self::form($page))['fields'], null, 'name');
        $name = (string) ($entry['name'] ?? '');
        // Its own field, else the path the page gives the address it provides
        $field = match (true) {
            isset($fields[$name]) => $name,
            (self::PROVIDE[$page]['setting'] ?? null) === $name && isset($fields['path']) => 'path',
            default => null,
        };

        return ['part' => ['kind' => 'settings', 'group' => $page] + ($field !== null && isset($fields[$field]['group']) ? ['sections' => [$fields[$field]['group']]] : [])]
            + ($field === null ? [] : ['field' => $field]) + ['title' => self::PAGES[$page]['title']];
    }

    /** @var array<string,array<string,mixed>> the forms of the pages, made once */
    private static array $forms = [];

    /**
     * The settings of a page, as the grid says them, else their defaults; a secret masked. The address of a page for people is its
     * way, its address and its path (SitePages::way()); so is the one of a service given in ways (serviceWay()).
     *
     * @return array<string,mixed>
     */
    public function read(string $page, bool $provide = true): array
    {
        $values = $this->values($page, $provide);
        foreach (self::CHOSEN_IN_GRID_INFO[$page] ?? [] as $name) {
            $values[$name] = self::value((array) Settings::named($name), $this->config());
        }
        // The registration page the site declared, announced while none is set: not set (nobody chose it)
        in_array($page, ['avatars', 'gridinfo'], true) && is_string($values['registerPage'] ?? null) && $values['registerPage'] !== '' && $values['registerPage'] === $this->registration() && ($values['registerPage'] = '');
        foreach (self::WEB_PAGES as $name => $sitePage) {
            array_key_exists($name, $values) && ($values[$name] = SitePages::way($this->grid, $sitePage, is_string($values[$name]) ? $values[$name] : null));
        }
        // Not set, what is used all the same (`default`), shown as the value really used: the site's registration while it is open,
        // the site as its web site
        if (($values['registerPage']['way'] ?? null) === '' && ($this->values('avatars')['registration'] ?? 'open') === 'open' && ($said = $this->registration()) !== '') {
            $values['registerPage']['default'] = $said;
        }
        ($values['aboutPage']['way'] ?? null) === '' && ($site = $this->grid->site()) !== null && ($values['aboutPage']['default'] = $site);
        // The grid info: the addresses set on a page of their own, as the grid says them; none written, none (the service inactive,
        // whatever its page pre-selects)
        if ($page === 'gridinfo') {
            foreach (self::announced() as $entry) {
                ($entry['admin'] ?? null) === 'gridinfo' || ($values[$entry['name']] = self::value($entry, $this->config()));
            }
        }
        // The address of a service given in ways: its way, its address and its path, as the one of a page
        if ($provide && isset(self::PROVIDE[$page]['ways']) && !in_array(self::PROVIDE[$page]['setting'], self::CHOSEN_IN_GRID_INFO[$page] ?? [], true)) {
            $setting = self::PROVIDE[$page]['setting'];
            $values[$setting] = $this->serviceWay($page, is_string($values[$setting] ?? null) ? $values[$setting] : null);
        }

        return $values;
    }

    /**
     * The settings of a page as the files of the grid say them, each an address or a value (read()).
     *
     * @return array<string,mixed>
     */
    private function values(string $page, bool $provide = true): array
    {
        $config = $this->config();
        $values = [];
        foreach (self::entries($page) as $entry) {
            $values[$entry['name']] = self::value($entry, $config);
        }
        // Podex: the generic money server, the helpers told it is Podex
        if (($values['economyModule'] ?? null) === 'DTLNSLMoneyModule' && strtolower(trim((string) $config->find('Helpers', 'CurrencyProvider'))) === 'podex') {
            $values['economyModule'] = 'Podex';
        }
        // The offline messages: Robust's (V2) when the grid says no module
        $page === 'offline' && trim((string) ($values['offlineModule'] ?? '')) === '' && ($values['offlineModule'] = self::OFFLINE_V2);
        // The registration: open when the grid says nothing
        $page === 'avatars' && trim((string) ($values['registration'] ?? '')) === '' && ($values['registration'] = 'open');
        // The forbidden names: the ones that apply, the words of the name of the grid among them when it set none
        isset($values['reservedNames']) && ($values['reservedNames'] = Avatar::reservedNames($config));
        // The map: the simple one, OpenSimulator's, when the grid says none
        $page === 'map' && trim((string) ($values['mapImageModule'] ?? '')) === '' && ($values['mapImageModule'] = MapRenderer::SIMPLE);
        // Its address chosen in the grid info: no Provide, its way says who serves it
        if (!$provide || !isset(self::PROVIDE[$page]) || in_array(self::PROVIDE[$page]['setting'], self::CHOSEN_IN_GRID_INFO[$page] ?? [], true)) {
            return $values;
        }
        // Provided: no address of its own, or one on the site of the grid
        $provide = self::PROVIDE[$page];
        $url = $values[$provide['setting']];
        $site = $this->grid->site();
        $on = !is_string($url) || $url === '' || ($site !== null && \W4OS\Engine\Provisioning\Web\Services::isUnder($url, $site));
        // The economy says it (EconomyProvided): its address alone never decides, a third-party application may be on the site
        $page === 'economy' && ($said = $this->grid->economyProvided()) !== null && ($on = $said);
        // The offline messages: Provide is whether the grid keeps them (the module None is off)
        $page === 'offline' && ($on = strcasecmp(trim((string) $values['offlineModule']), 'None') !== 0);
        // The path under its base, which ends with the slash: it starts with one only for an address of the site out of the
        // helpers' base, from the root of the site
        // The offline messages: the path of the address of their helper (V1, on the site), else the default one
        $served = $page === 'offline' ? $values['offlineModule'] === 'OfflineMessageModule' && is_string($url) && $this->onSite($url) : $on;
        $path = $served && is_string($url) && $url !== '' ? $this->pathOf($page, $url) : $this->defaultPath($page);
        (self::PROVIDE[$page]['base'] ?? 'site') === 'helpers' || ($path = ltrim($path, '/'));
        // The address of another server: the one kept, else the one the grid uses when it is elsewhere
        if (isset($provide['external']) && !$on && $config->find('Helpers', Settings::named($provide['external'])['key']) === null) {
            $values[$provide['external']] = $url;
        }
        $page === 'search' && ($values = $this->register($config, $on) + $values);
        unset($values[$provide['setting']]);
        isset($provide['external']) || ($values[$provide['setting']] = $url);

        return ['provide' => $on, 'path' => $path] + $values;
    }

    /** The address the path of a page is under: the helpers for what the viewers and the simulators call, else the site. */
    private function baseOf(string $page): ?string
    {
        if ((self::PROVIDE[$page]['base'] ?? 'site') === 'helpers') {
            $helpers = $this->grid->helpersUrl() ?? ($this->grid->site() === null ? null : $this->grid->site() . '/helpers');

            return $helpers === null ? null : rtrim($helpers, '/');
        }

        return $this->grid->site();
    }

    /**
     * The path of an address under the base of its page (with its query), as the page shows it: under the helpers for what they
     * serve, else from the root of the site, with its slash, so that the path written back gives the same address.
     */
    private function pathOf(string $page, string $url): string
    {
        $base = $this->baseOf($page);
        if ((self::PROVIDE[$page]['base'] ?? 'site') === 'helpers' && $base !== null) {
            return str_starts_with($url, $base . '/') ? substr($url, strlen($base) + 1) : '/' . ltrim(self::pathAndQuery($url), '/');
        }

        return self::pathAndQuery($url);
    }

    /** The address of a path of a page: under its base, or from the root of the site when it starts with a slash (pathOf()). */
    private function urlOf(string $page, string $base, string $path): string
    {
        $site = $this->grid->site();
        $path = trim($path);
        if ((self::PROVIDE[$page]['base'] ?? 'site') === 'helpers' && $site !== null && str_starts_with($path, '/')) {
            return rtrim($site, '/') . $path;
        }

        return rtrim($base, '/') . '/' . ltrim($path, '/');
    }

    /** Whether an address is on the site of the grid. */
    private function onSite(string $url): bool
    {
        $site = $this->grid->site();

        return $site !== null && \W4OS\Engine\Provisioning\Web\Services::isUnder($url, $site);
    }

    /**
     * The key the grid registers on its own search with: `DATA_SRV_` and its nick, as the search preset lays it in the master of
     * the simulators, so that the grid's own replaces it there (a key of its name, from before, is read as its own and replaced).
     */
    private function ownRegister(): string
    {
        $nick = preg_replace('/[^A-Za-z0-9_]/', '', $this->grid->nick());

        return 'DATA_SRV_' . ($nick !== '' ? $nick : preg_replace('/[^A-Za-z0-9]/', '', ucwords($this->grid->name() ?: 'Your Grid')));
    }

    /**
     * Where the simulators register for the search: their own register under the helpers (`registerPath`), and the registers of
     * other search engines (`registers`, the other DATA_SRV_ of [DataSnapshot]; 2do.directory's when the grid has none).
     *
     * @return array{registerPath:string,include2do:bool,registers:list<string>}
     */
    private function register(GridConfig $config, bool $on): array
    {
        $base = $this->baseOf('search');
        // A register on the site of the grid is its own, whatever its key (the simulators may name it by the nick)
        $mine = fn(string $url): bool => $base !== null && $this->onSite($url);
        $own = trim((string) $config->find('DataSnapshot', $this->ownRegister()), " \t\"");
        $others = [];
        $twoDo = null;
        $keys = $config->keys('DataSnapshot', '/^DATA_SRV_/i');
        foreach ($keys as $key => $url) {
            $url = trim((string) $url, " \t\"");
            if ($url === '') {
                continue;
            }
            // Its own key, whatever its case
            if (strcasecmp((string) $key, $this->ownRegister()) === 0) {
                $own !== '' || ($own = $url);
                continue;
            }
            if (self::is2do($url)) {
                $twoDo = true;
                continue;
            }
            $mine($url) ? ($own !== '' || ($own = $url)) : ($others[] = $url);
        }

        return [
            'registerPath' => $own !== '' && $base !== null && $this->onSite($own) ? $this->pathOf('search', $own) : 'register.php',
            // 2do.directory, on for a grid that registers nowhere yet
            'include2do' => $twoDo ?? array_filter(array_map(static fn($url): string => trim((string) $url, " \t\""), $keys)) === [],
            'registers' => array_values(array_unique($others)),
        ];
    }

    /** The register of 2do.directory, the one recommended. */
    private const REGISTER_2DO = 'http://2do.directory/helpers/register.php';

    /** The address of 2do.directory the grid registers on now (http or https), null when none. */
    private function twoDoRegister(): ?string
    {
        foreach ($this->config()->keys('DataSnapshot', '/^DATA_SRV_/i') as $url) {
            $url = trim((string) $url, " \t\"");
            if ($url !== '' && self::is2do($url)) {
                return $url;
            }
        }

        return null;
    }

    /** Whether an address is the one of 2do.directory. */
    private static function is2do(string $url): bool
    {
        return str_contains((string) parse_url($url, PHP_URL_HOST), '2do.directory');
    }

    /** The key of a register in [DataSnapshot]: DATA_SRV_2do for 2do.directory, else DATA_SRV_ and its host. */
    private static function registerKey(string $url): string
    {
        $host = (string) parse_url($url, PHP_URL_HOST);

        return str_contains($host, '2do.directory') ? 'DATA_SRV_2do' : 'DATA_SRV_' . preg_replace('/[^A-Za-z0-9]/', '', ucwords(str_replace(['.', '-'], ' ', $host)));
    }

    /** The path of an address with what follows it (its query), as a site shows it under its own address. */
    private static function pathAndQuery(string $url): string
    {
        $parts = parse_url($url) ?: [];

        return ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    /**
     * Change settings of a page: the ones given, checked; each written in the file of the grid that says it, else the file of its
     * instance.
     *
     * @param array<string,mixed> $values by name
     * @return array<string,mixed> the settings of the page now
     * @throws InvalidValue for a value its field does not take, a setting the options set (`invalid-request`)
     */
    /**
     * Where the site shows its registration, the address it declared (SitePages::declare(): its profiles, the registration in
     * them); empty when it declared none: the grid announces no page it does not know.
     */
    private function registration(): string
    {
        return trim((string) (SitePages::declared($this->grid)['register'] ?? ''));
    }

    public function write(string $page, array $values): array
    {
        // What it advertised before is kept (AddressHistory): a page of its site may have moved
        return AddressHistory::around($this->grid, fn(): array => $this->written($page, $values));
    }

    /** @return array<string,mixed> see write() */
    private function written(string $page, array $values): array
    {
        // A choice among the grid's own (a region): one of them, its UUID in small letters; not checked when they cannot be read
        foreach ($this->choices($page) as $name => $list) {
            if (is_string($values[$name] ?? null) && ($values[$name] = strtolower(trim($values[$name]))) !== '') {
                in_array($values[$name], array_column($list, 'value'), true)
                    || throw InvalidValue::because('invalid-request', "'{$values[$name]}' is not a region of the grid ($name)");
            }
        }
        // A setting locked once it has a value: changed only by a request that unlocks it
        $unlock = array_map('strval', (array) ($values['unlock'] ?? []));
        unset($values['unlock']);
        $known = isset(self::LOCKED[$page]) ? $this->values($page, false) : [];
        foreach ($this->locked($page) as $name => $reason) {
            $same = $name === 'loginUri' ? self::bare($values[$name] ?? null) === self::bare($known[$name] ?? '') : trim((string) json_encode($values[$name] ?? null), '"') === trim((string) json_encode($known[$name] ?? ''), '"');
            array_key_exists($name, $values) && $values[$name] !== null && !$same && !in_array($name, $unlock, true)
                && throw InvalidValue::because('invalid-request', "'$name' is locked once set: send unlock [\"$name\"] to change it");
        }
        // A login URI changed: the old one kept as an alias, said to the manager
        if (array_key_exists('loginUri', $known) && is_string($values['loginUri'] ?? null) && self::bare($values['loginUri']) !== self::bare($known['loginUri'] ?? '') && self::bare($known['loginUri'] ?? '') !== '') {
            $this->alias = self::bare($known['loginUri']);
        }
        // The web search page of the helpers needs their search engine: neither switched off under it, nor chosen without it
        $helpersSearch = fn(mixed $address): bool => is_string($address) && $address !== '' && SitePages::way($this->grid, 'search', $address)['way'] === 'helpers';
        if ($page === 'search' && array_key_exists('provide', $values) && !filter_var($values['provide'], FILTER_VALIDATE_BOOLEAN)
            && $helpersSearch(self::value((array) Settings::named('webSearchUrl'), $this->config()))) {
            throw InvalidValue::because('search-engine-needed', "the web search page of the helpers needs their search engine: choose another web search page in the grid info first");
        }
        if ($page === 'gridinfo' && ($values['webSearchUrl'] ?? null) !== null
            && $helpersSearch(SitePages::address($this->grid, 'search', $values['webSearchUrl'])) && !($this->values('search')['provide'] ?? true)) {
            throw InvalidValue::because('search-engine-needed', "the web search page of the helpers needs their search engine: provide it on the search page first");
        }
        // An address chosen in the grid info, shown read only here: sent back as it is, no change; changed, refused
        foreach (self::CHOSEN_IN_GRID_INFO[$page] ?? [] as $name) {
            if (array_key_exists($name, $values)) {
                $sent = $values[$name] === null ? '' : SitePages::address($this->grid, self::WEB_PAGES[$name], $values[$name]);
                rtrim($sent, '/') === rtrim((string) self::value((array) Settings::named($name), $this->config()), '/')
                    || throw InvalidValue::because('invalid-request', "'$name' is chosen in the grid info (settings gridinfo), not here");
                unset($values[$name]);
            }
        }
        // The address of a service given in ways: the one its way gives; what is read of one the grid has none of, sent back, is
        // no change
        if (isset(self::PROVIDE[$page]['ways']) && is_array($values[$setting = self::PROVIDE[$page]['setting']] ?? null)) {
            if ((string) ($values[$setting]['way'] ?? '') === '' && trim((string) ($values[$setting]['url'] ?? '')) === '') {
                unset($values[$setting]);
            } else {
                $values[$setting] = $this->serviceAddress($page, $values[$setting]);
            }
        }
        // The address of a page for people, from the way it is given in
        foreach (self::WEB_PAGES as $name => $sitePage) {
            array_key_exists($name, $values) && $values[$name] !== null && ($values[$name] = SitePages::address($this->grid, $sitePage, $values[$name]));
        }
        $entries = array_column(self::entries($page), null, 'name');
        // The web site of the grid, by default the site itself, written with the first change of its grid info
        if ($page === 'gridinfo' && !array_key_exists('aboutPage', $values) && trim((string) $this->config()->find('GridInfoService', 'about')) === '' && ($site = $this->grid->site()) !== null) {
            $values['aboutPage'] = $site;
        }
        // Provide switched on, before it becomes the address
        $switchedOn = filter_var($values['provide'] ?? false, FILTER_VALIDATE_BOOLEAN);
        // What was asked, before Provide becomes an address
        $asked = $values;
        // Whether the helpers serve the economy is said, for whoever reads it (its routes, the helpers), whatever its address
        $provided = $page === 'economy' && array_key_exists('provide', $values) ? filter_var($values['provide'], FILTER_VALIDATE_BOOLEAN) : null;
        isset(self::PROVIDE[$page]) && ($values = $this->addressOf($page, $values));
        if ($provided !== null) {
            // As a word: false would take the key off
            $values['economyProvided'] = $provided ? 'true' : 'false';
            $entries['economyProvided'] = Settings::named('economyProvided');
        }
        $now = $this->values($page);
        $before = $now;
        // The registration closed: no registration page announced, the grid's kept; open again: the one kept, else where the site
        // shows its registration (registration()), never an address no page of the site has
        if ($page === 'avatars' && isset($values['registration']) && $values['registration'] !== $now['registration']) {
            in_array($values['registration'], ['open', 'closed'], true) || throw InvalidValue::because('invalid-request', "registration is 'open' or 'closed'");
            $kept = trim((string) $this->config()->find('Avatars', 'RegisterPage'), " \t\"");
            // Open again with a page given in the same change: that one
            $given = trim((string) ($values['registerPage'] ?? ''));
            $values['registerPage'] = $values['registration'] === 'closed' ? '' : ($given !== '' ? $given : ($kept !== '' ? $kept : $this->registration()));
            $values['registerPageKept'] = $values['registration'] === 'closed' ? trim((string) $this->config()->find('GridInfoService', 'register'), " \t\"") : '';
            $entries['registerPage'] = Settings::named('registerPage');
            $entries['registerPageKept'] = Settings::named('registerPageKept');
        } elseif (in_array($page, ['avatars', 'gridinfo'], true) && array_key_exists('registerPage', $values) && trim((string) $values['registerPage']) === '' && ($now['registration'] ?? $this->values('avatars')['registration']) === 'open') {
            // No page set while the grid takes new avatars: the one where the site shows its registration
            $values['registerPage'] = $this->registration();
        }
        // The 3D map only where the simulators can write its tiles, in the folder their core reads, written with it
        if ($page === 'map' && strcasecmp(trim((string) ($values['mapImageModule'] ?? '')), MapRenderer::WARP3D) === 0) {
            ($notice = $this->warp3dNotice()) === null || throw InvalidValue::because('invalid-request', $notice['detail']);
            if (MapRenderer::hasFolderSetting($this->core()) && trim((string) $this->config()->find('Map', 'MapTilesDirectory')) === '') {
                $values['mapTilesDirectory'] = MapRenderer::FOLDER;
                $entries['mapTilesDirectory'] = Settings::named('mapTilesDirectory');
            }
        }
        // Podex is written as the generic money server, and the provider the helpers serve
        if ($page === 'economy' && isset($values['economyModule']) && $values['economyModule'] !== $now['economyModule']) {
            $values['currencyProvider'] = $values['economyModule'] === 'Podex' ? 'podex' : '';
            $values['economyModule'] === 'Podex' && ($values['economyModule'] = 'DTLNSLMoneyModule');
            $entries['currencyProvider'] = Settings::named('currencyProvider');
        }
        // The search not provided, saved without a web search page while the grid has none: the one of 2do.directory
        if ($page === 'search' && Grid::SHARED_WEB_SEARCH !== '' && !filter_var($asked['provide'] ?? $now['provide'] ?? true, FILTER_VALIDATE_BOOLEAN)
            && trim((string) ($asked['webSearchUrl'] ?? $this->config()->find('GridInfoService', 'search') ?? '')) === '' && (array_key_exists('webSearchUrl', $asked) || array_key_exists('provide', $asked))) {
            $values['webSearchUrl'] = Grid::SHARED_WEB_SEARCH;
            $entries['webSearchUrl'] = Settings::named('webSearchUrl');
        }
        // The web search: given to the viewers at login and by get_grid_info
        if (in_array($page, ['search', 'gridinfo'], true) && array_key_exists('webSearchUrl', $values)) {
            $values['loginSearchUrl'] = $values['webSearchUrl'];
            $entries['loginSearchUrl'] = Settings::named('loginSearchUrl');
        }
        // The guide saved without a source, or switched on without one, has the one of 2do.directory
        if ($page === 'guide' && ((array_key_exists('guideSource', $values) && trim((string) $values['guideSource']) === '')
            || ($switchedOn && ($this->config()->find('Helpers', 'GuideSource') ?? '') === '' && !isset($values['guideSource'])))) {
            $values['guideSource'] = (string) Settings::named('guideSource')['default'];
        }
        // Gloebit is a global currency: its symbol is G$
        $page === 'economy' && ($values['economyModule'] ?? $now['economyModule']) === 'Gloebit' && ($values['currencySymbol'] = 'G$');
        // The registers of the search, a key of the family DATA_SRV_ each
        foreach (array_filter(array_keys($values), static fn(string $name): bool => str_starts_with($name, 'DATA_SRV_')) as $key) {
            $entries[$key] = ['instance' => 'opensim', 'section' => 'DataSnapshot', 'key' => $key, 'name' => $key, 'type' => 'url', 'readers' => 'grid'];
        }
        $writes = [];
        foreach ($values as $name => $value) {
            $entry = $entries[$name] ?? throw InvalidValue::because('invalid-request', "'$name' is not a setting of $page (" . implode(', ', array_keys($entries)) . ')');
            if ($entry['readOnly'] ?? false) {
                // A form sends back what it shows: the same value is no change
                $value == $now[$name] || throw InvalidValue::because('invalid-request', "'$name' is set by the options of the grid, not here");
                continue;
            }
            // Nothing given, or the mask of a secret given back: no change
            if ($value === null || (($entry['secret'] ?? false) && $value === Settings::MASK)) {
                continue;
            }
            $where = $this->destination($entry, $page === 'economy' && ($values['economyModule'] ?? $now['economyModule'] ?? '') === 'Gloebit');
            if (isset($where['reason'])) {
                // Where it cannot be written: the same value is no change, one the save brings itself is the business of where it is
                // kept (the currency of Gloebit, in Robust on another machine), another one asked is refused with its reason
                if ($value == ($now[$name] ?? null) || !array_key_exists($name, $asked)) {
                    continue;
                }
                throw \W4OS\Engine\Exceptions\ChannelUnavailable::because("change $name of {$this->grid->nick()}", $where['reason']['code'], $where['reason']['params']);
            }
            $writes[] = [$entry, $value, $where];
        }
        foreach ($writes as [$entry, $value, $where]) {
            // Its default: what the grid uses when the setting says nothing (the database of Robust for the search); an empty address
            // sent is the default too, never an empty key (a page the grid does not announce: its registration closed)
            $default = (isset($entry['fallback']) && is_array($value) && filter_var($value['useDefault'] ?? false, FILTER_VALIDATE_BOOLEAN))
                || ((isset($entry['fallback']) || $entry['type'] === 'url') && is_string($value) && trim($value) === '');
            // A database in keys of its own (the money server) reads no other: the main database of the grid is written in them
            if ($default && isset($entry['parts'])) {
                $main = \W4OS\Engine\Data\Database::Robust->connection($this->config()) ?? throw InvalidValue::because('invalid-request', "the grid says no main database to use for {$entry['name']}");
                $value = ['host' => $main->host ?: $main->source, 'port' => $main->port, 'database' => $main->database, 'user' => $main->user, 'password' => $main->password];
                $default = false;
            }
            // The instances that read the file restart to take a value that changed (the helpers and the site read theirs each time)
            // A setting written with the page that is not one of its fields (the registration page of Robust): its value in the files
            $changed = array_key_exists($entry['name'], $before)
                ? $value != $before[$entry['name']]
                : trim((string) json_encode($value), '"') !== trim((string) json_encode(self::value($entry, $this->config()) ?? ''), '"');
            $changed && isset($where['file']) && $this->restartFor((string) $where['file'], (string) $entry['key']);
            // false: the key commented out, as w4os-wp leaves the register the grid does not use
            if ($value === false) {
                ($where['store'] ?? false) && $this->grid->environment()->settings->set($entry['section'], $entry['key'], '');
                foreach ($where['files'] ?? (isset($where['file']) ? [$where['file']] : []) as $file) {
                    if (is_file($file)) {
                        $ini = IniEditor::load($file);
                        $ini->comment($entry['section'], $entry['key']) && $ini->save($file);
                    }
                }
                continue;
            }
            if ($where['store'] ?? false) {
                $store = $this->grid->environment()->settings;
                $now = $store->all()[$entry['section']] ?? [];
                $keys = $default ? [$entry['key'] => ''] : (isset($entry['parts'])
                    ? self::partsOf($entry, self::partsValue($entry, $value), static fn(string $key): ?string => $now[$key] ?? null)
                    : [$entry['key'] => self::checked($entry, $value, $now[$entry['key']] ?? null)]);
                foreach ($keys as $key => $text) {
                    $store->set($entry['section'], $key, trim($text, '"'));
                }
                continue;
            }
            isset($where['includedBy']) && $this->includeGloebit((string) $where['file'], $where['includedBy']);
            foreach ($where['files'] ?? [$where['file']] as $file) {
                $ini = is_file($file) ? IniEditor::load($file) : new IniEditor('');
                if ($default && isset($entry['emptyWrites'])) {
                    // What the instance reads when nothing else is set: written, never left out (Robust gives nothing then)
                    $ini->set($entry['section'], $entry['key'], self::quoted((string) $entry['emptyWrites']));
                } elseif ($default) {
                    $ini->remove($entry['section'], $entry['key']);
                } elseif (isset($entry['parts'])) {
                    foreach (self::partsOf($entry, self::partsValue($entry, $value), static fn(string $key): ?string => $ini->get($entry['section'], $key)) as $key => $text) {
                        $ini->set($entry['section'], $key, $text);
                    }
                } else {
                    $current = $ini->get($entry['section'], $entry['key']);
                    $ini->set($entry['section'], $entry['key'], $this->withConstants($entry, self::checked($entry, $value, $current), $current));
                }
                $ini->save($file);
            }
        }

        return $this->read($page);
    }

    /** The file of Gloebit of a grid, which its simulators include: all the settings of the module in one place. */
    private const GLOEBIT_FILE = 'Gloebit.ini';

    /**
     * The Gloebit.ini of the grid made with its module on when it is not there, and included by each simulator that does not
     * include it yet (a simulator may leave it out afterwards).
     *
     * @param list<string> $simulators
     */
    private function includeGloebit(string $file, array $simulators): void
    {
        if (!is_file($file)) {
            $ini = new IniEditor(";; Gloebit.ini: the economy of the grid through Gloebit, every setting of the module in this one file (the simulators include it)\n");
            $ini->set('Gloebit', 'Enabled', 'true');
            $ini->save($file);
        }
        $include = '"${Const|EtcDirectory}/' . self::GLOEBIT_FILE . '"';
        foreach ($simulators as $simulator) {
            $ini = IniEditor::load($simulator);
            if ($ini->get('Gloebit', 'Include-Gloebit') === null) {
                $ini->set('Gloebit', 'Include-Gloebit', $include);
                $ini->save($simulator);
                $this->restartFor($simulator, 'Include-Gloebit');
            }
        }
    }

    /** @var array<string,list<string>> what the changes written leave to restart (`robust`, `simulators`), each the keys changed */
    private array $restarts = [];

    /** Who restarts for a key written in a file: Robust for its config and the money server's, the simulators for theirs, nobody for the helpers'. */
    private function restartFor(string $file, string $key): void
    {
        $robust = (string) $this->grid->robustIni();
        if (basename($file) === Settings::INSTANCES['helpers']['file']) {
            return;
        }
        $grid = !$this->grid->isStandalone() && ($file === $robust || basename($file) === Settings::INSTANCES['moneyserver']['file']);
        $this->restarts[$grid ? 'robust' : 'simulators'][] = $key;
    }

    /**
     * What the changes written leave to do: the one notice of the restart they need (Notice::restart(): Robust alone, the
     * simulators alone, or the whole grid when both read a change), none when nothing that an instance reads changed.
     *
     * @return list<array{code:string,params:array<string,string|int>,detail:string}>
     */
    public function reminders(): array
    {
        $robust = $this->restarts['robust'] ?? [];
        $simulators = $this->restarts['simulators'] ?? [];
        $scope = $robust === [] ? 'simulators' : ($simulators === [] ? 'robust' : 'grid');
        $restart = $robust === [] && $simulators === [] ? [] : [Notice::restart($scope, $this->grid->nick(), [...$robust, ...$simulators])];

        return $this->alias === null ? $restart : [...$restart, $this->aliasNotice($this->alias)];
    }

    /** @var ?string the login URI the grid had before this change, as an alias is written (host:port) */
    private ?string $alias = null;

    /**
     * The lines that keep the old login URI of the grid as an alias of its gatekeeper and of the homes of its avatars ([Hypergrid]
     * GatekeeperURIAlias, HomeURIAlias), the aliases it has already kept.
     *
     * @return array{code:string,params:array<string,string|int>,detail:string}
     */
    private function aliasNotice(string $old): array
    {
        $lines = [];
        foreach (['GatekeeperURIAlias', 'HomeURIAlias'] as $key) {
            $had = array_filter(array_map('trim', explode(',', (string) $this->config()->find('Hypergrid', $key))), 'strlen');
            $lines[] = "$key = " . implode(', ', array_values(array_unique([...$had, $old])));
        }

        return Notice::of('login-uri-alias', [
            'old' => $old,
            'file' => $this->robustFile(),
            'line' => implode("\n", $lines),
            'restart' => 'opensim restart ' . $this->grid->nick() . ' --full',
        ]);
    }

    /**
     * The settings of a page locked now (LOCKED, the ones that have a value): the reason of each, said once.
     *
     * @return array<string,array{reason:array{code:string,params:array<string,string|int>,detail:string}}>
     */
    public function locked(string $page): array
    {
        if (!isset(self::LOCKED[$page])) {
            return [];
        }
        $values = $this->values($page, false);
        $set = array_filter(self::LOCKED[$page], static fn(string $name): bool => trim((string) ($values[$name] ?? '')) !== '');

        return array_fill_keys(array_values($set), ['reason' => Notice::of('locked-setting')]);
    }

    /** An address as an alias is written: its host and its port, in lower case. */
    private static function bare(mixed $value): string
    {
        return is_string($value) ? strtolower((string) preg_replace(['#^[a-z][a-z0-9+.-]*://#i', '#/.*$#'], '', trim($value))) : '';
    }

    /**
     * Where a setting is written, at the best of what this process can do: the file of the grid that says it (or of its instance)
     * when this process can write it; else the settings the application keeps, for what the helpers and the site read only
     * (`readers` helpers); else nowhere here, with the reason (`reason`, a notice, and the file the grid reads it in, `file`).
     *
     * @param array<string,mixed> $entry
     * @return array{file?:?string,files?:list<string>,store?:bool,reason?:array{code:string,params:array<string,string|int>,detail:string}}
     */
    private function destination(array $entry, bool $gloebit = false): array
    {
        $store = $this->grid->environment()->settings;
        $kept = $store !== null && $store->writable() && ($entry['readers'] ?? 'grid') === 'helpers';
        // A grid in place: what only the helpers read goes to its section of the config of the suite, never in a file of the install
        if ($kept && $this->grid->in(Grid::IN_PLACE)) {
            return ['store' => true];
        }
        // A grid joined by a preset: the preset is never written, a setting of the simulators goes in the config of each of them
        if ($entry['instance'] === 'opensim' && in_array('files', $this->grid->access(), true) && \W4OS\Engine\Provisioning\SimulatorMaster::presetDir($this->grid->directory()) !== null) {
            $files = $this->simulatorFiles();
            if ($files === []) {
                return ['file' => null, 'reason' => Notice::of('setting-no-files')];
            }
            // Gloebit, and the economy it makes, in one file of the grid on this machine that each simulator includes
            if (strcasecmp($entry['section'], 'Gloebit') === 0 || ($gloebit && strcasecmp($entry['section'], 'Economy') === 0)) {
                $file = rtrim($this->grid->directory(), '/') . '/' . self::GLOEBIT_FILE;
                if (!self::canWrite($file)) {
                    return ['file' => $file, 'reason' => Notice::of('setting-file-unwritable', ['file' => basename($file)])];
                }

                return ['file' => $file, 'includedBy' => $files];
            }
            foreach ($files as $file) {
                if (!self::canWrite($file)) {
                    return ['file' => $file, 'reason' => Notice::of('setting-file-unwritable', ['file' => basename($file)])];
                }
            }

            return ['file' => $files[0], 'files' => $files];
        }
        // A grid whose files are here, the one of the setting among them: a grid a site describes has a folder, but no config of
        // Robust in it
        if (in_array('files', $this->grid->access(), true) && ($file = $this->fileOf($entry)) !== null) {
            if (self::canWrite($file)) {
                return ['file' => $file];
            }
            if ($kept) {
                return ['store' => true];
            }
            $name = basename($file);

            return ['file' => $file, 'reason' => Notice::of(($entry['readers'] ?? 'grid') === 'grid' ? 'setting-file-unwritable' : 'setting-file-unwritable-unkept', ['file' => $name])];
        }
        if ($kept) {
            return ['store' => true];
        }

        return ['file' => null, 'reason' => Notice::of(($entry['readers'] ?? 'grid') === 'grid' ? 'setting-no-files' : 'setting-no-files-unkept')];
    }

    /**
     * An address as a file of Robust or the simulators keeps it: under a constant of the grid (WebURL, BaseURL...), `${Const|Name}`
     * and the rest, the constant the line already used first; any other value as it is.
     *
     * @param array<string,mixed> $entry
     * @param ?string $current what the line says now, as it is written
     */
    private function withConstants(array $entry, string $text, ?string $current): string
    {
        $value = trim($text, '"');
        if ($entry['type'] !== 'url' || !in_array($entry['instance'], ['robust', 'opensim'], true) || $value === '') {
            return $text;
        }
        $constants = array_filter(
            // The constants of the instance that reads the file: Robust's for Robust, the simulators' for OpenSim.ini
            array_map(static fn($constant): string => trim((string) $constant, " \t\""), $this->config()->tree()[Settings::INSTANCES[$entry['instance']]['role']]['Const'] ?? []),
            static fn(string $constant): bool => preg_match('#^https?://#i', $constant) === 1,
        );
        // The constant the line uses, then the longest one the address is under; of two that say the same, the one of the web
        // (WebURL) for an address of the site of the grid, which follows the site when it moves
        $used = preg_match('/^"?\$\{Const\|([^}]+)\}/', (string) $current, $m) === 1 ? $m[1] : null;
        $site = $this->grid->site();
        $web = static fn(string $name): bool => $site !== null && strcasecmp($name, 'WebURL') === 0 && \W4OS\Engine\Provisioning\Web\Services::isUnder($value, $site);
        uksort($constants, static fn(string $one, string $two): int => [$two === $used, strlen($constants[$two] ?? ''), $web($two)] <=> [$one === $used, strlen($constants[$one] ?? ''), $web($one)]);
        foreach ($constants as $name => $constant) {
            $rest = substr($value, strlen(rtrim($constant, '/')));
            if (str_starts_with($value, rtrim($constant, '/')) && ($rest === '' || in_array($rest[0], ['/', ':', '?'], true))) {
                return '"${Const|' . $name . '}' . $rest . '"';
            }
        }

        return $text;
    }

    /** Whether this process can write a file: the file itself, or the folder it would be made in. Checked, never assumed. */
    private static function canWrite(string $file): bool
    {
        return is_file($file) ? is_writable($file) : is_dir(dirname($file)) && is_writable(dirname($file));
    }

    /**
     * The fields of a page this process cannot change for the grid: why, the file the grid reads it in, the lines to write there by
     * hand (`file`, `text`, never a secret), by field.
     *
     * @return array<string,array{reason:array{code:string,params:array<string,string|int>,detail:string},file:string,text:string}>
     */
    private function fixed(string $page): array
    {
        $config = $this->config();
        $values = $this->values($page, false);
        $fixed = [];
        foreach (self::entries($page) as $entry) {
            if ($entry['readOnly'] ?? false) {
                continue;
            }
            $where = $this->destination($entry);
            if (!isset($where['reason'])) {
                continue;
            }
            $value = $values[$entry['name']] ?? null;
            // Podex is the generic money server in the files of the grid
            $value === 'Podex' && $entry['name'] === 'economyModule' && ($value = 'DTLNSLMoneyModule');
            $line = [
                'reason' => $where['reason'],
                'file' => $where['file'] !== null ? basename($where['file']) : ($entry['instance'] === 'robust' ? $this->robustFile() : Settings::file($entry['instance'], $config)),
                'text' => self::ini([$entry['section'] => self::lines($entry, $value)]),
            ];
            // The address of a service: its path as well as the whole address
            ($entry['name'] === (self::PROVIDE[$page]['setting'] ?? null)) && ($fixed['path'] = $line);
            $fixed[$entry['name']] = $line;
        }

        return $fixed;
    }

    /**
     * Why the simulators of the grid cannot draw the 3D map, and what gives it (MapRenderer): the package of their core, a newer
     * OpenSimulator, or the folder of the tiles their account cannot write; null when they can.
     *
     * @return ?array{code:string,params:array<string,string>,detail:string}
     */
    private function warp3dNotice(): ?array
    {
        $core = $this->core();
        $account = $this->grid->environment()->layout->systemUser();
        $folder = MapRenderer::hasFolderSetting($core) ? (trim((string) $this->config()->find('Map', 'MapTilesDirectory'), " \t\"") ?: $this->grid->cacheDirectory()) : '';
        if (MapRenderer::whyNotWarp3D($core, $folder, $account) === null) {
            return null;
        }

        return match (true) {
            MapRenderer::hasFolderSetting($core) => Notice::of('map-folder', ['account' => $account !== '' ? $account : 'the simulators', 'folder' => $folder]),
            ($package = MapRenderer::package($core)) !== null => Notice::of('map-package', ['package' => $package]),
            default => Notice::of('map-core', []),
        };
    }

    /** The core the simulators of the grid run from. */
    private function core(): string
    {
        return $this->grid->coreDirectory() ?: $this->grid->environment()->layout->coreDirectory();
    }

    /**
     * The values of the page of the offline messages: Provide off, the module None (the address of the helper kept as it is); on, the
     * module said, else the one the grid has, Robust's (V2) when it has none; V2 without the address of a helper. V1 goes on with
     * the address of its helper (addressOf()).
     *
     * @param array<string,mixed> $values
     * @return array<string,mixed>
     */
    private function offlineOf(array $values): array
    {
        $now = array_key_exists('provide', $values) && array_key_exists('offlineModule', $values) ? [] : $this->values('offline');
        $on = array_key_exists('provide', $values) ? filter_var($values['provide'], FILTER_VALIDATE_BOOLEAN) : (bool) ($now['provide'] ?? true);
        if (!$on) {
            return ['offlineModule' => 'None'] + array_diff_key($values, ['provide' => 1, 'path' => 1, 'offlineMessageUrl' => 1]);
        }
        $module = trim((string) ($values['offlineModule'] ?? $now['offlineModule'] ?? ''));
        ($module === '' || strcasecmp($module, 'None') === 0) && ($module = self::OFFLINE_V2);
        if ($module !== 'OfflineMessageModule') {
            return ['offlineModule' => $module] + array_diff_key($values, ['provide' => 1, 'path' => 1, 'offlineMessageUrl' => 1]);
        }

        return ['provide' => true, 'offlineModule' => $module] + $values;
    }

    /**
     * The values of a page of a service with its address in place of Provide and the path: on, the site and the path; off, the
     * whole address given.
     *
     * @param array<string,mixed> $values
     * @return array<string,mixed>
     * @throws InvalidValue for a service provided by a grid that has no site, or not provided without its address
     */
    private function addressOf(string $page, array $values): array
    {
        $page === 'offline' && ($values = $this->offlineOf($values));
        if ($page === 'offline' && ($values['offlineModule'] ?? null) !== 'OfflineMessageModule') {
            return $values;
        }
        $provide = self::PROVIDE[$page];
        $setting = $provide['setting'];
        // Its address chosen in the grid info: no Provide nor path here, its way says who serves it
        if (in_array($setting, self::CHOSEN_IN_GRID_INFO[$page] ?? [], true)) {
            return $values;
        }
        $external = $provide['external'] ?? null;
        $register = $page === 'search' ? array_intersect_key($values, ['registerPath' => 1, 'registers' => 1, 'include2do' => 1]) : [];
        $given = array_key_exists('provide', $values) || array_key_exists('path', $values) || ($external !== null && array_key_exists($external, $values)) || $register !== [];
        $now = $given ? $this->values($page) : [];
        $on = array_key_exists('provide', $values) ? filter_var($values['provide'], FILTER_VALIDATE_BOOLEAN) : (bool) ($now['provide'] ?? true);
        $path = $values['path'] ?? null;
        unset($values['provide'], $values['path'], $values['registerPath'], $values['registers'], $values['include2do']);
        if (!$given) {
            return $values;
        }
        if ($on) {
            $base = $this->baseOf($page) ?? throw InvalidValue::because(
                'invalid-request',
                "the grid has no web site, WebURL of [Const], to provide $page on.\nGive the whole address of the service, Provide off",
            );
            $values = [$setting => $this->urlOf($page, $base, (string) ($path ?? $now['path']))] + $values;
        } else {
            $address = $external !== null ? ($values[$external] ?? $now[$external]) : ($values[$setting] ?? null);
            // Left empty, the address of another server is its default (the search of 2do.directory)
            $external !== null && trim((string) $address) === '' && ($address = Settings::named($external)['default'] ?? $address);
            trim((string) $address) !== '' || throw InvalidValue::because(
                'invalid-request',
                'Provide off needs the whole address of the service: ' . ($external ?? $setting),
            );
            $values = [$setting => $address] + $values;
        }
        if ($page === 'search') {
            // The simulators register on the search the grid uses: its own under the helpers, else the other one
            $own = $this->ownRegister();
            // The key the grid has already, whatever its case
            foreach (array_keys($this->config()->keys('DataSnapshot', '/^DATA_SRV_/i')) as $key) {
                strcasecmp((string) $key, $own) === 0 && ($own = (string) $key);
            }
            $values[$own] = $on ? $this->urlOf('search', (string) $this->baseOf('search'), (string) ($register['registerPath'] ?? $now['registerPath'])) : false;
            // The registers of other search engines, the ones not in the list left commented
            $registers = array_values(array_filter(array_map('trim', (array) ($register['registers'] ?? $now['registers'])), static fn(string $url): bool => $url !== ''));
            foreach ($this->config()->keys('DataSnapshot', '/^DATA_SRV_/i') as $key => $url) {
                strcasecmp((string) $key, $own) === 0 || ($values[(string) $key] = false);
            }
            // 2do.directory by its box; given in the list, it is included all the same
            $twoDo = array_values(array_filter($registers, self::is2do(...)));
            $registers = array_diff($registers, $twoDo);
            $include = $twoDo !== [] || filter_var($register['include2do'] ?? $now['include2do'] ?? true, FILTER_VALIDATE_BOOLEAN);
            $include && ($values['DATA_SRV_2do'] = $twoDo[0] ?? $this->twoDoRegister() ?? self::REGISTER_2DO);
            foreach ($registers as $url) {
                $values[self::registerKey($url)] = $url;
            }
        }

        return $values;
    }

    /**
     * The page of the offline messages: Provide, whether the grid keeps them (on by default, a service of the core), then the
     * module, V2 kept by Robust, or V1 kept by the helpers, which forward them by mail; for V1, the address of the helper
     * under the helpers, its database and the sender of its mails. The module tells what each of its choices is
     * (`optionDescriptions`: a third one to come, W4OS V2).
     *
     * @param list<array<string,mixed>> $fields provided()
     * @return list<array<string,mixed>>
     */
    private static function offlineFields(array $fields): array
    {
        $on = ['provide' => [true]];
        $v1 = $on + ['offlineModule' => ['OfflineMessageModule']];
        $byName = array_column($fields, null, 'name');
        $condition = static fn(array $field, array $more): array => ['condition' => $more] + $field;
        $options = (array) ($byName['offlineModule']['options'] ?? []);

        return [
            ['default' => true] + $byName['provide'],
            [
                // Each by the name its config has; None is Provide off, never a choice; no default: read() gives V2 when the grid
                // says none (a default would be the empty choice of a select)
                'options' => array_diff_key($options, ['None' => 1]),
                // What each choice is, by choice: a site shows the one chosen, or all of them as a list
                'label' => 'offline_module_label',
                'optionDescriptions' => ['OfflineMessageModule' => 'offline_module_help_v1', self::OFFLINE_V2 => 'offline_module_help_v2'],
            ] + array_diff_key($condition($byName['offlineModule'], $on), ['description' => 1]),
            $condition($byName['path'], $v1),
            $condition($byName['offlineDatabase'], $v1),
            $condition($byName['mailSender'], $v1),
        ];
    }

    /** The module V2 of the offline messages, Robust's: the one a grid keeps them with unless it says another. */
    private const OFFLINE_V2 = 'Offline Message Module V2';

    /**
     * The fields of a page of a service of the helpers: Provide first (on by default), the path under the site when on, the whole
     * address when off, then the others, shown when the helpers provide it (what the options set too).
     *
     * @param list<array<string,mixed>> $fields
     * @return list<array<string,mixed>>
     */
    private static function provided(string $page, array $fields): array
    {
        $provide = self::PROVIDE[$page];
        if (isset($provide['ways'])) {
            return self::providedInWays($page, $fields);
        }
        $on = ['provide' => [true]];
        $shownAs = self::SHOWN_AS[$page] ?? [];
        $words = ['label' => $provide['url']] + (isset($provide['help']) ? ['description' => $provide['help']] : []);
        $address = [
            ['name' => 'path', 'type' => 'path', 'base' => $provide['base'] ?? 'site'] + $words + ['condition' => $on],
        ];
        $others = [];
        $register = [];
        foreach ($fields as $field) {
            $more = array_diff_key($shownAs[$field['name']] ?? [], ['condition' => 1, 'always' => 1]);
            $condition = ($shownAs[$field['name']]['condition'] ?? []) + ($field['condition'] ?? []);
            // The address of the grid is kept apart from the one of another server: only the latter is a field
            if ($field['name'] === $provide['setting'] && isset($provide['external'])) {
                continue;
            }

            if ($field['name'] === ($provide['external'] ?? $provide['setting'])) {
                $address[] = ['condition' => ['provide' => [false]] + ($shownAs[$field['name']]['condition'] ?? []), 'label' => $provide['url'], 'description' => $provide['urlHelp'] ?? $provide['help'] ?? []]
                    + array_intersect_key($provide, ['example' => 1, 'required' => 1]) + $field;
                $address[1]['description'] === [] && ($address[1] = array_diff_key($address[1], ['description' => 1]));
                continue;
            }
            // Shown when the helpers provide the service, but what is set whatever they do (`always`)
            $shown = ($shownAs[$field['name']]['always'] ?? false) ? $condition : (isset($condition['provide']) ? $condition : $on + $condition);
            $others[] = ($shown === [] ? [] : ['condition' => $shown]) + $more + $field;
        }
        $order = array_flip(self::ORDER[$page] ?? []);
        usort($others, static fn(array $one, array $two): int => ($order[$one['name']] ?? PHP_INT_MAX) <=> ($order[$two['name']] ?? PHP_INT_MAX));
        // The notes of the page, after the field w4os-wp shows them after
        foreach ($shownAs as $name => $note) {
            if (!($note['note'] ?? false)) {
                continue;
            }
            $at = array_search($note['after'], array_column($others, 'name'), true);
            array_splice($others, $at === false ? count($others) : $at + 1, 0, [
                ['name' => $name, 'type' => 'note', 'label' => $note['label'], 'description' => $note['description'], 'condition' => $on + $note['condition']],
            ]);
        }
        // The registers of the search: its own under the helpers, and the ones of other search engines, whatever Provide
        $page === 'search' && ($register = [
            ['name' => 'registerPath', 'type' => 'path', 'base' => 'helpers', 'label' => 'search_register_url', 'description' => ['search_register_help_data'], 'condition' => $on],
            ['name' => 'include2do', 'type' => 'boolean', 'label' => 'search_include_2do', 'description' => ['search_register_help_2do'], 'default' => true],
            ['name' => 'registers', 'type' => 'url', 'multiple' => true, 'label' => 'search_registers'],
        ]);
        // The address where w4os-wp shows it: after Provide, or after the field it follows
        $at = isset($provide['after']) ? array_search($provide['after'], array_column($others, 'name'), true) : false;
        array_splice($others, $at === false ? 0 : $at + 1, 0, [...$address, ...$register]);

        return [
            ['name' => 'provide', 'label' => $provide['label'], 'type' => 'boolean', 'widget' => 'switch']
                + (isset($provide['description']) ? ['description' => $provide['description']] : [])
                // The search engine: its own choice, whatever the web search page, but needed by the one of the helpers
                + ($page === 'search' ? ['forcedOn' => ['condition' => ['webSearchUrl.way' => ['helpers']], 'reason' => 'search_engine_required']] : []),
            ...$others,
        ];
    }

    /**
     * The fields of a page of a service whose address is given in ways (PROVIDE `ways`): the address first, a `web-address` field
     * under the name of its setting, the helpers first and the way a form offers; then the others, shown while the grid serves it
     * itself (its helpers, a page of its site), not for the address of another server.
     *
     * @param list<array<string,mixed>> $fields
     * @return list<array<string,mixed>>
     */
    private static function providedInWays(string $page, array $fields): array
    {
        $provide = self::PROVIDE[$page];
        $shownAs = self::SHOWN_AS[$page] ?? [];
        // Its address chosen in the grid info: the others shown whatever it is (a block of the service works on any page)
        $on = in_array($provide['setting'], self::CHOSEN_IN_GRID_INFO[$page] ?? [], true) ? [] : [$provide['setting'] . '.way' => array_values(array_diff($provide['ways'], ['url']))];
        $address = [];
        $others = [];
        foreach ($fields as $field) {
            if ($field['name'] === $provide['setting']) {
                $address[] = ['type' => 'web-address', 'ways' => array_intersect_key(array_replace(array_flip($provide['ways']), self::WAYS), array_flip($provide['ways'])),
                    'helpersPath' => self::servicePath($page), 'defaultWay' => 'helpers', 'label' => $provide['url']]
                    + (isset($provide['help']) ? ['description' => $provide['help']] : []) + array_diff_key($field, ['description' => 1]);

                continue;
            }
            $more = array_diff_key($shownAs[$field['name']] ?? [], ['condition' => 1, 'always' => 1]);
            $condition = ($shownAs[$field['name']]['condition'] ?? []) + ($field['condition'] ?? []);
            $shown = ($shownAs[$field['name']]['always'] ?? false) ? $condition : $on + $condition;
            $others[] = ($shown === [] ? [] : ['condition' => $shown]) + $more + $field;
        }
        $order = array_flip(self::ORDER[$page] ?? []);
        usort($others, static fn(array $one, array $two): int => ($order[$one['name']] ?? PHP_INT_MAX) <=> ($order[$two['name']] ?? PHP_INT_MAX));

        return [...$address, ...$others];
    }

    /** The path the helpers serve the service of a page at, under their base (`guide`, `assets`). */
    private static function servicePath(string $page): string
    {
        return (string) (Service::defaultPage(self::PROVIDE[$page]['service']) ?? self::PROVIDE[$page]['service']);
    }

    /**
     * The address of a service given in ways, as whoever sets it reads it (as SitePages::way() for a page): its `way` (`helpers`
     * under their base, `page` elsewhere on the site of the grid where the service has a page, `url` on another server; empty
     * when the grid has none), its `url`, its `path` under the base of the helpers, and that `base`.
     *
     * @return array{way:string,url:string,path:string,base:string}
     */
    private function serviceWay(string $page, ?string $url): array
    {
        $url = trim((string) $url);
        $path = self::servicePath($page);
        $helpers = $this->grid->helpersUrl();
        $base = $helpers === null ? '' : rtrim($helpers, '/') . '/';
        if ($url === '') {
            return ['way' => '', 'url' => '', 'path' => $path, 'base' => $base];
        }
        if ($base !== '' && \W4OS\Engine\Provisioning\Web\Services::isUnder($url, $base) && rtrim($url, '/') . '/' !== $base) {
            return ['way' => 'helpers', 'url' => $url, 'path' => ltrim(substr($url, strlen($base) - 1), '/'), 'base' => $base];
        }
        $site = $this->grid->site();
        $onSite = in_array('page', self::PROVIDE[$page]['ways'], true) && $site !== null && \W4OS\Engine\Provisioning\Web\Services::isUnder($url, $site);

        return ['way' => $onSite ? 'page' : 'url', 'url' => $url, 'path' => $path, 'base' => $base];
    }

    /**
     * The address a way gives a service (serviceWay()): the helpers and a `path` under their base (theirs for the service without
     * one), a page of the site or another server and its `url`.
     *
     * @param array<string,mixed> $given
     * @throws InvalidValue for a way that is not one of the service, a path that is not one, a grid without helpers, no address
     */
    private function serviceAddress(string $page, array $given): string
    {
        $ways = self::PROVIDE[$page]['ways'];
        $way = (string) ($given['way'] ?? '') ?: 'url';
        in_array($way, $ways, true) || throw InvalidValue::because('invalid-request', "'$way' is not a way to give the address of $page: " . implode(', ', $ways));
        if ($way === 'helpers') {
            $base = $this->grid->helpersUrl() ?? throw InvalidValue::because('invalid-request', "the grid has no helpers to provide $page.\nGive the whole address of the service");
            $path = trim((string) ($given['path'] ?? ''), "/ \t") ?: self::servicePath($page);
            preg_match('#^[^\s"<>:]+$#', $path) === 1 || throw InvalidValue::because('invalid-request', "'$path' is not a path under the helpers");

            return rtrim($base, '/') . '/' . $path;
        }
        $url = trim((string) ($given['url'] ?? ''));
        $url !== '' || throw InvalidValue::because('invalid-request', "the address of $page is needed: the one of " . ($way === 'page' ? 'a page of the site' : 'another server'));

        return $url;
    }

    /**
     * The choices of the fields of a page that are the grid's own (`choices` of their setting), by field, each `value` and `label`
     * in the order a list shows them (`choices`): `regions`, the regions of the grid by name, the links to other grids left out.
     * None for a field whose choices cannot be read (the database of the grid out of reach).
     *
     * @return array<string,list<array{value:string,label:string}>>
     */
    public function choices(string $page): array
    {
        $choices = [];
        foreach (self::entries($page) as $entry) {
            if (($entry['choices'] ?? null) !== 'regions' || ($config = $this->grid->config()) === null) {
                continue;
            }
            try {
                $regions = array_filter(Region::all($config)->items(), static fn(Region $region): bool => !$region->isHyperlink() && $region->uuid() !== null);
            } catch (\Throwable) {
                continue;
            }
            $list = array_map(static fn(Region $region): array => ['value' => strtolower((string) $region->uuid()), 'label' => $region->name()], array_values($regions));
            usort($list, static fn(array $one, array $two): int => strnatcasecmp($one['label'], $two['label']));
            $choices[$entry['name']] = $list;
        }

        return $choices;
    }

    /**
     * What a field of a page left empty is, by its name, for a site to show it there (`placeholders`): the login URI of the grid
     * for an address of the login (emptyWrites).
     *
     * @return array<string,string>
     */
    private function placeholders(string $page): array
    {
        $login = rtrim((string) $this->grid->loginUrl(), '/');
        $placeholders = [];
        foreach (self::entries($page) as $entry) {
            isset($entry['emptyWrites']) && $login !== '' && ($placeholders[$entry['name']] = $login);
        }

        return $placeholders;
    }

    /**
     * Who handles the requests of the service of a page, for a site to route them: `base` the site (its web address), `helpers` the
     * base of the helpers, `handledBy` the helpers (its address under their base), the site (elsewhere on it: a page of the site
     * that shows `block`, or the operation of the engine `endpoint`), elsewhere (another server, Provide off), null when it has none.
     *
     * @return array<string,mixed> empty for a page that is not of a service
     */
    public function meta(string $page): array
    {
        $fixed = $this->fixed($page);
        if (!isset(self::PROVIDE[$page])) {
            $notices = $page === 'map' && ($notice = $this->warp3dNotice()) !== null ? [$notice] : [];

            $locked = $this->locked($page);
            $placeholders = $this->placeholders($page);
            $choices = $this->choices($page);

            return ($fixed === [] ? [] : ['fixed' => $fixed]) + ($locked === [] ? [] : ['locked' => $locked]) + ($notices === [] ? [] : ['notices' => $notices])
                + ($placeholders === [] ? [] : ['placeholders' => $placeholders]) + ($choices === [] ? [] : ['choices' => $choices]);
        }
        $provide = self::PROVIDE[$page];
        $url = $this->address($page);
        $site = $this->grid->site();
        $helpers = $this->grid->helpersUrl();
        $under = static fn(?string $base): bool => $url !== null && $base !== null && \W4OS\Engine\Provisioning\Web\Services::isUnder($url, $base);
        $service = new Service($this->grid->environment(), $this->grid, $provide['service']);

        return ($fixed === [] ? [] : ['fixed' => $fixed]) + ['snippets' => $this->snippets($page)] + self::examples($page) + ['service' => [
            'key' => $provide['service'],
            // What the path is under, read-only, ending with the slash the path never starts with
            'prefix' => ($prefix = $this->baseOf($page)) === null ? null : rtrim($prefix, '/') . '/',
            'base' => $site,
            'helpers' => $helpers,
            'handledBy' => match (true) {
                $url === null => null,
                $under($helpers) => 'helpers',
                $under($site) => 'site',
                default => 'elsewhere',
            },
            'block' => $provide['block'] ?? null,
            'endpoint' => $service->endpoint() ?? $service->standard(),
        ]];
    }

    /**
     * The lines of the files of the grid a page needs, for the values chosen now: one block for each file, in the order the page
     * needs them (`file`, `text`: its sections and their lines). Never a secret: a key, a password are named, not given.
     *
     * @return list<array{file:string,text:string}>
     */
    private function snippets(string $page): array
    {
        $config = $this->config();
        $robust = $this->robustFile();
        $url = $this->address($page) ?? '';
        $values = $this->values($page);
        $blocks = [];
        // The sections of a file, the ones given after the first merged in them
        $add = static function (string $file, array $sections) use (&$blocks): void {
            foreach ($sections as $section => $keys) {
                $blocks[$file][$section] = ($blocks[$file][$section] ?? []) + $keys;
            }
        };
        match ($page) {
            'economy' => $this->economyLines($add, $values, $url, $robust),
            'search' => $this->searchLines($add, $values, $url),
            'guide' => [
                $add($robust, ['LoginService' => ['DestinationGuide' => $url]]),
                $add('Helpers.ini', ['Helpers' => ['GuideSource' => (string) $values['guideSource']]]),
            ],
            'offline' => $this->offlineLines($add, $values, $url, $robust),
            'assets' => $values['provide'] ? null : $add('Helpers.ini', ['Helpers' => ['AssetsURL' => (string) ($values['assetsUrl'] ?? '')]]),
            default => null,
        };

        return array_map(static fn(string $file, array $sections): array => ['file' => $file, 'text' => self::ini($sections)], array_keys($blocks), array_values($blocks));
    }

    /** The lines of the economy: its address, its module and the settings of the module, the settings of the helpers. */
    private function economyLines(\Closure $add, array $values, string $url, string $robust): void
    {
        $module = (string) $values['economyModule'];
        $money = in_array($module, ['DTLNSLMoneyModule', 'Podex'], true);
        $add($robust, ['GridInfoService' => ['economy' => $url]]);
        ($values['currencySymbol'] ?? '') !== '' && $add($robust, ['LoginService' => ['Currency' => (string) $values['currencySymbol']]]);
        $add('OpenSim.ini', ['Economy' => ['economymodule' => $money ? 'DTLNSLMoneyModule' : $module, 'economy' => $url]]);
        if ($module === 'Gloebit') {
            $add('OpenSim.ini', [
                'Economy' => ['SellEnabled' => 'true'],
                'Gloebit' => ['Enabled' => 'true'] + self::lines(Settings::named('gloebitEnvironment'), $values['gloebitEnvironment'] ?? 'production')
                    + ['GLBKey' => '(your Gloebit app key)', 'GLBSecret' => '(your Gloebit app secret)']
                    + self::lines(Settings::named('gloebitOwnerName'), $values['gloebitOwnerName'] ?? '')
                    + self::lines(Settings::named('gloebitOwnerEmail'), $values['gloebitOwnerEmail'] ?? '')
                    + ($values['gloebitDatabase'] === null ? [] : self::lines(Settings::named('gloebitDatabase'), $values['gloebitDatabase'])),
            ]);
        }
        if ($money) {
            $database = $values['moneyDatabase'] ?? null;
            $add('MoneyServer.ini', [
                'MoneyServer' => ['EnableScriptSendMoney' => 'true', 'MoneyScriptAccessKey' => '(your key)'] + (($values['moneyBanker'] ?? '') !== '' ? ['BankerAvatar' => (string) $values['moneyBanker']] : []),
                'MySql' => self::lines(Settings::named('moneyDatabase'), $database ?? ['host' => 'localhost', 'database' => 'money', 'user' => 'opensim']),
            ]);
        }
        $helpers = in_array($module, ['BetaGridLikeMoneyModule', 'DTLNSLMoneyModule', 'Podex'], true) ? ['CurrencyRate' => (string) $values['currencyRate']] : [];
        $module === 'Podex' && ($helpers += ['CurrencyProvider' => 'podex', 'PodexMessage' => '"' . $values['podexMessage'] . '"', 'PodexUrl' => '"' . $values['podexUrl'] . '"']);
        $helpers === [] || $add('Helpers.ini', ['Helpers' => $helpers]);
    }

    /** The lines of the search: what the simulators call and where they register, the database and the events of the helpers. */
    private function searchLines(\Closure $add, array $values, string $url): void
    {
        $register = $values['provide'] ? [$this->ownRegister() => '"' . $this->urlOf('search', (string) $this->baseOf('search'), $values['registerPath']) . '"'] : [];
        ($values['include2do'] ?? true) && ($register['DATA_SRV_2do'] = '"' . ($this->twoDoRegister() ?? self::REGISTER_2DO) . '"');
        foreach ($values['registers'] as $url) {
            $register[self::registerKey($url)] = '"' . $url . '"';
        }
        ($values['webSearchUrl'] ?? '') !== '' && $add($this->robustFile(), ['LoginService' => ['SearchURL' => (string) $values['webSearchUrl']], 'GridInfoService' => ['search' => (string) $values['webSearchUrl']]]);
        $add('OpenSim.ini', [
            'Search' => ['Module' => 'OpenSimSearch', 'SearchURL' => "\"$url\""],
            'DataSnapshot' => ['index_sims' => 'true', 'gridname' => '"' . $this->grid->name() . '"'] + $register,
        ]);
        $values['provide'] && $add('Helpers.ini', ['Helpers' => ['HypEventsURL' => (string) $values['eventsUrl']]]);
    }

    /** The lines of the offline messages: the module chosen, V1 and its address or V2 and the connector of Robust; the sender of the mails. */
    private function offlineLines(\Closure $add, array $values, string $url, string $robust): void
    {
        $v2 = stripos((string) $values['offlineModule'], 'V2') !== false;
        $add('OpenSim.ini', ['Messaging' => $v2
            ? ['OfflineMessageModule' => '"Offline Message Module V2"', 'OfflineMessageURL' => '${Const|PrivateURL}:${Const|PrivatePort}']
            : ['OfflineMessageModule' => 'OfflineMessageModule', 'OfflineMessageURL' => $url]]);
        // V2: the connector of Robust that keeps them, commented in the distribution; V1: the address of the helpers, which relay
        // the messages between the grids that use them too (not a standard key of Robust)
        $v2 ? $add($robust, ['ServiceList' => ['OfflineIMServiceConnector' => '"${Const|PrivatePort}/OpenSim.Addons.OfflineIM.dll:OfflineIMServiceRobustConnector"']])
            : $add($robust, ['GridInfoService' => ['OfflineMessageURL' => $url]]);
        $values['provide'] && $add('Helpers.ini', ['Helpers' => ['MailSender' => (string) $values['mailSender']]]);
        // The database the helpers keep the messages in, when it is not the one of Robust
        $values['provide'] && ($values['offlineDatabase'] ?? null) !== null
            && $add($robust, ['Messaging' => self::lines(Settings::named('offlineDatabase'), $values['offlineDatabase'])]);
    }

    /**
     * The examples a page shows at its bottom, apart from its settings: an example of a list of destinations for the guide.
     *
     * @return array{examples?:list<array{label:string,description:list<string>,text:string}>}
     */
    private static function examples(string $page): array
    {
        return $page !== 'guide' ? [] : ['examples' => [['label' => 'guide_example',
            // What the format is, with the example of it
            'description' => ['guide_source_help_file', 'guide_source_help_pipe', 'guide_source_help_categories', 'guide_source_help_comments', 'guide_source_help_board'],
            'text' => implode("\n", [
            'Section 1', 'Display Name|yourgrid.org:8002/Region Name', 'Display Name|yourgrid.org:8002/Region Name/128/128/22',
            'Section 2', 'Display Name|othergrid.org:8002', 'Display Name|othergrid.org:8002/Region Name/128/128/22',
        ])]]];
    }

    /** @param array<string,array<string,?string>> $sections section => key => value, a key with no value a line of its own */
    private static function ini(array $sections): string
    {
        $text = [];
        foreach ($sections as $section => $keys) {
            $text[] = "[$section]";
            foreach ($keys as $key => $value) {
                $text[] = '    ' . ($value === null ? $key : "$key = $value");
            }
        }

        return implode("\n", $text);
    }

    /** The file of Robust of the grid: the one its config has, else the usual one of a hypergrid grid or of a closed one. */
    private function robustFile(): string
    {
        $file = $this->config()->file('Robust');

        return $file !== null && $file !== '' ? basename($file) : ($this->grid->isHypergrid() ? 'Robust.HG.ini' : 'Robust.ini');
    }

    /** The address of the service of a page: the one the grid sets, else where its helpers answer it on its site; null for none. */
    private function address(string $page): ?string
    {
        $said = self::value((array) Settings::named(self::PROVIDE[$page]['setting']), $this->config());
        if (is_string($said) && $said !== '') {
            return $said;
        }
        $base = $this->baseOf($page);

        return $base === null ? null : rtrim($base, '/') . '/' . ltrim($this->defaultPath($page), '/');
    }

    /** Where the helpers answer the service of a page, under the site: their base, and the page of the service. */
    private function defaultPath(string $page): string
    {
        $base = rtrim(\W4OS\Engine\Provisioning\Web\Services::pathOf((string) ($this->grid->helpersUrl() ?? '/helpers')), '/');
        if (self::PROVIDE[$page]['prefix'] ?? false) {
            return "$base/";
        }
        $default = (string) (Service::defaultPage(self::PROVIDE[$page]['service']) ?? self::PROVIDE[$page]['service']);
        $url = $this->grid->helperUrl($default);
        if ((self::PROVIDE[$page]['base'] ?? 'site') === 'helpers') {
            return $url !== '' ? $this->pathOf($page, $url) : $default;
        }

        return $url !== '' ? \W4OS\Engine\Provisioning\Web\Services::pathOf($url) : "$base/$default";
    }

    /**
     * The settings of a page.
     *
     * @return list<array<string,mixed>>
     * @throws NotFound for a page there is not
     */
    private static function entries(string $page): array
    {
        isset(self::PAGES[$page]) || throw NotFound::for("settings called '$page'");

        return Settings::page($page);
    }

    /** @param array<string,mixed> $entry */
    private static function fieldType(array $entry): string
    {
        return self::FIELD_TYPES[$entry['type']] ?? $entry['type'];
    }

    /**
     * The value of a setting as the grid says it, else its default, as its type reads; a secret masked.
     *
     * @param array<string,mixed> $entry
     */
    private static function value(array $entry, GridConfig $config): mixed
    {
        if ($entry['prefix'] ?? false) {
            return array_values($config->keys($entry['section'], '/^' . preg_quote($entry['key'], '/') . '/i'));
        }
        if (isset($entry['parts'])) {
            return self::parts($entry, $config);
        }
        $said = $config->find($entry['section'], $entry['key']);
        // Empty, or its quotes only, or what it is when left empty (emptyWrites, its constants as the file has them): the file says nothing
        $blank = isset($entry['emptyWrites']) ? [$entry['emptyWrites'], \W4OS\Engine\Config\ConfigReader::replaceConstants((string) $entry['emptyWrites'], $config->section('Const'))] : [];
        $said = $said === null || trim($said, " \t\"") === '' || in_array(trim($said, " \t\""), $blank, true) ? null : trim($said, " \t\"");
        if (($codec = Settings::type($entry['type'])) !== null) {
            $value = $said === null ? null : $codec->decode($said);

            return ($entry['secret'] ?? false) ? $codec->mask($value) : $value;
        }
        if ($entry['secret'] ?? false) {
            return $said === null ? '' : Settings::MASK;
        }
        if ($entry['multiple'] ?? false) {
            // Boxes all unchecked are a choice: none (the setting is there, empty), where no setting is its default
            if ($entry['type'] === 'checkboxes') {
                $section = $config->section($entry['section']);

                return array_key_exists($entry['key'], $section) ? self::list($section[$entry['key']]) : ($entry['default'] ?? []);
            }

            return $said === null ? ($entry['default'] ?? []) : ($entry['type'] === 'avatar' ? array_map('strtolower', self::list($said)) : self::list($said));
        }
        if ($said === null) {
            return $entry['default'] ?? null;
        }

        return match ($entry['type']) {
            'integer' => is_numeric($said) ? (int) $said : $said,
            'float' => is_numeric($said) ? (float) $said : $said,
            'bool' => in_array(strtolower($said), ['true', '1', 'yes', 'on'], true),
            // What OpenSimulator keeps as a URL is shown as the URI people give a viewer
            'login-uri' => Destination::loginUri($said) ?? $said,
            default => $said,
        };
    }

    /**
     * A value as the file keeps it, checked against its setting.
     *
     * @param array<string,mixed> $entry
     * @param ?string $current what the file says now
     */
    private static function checked(array $entry, mixed $value, ?string $current): string
    {
        $name = $entry['name'];
        $refuse = static fn(string $why): never => throw InvalidValue::because('invalid-request', "$why ($name)");
        if (($codec = Settings::type($entry['type'])) !== null) {
            is_array($value) || $refuse('a value of parts is expected');

            return self::quoted($codec->encode($value, $current === null ? null : trim($current, " \t\"")));
        }
        if ($entry['multiple'] ?? false) {
            $list = is_array($value) ? $value : self::list((string) $value);
            // The UUIDs in small letters, the names as they are typed
            $list = array_values(array_unique(array_filter(array_map(static fn($v): string => $entry['type'] === 'avatar' ? strtolower(trim((string) $v)) : trim((string) $v), $list), 'strlen')));
            foreach ($list as $item) {
                $entry['type'] === 'avatar' && !Uuid::isValid($item) && $refuse("'$item' is not the UUID of an avatar");
                isset($entry['options']) && !isset($entry['options'][$item]) && $refuse("'$item' is not a choice. Choices: " . implode(', ', array_keys($entry['options'])));
            }

            return '"' . implode(', ', $list) . '"';
        }
        if ($entry['type'] === 'bool') {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
        }
        $value = trim((string) (is_scalar($value) ? $value : ''));
        // What the grid info sends is ASCII only: refused otherwise, its ASCII form proposed
        ($entry['section'] ?? '') === 'GridInfoService' && !\W4OS\Engine\Config\GridInfoText::sendable($value) &&
            $refuse("'$value' has characters " . \W4OS\Engine\Config\GridInfoText::WHY . ": '" . \W4OS\Engine\Config\GridInfoText::ascii($value) . "' instead");
        if ($value !== '') {
            match ($entry['type']) {
                'url' => preg_match('#^https?://[^\s"<>/]+(/[^\s"<>]*)?$#i', $value) === 1 || $refuse("'$value' is not an address (https://...)"),
                'login-uri' => preg_match('/^[a-z0-9.-]+(:\d+)?$/i', (string) Destination::loginUri($value)) === 1 || $refuse("'$value' is not the login URI of a grid: host:port"),
                'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false || $refuse("'$value' is not an email address"),
                'integer' => preg_match('/^-?\d+$/', $value) === 1 || $refuse("'$value' is not a whole number"),
                'float' => is_numeric($value) || $refuse("'$value' is not a number"),
                default => true,
            };
        }
        isset($entry['options']) && !isset($entry['options'][$value]) && $refuse(
            "'$value' is not a choice. Choices: " . implode(', ', array_keys($entry['options'])),
        );

        return self::quoted(self::kept($entry, $value));
    }

    /**
     * A database a section says in keys of their own (`parts`: the [MySql] of the money server), null when it names none; the
     * password masked.
     *
     * @param array<string,mixed> $entry
     * @return ?array<string,mixed>
     */
    private static function parts(array $entry, GridConfig $config): ?array
    {
        $said = [];
        foreach ($entry['parts'] as $part => $key) {
            $said[$part] = trim((string) $config->find($entry['section'], $key), " \t\"");
        }
        if ($said['database'] === '') {
            return null;
        }
        // The main database of the grid, its keys written for the money server: its default
        $main = \W4OS\Engine\Data\Database::Robust->connection($config);
        if ($main !== null && $main->database === $said['database'] && $main->user === $said['user']
            && strcasecmp($main->host ?: $main->source, $said['host'] ?: 'localhost') === 0 && (int) ($main->port ?? 3306) === (int) ($said['port'] ?: 3306)) {
            return null;
        }

        return [
            'host' => $said['host'] ?: 'localhost',
            'port' => ctype_digit($said['port']) ? (int) $said['port'] : null,
            'database' => $said['database'],
            'user' => $said['user'],
            'password' => $said['password'] !== '' ? Settings::MASK : '',
            'options' => [],
        ];
    }

    /**
     * A value as the file keeps it: the login URI given in any form (host:port, http://, hop://) as the URL OpenSimulator says at
     * get_grid_info and the viewers log in at (`http://host:port/`).
     *
     * @param array<string,mixed> $entry
     */
    private static function kept(array $entry, string $value): string
    {
        return $entry['type'] === 'login-uri' && $value !== '' && ($url = Destination::loginUrl($value)) !== null ? "$url/" : $value;
    }

    /**
     * The lines of a setting to write by hand, by key: its value as the file keeps it, a key or a password named, never given.
     *
     * @param array<string,mixed> $entry
     * @return array<string,string>
     */
    private static function lines(array $entry, mixed $value): array
    {
        $database = is_array($value) ? ['password' => 'your_password'] + $value : ['host' => 'localhost', 'database' => '', 'user' => '', 'password' => 'your_password'];
        if (isset($entry['parts'])) {
            return array_combine(array_values($entry['parts']), array_map(
                static fn(string $part): string => $part === 'password' ? '(your password)' : (string) ($database[$part] ?? ''),
                array_keys($entry['parts']),
            ));
        }
        if (($codec = Settings::type($entry['type'])) !== null) {
            return [$entry['key'] => '"' . $codec->encode(['password' => 'your_password'] + $database) . '"'];
        }
        if ($entry['secret'] ?? false) {
            return [$entry['key'] => '(your key)'];
        }

        return [$entry['key'] => is_array($value) ? implode(', ', array_map('strval', $value)) : self::kept($entry, (string) ($value ?? ''))];
    }

    /**
     * A value of parts as a page sends it, checked.
     *
     * @param array<string,mixed> $entry
     * @return array<string,mixed>
     */
    private static function partsValue(array $entry, mixed $value): array
    {
        is_array($value) || throw InvalidValue::because('invalid-request', "a value of parts is expected ({$entry['name']})");
        isset($value['port']) && $value['port'] !== '' && !ctype_digit((string) $value['port'])
            && throw InvalidValue::because('invalid-request', "'{$value['port']}' is not a port ({$entry['name']})");

        return $value;
    }

    /**
     * The keys a database in parts is written in, from a value of parts: a part not given, or the mask of the password, as it is now.
     *
     * @param array<string,mixed> $entry
     * @param array<string,mixed> $value
     * @param \Closure(string):?string $current what a key says now
     * @return array<string,string> by key
     */
    private static function partsOf(array $entry, array $value, \Closure $current): array
    {
        $keys = [];
        foreach ($entry['parts'] as $part => $key) {
            $given = $value[$part] ?? null;
            $keep = $given === null || ($part === 'password' && $given === Settings::MASK);
            $text = $keep ? trim((string) $current($key), " \t\"") : trim((string) $given);
            ($text !== '' || $part === 'password') && ($keys[$key] = self::quoted($text));
        }

        return $keys;
    }

    /** A value as an ini file keeps it: as it is when it is a word, else between quotes. */
    private static function quoted(string $value): string
    {
        return preg_match('/^[A-Za-z0-9_.+-]*$/', $value) === 1 ? $value : '"' . str_replace('"', '', $value) . '"';
    }

    /** @return list<string> the items of a list as the files keep it, separated by commas, spaces or semicolons */
    private static function list(string $text): array
    {
        return array_values(preg_split('/[\s,;]+/', trim($text, " \t\""), -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    /**
     * The file of the grid a setting is written in: the file of its instance that says it already, else the file of its instance (the
     * Robust config, the one of a standalone; the OpenSim.ini, the MoneyServer.ini, the Helpers.ini of the grid). For a process, the
     * same key in a file of another instance is never the one: it does nothing there; the helpers read every file of the grid.
     * Null for a setting of Robust where the grid has no config of Robust (a grid a site describes from its login address).
     *
     * @param array<string,mixed> $entry
     */
    private function fileOf(array $entry): ?string
    {
        $config = $this->config();
        // A process reads only its own files: the same key in another one does nothing there (the [Messaging] of the simulators in
        // Robust); the helpers read theirs where the grid says them (Robust, the simulators, Helpers.ini)
        $own = $entry['instance'] === 'helpers' ? null : (Settings::INSTANCES[$entry['instance']]['role'] ?? null);
        foreach (array_filter(self::FILES, static fn(string $role): bool => $own === null || $role === $own) as $role) {
            $file = $config->file($role);
            if ($file !== null && $file !== '' && is_file($file)) {
                $ini = array_change_key_case(ConfigReader::file($file));
                if (array_key_exists(strtolower($entry['key']), array_change_key_case($ini[strtolower($entry['section'])] ?? []))) {
                    return $file;
                }
            }
        }
        $dir = rtrim($this->grid->directory(), '/');

        return match ($entry['instance']) {
            'robust' => $this->grid->isStandalone() ? "$dir/config-include/StandaloneCommon.ini" : $this->grid->robustIni(),
            'helpers' => HelpersConfig::path($dir),
            default => $dir . '/' . Settings::INSTANCES[$entry['instance']]['file'],
        };
    }

    /**
     * The config of each simulator of the grid, the file it starts with.
     *
     * @return list<string>
     */
    private function simulatorFiles(): array
    {
        $config = $this->config();
        $files = [];
        foreach (array_keys($config->tree()['simulators'] ?? []) as $name) {
            ($file = $config->file("simulators/$name")) !== null && ($files[] = $file);
        }

        return $files;
    }

    /** The config of the grid as it reads it: its files on this machine, or the one an application gives (Grid::config()). */
    private function config(): GridConfig
    {
        return $this->grid->config() ?? new GridConfig();
    }
}
