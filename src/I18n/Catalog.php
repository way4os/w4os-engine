<?php

declare(strict_types=1);

namespace W4OS\Engine\I18n;

use W4OS\Engine\Api\Problem;

/**
 * The texts the websites of a grid show its people (registration, sign-in, account, lost password, email confirmation, avatars
 * of the grid, and one per problem code of the API), and their translations: one source for every bridge (the Grav plugin, w4os).
 * The engine itself does not translate them: it ships them as gettext files, that a bridge turns into its own format.
 *
 * Each text has a stable key (the `msgctxt` of the gettext files), the English text (`msgid`) and its translation (`msgstr`).
 * The text of a problem code is `error_` and the code with `_` for `-` (`error_name_taken`).
 *
 *     Catalog::messages('fr_FR');   // ['register_title' => 'Créer mon avatar', ...], the translated texts only
 *     Catalog::messages('en');      // the English texts
 *     Catalog::file('fr_FR');       // share/languages/w4os-engine-fr_FR.po
 *     Catalog::statusKey('pending'); // status_pending; roleKey('god-like'): role_god_like, the texts of an avatar's status and role
 *     Catalog::plural('fr_FR', 'profile_age_days', 1); // '%d jour': a text that changes with a number, in the form of that number
 *
 * A text that changes with a number has its English singular in SINGULARS, its plural in MESSAGES; the gettext files have it as
 * msgid and msgid_plural, a form for each that the language has (PLURAL_FORMS, the `Plural-Forms` of their header).
 *
 * To change a text, edit MESSAGES, then run `composer translations` (the .pot, and the .po files merged with it).
 */
final class Catalog
{
    public const DOMAIN = 'w4os-engine';

    /** The language of the source texts. */
    public const SOURCE = 'en';

    /** The languages of the catalog. */
    public const LOCALES = ['cy_GB', 'de_DE', 'fr_FR', 'it_IT', 'nl_NL', 'pt_BR'];

    /**
     * The texts whose English waits to be agreed before it is translated: shown in English in every language meanwhile. A text
     * leaves the list when its translations are written (the tests hold the two together).
     *
     * @var list<string>
     */
    public const PENDING = [
        'notice_locked_setting', 'notice_login_uri_alias', 'admin_platform', 'account_menu', 'menu_when_signed_in', 'menu_signed_in', 'menu_signed_out', 'menu_when_avatar', 'menu_with_avatar', 'menu_without_avatar', 'menu_when_level', 'health_restart_removed', 'group_grid_services', 'group_login_service', 'login_service_help', 'service_home', 'service_im', 'health_guide_cached', 'health_guide_cached_none', 'health_guide_cached_meanwhile', 'health_guide_cached_missing', 'value_set_on', 'error_search_engine_needed', 'error_grid_api_refused', 'site_login_page_help', 'provide_search', 'search_engine_required',
        'ask_restart_instance', 'restart_choice_wait', 'restart_choice_now',
        'site_confirm_email', 'site_confirm_email_help',
        'site_terms_page', 'site_terms_page_help',
        'confirm_button',
        'parcels_count', 'parcels_search',
        'settings_web_map', 'web_map_intro', 'setting_map_center', 'setting_map_center_help', 'map_center_default',
        'site_hypergrid_examples', 'site_hypergrid_examples_help', 'site_hypergrid_count', 'site_hypergrid_count_help', 'shortcode_tp_link', 'shortcode_tp_link_help',
        'shortcode_getting_started_help', 'shortcode_hypergrid_visit_help', 'shortcode_option_content', 'shortcode_option_footer', 'shortcode_option_destination', 'shortcode_option_label',
        'detail_up', 'error_email_unconfirmed', 'error_name_held', 'grid_info_intro', 'web_address_native', 'web_address_override', 'error_estate_shared', 'error_page_set_elsewhere', 'error_source_not_readable',
        'error_token_refused', 'notice_import_enable_start', 'notice_import_module_found', 'notice_import_module_missing',
        'notice_import_module_package', 'notice_import_no_region', 'notice_import_read_access', 'notice_import_switch',
        'notice_in_place_enable', 'notice_install_account', 'notice_map_package', 'notice_plan_reserves_nothing',
        'notice_region_removed', 'notice_region_roles_later', 'notice_registered_mail_failed',
        'notice_restore_estate_missing', 'notice_restore_estate_unchecked', 'notice_restore_start',
        'notice_robust_config_elsewhere', 'notice_robust_config_line', 'notice_robust_config_remove',
        'notice_robust_restart_roles', 'notice_setting_file_unwritable', 'notice_setting_file_unwritable_unkept',
        'notice_setting_no_files', 'settings_set_by_hand', 'notice_start_simulator', 'notice_start_simulator_regions', 'registered_not_sent',
        // The admin of a site, new
        'setting_reserved_names_help', 'admin_settings', 'admin_connection', 'admin_site', 'admin_shortcodes', 'site_helpers', 'action_show', 'action_hide',
        // The pages of the services, after their review
        'group_links', 'search_intro', 'search_help_local', 'search_help_external', 'search_help_both', 'offline_intro', 'offline_module_label',
        'admin_health_issues_one', 'admin_health_issues_other',
        // The address of a page of the grid, in three ways
        'web_address_helpers', 'web_profile_tags_help',
        // The search of the list of the simulators
        'simulators_search',
        // Another avatar, by someone who has one
        'another_title', 'another_text', 'another_button', 'another_made',
        // What must restart for changes of the config to apply, and the button that does it
        'action_restart_robust', 'action_restart_grid', 'action_restart_simulators', 'action_restart_named', 'restart_choices_help', 'ask_restart_robust', 'ask_restart_grid', 'ask_restart_simulators',
        'notice_restart_robust', 'notice_restart_grid', 'notice_restart_simulators', 'notice_restart_simulator',
        // The pages of an account
        'setting_register_default', 'site_login_page',
        // The splash page
        'settings_splash', 'setting_splash_blocks', 'setting_splash_blocks_help', 'splash_block_logo',
        // The names of the blocks of a site, as an editor lists them
        'block_grid_info', 'block_grid_status', 'block_profile', 'block_popular_places', 'block_search', 'block_destination_guide',
        'block_new_avatars', 'block_directory_info', 'block_motd', 'block_map', 'shortcode_base_url',
        // What a site says of itself and of its lists
        'action_filter', 'list_not_described', 'settings_not_described', 'settings_need_api', 'admin_connection_settings', 'site_connected',
        'site_not_connected', 'site_not_connected_where', 'site_connect', 'site_needs_pdo_mysql',
        'site_engine', 'site_engine_bundled', 'site_engine_bundled_help', 'site_engine_remote', 'site_engine_remote_help',
        'site_database', 'site_api_url', 'site_api_url_help', 'site_api_key', 'site_api_key_help', 'site_grid',
        'site_grid_help', 'site_helpers_url', 'site_helpers_url_help', 'site_admin_level', 'site_admin_level_help',
        'site_send_mail', 'site_send_mail_help', 'health_group_grid_info', 'health_group_pages', 'health_group_php',
        'health_group_guide', 'health_group_php_fpm', 'health_group_cache', 'health_group_options', 'health_group_modules',
        'health_group_runtime', 'health_group_files', 'health_group_settings', 'health_group_other',
    ];

    /**
     * How each language picks the form of a number, as gettext says it (`Plural-Forms`). Catalog::pluralIndex() is the same rule.
     */
    public const PLURAL_FORMS = [
        'en' => 'nplurals=2; plural=(n != 1);',
        'cy_GB' => 'nplurals=4; plural=(n==1) ? 0 : (n==2) ? 1 : (n != 8 && n != 11) ? 2 : 3;',
        'de_DE' => 'nplurals=2; plural=(n != 1);',
        'fr_FR' => 'nplurals=2; plural=(n > 1);',
        'it_IT' => 'nplurals=2; plural=(n != 1);',
        'nl_NL' => 'nplurals=2; plural=(n != 1);',
        'pt_BR' => 'nplurals=2; plural=(n > 1);',
    ];

    /** The texts that change with a number, by key: their English singular (MESSAGES has their plural). */
    public const SINGULARS = [
        'profile_age_days' => '%d day',
        'regions_count' => '%d region',
        'parcels_count' => '%d parcel',
        'avatars_count' => '%d avatar',
        'posts_count' => '%d post',
        'simulators_count' => '%d simulator',
        'filters_active' => '%d active filter',
        'count_avatars_short' => '%d av.',
        'count_prims' => '%d prim',
        'count_scripts' => '%d script',
    ];

    /** The texts, by key, in English. Placeholders are the ones of printf (%s, %1$s, %d). */
    public const MESSAGES = [
        // Home
        'welcome_title' => 'Welcome to %s',
        'guide_title' => 'Destinations guide',
        'map_title' => 'Map',

        // Registration
        'register_title' => 'Create My Avatar',
        'register_text' => 'Choose a name below. This is how people will see you in-world.',
        'register_button' => 'Create My Avatar',
        'another_title' => 'Create Another Avatar',
        'another_text' => 'It has the email of your avatar. You log in with its name and its own password.',
        'another_button' => 'Create Avatar',
        'another_made' => 'Avatar %s created. Log in with its name and its password.',
        // The link to the registration page (menu, sign-in page)
        'register' => 'Register',
        'have_avatar' => 'Already have an avatar?',
        'first_name' => 'First name',
        'last_name' => 'Last name',
        'first_name_help' => 'First name must start with a letter and contain only letters and numbers',
        'last_name_help' => 'Last name must start with a letter and contain only letters and numbers',
        'email' => 'Email',
        'password' => 'Password',
        'password_confirm' => 'Confirm password',
        'password_help' => 'The same password logs you in here and in-world.',
        'model' => 'Choose the first outfit for your avatar.',
        'model_help' => 'You can always change your appearance in-world.',
        'terms_agree' => 'I agree to the terms on page %s.',
        'registered' => 'Avatar %s created successfully. Log in with its name or your email.',
        'registered_confirm' => 'Almost there: click the link in the email sent to you to create %s.',
        'registered_not_sent' => "The confirmation mail could not be sent.\nAsk for a new one below to create %s\nOr contact the managers of the grid",
        'registered_test' => 'Almost there. Test site, no mail: create %1$s with this link: %2$s',

        // Email confirmation
        'confirm_title' => 'Confirm your email',
        'confirm_text' => 'Your avatar is created once you click the link in the email we sent you. Nothing within a few minutes? Check your spam folder.',
        'confirmed' => 'Your email is confirmed, %s is ready. You can log in now, here and in-world.',
        'resend_title' => 'Get a new link',
        'resend_button' => 'Send a new link',
        'confirm_resent' => 'A new link is on its way.',
        'confirm_resent_test' => 'Test site, no mail: confirm with this link: %s',
        'avatar_name' => 'Avatar Name',

        // Log in, lost password
        'login_title' => 'Login',
        'log_in' => 'Log in',
        'logout' => 'Logout',
        'login' => 'Avatar name or email',
        // The headline of a refused sign-in, above the reason (error_account_disabled, error_email_unconfirmed...)
        'sign_in_failed' => 'Login failed',
        'forgot_title' => 'Forgotten password',
        'forgot_text' => 'Type the name of your avatar or your email: you will get a link to choose a new password.',
        'forgot_button' => 'Send me a link',
        'forgot_sent' => 'If an avatar has this name or this email, a link is on its way to its address.',
        'forgot_test' => 'Test site, no mail: the link of a new password is not shown here, the engine API gives it (send: false).',
        'reset_title' => 'Reset Password',
        'reset_text' => 'Choose the new password of your avatar.',
        'reset_no_token' => 'This page opens from the link in the email you received.',
        'reset_button' => 'Save the new password',
        'reset_done' => 'Your password is changed. You can log in with it now.',
        'new_password' => 'New password',
        'current_password' => 'Current password',

        // My avatar
        'account_title' => 'Avatar Profile',
        'born' => 'Born',
        'profile_title' => 'Profile',
        'profile_text' => 'What other people see of you in-world (the picture and the interests are set in the viewer).',
        'about' => 'About',
        'wants' => 'Wants to',
        'skills' => 'Skills',
        // The check boxes of a profile, as the API names them (Avatar::profileFlags()): want_ or skill_ and the name, - as _
        'want_build' => 'Build',
        'want_explore' => 'Explore',
        'want_meet' => 'Meet',
        'want_group' => 'Group',
        'want_buy' => 'Buy',
        'want_sell' => 'Sell',
        'want_be_hired' => 'Be Hired',
        'want_hire' => 'Hire',
        'skill_textures' => 'Textures',
        'skill_architecture' => 'Architecture',
        'skill_event_planning' => 'Event Planning',
        'skill_modeling' => 'Modeling',
        'skill_scripting' => 'Scripting',
        'skill_custom_characters' => 'Custom Characters',
        'languages' => 'Languages',
        'real_life' => 'Real life',
        'profile_url' => 'Web page',
        'edit_profile' => 'Edit profile',
        // The free text under the check boxes of the wants and the skills
        'profile_other' => 'Other',
        // The tabs of a profile, in the order of the legacy profile of Firestorm but named for any grid, and what names them for a
        // screen reader
        'profile_sections' => 'Profile sections',
        'profile_tab_inworld' => 'In-world',
        'profile_tab_about' => 'About',
        'profile_tab_web' => 'Web',
        // The stream of the avatar (w4os-flux), the tab the viewers call Feed
        'profile_tab_feed' => 'Feed',
        'post_label' => 'New post',
        'post_help' => 'Plain text, 1000 characters at most.',
        'action_save' => 'Save',
        // The settings of the avatar models, in the words of w4os-wp (its rule, its help in five points, the preview of the models)
        'settings_models' => 'Avatar Models',
        'settings_avatars' => 'Avatar Settings',
        // The page of the grid: what it is, the ways to reach its Robust, its services apart, what the numbers leave out
        // The page of a simulator: its address, its console, its database
        'group_simulator' => 'Simulator',
        'group_console' => 'Console',
        'group_database' => 'Database',
        'setting_simulator_uri' => 'Simulator URI',
        'setting_http_port' => 'HTTP Port',
        'setting_simulator_database' => 'Simulator Database',
        'db_default_opensim' => "Default: the grid's simulator database, else its main database.",
        'settings_grid' => 'Grid Settings',
        'settings_menu_grid' => 'Grid',
        'group_grid_info' => 'Grid Info',
        'group_robust' => 'Robust',
        'group_services' => 'Services',
        'group_grid_services' => 'Grid services',
        'group_login_service' => 'Login Service',
        'group_avatars' => 'Avatars',
        'setting_robust_uri' => 'Robust URI',
        'setting_robust_uri_help' => "Robust's private address, which the simulators call for the grid services.",
        'setting_robust_database' => 'ROBUST Database',
        'setting_console_user' => 'Console User',
        'setting_console_pass' => 'Console Password',
        'setting_console_port' => 'Console Port',
        'setting_assets_service_uri' => 'Assets Service URI',
        'setting_profile_service_uri' => 'Profile Service URI',
        'uri_default_robust' => 'Default: the address of Robust.',
        'uri_default_login' => 'Default: the login URI.',
        'login_service_help' => 'The addresses the login gives the viewers, one for each service. Leave a field empty to use the login URI.',
        'setting_profile_page' => 'Profile Page',
        'setting_exclude_from_stats' => 'Exclude from stats',
        'setting_exclude_from_stats_help' => 'Accounts without email address are usually test or service accounts, created from the console. Uncheck only if you have real avatars without email address.',
        'exclude_models' => 'Models',
        'exclude_nomail' => 'Accounts without mail address',
        'exclude_hypergrid' => 'Hypergrid visitors',
        'setting_allow_multiple_avatars' => 'Allow multiple avatars',
        'setting_reserved_names' => 'Forbidden names',
        'setting_reserved_names_help' => 'No new avatar may use one of them as its first or last name. Leave empty to forbid Default, Test, Admin and each word of the grid name.',
        'settings_economy' => 'Economy Settings',
        'settings_search' => 'Search Engine Settings',
        'settings_guide' => 'Destinations Guide Settings',
        'settings_splash' => 'Splash page',
        'setting_splash_blocks' => 'Blocks',
        'setting_splash_blocks_help' => 'What the splash page shows when the helpers provide it.',
        'splash_block_logo' => 'Logo',
        'settings_offline' => 'Offline Messages Settings',
        'settings_assets' => 'Web Assets Server',
        'settings_map' => 'Map Settings',
        'settings_menu_economy' => 'Economy',
        'settings_menu_search' => 'Search Engine',
        'settings_menu_guide' => 'Destination Guide',
        'settings_menu_offline' => 'Offline Messages',
        'settings_menu_assets' => 'Web Assets',
        'settings_menu_map' => 'Map',
        // The page of the map (GridSettings, Settings [Map])
        'setting_map_module' => 'Renderer',
        'setting_map_module_help' => 'Warp3D gives a more detailed rendering but uses more server resources. Use the default module on servers with limited resources.',
        // The names of the modules, as the config writes them
        'map_module_simple' => 'MapImageModule',
        'map_module_warp3d' => 'Warp3DImageModule',
        'setting_map_terrain' => 'Terrain textures',
        'setting_map_prims' => 'Objects',
        'setting_map_prims_help' => 'Slow to draw on a region with many objects.',
        'setting_map_prim_textures' => 'Object textures',
        'setting_map_meshes' => 'Meshes and sculpties',
        'setting_map_refresh' => 'Refresh',
        'setting_map_refresh_help' => 'Seconds between two tiles of a running region, 0 at its start only.',
        'setting_map_tiles_directory' => 'Tiles folder',
        // The page of the web map (GridSettings webmap, Settings [WebMap])
        'settings_web_map' => 'Web Map Settings',
        'web_map_intro' => 'The map of the grid on the site.',
        'setting_map_center' => 'Center',
        'setting_map_center_help' => 'The region the map opens on.',
        'map_center_default' => 'The default region of the grid',
        'settings_saved' => 'Settings saved.',
        'provide_economy' => 'Provide Economy Helper',
        'provide_search' => 'Provide search engine',
        'search_engine_required' => 'The web search page of the helpers needs it.',
        'provide_guide' => 'Provide Destinations Guide Service',
        'provide_offline' => 'Provide Offline Messages Service',
        'provide_offline_help' => 'Honor "Email me IMs when I\'m offline" viewer option.',
        'provide_assets' => 'Provide Web Assets Server',
        'provide_assets_help' => 'A web assets server is required to display in-world assets (from the grid) on the website (e.g. profile pictures).',
        'provide_path' => 'Path',
        'provide_offline_help_core' => 'OpenSimulator core offline messages module doesn\'t handle e-mail forwarding option available in the viewer settings.',
        'economy_helper_uri' => 'Economy Helper URI',
        'economy_help_helpers' => 'Economy helpers are additional scripts needed if you implement economy on your grid (with real or fake currency).',
        'economy_help_scripts' => 'Helper scripts allow communication between the money server and the grid: current balance update, currency cost estimation, land and object sales, payments...',
        'economy_help_module' => 'This plugin only provides the web helpers required by the money server module. A third-party module must be installed and configured on the simulator, for example:',
        'economy_help_modules' => 'Gloebit (gloebit.com), Podex (podex.info), DTL/NSL Money Server (nsl.tuis.ac.jp)',
        'economy_help_binaries' => 'Ready to use binaries and example config files can be downloaded here: github.com/way4os/w4os-helpers',
        'gloebit_configuration' => 'Gloebit Configuration',
        'gloebit_help_crash' => 'Gloebit module needs to be configured before restarting the region, otherwise it could crash the simulator.',
        'gloebit_help_linux' => 'For Linux, see README-Gloebit.md (github.com/way4os/w4os-helpers) to avoid certificate-related errors.',
        'gloebit_help_register' => 'Register an account or connect on gloebit.com and Follow instructions on dev.gloebit.com to setup an app for your grid/simulator.',
        'gloebit_help_config' => 'Add Gloebit configuration in OpenSim.ini.',
        'gloebit_help_dll' => 'Download the latest dll in your OpenSimulator bin/ folder (rename it Gloebit.dll), from github.com/way4os/opensim-kit or dev.gloebit.com',
        'money_script_access_key' => 'Money Script Access Key',
        'money_script_access_key_help' => 'Choose a unique access key and set it in MoneyServer.ini',
        'search_engine_url' => 'Search Engine URL',
        'search_url_help_viewer' => 'URL of the search engine used by the viewer to provide search results (without arguments).',
        'search_url_help_web' => 'Please note that Search URL is different from Web search URL, which is not handled by W4OS currently. Web search is relevant if you have a web search page dedicated to grid content, providing results with in-world URLs (hop:// or secondlife://). It is optional and is referenced here only to disambiguate settings which unfortunately have similar names.',
        'search_register_url' => 'Search Register URL',
        'search_include_2do' => 'Include 2do.directory',
        'search_registers' => 'Other Search Registers',
        'search_register_help_2do' => "Registering on 2do.directory is recommended: other grids' search then finds this grid's regions too.",
        'web_search_url' => 'Web Search URL',
        'web_search_help' => 'A web page where people search the places, events and people of the grid; the viewers open it from their search window. The Search Engine URL above is another thing: the simulators call it, nobody sees it.',
        'search_register_help_data' => 'Data service, used to register regions, objects or land for sale.',
        'search_register_help_prefix' => 'Each line must have a unique identifier beginning with "DATA_SRV_"',
        'events_help_fetch' => 'HYPEvents Server URL, used to fetch upcoming events and make them available in search.',
        'search_intro' => "Search for the grid's places, events and classifieds, from the viewer search window.",
        'search_help_local' => 'Enable to have this site answer viewer searches for the regions that register here.',
        'search_help_external' => 'Disable to use the search engine of another server, like 2do Directory.',
        'search_help_both' => 'Either way, the regions can register on other search engines too, to be found from other grids.',
        'search_help_module' => 'Search features require the installation of OpenSimSearch Module on OpenSimulator.',
        'search_help_binary' => 'Ready to use OpenSimSearch.Modules.dll binary can be found here: github.com/way4os/w4os-helpers',
        'guide_url' => 'Destinations Guide URL',
        'guide_source_help_file' => 'A text file with a formatted list of destinations.',
        'guide_source_help_where' => 'The source can be an URL or the full path of a local file your web server can access.',
        'guide_source_help_name' => 'A file name alone is read in the config folder of the grid.',
        'guide_example' => 'Example of a destinations file',
        'snippet_ini' => 'Lines to add to %s',
        'snippet_example' => 'Example',
        // The cards of the dashboard of a site, as the blocks of w4os-wp
        'dashboard_grid_info' => 'Grid Info',
        'dashboard_grid_status' => 'Grid Status',
        // The link of the grid info that adds the grid to the viewer (addGrid of the info of a grid)
        'grid_add_to_viewer' => 'Add this grid to your viewer',
        // The button that adds a grid to the viewer (%1$s its name), and the Connect block of a site: its steps, a button each in the same
        // mood (start_avatar, start_add_grid, start_login); %s the avatar in start_avatar_done
        'viewer_add_grid' => 'Add %1$s to your viewer',
        'viewer_add_grid_other' => 'secondlife:// link',
        'viewer_login_uri_by_hand' => 'Or add it in the grid manager of your viewer with its login URI:',
        'copy' => 'Copy',
        'copied' => 'Copied',
        'start_title' => 'Connect',
        'start_avatar' => 'Create your avatar',
        'start_avatar_done' => 'Signed in as %s',
        'start_add_grid' => 'Add the grid',
        'start_login' => 'Log in',
        // The same button for an avatar that has been in the world already
        'start_login_done' => 'Enjoy!',
        'start_done' => 'Done',
        // The link under the last news of a site, to its news page
        'home_all_news' => 'All news',
        // The block of a site for the visitors who have an avatar on another grid (the grid reachable by hypergrid): its title, what to
        // do, the button that takes them there
        'hg_visit_title' => 'Visit from another grid',
        'hg_visit_text' => "Already have an avatar on another OpenSim grid? Visit us without creating one: enter this address in your viewer's map or search.",
        'hg_visit_go' => 'Teleport here',
        // The same with grids an avatar may come from (%s: their names, list_or), when the site names some
        'hg_visit_text_examples' => "Already have an avatar on another OpenSim grid, like %s? Visit us without creating one: enter this address in your viewer's map or search.",
        // The last two of a list of choices (A, B or C: the others before them, joined by a comma)
        'list_or' => '%1$s or %2$s',
        'total' => 'Total',
        // The tips of the fields of the settings pages, under their label: a few words
        'tip_models_match' => 'How a model is recognised',
        'tip_models_pattern' => 'Part of the model names',
        'tip_economy_url' => 'Where currency.php and landtool.php are',
        'tip_gloebit_environment' => 'Sandbox to test, production to sell',
        'tip_gloebit_keys' => 'From your Gloebit merchant account',
        'tip_podex_message' => 'Shown before the teleport',
        'tip_podex_url' => 'Where the Podex terminals are',
        'tip_search_url' => 'Used directly by the simulators',
        'tip_offline_url' => 'Called by the simulators',
        // The message of the day of a grid that sets none (Grid::motd()): the name of the grid, the name of the avatar or the word for a visitor
        'motd_welcome' => 'Welcome to %1$s, %2$s!',
        'motd_visitor' => 'traveler',
        // The welcome of a page (Grid::welcome()): the name of the avatar signed in, or the word when nobody is
        'motd_avatar' => 'Welcome, %s',
        'motd_avatar_visitor' => 'Avatar',
        'guide_source_help_pipe' => 'Destination name and teleport URL are separated by a pipe (|) character.',
        'guide_source_help_categories' => 'Lines containing only text are interpreted as categories.',
        'guide_source_help_comments' => 'Lines beginning with "#" or "//" are ignored.',
        'guide_source_help_board' => 'The format is identical to the format used by the in-world object Gudz Teleport Board so the same source URL can be used for both.',
        'guide_help_feature' => 'Destinations guide is a Viewer 3 feature, providing a window with places suggestions.',
        'guide_help_places' => 'While it is not mandatory, and not every avatar will benefit from it, it is a useful way to provide them a list of must-see places, from your own grid or outside.',
        'offline_helper' => 'Offline Messages Helper',
        'assets_url' => 'Web Assets Server URL',
        'assets_external_help' => 'If \'Provide Web Assets Server\' is disabled, it is necessary to install a third-party service and enter its URL here to ensure the proper functioning of the plugin.',
        'assets_path_help' => 'Any path under the site: the engine serves the pictures there, whatever the helpers.',
        'models_match' => 'Match',
        'models_match_first' => 'First Name',
        'models_match_any' => 'Any',
        'models_match_last' => 'Last Name',
        'models_match_uuid' => 'Custom list',
        'models_pattern' => 'Name',
        'models_list' => 'Select Models',
        'models_list_placeholder' => 'Select one or more existing avatars',
        'action_save_changes' => 'Save Changes',
        // A secret of a form, shown or hidden again
        'action_show' => 'Show',
        'action_hide' => 'Hide',
        'models_preview' => 'Models Preview',
        'models_none' => 'No models found.',
        'models_help_choice' => 'If avatar models are defined, the avatar creation form offers a choice of them, which determines the initial outfit of the new avatar.',
        'models_help_create' => 'The grid administrator needs to create each model from the ROBUST console, log in with the viewer, customize the outfit, and add a profile picture.',
        'models_help_not_users' => 'The avatars used for the models should never be avatars that people use.',
        'models_help_outfit' => 'The new avatar will wear the same outfit as the model at the time of registration.',
        'models_help_rule' => 'If the model assignment rule is based on the name, each newly created avatar matching that rule will be automatically added to the list.',
        'action_post' => 'Post',
        'action_new_avatar' => 'New Avatar',
        'action_create_avatar' => 'Create Avatar',
        'action_delete_post' => 'Delete',
        'ask_delete_post' => 'Delete this post?',
        'manage_post' => 'Your post is published.',
        'manage_delete_post' => 'Your post is deleted.',
        'profile_tab_interests' => 'Interests',
        'profile_tab_picks' => 'Picks',
        'profile_tab_classifieds' => 'Classifieds',
        'profile_tab_real_life' => 'Real life',
        'profile_tab_notes' => 'My Notes',
        // The tab of the edit page after the viewer's: the email, the role, the password
        'profile_tab_account' => 'Account',
        // The in-world tab of the edit page: the UUID of the avatar, its partner, the box of PUBLISHED_FLAG
        'profile_key' => 'Key',
        'profile_picture' => 'Picture',
        'partner' => 'Partner',
        'show_in_search' => 'Show in search',
        'interests_removed' => 'Viewers no longer show this section since 2023.',
        // The picks and the classifieds, which only a viewer makes and changes, and a tab of a profile that has nothing
        'profile_viewer_only' => 'Created and edited in the viewer.',
        'profile_none' => 'None.',
        // What the page of a profile says instead of it: one its avatar did not publish, an avatar that has no page
        'profile_private' => 'This profile is not public.',
        'profile_not_found' => 'This profile does not exist.',
        // The in-world tab of a profile: the name, the age of the account (profile_age_days changes with the number)
        'profile_name' => 'Name',
        'profile_age_today' => 'Joined today',
        'profile_age_days' => '%d days',
        'profile_groups' => 'Groups',
        // A pick or a classified: what the viewer shows of each, and the end of a classified
        'profile_no_description' => 'No description given.',
        'profile_location' => 'Location',
        'profile_teleport' => 'Teleport',
        'profile_until' => 'Until',
        'save_button' => 'Save',
        'profile_saved' => 'Your profile is saved.',
        'password_title' => 'Password',
        'password_button' => 'Change the password',
        'password_saved' => 'Your password is changed.',
        'email_pending' => 'Your profile is saved. A link is on its way to %s: click it to make it your email.',
        'email_pending_test' => 'Your profile is saved. Test site, no mail: confirm %1$s with this link: %2$s',
        'email_changed' => 'Your email is now %s.',

        // The regions of the grid (managers): the page, its search, how many it lists (regions_count changes with the number), how many
        // are online of all
        'regions_title' => 'Regions',
        'search_regions' => 'Region name',
        'regions_count' => '%d regions',
        'parcels_count' => '%d parcels',
        'parcels_search' => 'Search Parcels',
        'no_regions' => 'No region',
        'regions_online' => '%1$s online of %2$s',

        // The simulators of the machine (managers): the page, its search, how many it lists (simulators_count changes with the number)
        'simulators_title' => 'Simulators',
        'search_simulators' => 'Simulator name',
        'simulators_count' => '%d simulators',
        'no_simulators' => 'No simulator',
        'simulators_running' => '%1$s running of %2$s',
        // The dashboard of a site: its cards, the link to a whole list
        'recent_avatars' => 'Recent Avatars',
        'see_all' => 'See all',
        // Its status, each state saying it all on its own: enabled, running, and the ways the engine reaches it, named as they are
        // (a file, a program: the same in every language) while they are there, with what is wrong when they are not
        // The toolbar of a list: its filters, how many are on (filters_active changes with the number), a label before its value
        'filters' => 'Filters',
        'filters_active' => '%d active filters',
        'label_value' => '%1$s: %2$s',
        // An example in an empty field, never taken: a default is shown as it is
        'example_value' => 'e.g.: %s',
        // The first tab of the page of an item
        'tab_overview' => 'Overview',
        'column_status' => 'Status',
        'state_enabled' => 'Enabled',
        'state_disabled' => 'Disabled',
        'state_running' => 'Running',
        'state_stopped' => 'Stopped',
        'state_unresponsive' => 'Not answering',
        'state_crashed' => 'Crashed',
        'connection_console' => 'Console',
        'connection_console_failed' => 'Console unreachable',
        'connection_screen' => 'Screen',
        'connection_screen_failed' => 'Screen not found',
        'connection_config' => 'OpenSim.ini',
        'connection_config_failed' => 'OpenSim.ini unreadable',
        'connection_regions' => 'Regions .ini',
        'connection_regions_failed' => 'Regions .ini unreadable',
        'connection_mysql' => 'MySQL',
        'connection_mysql_failed' => 'MySQL unreachable',
        'connection_sqlite' => 'SQLite',
        'connection_sqlite_failed' => 'SQLite unreadable',

        // Avatars of the grid (managers)
        'menu_admin' => 'Admin',
        'menu_account' => 'My avatar',
        'account_menu' => 'Account menu',
        'menu_when_signed_in' => 'Sign-in',
        'menu_signed_in' => 'Signed in',
        'menu_signed_out' => 'Not signed in',
        'menu_when_avatar' => 'Avatar',
        'menu_with_avatar' => 'Has an avatar',
        'menu_without_avatar' => 'Has no avatar',
        'menu_when_level' => 'Lowest role',
        'dashboard_title' => 'Dashboard',
        // What a site says of itself and of its lists, the same on every site
        'action_filter' => 'Filter',
        'admin_menu_list' => 'List',
        'list_not_described' => 'The engine does not describe this list.',
        'settings_not_described' => 'The engine does not describe these settings.',
        'settings_need_api' => "Not available with a database connection: these settings are in the .ini files of the grid.\nSwitch to an Engine API connection to edit them here.",
        'admin_connection_settings' => 'Connection settings',
        'site_connected' => 'Connected to %1$s (%2$s).',
        'site_not_connected' => 'This site is not connected to its grid yet.',
        'site_not_connected_where' => "Set the engine API address and its key in %s, or from the site's server:",
        'site_connect' => 'Connect it',
        'site_needs_pdo_mysql' => 'A database connection requires the PHP extension pdo_mysql, missing on this server.',
        'admin_health_check' => 'Check again',
        'admin_health_checked' => 'checked %s',
        // The admin of a site (Api\Admin): its menu, the settings of the site, the titles of the groups of the health report
        'admin_settings' => 'Settings',
        'admin_platform' => 'Platform',
        'admin_connection' => 'Connection',
        'admin_site' => 'Site',
        'admin_shortcodes' => 'Shortcodes',
        'admin_health' => 'Diagnostics',
        // The problems of the health, as a notice (the dashboard): how many, then a link to its page
        'admin_health_link' => 'Diagnostics page',
        'admin_health_errors_one' => '%d error',
        'admin_health_errors_other' => '%d errors',
        'admin_health_warnings_one' => '%d warning',
        'admin_health_warnings_other' => '%d warnings',
        'admin_health_none' => 'No problem',
        // The report of the health: the heads of its columns, what a yes or a no is about, the state of a requirement
        'admin_health_setting' => 'Setting',
        'admin_health_value' => 'Value',
        'admin_health_expected' => 'Expected',
        'admin_health_answer' => 'Answer',
        'admin_health_time' => 'Time',
        'admin_health_set' => 'Set',
        'admin_health_exists' => 'Exists',
        'admin_health_writable' => 'Writable',
        'admin_health_readable' => 'Readable',
        'admin_health_installed' => 'Installed',
        'admin_health_missing' => 'Missing',
        'admin_health_extension' => 'Extension',
        'admin_health_path' => 'Path',
        'admin_health_instance' => 'Instance',
        // The notice of a dashboard, one sentence: how many issues (errors and warnings together), and the link to their page
        'admin_health_issues_one' => '%1$d configuration issue detected, see %2$s.',
        'admin_health_issues_other' => '%1$d configuration issues detected, see %2$s.',
        'site_helpers' => 'Helpers',
        'site_engine' => 'Connection type',
        'site_engine_bundled' => 'Database',
        'site_engine_bundled_help' => 'The site reads the Robust database. Nothing to install on the grid server. Grid settings (.ini files) cannot be edited from here.',
        'site_engine_remote' => 'Engine API',
        'site_engine_remote_help' => 'The site uses the w4os engine installed on the grid server. All features, including grid settings.',
        'site_database' => 'Database',
        'site_api_url' => 'API URL',
        'site_api_url_help' => "To enable it, on the grid server:\nopensim web api caddy|nginx|apache --install",
        'site_api_key' => 'API key',
        'site_api_key_help' => "To create one, on the grid server:\nopensim api-key create LABEL",
        'site_grid' => 'Grid',
        'site_grid_help' => 'Only if the engine manages several grids.',
        'site_helpers_url' => 'Helpers URL',
        'site_helpers_url_help' => 'Only if another server provides the helpers.',
        'site_admin_level' => 'Admin level',
        'site_admin_level_help' => 'Avatars from this level manage the grid and this site.',
        'site_send_mail' => 'Emails',
        'site_send_mail_help' => 'Send confirmation and password reset emails',
        'site_confirm_email' => 'Confirm the email',
        'confirm_button' => 'Confirm my email',
        'site_terms_page' => 'Terms page',
        'site_terms_page_help' => 'A site page a visitor agrees to before registering. Leave empty for no terms to agree to.',
        'site_hypergrid_examples' => 'Grids to name as examples',
        'site_hypergrid_examples_help' => 'Grids an avatar may come from, a few of them named by the visit from another grid ([hypergrid-visit]); empty: no names',
        'site_hypergrid_count' => 'Grids named at a time',
        'site_hypergrid_count_help' => 'How many of these grids the visit names, others chosen each day; 0: all of them',
        'shortcode_tp_link' => 'Teleport link',
        'shortcode_tp_link_help' => 'A teleport link that fits where it is seen: from a browser or from the viewer, its own link, and a menu of the others and the address to copy',
        'shortcode_getting_started_help' => 'The steps of a newcomer: create the avatar, add the grid to the viewer, log in; the next one to do stands out',
        'shortcode_hypergrid_visit_help' => 'The visit of the grid for the avatars of other grids (its hypergrid address and a button to come); nothing when the grid is not reachable by hypergrid',
        'shortcode_option_content' => "A text between the title and the steps (Markdown, a link to /help goes to the page in the visitor's language)",
        'shortcode_option_footer' => 'A text under the steps (Markdown: a link to the help page, for instance)',
        'shortcode_option_destination' => 'The place: host:port:Region/x/y/z, hop://..., or a region of the grid',
        'shortcode_option_label' => 'Its text (the place name by default)',
        'site_confirm_email_help' => 'A new avatar, and a new email of an avatar, wait until the link mailed to it is clicked',
        'health_group_grid_info' => 'Grid info',
        'health_group_pages' => 'Pages',
        'health_group_php' => 'PHP',
        'health_group_guide' => 'Destination guide',
        'health_group_php_fpm' => 'PHP-FPM',
        'health_group_cache' => 'Cache',
        'health_group_options' => 'Grid options',
        'health_group_modules' => 'Modules',
        'health_group_runtime' => 'Runtime',
        'health_group_files' => 'Files',
        'health_group_settings' => '{section} settings, {file}',
        'health_group_other' => '{name}',
        'manage_title' => 'Avatars',
        'search_avatars' => 'Name or email',
        'search' => 'Search',
        // The search of the grid as a page and an entry of a menu (a noun; search is the verb of its buttons)
        'search_title' => 'Search',
        'no_avatars' => 'No result',
        // How many avatars the list has (a text that changes with the number)
        'avatars_count' => '%d avatars',
        'status' => 'Status',
        'last_seen' => 'Last Seen',
        'created' => 'Created',
        'actions' => 'Actions',
        'god' => 'God',
        'online' => 'Online',
        // The status of an avatar, as the API says it (Avatar::STATUSES): status_ and the status
        'status_active' => 'Active',
        'status_disabled' => 'Disabled',
        'status_pending' => 'Pending',
        'status_banned' => 'Banned',
        // What an avatar is: a person's, a model of the grid, the account of its services
        'avatar_type_user' => 'Resident',
        'avatar_type_model' => 'Default Model',
        'avatar_type_service' => 'Service Account',
        // A ban of some estates, not of the grid; the bans, a god's
        'state_grid_banned' => 'Banned from the grid',
        'state_estate_banned' => 'Banned from estates',
        'filter_estate_banned' => 'Estate bans',
        'action_ban' => 'Ban',
        'action_unban' => 'Unban',
        'action_estate_ban' => 'Ban from estates',
        'action_estate_unban' => 'Unban from estates',
        'ask_ban' => 'Ban this avatar? It can no longer log in, until it is unbanned.',
        'ask_estate_ban' => 'Ban this avatar from every estate of the grid?',
        // The role of an avatar, as the API says it (Avatar::ROLES): role_ and the role, - as _
        'role' => 'Role',
        'role_resident' => 'Resident',
        'role_god_like' => 'God-like',
        'role_customer_service' => 'Customer Service',
        'role_liaison' => 'Liaison',
        'role_god' => 'God',
        'role_maintenance' => 'Maintenance',
        // The roles a list shows besides the levels: a model of the grid, the account of its services
        'role_model' => 'Model',
        'role_service_account' => 'Service Account',
        'action_enable' => 'Enable',
        'action_disable' => 'Disable',
        'action_start' => 'Start',
        'action_stop' => 'Stop',
        'action_restart' => 'Restart',
        'ask_stop_instance' => 'Stop this simulator? The avatars in its regions are sent away.',
        'ask_restart_instance' => 'Restart this simulator? The avatars in its regions are disconnected when it stops.',
        'ask_restart_robust' => 'Restart Robust? Signing in and the grid services are unavailable while it restarts; avatars in the regions stay in-world.',
        'ask_restart_grid' => 'Restart the whole grid? Signing in and the grid services are unavailable while Robust restarts; avatars are disconnected when their simulator stops.',
        'ask_restart_simulators' => "Restart the grid's simulators? Avatars in their regions are disconnected when they stop.",
        'restart_choice_wait' => 'Warn avatars before',
        'restart_choice_now' => 'Immediately',
        'restart_choices_help' => 'Warn avatars to give them time to leave the regions. Simulators will be restarted as soon as they are empty or after 2 minutes.',
        'action_restart_robust' => 'Restart Robust',
        'action_restart_grid' => 'Restart grid and simulators',
        'action_restart_simulators' => 'Restart simulators',
        'action_restart_named' => 'Restart %s',
        'action_reset' => 'Send a password reset link',
        'action_view' => 'View profile',
        'action_view_item' => 'View',
        'action_edit' => 'Edit',
        'edit_title' => 'Edit %s',
        'manage_enable' => '%s is enabled.',
        'manage_disable' => '%s is disabled.',
        'manage_start' => '%s is started.',
        'manage_stop' => '%s is stopped.',
        'manage_restart' => '%s is restarted.',
        'manage_ban' => '%s is banned.',
        'manage_unban' => '%s is no longer banned.',
        'manage_delete' => '%s is deleted.',
        'manage_estate_ban' => '%s is banned from the estates.',
        'manage_estate_unban' => '%s is no longer banned from the estates.',
        'manage_reset' => 'A link to choose a new password is on its way to %s.',
        'manage_saved' => '%s is saved.',

        // The lists of the models (Listing): the titles of their columns and of their filters, the values of a filter
        'yes' => 'Yes',
        'no' => 'No',
        // What a filter offers besides its values: none of them chosen, and to take the filter away
        'filter_any' => 'Any',
        'filter_clear' => 'Remove the filter',
        'filter_email' => 'With an email',
        'filter_model' => 'Avatar model',
        'filter_technical' => 'Service account',
        'filter_active' => 'Can log in',
        'column_map' => 'Map',
        'column_region' => 'Region',
        'column_region_name' => 'Region Name',
        'column_presence' => 'Presence',
        'column_prims' => 'Prims',
        'column_scripts' => 'Scripts',
        // Short titles of narrow columns: avatars, prims, scripts
        'column_presence_short' => 'av.',
        'column_prims_short' => 'pr.',
        'column_scripts_short' => 'scr.',
        // A number of avatars in a narrow column: av. for avatars
        'count_avatars_short' => '%d av.',
        'count_prims' => '%d prims',
        'count_scripts' => '%d scripts',
        'column_internal_port' => 'Internal Port',
        'internal_port_help' => "Not a public port: it only needs to be unique on its simulator's machine.",
        'last_activity' => 'Last Activity',
        'column_size' => 'Size',
        'column_owner' => 'Owner',
        'column_roles' => 'Roles',
        'column_flags' => 'Flags',
        // Online or offline: a region that runs (its status), an avatar in the world (its presence)
        'offline' => 'Offline',
        // The views of a list (Listing::view()), the row of links above it, in the words of w4os-wp
        'all' => 'All',
        'view_active' => 'Active',
        'view_inactive' => 'Inactive',
        'filter_recent' => 'Active (30 days)',
        'view_recent' => 'Active (30 days)',
        'view_not_recent' => 'Inactive (30 days)',
        // A grid partly broken (GridMonitor::DEGRADED)
        'degraded' => 'Degraded',
        // The parcels of a region, in the words of w4os-wp (its region page)
        'parcels' => 'Parcels',
        // The page of the shortcodes and blocks of a site, in the words of w4os-wp (its admin page Shortcodes): what each block shows,
        // its options
        'shortcodes_title' => 'Available Shortcodes',
        'shortcodes_help' => 'Shortcodes can be included in any page or articles.',
        'shortcode_options' => 'Options',
        'shortcode_option_title' => 'Block title',
        'shortcode_option_level' => 'Title level (h1 to h6)',
        'shortcode_option_name' => 'The name of the avatar (First.Last)',
        'shortcode_option_count' => 'Max Results',
        'shortcode_option_include_hypergrid' => 'Include Hypergrid',
        'shortcode_option_include_landsales' => 'Include Land for Sale',
        // The shortcodes of a site (Api\Shortcodes): the name of each block, as an editor lists it, and what the values say
        'block_grid_info' => 'Grid info',
        'block_grid_status' => 'Grid status',
        'block_profile' => 'Avatar profile',
        'block_popular_places' => 'Popular places',
        'block_search' => 'Web search',
        'block_destination_guide' => 'Destinations guide',
        'block_new_avatars' => 'New avatars',
        'block_directory_info' => 'Directory info',
        'block_motd' => 'Message of the day',
        'block_map' => 'Grid map',
        'shortcode_base_url' => 'Site address',
        'shortcode_option_add_grid' => 'With the button that adds the grid to a viewer, and the login URI to copy',
        'shortcode_option_fill' => 'The whole height left in the window',
        'shortcode_grid_name_help' => 'The name of the grid',
        'shortcode_base_url_help' => 'The address of the site',
        'block_grid_info_help' => 'General information (grid name and login uri)',
        'block_grid_status_help' => 'Online avatars, regions, etc.',
        'block_popular_places_help' => 'Most visited regions in your grid.',
        'block_motd_help' => "A welcome title, the grid's message when it has one, else the signed-in avatar.",
        'block_destination_guide_help' => 'Places to visit, the same list the viewers show in their destinations guide.',
        'block_directory_info_help' => 'The other grids whose places can be found in the search of this grid.',
        'block_search_help' => 'A search form for the places, events, classifieds and people of the grid.',
        'block_map_help' => 'The map of the grid and its regions, a click on one gives its teleport link.',
        'block_profile_help' => 'The profile of an avatar.',
        'block_new_avatars_help' => 'The last avatars who joined the grid.',
        // The shortcodes of a site that are not blocks
        'shortcode_home_help' => 'Your text with the popular places, the guide, the grid status and the message of the day.',
        'shortcode_guest_help' => 'Shows its text only to visitors who are not signed in.',
        'shortcode_register_help' => 'Shows its text only when the site has a registration page.',
        'shortcode_text_help' => 'Shows a site text in the page language.',
        'shortcode_uri_help' => 'The login address of the grid, to copy in a viewer.',
        'shortcode_slogan_help' => 'The slogan of the site.',
        // The settings (the registry, Settings) and the pages of the health (Health::ROWS): setting_ and the name, and what each is for
        'setting_login' => 'Login URI',
        'setting_login_help' => 'The address the viewers log in at, and ask what the grid says of itself (get_grid_info).',
        'setting_gatekeeper' => 'Gatekeeper',
        // The link a page gives a destination, in a web browser and in the viewer, and the formats it can be
        'group_links' => 'Teleport links',
        'setting_link_format_browser' => 'Links in a web browser',
        'setting_link_format_browser_help' => 'hop:// is the format of OpenSimulator, secondlife:// may open a Second Life viewer.',
        'setting_link_format_viewer' => 'Links in the viewer',
        'link_format_grid' => 'Location with its grid (secondlife://grid/secondlife/Region)',
        'link_format_hop' => 'Hypergrid link (hop://)',
        'link_format_apptp' => 'Teleport of the viewer (secondlife:///app/teleport)',
        'link_format_local' => 'Region of the grid the viewer is on (secondlife://Region)',
        // The links of a place in its menu: what each does, then its format
        'link_menu_grid' => 'Teleport (secondlife://)',
        'link_menu_hop' => 'Teleport (hop://)',
        'link_menu_apptp' => 'Teleport (app/teleport)',
        'link_menu_local' => 'Teleport (this grid)',
        'link_menu_map' => 'Show on the map',
        'link_menu_copy' => 'Copy the address',
        'link_menu_addgrid' => 'Add the grid',
        // The web search, its kinds as the viewers have them, their fields and their categories
        'web_search_places' => 'Places',
        'web_search_land' => 'Land Sales',
        'web_search_events' => 'Events',
        'web_search_classifieds' => 'Classifieds',
        'web_search_people' => 'People',
        'web_search_submit' => 'Search',
        'web_search_words' => 'Enter search terms',
        'web_search_name' => 'Name',
        'web_search_min_letters' => 'At least %d letters.',
        'web_search_category' => 'Category',
        'web_search_any_category' => 'Any Category',
        'web_search_ratings' => 'Ratings',
        'web_search_rating_general' => 'General',
        'web_search_rating_moderate' => 'Moderate',
        'web_search_rating_adult' => 'Adult',
        'web_search_land_type' => 'Type',
        'web_search_land_any' => 'All Types',
        'web_search_land_mainland' => 'For Sale - Mainland',
        'web_search_land_estate' => 'For Sale - Estate',
        'web_search_price_max' => 'Price ≤',
        'web_search_area_min' => 'Area ≥',
        'web_search_when' => 'When',
        'web_search_upcoming' => 'In-Progress & Upcoming',
        'web_search_day' => 'Date',
        'web_search_previous_day' => 'Go back a day',
        'web_search_next_day' => 'Go forward a day',
        'web_search_nothing' => 'No results',
        'web_search_price' => 'Price',
        'web_search_area' => 'Area',
        'web_search_traffic' => 'Traffic',
        'web_search_region' => 'Region',
        'web_search_date' => 'Date',
        'web_search_duration' => 'Event Duration',
        'web_search_sort' => 'Sort by',
        'web_search_price_m2' => 'Price/m²',
        'web_search_time' => 'Time',
        'web_search_adult_content' => 'Mature Content',
        'web_search_yes' => 'Yes',
        'web_search_no' => 'No',
        'web_search_organizer' => 'Run By',
        'web_search_location' => 'Location',
        'web_search_entry_fee' => 'Cover Charge',
        'web_search_none' => 'none',
        'web_search_description' => 'Description',
        'web_search_content_type' => 'Content Type',
        'web_search_creation_date' => 'Creation date',
        'web_search_listing_cost' => 'Price for listing',
        'web_search_rating' => 'Rating',
        'web_search_next' => 'Next',
        'web_search_previous' => 'Back',
        'web_search_groups' => 'Groups',
        'web_search_members' => 'Members',
        'web_search_key' => 'Key',
        'web_search_born' => 'Birthdate',
        'web_search_account' => 'Account',
        'web_search_partner' => 'Partner',
        'web_search_about' => 'About',
        'web_search_show_profile' => 'Open Profile',
        'web_search_group_key' => 'Group Key',
        'web_search_founder' => 'Founded by',
        'web_search_charter' => 'Group Charter',
        'web_search_member' => 'Member',
        'web_search_title' => 'Title',
        'web_search_status' => 'Status',
        'web_search_online' => 'Online',
        'web_search_open_enrollment' => 'Anyone can join',
        'web_search_join_fee' => 'Cost to join',
        'web_search_content_general' => 'General Content',
        'web_search_content_moderate' => 'Moderate Content',
        'place_category_arts' => 'Arts & Culture',
        'place_category_business' => 'Business',
        'place_category_educational' => 'Educational',
        'place_category_gaming' => 'Gaming',
        'place_category_hangout' => 'Hangout',
        'place_category_newcomer' => 'Newcomer Friendly',
        'place_category_parks' => 'Parks & Nature',
        'place_category_residential' => 'Residential',
        'place_category_shopping' => 'Shopping',
        'place_category_other' => 'Other',
        'place_category_rental' => 'Rental',
        'event_category_discussion' => 'Discussion',
        'event_category_sports' => 'Sports',
        'event_category_live_music' => 'Live Music',
        'event_category_commercial' => 'Commercial',
        'event_category_nightlife' => 'Nightlife/Entertainment',
        'event_category_games' => 'Games/Contests',
        'event_category_pageants' => 'Pageants',
        'event_category_education' => 'Education',
        'event_category_arts' => 'Arts and Culture',
        'event_category_charity' => 'Charity/Support Groups',
        'event_category_miscellaneous' => 'Miscellaneous',
        'classified_category_shopping' => 'Shopping',
        'classified_category_land_rental' => 'Land Rental',
        'classified_category_property_rental' => 'Property Rental',
        'classified_category_attraction' => 'Special Attraction',
        'classified_category_new_products' => 'New Products',
        'classified_category_employment' => 'Employment',
        'classified_category_wanted' => 'Wanted',
        'classified_category_service' => 'Service',
        'classified_category_personal' => 'Personal',
        // The button beside a teleport link that opens the menu of its other links
        'tp_more' => 'More ways to go there',
        'setting_gatekeeper_help' => 'The address other grids reach this one by (hypergrid).',
        'setting_uas' => 'User agent service',
        'setting_uas_help' => 'Where the avatars of this grid are known when they visit other grids (hypergrid).',
        'setting_welcome' => 'Splash',
        'setting_welcome_help' => 'The welcome page displayed in the viewer with the login form. A short, no-scroll page, with only essential info. It is required, or at least highly recommended.',
        'setting_economy' => 'Economy',
        'setting_economy_help' => 'Currencies and some other services queried by the viewer. The avatars do not open them directly.',
        'setting_about' => 'About page',
        'value_set_on' => 'Set on the %s settings page.',
        'value_none' => 'None',
        'web_address_native' => '%s page',
        'web_address_override' => 'Override %s defaults',
        'grid_info_intro' => 'What the grid is, and the pages it announces to the viewers, shown in their grid manager: each one chosen here.',
        'setting_register' => 'Registration page',
        'setting_groups_external' => 'Groups address for other grids',
        'setting_registration' => 'Registration',
        'setting_registration_help' => 'Closed, the grid announces no registration page and its sites make no new avatar.',
        'registration_open' => 'Open',
        'registration_closed' => 'Closed',
        'setting_register_default' => 'Leave empty to show the registration on the profile page.',
        'site_login_page' => 'Login page',
        'site_login_page_help' => 'Leave empty to use the profile page.',
        'setting_help' => 'Help page',
        'setting_password' => 'Password recovery page',
        'setting_grid_status' => 'Grid status page',
        'setting_grid_status_rss' => 'Grid status feed',
        'setting_grid_status_rss_help' => 'The grid status feed the viewers read (RSS).',
        'setting_web_profile' => 'Avatar profile',
        'web_profile_tags_help' => 'The grid replaces [AGENT_NAME] with the avatar name. It is added at the end of the address when missing.',
        // The ways the address of a page of the grid for people is given in
        'web_address_page' => 'Select a page',
        'web_address_helpers' => 'Provided by the helpers',
        'web_address_url' => 'Custom URL',
        'setting_web_search' => 'Web Search',
        'setting_web_search_help' => 'Web tab of viewer search windows. Relevant if you have a search page providing content from the grid.',
        'setting_destination_guide' => 'Destinations Guide',
        'setting_destination_guide_help' => 'Destinations guide is a Viewer 3 feature, providing a window with places suggestions.',
        'setting_message_url' => 'Message of the day',
        'setting_message_url_help' => 'The message the viewers show at login.',
        'setting_search_service' => 'Search Service',
        'setting_search_service_help' => 'Search service used by the viewer. Search can be provided by the simulator core (limited), or by an external service for additional functionalities (like events). Requires OpenSimSearch.Modules.dll.',
        'setting_data_service' => 'Data service',
        'setting_data_service_help' => 'Where the simulators register their regions, so that the search finds them. Not a page.',
        'setting_offline_messages' => 'Offline messages',
        'setting_offline_messages_help' => 'Needed by viewers to keep messages while an avatar is offline and deliver them when it comes back online. Internal service, the avatars do not open it directly.',
        'setting_offline_module' => 'Offline messages module',
        'setting_offline_module_help' => 'The simulator module that keeps messages for avatars who are away: V2 by Robust, V1 by the helpers.',
        'setting_money_script_key' => 'Money script key',
        'setting_money_script_key_help' => 'The key the currency services and the money server share: never shown, only whether it is set.',
        'setting_helpers' => 'Helpers base',
        'setting_helpers_help' => "The base address of the helpers' pages and services.",
        'setting_directory' => 'Directory',
        'setting_directory_help' => "The grid's page in the shared region directory.",
        'setting_cache_assets' => 'Picture cache',
        'setting_cache_assets_help' => 'The folder the pictures are kept in: without it, they are made again on every request.',
        'setting_cache_tasks' => 'Task state',
        'setting_cache_tasks_help' => 'The task state folder: without it, no task runs and the search index never fills.',
        'setting_base_url' => 'Base URL',
        'setting_base_hostname' => 'Base Hostname',
        'setting_public_port' => 'Public Port',
        'setting_private_port' => 'Private Port',
        'setting_storage_provider' => 'Storage Provider',
        'setting_database' => 'Database Connection String',
        'setting_grid_name' => 'Grid Name',
        'setting_grid_nick' => 'Grid Nickname',
        'setting_welcome_message' => 'Welcome Message',
        'setting_welcome_message_help' => '<USERNAME> is replaced by the avatar name',
        'setting_currency_symbol' => 'Currency Symbol',
        'setting_search_module' => 'Search Module',
        'setting_index_sims' => 'Index Regions',
        'setting_economy_module' => 'Economy Module',
        'setting_economy_module_help' => 'Changed with the grid options, which set the module and what it needs.',
        'economy_module_free' => 'Free transactions only',
        'economy_module_gloebit' => 'Gloebit',
        'economy_module_moneyserver' => 'Generic MoneyServer, for fake money or alternate providers.',
        'economy_module_podex' => 'Podex',
        'setting_sell_enabled' => 'Enable Selling',
        'setting_price_upload' => 'Price Upload',
        'setting_price_group_create' => 'Price Group Create',
        'setting_gloebit_enabled' => 'Enable Gloebit',
        'setting_gloebit_environment' => 'Gloebit Environment',
        'setting_gloebit_key' => 'Gloebit App Key',
        'setting_gloebit_secret' => 'Gloebit App Secret',
        'setting_gloebit_owner_name' => 'Banker Name',
        'setting_gloebit_owner_email' => 'Banker Email',
        'gloebit_banker_help' => 'With Gloebit, the banker is the person of reference for Gloebit: Gloebit itself holds and manages all the transactions.',
        'setting_money_banker' => 'Banker Avatar',
        'money_banker_help' => 'With the money server, the banker really owns the printing press: this avatar can create money, buying it from the system at no cost. Zeros: every avatar can; empty: nobody.',
        'money_banker_podex_help' => 'With Podex, the banker is the avatar agreed with Podex, who runs its office and ATMs.',
        'money_server_warning_title' => 'Security',
        'money_server_warning' => 'The money server and Podex are offered as a convenience, not as a recommendation: the money server can create money, it needs a security audit before it handles real money.',
        'currency_symbol_help' => 'G$ with Gloebit, a global currency; any symbol with the other modules.',
        'setting_currency_provider' => 'Currency Provider',
        'gloebit_sandbox' => 'Sandbox',
        'gloebit_production' => 'Production',
        'setting_guide_source' => 'Source',
        'setting_guide_source_help' => 'A text file with a formatted list of destinations.',
        'setting_search_database' => 'OS Search Database',
        'setting_events_url' => 'Events Server URL',
        'setting_logo_url' => 'Grid Logo URL',
        'setting_mail_sender' => 'Sender e-mail address',
        'setting_mail_sender_help' => 'A no-reply e-mail address used to forward messages for avatars enabling "Email me IMs when I\'m offline" option.',
        'setting_currency_rate' => 'Currency Conversion Rate',
        'setting_currency_rate_help' => 'Amount to pay in US$ for 1000 in-world money units. Used for cost estimation. If not set, the rate will be 10/1000 (1 cent per money unit).',
        'setting_currency_rate_per' => 'Money Units per Rate',
        'setting_gloebit_threshold' => 'Gloebit Conversion Threshold',
        'setting_podex_message' => 'Podex Redirect Message',
        'setting_podex_url' => 'Exchange Teleport URL',
        'setting_assets_url' => 'Web Assets Server URL',
        'setting_assets_url_help' => "The grid's web assets server when it is not the helpers' own: it converts world pictures (JPEG 2000) for the web.",
        'offline_intro' => 'Handling of Instant Messages sent to an offline avatar.',
        'offline_module_label' => 'Module',
        'offline_module_v1' => 'OfflineMessageModule (core v1) + helper',
        'offline_module_help_v1' => 'v1: allows mail relay when enabled by avatar, active at sim level (in OpenSim config)',
        'offline_module_v2' => 'Offline Message Module V2 (core)',
        'offline_module_help_v2' => 'v2 core: offline messages saved only, no mail relay, active grid-wide (in Robust config)',
        'offline_database' => 'Offline Messages Database',
        'db_host' => 'Hostname',
        'db_port' => 'Port',
        'db_name' => 'Database name',
        'db_user' => 'User',
        'db_password' => 'Password',
        // The switch of a field that may use the default, what the default is in its description
        'db_use_default' => 'Use default',
        'db_default_main' => 'Default: the main database of the grid.',
        'db_default_simulator' => 'Default: the simulator database.',
        'economy_database' => 'Economy Database',
        // What an address of the grid is used for (Service::usage())
        'usage_robust_simulators' => 'Robust service, used by the simulators',
        'usage_robust_viewers' => 'Robust service, used by the viewers and the other grids',
        'usage_helper_simulators' => 'Helper called by the simulators',
        'usage_helper_viewers' => 'Helper called by the viewer',
        'usage_page' => 'Web page, shown by the viewer or the web site',
        'usage_web_tool' => 'Web tool, used with a script in-world',
        'usage_task' => 'Task of the grid, run in the background',
        'usage_web_assets' => 'Web assets, for the web sites',
        // The services of a grid (Service::address()): service_ and the key, and what each is for
        'service_asset' => 'Assets service',
        'service_asset_help' => 'The assets of the grid (textures, sounds, objects...): the simulators read and store them.',
        'service_inventory' => 'Inventory service',
        'service_inventory_help' => 'The inventories of the avatars.',
        'service_grid' => 'Grid service',
        'service_grid_help' => 'The regions of the grid: where each one is, and which simulator runs it.',
        'service_estate' => 'Estate service',
        'service_estate_help' => 'The estates of the regions, their owners and their managers.',
        'service_authentication' => 'Authentication service',
        'service_authentication_help' => 'The passwords of the accounts, and their sessions.',
        'service_avatar' => 'Avatar service',
        'service_avatar_help' => 'The appearance of the avatars: what they wear.',
        'service_agent_preferences' => 'Agent preferences service',
        'service_agent_preferences_help' => 'The preferences of the avatars the grid keeps (language, maturity).',
        'service_presence' => 'Presence service',
        'service_presence_help' => 'Who is in the world now, and where.',
        'service_user_account' => 'User account service',
        'service_user_account_help' => 'The accounts of the avatars: their names, emails and levels.',
        'service_grid_user' => 'Grid user service',
        'service_grid_user_help' => 'The last position and the home of each avatar.',
        'service_friends' => 'Friends service',
        'service_friends_help' => 'The friendships of the avatars.',
        'service_map_image' => 'Map tiles service',
        'service_map_image_help' => 'The world map tiles: the simulators add them.',
        'service_mute_list' => 'Mute list service',
        'service_mute_list_help' => 'What each avatar blocks.',
        'service_bakes' => 'Baked textures service',
        'service_bakes_help' => 'The baked textures of the avatars, shared between the simulators.',
        'service_groups' => 'Groups service',
        'service_home' => 'Home URI',
        'service_im' => 'Instant messages service',
        'service_groups_help' => 'The groups of the avatars, their members, roles and notices.',
        'service_profile' => 'Profiles service',
        'service_profile_help' => 'Avatar profiles, with their picks and classifieds.',
        'service_get_grid_info' => 'Grid info',
        'service_get_grid_info_help' => 'What the grid says of itself to the viewers (get_grid_info).',
        'service_hg_friends' => 'Hypergrid friends service',
        'service_hg_friends_help' => 'The friendships with the avatars of other grids (hypergrid).',
        'service_hg_asset' => 'Hypergrid assets service',
        'service_hg_asset_help' => 'The assets the other grids ask for (hypergrid).',
        'service_hg_inventory' => 'Hypergrid inventory service',
        'service_hg_inventory_help' => 'The inventories the avatars of this grid reach from other grids (hypergrid).',
        'service_hg_groups' => 'Hypergrid groups service',
        'service_hg_groups_help' => 'The groups the avatars of other grids reach (hypergrid).',
        'service_map' => 'Map service',
        'service_map_help' => 'The tiles of the map the viewers and the other grids read.',
        'service_currency' => 'Currency helper',
        'service_currency_help' => 'The currency of the grid, called by the viewer (currency.php): the balance, the cost of currency.',
        'service_landtool' => 'Land tool helper',
        'service_landtool_help' => 'The land sales the viewer calls (landtool.php).',
        'service_parser' => 'Search parser',
        'service_parser_help' => 'Reads the regions registered with the search: a task of the grid.',
        'service_events_parser' => 'Events parser',
        'service_events_parser_help' => 'Reads the calendar events: a grid task.',
        'service_text_images' => 'Text to image',
        'service_text_images_help' => 'Makes an image of a text, for a script in-world (textgen.php).',
        'service_assets' => 'Web Assets Server',
        'service_assets_help' => 'A web assets server is required to display in-world assets (from the grid) on the website (e.g. profile pictures).',
        'service_instant_message' => 'Instant messages service',
        'service_instant_message_help' => 'The messages between the avatars of different grids (hypergrid).',
        // A setting of the health that is not given: not served, not asked
        'health_unset' => 'None',
        // What the health says of a line (Health::say()): whole sentences, their values as placeholders
        'health_options_all' => 'all grid options',
        'health_options_missing' => 'missing: %s',
        'health_module_unconfigured' => '%s installed but not configured, off: %s to set',
        'health_runtime_wrong' => 'runs on .NET %s, its core targets .NET %s: its asset cache keeps nothing (grey skins); install .NET %s and restart it',
        'health_grid_info_broken' => 'the grid info is not well-formed UTF-8 XML, the viewers refuse the grid: %s. Its values must be ASCII (opensim settings GRID grid --set gridName=...)',
        'health_matches_grid_info' => 'matches %s of get_grid_info',
        'health_differs_grid_info' => 'differs from %s of get_grid_info',
        'health_restart_removed' => 'removed from the config, still announced: restart Robust (%s of get_grid_info)',
        'health_web_search' => 'Web search',
        'health_offline_robust' => 'served by Robust (module V2)',
        'health_groups_external_status' => 'unreachable by the other grids',
        'health_groups_external' => 'the other grids keep the groups of this one under this address ("name @ 127.0.0.1"): set it to the public address of Robust, %s',
        'health_search_is_service' => 'this is the search the simulators call (XML-RPC), not a page: give the web search page of the site instead',
        'health_search_is_robust' => 'this is the address of Robust, which has no search page: give the web search page of the site instead',
        'health_offline_unused' => 'set, but the module V2 does not use it (Robust keeps the offline messages): remove %s',
        'health_set' => 'set',
        'health_missing' => 'missing',
        'health_signed_out' => 'signed out',
        'health_matches_search' => 'matches [GridInfoService] search',
        'health_with_xmlrpc' => 'with valid XMLRPC request',
        'health_with_post' => 'with valid post data',
        'health_with_query' => 'with valid query',
        'health_without_data' => 'without data',
        'health_slow' => 'answered in %d ms, after more than %s s the first time',
        'health_block_missing' => 'the page does not show the block %s',
        'health_sends_elsewhere' => 'sends to %s, not to %s',
        'health_curl_error' => 'cURL error %d',
        'health_ok' => 'OK',
        'health_readable' => 'readable',
        'health_not_readable' => 'not readable',
        'health_pool_reached' => 'reached by the web server',
        'health_pool_unreached' => 'not reached by the web server',
        'health_helpers' => 'helpers',
        'health_site' => 'site',
        'health_helpers_signed_out' => 'helpers, signed out',
        'health_site_signed_out' => 'site, signed out',
        'health_writable' => 'writable',
        'health_can_be_made' => 'can be made',
        'health_not_writable' => 'not writable',
        'health_jp2_reads' => 'reads JPEG 2000',
        'health_guide_cached' => 'cached copy of %s',
        'health_guide_cached_none' => 'no cached copy yet: the site keeps a copy of this list, made the first time the guide is shown; open the guide to make it now',
        'health_guide_cached_meanwhile' => 'its cached copy of %s is shown meanwhile; check the address and that its server answers',
        'health_guide_cached_missing' => 'no cached copy: the guide shows the places of the search instead; check the address and that its server answers',
        'health_jp2_reads_detail' => 'required by the web assets service: world pictures (JPEG 2000)',
        'health_jp2_external' => 'external web assets service',
        'health_jp2_external_detail' => "world pictures are converted by the grid's web assets service (%s)",
        'health_jp2_missing' => 'cannot read JPEG 2000',
        'health_jp2_missing_detail' => 'required by the web assets service, for world pictures (imagick built with OpenJPEG): without it, set an external web assets service (%s)',
        'health_installed' => 'installed %s',
        'health_installed_polyfill' => 'installed (polyfill)',
        'health_for_xmlrpc' => 'extension or polyfill',
        'health_for_imagick' => 'text to image, web assets',
        'health_for_gettext' => 'translations',
        // A service of the health that does not answer and is not served by the helpers of the grid
        'health_third_party' => 'This service requires a separate web application.',
        'presence' => 'Presence',
        // The roles of a region (Region::roleKeys()): region_flag_ and the name of its flag in the config of Robust, in snake case
        'region_flag_default_region' => 'Default',
        'region_flag_default_hg_region' => 'Default HG',
        'region_flag_fallback_region' => 'Fallback',
        'region_flag_no_direct_login' => 'No direct login',
        'region_flag_persistent' => 'Persistent',
        'region_flag_locked_out' => 'Locked out',
        'region_flag_reservation' => 'Reservation',
        'region_flag_no_move' => 'No move',
        'region_flag_authenticate' => 'Authenticate',
        'region_flag_region_online' => 'Online',
        'region_flag_hyperlink' => 'Hyperlink',
        // What each flag means, as OpenSimulator says it (OpenSim.Framework.RegionFlags): a tooltip
        'region_flag_default_region_help' => 'Where avatars arrive when they do not ask for a region; one at random when there are several.',
        'region_flag_fallback_region_help' => 'Where avatars are sent when the region they ask for is down.',
        'region_flag_region_online_help' => 'The region is running: set when it comes online, unset when it leaves the grid.',
        'region_flag_no_direct_login_help' => 'Avatars cannot log in to it directly by its name.',
        'region_flag_persistent_help' => 'Kept in the grid list when it leaves.',
        'region_flag_locked_out_help' => 'The region is not allowed to register.',
        'region_flag_no_move_help' => 'The region cannot be moved on the map.',
        'region_flag_reservation_help' => 'An inactive reservation of a place on the map.',
        'region_flag_authenticate_help' => 'Visitors must be authenticated.',
        'region_flag_hyperlink_help' => 'A link to a region of another grid.',
        'region_flag_default_hg_region_help' => 'Where visitors from other grids arrive, for hypergrid teleports only.',
        'filter_simulator' => 'Simulator',
        'column_name' => 'Name',
        'column_nick' => 'Nick',
        'column_slug' => 'Slug',
        // The URI of an item (a grid, a simulator, a region: host:port...), its fixed name; the URL of a web service
        'column_uri' => 'URI',
        'column_url' => 'URL',
        'column_server' => 'Server',
        'column_enabled' => 'Enabled',
        'filter_remote' => 'On another machine',
        'filter_hypergrid' => 'Hypergrid',
        'column_grid' => 'Grid',
        'column_port' => 'Port',
        'column_running' => 'Running',
        'column_service' => 'Service',
        'column_provider' => 'Served by',
        'filter_served' => 'Served',
        'port_private' => 'Private',
        'port_public' => 'Public',
        'port_web' => 'Web',
        'column_file' => 'File',
        'column_kind' => 'Kind',
        'column_date' => 'Date',
        'column_author' => 'Author',
        'avatars_title' => 'Avatars',
        'avatars_menu' => 'Avatars',
        'avatars_search' => 'Search Avatars',
        'regions_title' => 'Regions',
        'regions_menu' => 'Regions',
        'simulators_search' => 'Search Simulators',
        'regions_search' => 'Search Regions',
        'flux_title' => 'Flux Posts',
        'flux_menu' => 'Flux',
        'flux_search' => 'Search Flux Posts',
        'flux_empty' => 'No Flux Posts found',
        'list_empty' => 'No items found.',
        'detail_up' => 'Back to the list',
        'back_to_avatars' => 'Back to avatars',
        'back_to_regions' => 'Back to regions',
        'back_to_simulators' => 'Back to simulators',
        'posts_count' => '%d posts',
        'flux_post' => 'Flux Post',
        'kind_iar' => 'Inventory (IAR)',
        'kind_oar' => 'Region (OAR)',
        'kind_backup' => 'Backup',
        'column_area' => 'Area',
        // The units an amount is shown in (Text\Units), the number as %s, and a usage: what it takes of its total
        'unit_km2' => '%s km²',
        'unit_dimensions' => '%1$s x %2$s',
        'unit_mb' => '%s MB',
        'unit_percent' => '%s %%',
        // A duration (minutes): in minutes under an hour, in hours from 60 (45 min, 1 h, 1 h 30)
        'unit_minutes' => '%s min',
        'unit_hours' => '%s h',
        'unit_hours_minutes' => '%1$s h %2$s',
        'usage_of' => '%1$s of %2$s',
        // What the process of a simulator takes, in percents of the machine
        'column_cpu' => 'CPU',
        // The people in a region or a simulator: members and visitors of other grids, never a NPC
        'column_avatars' => 'Avatars',
        'column_memory' => 'Memory',
        'column_traffic' => 'Traffic',
        'column_for_sale' => 'For sale',
        'column_in_search' => 'In search',
        'parcel_scripts' => 'Scripts',
        'parcel_build' => 'Build',
        'parcel_public' => 'Public access',
        'column_regions' => 'Regions',
        'column_estates' => 'Estates',
        'parcel' => 'Parcel',
        'column_type' => 'Type',
        'filter_local' => 'Local',
        'filter_temporary' => 'Temporary',
        // The types of the assets (Asset::TYPES): asset_ and the type, - as _
        'asset_texture' => 'Texture',
        'asset_sound' => 'Sound',
        'asset_calling_card' => 'Calling card',
        'asset_landmark' => 'Landmark',
        'asset_clothing' => 'Clothing',
        'asset_object' => 'Object',
        'asset_notecard' => 'Notecard',
        'asset_folder' => 'Folder',
        'asset_script' => 'Script',
        'asset_script_bytecode' => 'Compiled script',
        'asset_texture_tga' => 'Texture (TGA)',
        'asset_body_part' => 'Body part',
        'asset_sound_wav' => 'Sound (WAV)',
        'asset_image_tga' => 'Image (TGA)',
        'asset_image_jpeg' => 'Image (JPEG)',
        'asset_animation' => 'Animation',
        'asset_gesture' => 'Gesture',
        'asset_simstate' => 'Region state',
        'asset_link' => 'Link',
        'asset_link_folder' => 'Folder link',
        'asset_mesh' => 'Mesh',
        'asset_settings' => 'Environment settings',
        'asset_material' => 'Material',

        // What the forms check
        'error_required' => 'Please fill in every field.',
        'error_password_match' => 'The two passwords are not the same.',
        'error_terms' => 'You must agree to the terms on page %s.',
        'error_current_password' => 'The current password is wrong.',
        'error_forbidden' => 'This is not allowed.',
        'error_nonce' => 'This page has expired, please try again.',
        'error_too_many_registrations' => 'Too many registrations from this address. Try again in %s minutes.',

        // The problem codes of the API (Problem::CODES)
        'error_not_found' => 'Not found',
        // What is not there, by the kind of resource the problem names (`resource`)
        'error_not_found_grid' => 'Grid not found',
        'error_not_found_avatar' => 'Avatar not found',
        'error_not_found_avatar_model' => 'Avatar model not found',
        'error_not_found_region' => 'Region not found',
        'error_not_found_simulator' => 'Simulator not found',
        'error_not_found_estate' => 'Estate not found',
        'error_not_found_parcel' => 'Parcel not found',
        'error_not_found_asset' => 'Asset not found',
        'error_not_found_post' => 'Post not found',
        'error_not_found_destination' => 'Destination not found',
        'error_invalid_request' => 'This cannot be done.',
        'error_invalid_document' => 'This cannot be done.',
        'error_type_conflict' => 'This cannot be done.',
        'error_unauthorized' => 'The grid cannot be reached right now. Please try again later.',
        'error_method_not_allowed' => 'This cannot be done.',
        'error_channel_unavailable' => 'The grid cannot be reached right now. Please try again later.',
        'error_instance_failed' => 'The grid cannot be reached right now. Please try again later.',
        'error_internal_error' => 'The grid cannot be reached right now. Please try again later.',
        'error_sign_in_refused' => 'The name or the password is wrong.',
        'error_account_disabled' => 'This avatar is disabled. Contact the grid managers.',
        'error_account_banned' => 'This avatar is banned.',
        'error_post_invalid' => 'A post has 1 to 1000 characters.',
        'error_email_unconfirmed' => "This avatar is not active yet.\nConfirm your email with the link of the mail we sent you",
        'error_name_invalid' => 'The first and the last name are made of letters, digits and hyphens, without accents.',
        'error_name_reserved' => 'This name is reserved, please choose another one.',
        'error_name_taken' => 'An avatar already has this name, please choose another one.',
        'error_name_held' => 'This name belongs to an account of this site. Sign in with that account to take it, or choose another name.',
        'error_email_taken' => 'An avatar already has this email address.',
        'error_password_required' => 'Please fill in every field.',
        'error_password_invalid' => 'The password is missing.',
        'error_email_invalid' => 'This email address is not valid.',
        'error_email_required' => 'This avatar has no email address.',
        'error_model_unknown' => 'This outfit is not available, please choose another one.',
        'error_link_invalid' => 'This cannot be done.',
        'error_field_unknown' => 'This cannot be done.',
        'error_field_read_only' => 'The name, the place and the size of a region are changed in its file, by its operator.',
        'error_flag_unknown' => 'This flag does not exist.',
        'error_owner_unknown' => 'This avatar does not exist.',
        'error_config_not_writable' => 'This cannot be changed from here: the grid files belong to its server.',
        'error_instance_user_required' => 'This cannot be done from here: the simulators are started and stopped on their server.',
        'error_search_engine_needed' => 'The web search page of the helpers needs their search engine: provide it on the Search Engine settings page, or choose another web search page in Grid Info.',
        'error_grid_api_refused' => 'The engine of the grid, on its own server, refused or did not answer: check its address and its API key.',
        'error_page_set_elsewhere' => "This page has its address from elsewhere, the grid it came from or a manager: the site does not replace it.",
        'error_restore_conflict' => 'This backup holds what this server has already: nothing was replaced.',
        'error_source_not_readable' => "The server cannot read some files of the older install.\nGive it read access to them first",
        'error_estate_shared' => "This region's owner owns its estate, which has other regions.\nChange the estate owner",
        'error_filter_unknown' => 'This list cannot be filtered this way.',
        'error_filter_value_unknown' => 'This list cannot be filtered this way.',
        'error_sort_unknown' => 'This list cannot be sorted this way.',
        'error_role_unknown' => 'This role does not exist.',
        'error_role_level_conflict' => 'The level does not match the role.',
        'error_token_refused' => "This link does not work: it has expired or it was already used.\nAsk for a new one",
        'error_no_confirmation_pending' => 'This avatar is not waiting for its email to be confirmed.',
        'error_mail_failed' => 'The mail could not be sent. Please try again later.',

        // What the engine says outside its errors (Text\Notice): notice_ and its code, its values as {name}
        'notice_map_package' => "The 3D map needs the package {package}: without it, the simulators cannot write its tiles.\nsudo apt install {package}",
        'notice_map_core' => 'The 3D map needs a newer OpenSimulator: this one cannot write its tiles where it runs from.',
        'notice_map_folder' => 'The 3D map needs {folder} writable by {account}.',
        'notice_robust_restart_roles' => "Robust reads {key} when it starts: the region gets these roles when it registers again.\n{restart}",
        'notice_robust_config_line' => "{file} cannot be written by this process.\nSet {line} in its [{section}]\n{restart}",
        'notice_robust_config_remove' => "{file} cannot be written by this process.\nRemove {key} from its [{section}]\n{restart}",
        'notice_robust_config_elsewhere' => "The config of Robust is not on this machine.\nSet {line} in its [{section}], so the region keeps its roles when it registers again",
        'notice_start_simulator' => "The simulator {slug} is not started.\n{command}",
        'notice_start_simulator_regions' => "The simulator {slug} loads its new regions when it starts.\n{command}",
        'notice_region_roles_later' => "Robust gives {region} its roles, {roles}, from its config, read when it starts. Restart Robust before starting {slug}, or set them once the region runs.\n{restart}\n{command}",
        'notice_plan_reserves_nothing' => "A plan reserves nothing: the places and the ports it proposes are the free ones now, chosen again when it is applied.\nApply a plan before planning the next one\nOr give the regions in one file",
        'notice_import_read_access' => "The user that runs the import cannot read {paths}: nothing is written until it can.\nGive it read access to the etc, var/data and var/cache of the older install\nsetfacl -R -m u:<user>:rX <folder>",
        'notice_import_stop_source' => 'The simulator that runs {regions} now keeps running until it is stopped: stop it and keep it from starting again (its cron, its screen) before this one starts, the database is the same.',
        'notice_import_no_region' => "No region was found for {simulator} in {folder}, the folder its config names: nothing of its regions would be copied.\nCheck that it is the folder it reads before applying",
        'notice_import_module_package' => "The module {module} ({key} of [{section}]) is not installed for this core: the simulator would not load it.\nsudo apt install {package}\nsudo opensim module enable {name}\nOr leave the setting out",
        'notice_import_module_missing' => "The module {module} ({key} of [{section}]) is in neither the core nor the modules of this install: the simulator would not load it.\nPut a build of it for this core in {folder}\nsudo opensim module enable {name}\nOr leave the setting out",
        'notice_import_module_found' => "The module {module} ({key} of [{section}]) is in neither the core nor the modules of this install: the simulator would not load it. The older install has it in {file}: a module is built for a version of OpenSimulator, so that file only if both cores are the same version.\nPut a build of it for this core in {folder}\nsudo opensim module enable {name}\nOr leave the setting out",
        'notice_import_enable_start' => "Then:\n{enable}\n{start}",
        'notice_locked_setting' => 'Viewers, friends and other grids know the grid by this. Change it only if you must.',
        'notice_login_uri_alias' => "Viewers, friends and other grids that knew {old} still use it. Keep it as an alias in [Hypergrid] of {file} and of the simulators:\n{line}\n{restart}",
        'notice_restart_robust' => "robust service needs to be restarted to apply config changes ({settings}).\n{restart}",
        'notice_restart_grid' => "a full grid restart is required to apply config changes ({settings}).\n{restart}",
        'notice_restart_simulators' => "simulators need to be restarted to apply config changes ({settings}).\n{restart}",
        'notice_restart_simulator' => "{name} simulator needs to be restarted to apply config changes ({settings}).\n{restart}",
        'notice_import_stop_grid' => "{grid}'s old Robust keeps running until it is stopped: stop it and keep it from starting again (its service, its cron, its screen); its ports {ports} are the grid's ports here, its database the same.",
        'notice_in_place_enable' => "The grid is registered in place, disabled. Stop its own start and its running instances first: kickstart.sh --in-place does it; by hand, set its cron or its service aside and stop its instances with kill -TERM.\n{enable}\n{start}",
        'notice_in_place_unwritable' => 'Its instances run as the account {account}, which cannot write in {folders} (folders of {owner}). The install is left as it is: they cannot run until {account} can write there.',
        'notice_region_removed' => "{region} is out of {simulator}: its region file is {file} now; named back, the region is back. What it holds stays in the database of {simulator}. To give it to another simulator:\n{command}",
        'notice_install_account' => "The instances run as {account}, the owner of the install, and its site is served as {web}: SystemUser, WebUser and WebGroup of {conf}. The service takes the account with:\n{command}",
        'notice_import_switch' => "Then switch: the grid and its simulators are enabled and started here.\n{command}",
        'notice_restore_estate_missing' => "The regions {regions} have no estate in {database}, the database of the grid here, which is kept as it is: they would start with none. Restore their estate there, or link them to one in the console before starting.\nestate link region",
        'notice_restore_estate_unchecked' => "The estates of the regions could not be checked in {database}, the database of the grid here, which is kept as it is.\nCheck that they are there before starting",
        'notice_restore_start' => "{instance} is restored, not started.\n{command}",
        'notice_mail_sent_if_known' => 'When an avatar has this name or this email, a mail was sent to it.',
        'notice_mail_sent' => 'A mail was sent to the avatar.',
        'notice_registered' => 'The avatar {name} is ready: sign in with its name and its password.',
        'notice_registered_confirm' => 'A mail was sent to {email}: the account is made once the link it holds is followed.',
        'notice_registered_mail_failed' => "The registration is kept, but the mail to {email} could not be sent.\nAsk for it again later",
        'notice_setting_file_unwritable' => 'This server cannot write {file}.',
        'notice_setting_file_unwritable_unkept' => 'This server cannot write {file}, and the application keeps no settings for the grid.',
        'notice_setting_no_files' => 'The grid has no files on this machine.',
        'settings_set_by_hand' => 'Enable API access under {link} to make direct changes, or apply these settings in the corresponding configuration files.',
        'notice_setting_no_files_unkept' => 'The grid has no files on this machine, and the application keeps no settings for it.',
        'notice_options_no_files' => 'The grid has no files on this machine: its options are repaired where its config is kept.',
        'notice_database_unsaid' => 'The config of the grid does not say where this database is.',
        'notice_database_unreachable' => 'The database cannot be reached.',
    ];

    /**
     * The key of the text of a problem code; for not-found, the one of the kind of resource the problem names (`resource`, a type
     * of the API: avatars is error_not_found_avatar) when the catalog has it, else the neutral one.
     */
    public static function errorKey(string $code, ?string $resource = null): string
    {
        $key = 'error_' . str_replace('-', '_', $code);
        if ($code !== 'not-found' || $resource === null || $resource === '') {
            return $key;
        }
        $named = $key . '_' . str_replace('-', '_', rtrim($resource, 's'));

        return isset(self::MESSAGES[$named]) ? $named : $key;
    }

    /** The key of the text of the status of an avatar (active, disabled, pending). */
    public static function statusKey(string $status): string
    {
        return 'status_' . $status;
    }

    /** The key of the text of the role of an avatar (resident, god-like, customer-service, liaison, god, maintenance). */
    public static function roleKey(string $role): string
    {
        return 'role_' . str_replace('-', '_', $role);
    }

    /** The key of the message a site says once an action of a list is done: `manage_` and its name in snake case (estateBan: manage_estate_ban). */
    public static function doneKey(string $action): string
    {
        return 'manage_' . strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $action));
    }

    /** The text of a problem code in English (the one of `invalid-request` for a code it does not know), of its resource for not-found. */
    public static function error(string $code, ?string $resource = null): string
    {
        return self::MESSAGES[self::errorKey($code, $resource)] ?? self::MESSAGES[self::errorKey('invalid-request')];
    }

    /**
     * The text of a notice (Text\Notice) in a language, its values in it ({name}); English when the language has no text for it.
     *
     * @param array<string,string|int> $params
     */
    public static function notice(string $locale, string $code, array $params = []): string
    {
        $key = 'notice_' . str_replace('-', '_', $code);
        $text = (self::messages($locale) + self::MESSAGES)[$key] ?? $code;

        return strtr($text, array_combine(array_map(static fn(string $name): string => '{' . $name . '}', array_keys($params)), array_map('strval', $params)));
    }

    /** The folder of the gettext files. */
    public static function directory(): string
    {
        return dirname(__DIR__, 2) . '/share/languages';
    }

    /** The template of the translations (.pot). */
    public static function template(): string
    {
        return self::directory() . '/' . self::DOMAIN . '.pot';
    }

    /** The translations of a language (.po), whether it exists or not. */
    public static function file(string $locale): string
    {
        return self::directory() . '/' . self::DOMAIN . '-' . self::locale($locale) . '.po';
    }

    /**
     * The texts in a language, by key: the translated ones only (a bridge falls back on the English ones). An unknown language
     * gives none; `en` gives the English texts. A text that changes with a number is in the form of several (ten): the others are
     * Catalog::plurals().
     *
     * @param bool $fuzzy with the fuzzy ones (a translation whose English changed since)
     * @return array<string,string>
     */
    public static function messages(string $locale, bool $fuzzy = true): array
    {
        if (self::locale($locale) === self::SOURCE) {
            return self::MESSAGES;
        }
        $file = self::file($locale);
        if (!is_file($file)) {
            return [];
        }
        $messages = [];
        foreach (PoFile::read((string) file_get_contents($file)) as $entry) {
            $translation = isset($entry['forms']) ? $entry['forms'][self::pluralIndex($locale, 10)] ?? '' : $entry['translation'];
            if ($entry['context'] !== '' && $translation !== '' && ($fuzzy || !$entry['fuzzy']) && isset(self::MESSAGES[$entry['context']])) {
                $messages[$entry['context']] = $translation;
            }
        }

        return $messages;
    }

    /**
     * The forms of the texts that change with a number, in a language, by key: the translated ones only, in the order of its
     * `Plural-Forms` (PLURAL_FORMS). `en` gives the English singular and plural.
     *
     * @return array<string,list<string>>
     */
    public static function plurals(string $locale, bool $fuzzy = true): array
    {
        $locale = self::locale($locale);
        if ($locale === self::SOURCE) {
            $keys = array_keys(self::SINGULARS);

            return array_combine($keys, array_map(static fn(string $key): array => [self::SINGULARS[$key], self::MESSAGES[$key]], $keys));
        }
        $file = self::file($locale);
        $plurals = [];
        foreach (is_file($file) ? PoFile::read((string) file_get_contents($file)) : [] as $entry) {
            if (isset($entry['forms'], self::SINGULARS[$entry['context']]) && !in_array('', $entry['forms'], true) && ($fuzzy || !$entry['fuzzy'])) {
                $plurals[$entry['context']] = $entry['forms'];
            }
        }

        return $plurals;
    }

    /**
     * A text in the form of a number, in a language: translated, else in English. A text that does not change with a number is
     * the one of Catalog::messages(). The number is not put in: the text is the one to format (sprintf($text, $n)).
     */
    public static function plural(string $locale, string $key, int $n): string
    {
        if (!isset(self::SINGULARS[$key])) {
            return self::messages($locale)[$key] ?? self::MESSAGES[$key] ?? $key;
        }
        $forms = self::plurals($locale)[$key] ?? null;

        return $forms === null
            ? ($n === 1 ? self::SINGULARS[$key] : self::MESSAGES[$key])
            : $forms[self::pluralIndex($locale, $n)] ?? end($forms);
    }

    /** The form a number takes in a language: the rule of its `Plural-Forms` (PLURAL_FORMS), the English one for another. */
    public static function pluralIndex(string $locale, int $n): int
    {
        return match (self::locale($locale)) {
            'cy_GB' => $n === 1 ? 0 : ($n === 2 ? 1 : ($n !== 8 && $n !== 11 ? 2 : 3)),
            'fr_FR', 'pt_BR' => $n > 1 ? 1 : 0,
            default => $n !== 1 ? 1 : 0,
        };
    }

    /** A language as the files name it: fr, fr-FR, fr_FR.UTF-8 give fr_FR; pt-br gives pt_BR; en and en_US give en. */
    public static function locale(string $locale): string
    {
        $locale = preg_replace('/[.@].*/', '', str_replace('-', '_', trim($locale))) ?? '';
        [$language, $region] = array_pad(explode('_', $locale, 2), 2, '');
        $language = strtolower($language);
        if ($language === self::SOURCE) {
            return self::SOURCE;
        }
        if ($region !== '') {
            return $language . '_' . strtoupper($region);
        }
        foreach (self::LOCALES as $known) {
            if (str_starts_with($known, $language . '_')) {
                return $known;
            }
        }

        return $language;
    }

    /** The template of the translations, as gettext writes it. */
    public static function pot(): string
    {
        $header = PoFile::entry('', '', implode("\n", [
            'Project-Id-Version: ' . self::DOMAIN,
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
            'Plural-Forms: ' . self::PLURAL_FORMS[self::SOURCE],
            '',
        ]));
        $entries = [];
        foreach (self::MESSAGES as $key => $text) {
            $flags = str_contains($text, '%') ? ['php-format'] : [];
            $entries[] = isset(self::SINGULARS[$key])
                ? PoFile::plural($key, self::SINGULARS[$key], $text, ['', ''], $flags)
                : PoFile::entry($key, $text, '', $flags);
        }

        return "# The texts of the websites of a grid. Made from W4OS\\Engine\\I18n\\Catalog::MESSAGES by `composer translations`.\n"
            . "# This file is distributed under the same license as w4os-engine (AGPL-3.0-or-later).\n"
            . "#\n"
            . "#, fuzzy\n"
            . $header . "\n" . implode("\n", $entries);
    }

    /** The codes of the problems the catalog has no text for (none, unless a code was added to Problem::CODES alone). @return list<string> */
    public static function missingCodes(): array
    {
        return array_values(array_filter(
            array_keys(Problem::CODES),
            static fn(string $code): bool => !isset(self::MESSAGES[self::errorKey($code)]),
        ));
    }
}
