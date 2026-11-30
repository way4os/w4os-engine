<?php

declare(strict_types=1);

/**
 * The settings of the avatars (`[Avatars]` of Helpers.ini), checked when an avatar is made: more than one avatar for an email
 * (allowed by default), the names no new avatar may have (the name of the grid always). avatars_in() and avatar_creation_database()
 * of AvatarTest.
 */

use W4OS\Engine\Config\GridConfig;
use W4OS\Engine\Exceptions\InvalidValue;
use W4OS\Engine\I18n\Catalog;
use W4OS\Engine\Models\Avatar;
use W4OS\Engine\Models\GridSettings;

/** A grid named My Grid, with these lines in its Helpers.ini. */
function avatar_settings_grid(string $helpers = ''): GridConfig
{
    $dir = test_tmp() . '/avatar-settings-' . bin2hex(random_bytes(4));
    mkdir($dir, 0o755, true);
    file_put_contents("$dir/Robust.HG.ini", "[Const]\n BaseURL = \"http://play.example.org\"\n[DatabaseService]\n ConnectionString = \"Data Source=localhost;Database=robust;User ID=os;Password=pw;\"\n[GridInfoService]\n gridname = \"My Grid\"\n");
    file_put_contents("$dir/Helpers.ini", "[Helpers]\n$helpers");

    return GridConfig::fromFolder($dir, ['Helpers' => 'Helpers.ini']);
}

/** The reason an avatar is refused, null when it is made. */
function avatar_refusal(GridConfig $config, array $values): ?string
{
    try {
        Avatar::create($config, $values + ['password' => 'secret']);
    } catch (InvalidValue $e) {
        return $e->reason;
    }

    return null;
}

describe('The settings of the avatars', function () {
    test('are a page: more than one avatar for an email, on by default; the forbidden names, Default, Test, Admin by default', function () {
        $form = GridSettings::form('avatars');
        $fields = array_column($form['fields'], null, 'name');

        expect(array_keys($fields))->toBe(['registration', 'registerPage', 'allowMultipleAvatars', 'reservedNames', 'excludeFromStats'])
            ->and($fields['allowMultipleAvatars'])->toMatchArray(['type' => 'boolean', 'default' => true, 'label' => 'setting_allow_multiple_avatars'])
            ->and($fields['reservedNames'])->toMatchArray(['type' => 'string', 'multiple' => true, 'default' => ['Default', 'Test', 'Admin'], 'label' => 'setting_reserved_names'])
            ->and(Catalog::MESSAGES[$form['title']])->toBe('Avatar Settings')
            // Its label says it all: no description that says it again
            ->and(Catalog::MESSAGES)->not->toHaveKey('setting_allow_multiple_avatars_help')
            ->and(Catalog::MESSAGES['setting_reserved_names'])->toBe('Forbidden names');
        foreach (Catalog::LOCALES as $locale) {
            expect(Catalog::messages($locale, false))->toHaveKeys(['settings_avatars', 'setting_allow_multiple_avatars', 'setting_reserved_names', 'error_email_taken']);
        }
    });

    test('allow several avatars for an email by default; off, a second one is refused', function () {
        avatars_in(avatar_creation_database());

        expect(avatar_refusal(avatar_settings_grid(), ['name' => 'Jane Doe', 'email' => 'ada@example.org']))->toBeNull()
            ->and(avatar_refusal(avatar_settings_grid("[Avatars]\nAllowMultipleAvatars = false\n"), ['name' => 'John Doe', 'email' => 'ADA@example.org']))->toBe('email-taken')
            ->and(avatar_refusal(avatar_settings_grid("[Avatars]\nAllowMultipleAvatars = false\n"), ['name' => 'John Doe', 'email' => 'john@example.org']))->toBeNull();
    });

    test('forbid the names of the list and no other; not set: Default, Test, Admin and each word of the name of the grid, shown as its value', function () {
        avatars_in(avatar_creation_database());
        $staff = avatar_settings_grid("[Avatars]\nReservedNames = \"Staff, Support\"\n");
        $unset = avatar_settings_grid();

        expect(avatar_refusal($staff, ['name' => 'Jane Staff']))->toBe('name-reserved')
            // The list saved is the only one: neither the names of before, nor a word of the name of the grid
            ->and(avatar_refusal($staff, ['name' => 'Jane Grid']))->toBeNull()
            ->and(avatar_refusal($staff, ['name' => 'Test Person']))->toBeNull()
            ->and(Avatar::reservedNames($staff))->toBe(['Staff', 'Support'])
            ->and(avatar_refusal($unset, ['name' => 'Test Someone']))->toBe('name-reserved')
            ->and(avatar_refusal($unset, ['name' => 'Jane Grid']))->toBe('name-reserved')
            ->and(avatar_refusal($unset, ['name' => 'Jane Mygrid']))->toBeNull()
            ->and(Avatar::reservedNames($unset))->toBe(['Default', 'Test', 'Admin', 'My', 'Grid'])
            // An empty list is no list
            ->and(Avatar::reservedNames(avatar_settings_grid("[Avatars]\nReservedNames = \"\"\n")))->toBe(['Default', 'Test', 'Admin', 'My', 'Grid'])
            ->and(Catalog::MESSAGES['setting_reserved_names_help'])->toBe('No new avatar may use one of them as its first or last name. Leave empty to forbid Default, Test, Admin and each word of the grid name.');
    });
});

describe('The field of the forbidden names', function () {
    test('shows the names that apply: the default with the words of the name of the grid, then the list saved alone', function () {
        $machine = new W4OS\Engine\Testing\Machine();
        $machine->write($machine->grid . '/Robust.HG.ini', (string) file_get_contents($machine->grid . '/Robust.HG.ini') . "\n[GridInfoService]\n    gridname = \"Speculoos World\"\n");
        $grid = static fn(): W4OS\Engine\Models\Grid => W4OS\Engine\Models\Grid::find($machine->environment, 'demo');
        $settings = static fn(): GridSettings => new GridSettings($grid());

        $default = $settings()->read('avatars')['reservedNames'];
        // Another setting saved: the default is not written with it
        $settings()->write('avatars', ['allowMultipleAvatars' => false]);
        $kept = Avatar::reservedNames($grid()->config());
        $settings()->write('avatars', ['reservedNames' => ['Speculoos']]);

        expect($default)->toBe(['Default', 'Test', 'Admin', 'Speculoos', 'World'])
            ->and($kept)->toBe(['Default', 'Test', 'Admin', 'Speculoos', 'World'])
            ->and($settings()->read('avatars')['reservedNames'])->toBe(['Speculoos']);
    });
});

describe('The registration of the grid', function () {
    test('is open by default; closed, the grid announces no registration page, its old one kept and given back when it opens again', function () {
        $machine = new W4OS\Engine\Testing\Machine();
        $robust = $machine->grid . '/Robust.HG.ini';
        $machine->write($robust, str_replace("[Const]\n", "[Const]\n    WebURL = \"https://play.example.org\"\n", (string) file_get_contents($robust)) . "\n[GridInfoService]\n    register = \"https://play.example.org/join\"\n");
        $grid = static fn(): W4OS\Engine\Models\Grid => W4OS\Engine\Models\Grid::find($machine->environment, 'demo');
        $register = static fn(): ?string => W4OS\Engine\Config\ConfigReader::file($robust)['GridInfoService']['register'] ?? null;
        $form = array_column(GridSettings::form('avatars')['fields'], null, 'name')['registration'] ?? [];

        $open = (new GridSettings($grid()))->read('avatars')['registration'];
        $closing = new GridSettings($grid());
        $closing->write('avatars', ['registration' => 'closed']);
        $closed = [(new GridSettings($grid()))->read('avatars')['registration'], $register()];
        (new GridSettings($grid()))->write('avatars', ['registration' => 'open']);
        $reopened = $register();
        // Closed again then opened with no page kept: still no page, the site shows the registration where its profiles are, never
        // an address no page of the site has
        (new GridSettings($grid()))->write('avatars', ['registration' => 'closed']);
        file_put_contents($machine->grid . '/Helpers.ini', preg_replace('/^\s*RegisterPage\s*=.*$/m', '', (string) file_get_contents($machine->grid . '/Helpers.ini')));
        (new GridSettings($grid()))->write('avatars', ['registration' => 'open']);

        expect($form)->toMatchArray(['type' => 'select', 'options' => ['open' => 'registration_open', 'closed' => 'registration_closed']])
            ->and($open)->toBe('open')
            ->and($closed)->toBe(['closed', null])
            ->and(array_column($closing->reminders(), 'code'))->toContain('restart-robust')
            // Written with the constant of the site, as the engine writes its addresses
            ->and(trim((string) $reopened, '"'))->toBe('${Const|WebURL}/join')
            ->and($register())->toBeNull()
            ->and((new GridSettings($grid()))->read('avatars')['registerPage']['way'])->toBe('');
    });
});

describe('The registration page the grid announces', function () {
    test('is, when none is set, the address where the site shows its registration (the one it declared), never one made up; none while closed', function () {
        $machine = new W4OS\Engine\Testing\Machine();
        $robust = $machine->grid . '/Robust.HG.ini';
        $machine->write($robust, str_replace("[Const]\n", "[Const]\n    WebURL = \"https://play.example.org\"\n", (string) file_get_contents($robust)));
        $settings = static fn(): GridSettings => new GridSettings(W4OS\Engine\Models\Grid::find($machine->environment, 'demo'));
        $register = static fn(): ?string => W4OS\Engine\Config\ConfigReader::load($robust)['GridInfoService']['register'] ?? null;
        $settings()->write('avatars', ['registration' => 'closed']);
        // The site says where it shows its registration: its profiles, the registration in them
        file_put_contents($machine->grid . '/' . W4OS\Engine\Provisioning\Web\SitePages::DECLARED, json_encode(['register' => 'https://play.example.org/profile?register=1']));

        $closed = $register();
        $settings()->write('avatars', ['registration' => 'open']);
        $reopened = $register();
        // Set empty while open: the site's own again, never nothing
        $settings()->write('gridinfo', ['registerPage' => ['way' => 'url', 'url' => 'https://other.example.org/join']]);
        $settings()->write('gridinfo', ['registerPage' => ['way' => '', 'url' => '']]);

        expect($closed)->toBeNull()
            ->and($reopened)->toBe('https://play.example.org/profile?register=1')
            ->and($settings()->read('gridinfo')['registerPage'])->toMatchArray(['way' => '', 'default' => 'https://play.example.org/profile?register=1'])
            ->and($register())->toBe('https://play.example.org/profile?register=1')
            // Read as not set: the grid announces the site's own, nobody chose it
            ->and($settings()->read('avatars')['registerPage']['way'])->toBe('');
    });
});

describe('The grid info of the grid', function () {
    test('chooses every address the grid announces, its name and its login first; a service with more settings linked to its page', function () {
        $machine = new W4OS\Engine\Testing\Machine();
        $robust = $machine->grid . '/Robust.HG.ini';
        $machine->write($robust, str_replace("[Const]\n", "[Const]\n    WebURL = \"https://play.example.org\"\n", (string) file_get_contents($robust)) . "\n[GridInfoService]\n    welcome = \"https://play.example.org/splash\"\n");
        $settings = static fn(): GridSettings => new GridSettings(W4OS\Engine\Models\Grid::find($machine->environment, 'demo'));
        $said = static fn(string $key): ?string => W4OS\Engine\Config\ConfigReader::load($robust)['GridInfoService'][$key] ?? null;
        $fields = array_column(GridSettings::form('gridinfo')['fields'], null, 'name');

        $read = $settings()->read('gridinfo');
        $settings()->write('gridinfo', ['helpPage' => ['way' => 'page', 'url' => 'https://play.example.org/help'], 'welcomePage' => ['way' => 'url', 'url' => 'https://other.example.org/splash']]);
        $splash = $settings()->read('splash');
        $splashFields = array_column(GridSettings::form('splash')['fields'], null, 'name');

        expect(GridSettings::groups())->toContain('gridinfo')
            ->and(array_keys($fields))->toBe(['loginUri', 'gridName', 'gridNick', 'welcomeMessage', 'welcomePage', 'economyUrl', 'aboutPage', 'registerPage', 'helpPage', 'passwordPage', 'gridStatusPage', 'gridStatusRss', 'webProfileUrl', 'webSearchUrl', 'destinationGuide'])
            // Chosen here, as a page of the site, the helpers, or another server
            ->and($fields['helpPage'])->toMatchArray(['type' => 'web-address', 'searchable' => true, 'empty' => 'value_none', 'label' => 'setting_help', 'ways' => ['page' => 'web_address_page', 'url' => 'web_address_url']])
            ->and($fields['welcomePage'])->toMatchArray(['type' => 'web-address'])->not->toHaveKey('readOnly')
            // The settings of its service on a page of their own: a link there, named for it
            ->and($fields['welcomePage']['settings'])->toBe(['part' => ['kind' => 'settings', 'group' => 'splash'], 'title' => 'settings_splash'])
            // What each address is for: a bridge offers its platform's own page of it as a way (web_address_native: "%s page")
            ->and(array_column(array_filter($fields, static fn(array $field): bool => isset($field['purpose'])), 'purpose', 'name'))->toMatchArray(['welcomePage' => 'welcome', 'registerPage' => 'register', 'passwordPage' => 'password', 'webProfileUrl' => 'profile', 'helpPage' => 'help'])
            ->and(W4OS\Engine\I18n\Catalog::MESSAGES['web_address_native'])->toBe('%s page')
            // The pages a site may also put in place of its platform's own: a box beside, the site's, on by default
            ->and($fields['registerPage']['override'])->toBe(['label' => 'web_address_override', 'default' => true])
            ->and($fields['passwordPage']['override'] ?? null)->not->toBeNull()
            ->and($fields['webProfileUrl']['override'] ?? null)->not->toBeNull()
            ->and($fields['helpPage'])->not->toHaveKey('override')
            ->and(sprintf(W4OS\Engine\I18n\Catalog::MESSAGES['web_address_override'], 'WordPress'))->toBe('Override WordPress defaults')
            ->and($fields['registerPage']['settings'])->toBe(['part' => ['kind' => 'settings', 'group' => 'avatars'], 'title' => 'settings_avatars'])
            ->and($fields['webSearchUrl']['settings']['title'])->toBe('settings_search')
            // The economy and the guide: their address is what their page provides, shown here with where it is chosen
            ->and($fields['economyUrl'])->toMatchArray(['type' => 'value', 'readOnly' => true, 'place' => ['part' => ['kind' => 'settings', 'group' => 'economy'], 'field' => 'economyUrl', 'title' => 'settings_economy']])
            ->and($read['welcomePage']['url'])->toBe('https://play.example.org/splash')
            // Not set yet: the web site the grid gets all the same, shown as the value used
            ->and($read['aboutPage'])->toMatchArray(['way' => '', 'default' => 'https://play.example.org'])
            ->and($said('help'))->toBe('https://play.example.org/help')
            ->and($said('welcome'))->toBe('https://other.example.org/splash')
            // The web site of the grid by default, written with the first change of the page
            ->and($said('about'))->toBe('https://play.example.org')
            // On the page of its service, the address read only, with a link back here
            ->and($splashFields['welcomePage'])->not->toHaveKey('ways')
            ->and($splashFields['welcomePage'])->toMatchArray(['type' => 'value', 'readOnly' => true, 'place' => ['part' => ['kind' => 'settings', 'group' => 'gridinfo'], 'field' => 'welcomePage', 'title' => 'group_grid_info']])
            ->and($splash['welcomePage']['url'])->toBe('https://other.example.org/splash')
            ->and(GridSettings::form('gridinfo')['title'])->toBe('group_grid_info')
            ->and(W4OS\Engine\I18n\Catalog::MESSAGES)->not->toHaveKey('setting_set_on_page');
    });
});

describe('The registration page of the grid', function () {
    test('is shown with the avatars, chosen in the grid info as a page of the site or a custom URL, while the grid takes new avatars; empty, the site shows it where its profiles are', function () {
        $field = array_column(GridSettings::form('avatars')['fields'], null, 'name')['registerPage'];

        // Its value only: no way to choose here
        expect($field)->toMatchArray(['type' => 'value', 'label' => 'setting_register', 'condition' => ['registration' => ['open']]])->not->toHaveKey('ways')
            ->and($field)->toMatchArray(['readOnly' => true, 'place' => ['part' => ['kind' => 'settings', 'group' => 'gridinfo'], 'field' => 'registerPage', 'title' => 'group_grid_info']])
            // The helpers have no registration page
            ->and($field)->not->toHaveKey('helpersPath')
            // Its value only here: where it is set said in a sentence, the default said where it is chosen
            ->and($field['description'])->toBe(['value_set_on'])
            ->and(Catalog::MESSAGES['setting_register'])->toBe('Registration page');
    });

    test('is read with its way and written by it; closing the registration takes it off, opening it with a page gives that page', function () {
        $machine = new W4OS\Engine\Testing\Machine();
        $robust = $machine->grid . '/Robust.HG.ini';
        $machine->write($robust, str_replace("[Const]\n", "[Const]\n    WebURL = \"https://play.example.org\"\n", (string) file_get_contents($robust)));
        $settings = static fn(): GridSettings => new GridSettings(W4OS\Engine\Models\Grid::find($machine->environment, 'demo'));
        $register = static fn(): ?string => W4OS\Engine\Config\ConfigReader::load($robust, expand: false)['GridInfoService']['register'] ?? null;

        $none = $settings()->read('avatars')['registerPage'];
        $page = $settings()->write('gridinfo', ['registerPage' => ['way' => 'page', 'url' => 'https://play.example.org/profile']])['registerPage'];
        $written = $register();
        $elsewhere = $settings()->write('gridinfo', ['registerPage' => ['way' => 'url', 'url' => 'https://other.example.org/join']])['registerPage'];
        $settings()->write('avatars', ['registration' => 'closed']);
        $closed = [$register(), $settings()->read('avatars')['registerPage']['way']];
        $settings()->write('avatars', ['registration' => 'open']);
        $reopened = $register();
        $settings()->write('gridinfo', ['registerPage' => ['way' => 'page', 'url' => 'https://play.example.org/welcome-in']]);

        expect($none)->toBe(['way' => '', 'url' => '', 'path' => '', 'base' => ''])
            ->and($page)->toBe(['way' => 'page', 'url' => 'https://play.example.org/profile', 'path' => '', 'base' => ''])
            ->and($written)->toBe('${Const|WebURL}/profile')
            ->and($elsewhere)->toBe(['way' => 'url', 'url' => 'https://other.example.org/join', 'path' => '', 'base' => ''])
            ->and($closed)->toBe([null, ''])
            // Open again: the page it had, chosen again in the grid info
            ->and($reopened)->toBe('https://other.example.org/join')
            ->and($register())->toBe('${Const|WebURL}/welcome-in')
            // The helpers have no registration page to provide
            ->and(fn () => $settings()->write('gridinfo', ['registerPage' => ['way' => 'helpers']]))->toThrow(W4OS\Engine\Exceptions\InvalidValue::class);
    });
});
