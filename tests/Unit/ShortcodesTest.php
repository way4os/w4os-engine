<?php

declare(strict_types=1);

/**
 * The shortcodes a site offers are said once, by the engine (`x-shortcodes` of the contract): their names, the block or the value
 * each shows, what it is, its parameters and its other names. A bridge registers them its own way and renders them with its
 * own framework.
 */

use W4OS\Engine\Api\Contract;
use W4OS\Engine\Api\Shortcodes;
use W4OS\Engine\I18n\Catalog;

describe('The shortcodes of a site', function () {
    test('are in the contract: one for each block, by the names of w4os-wp, then the values of the grid and of the site', function () {
        $shortcodes = Contract::document()['x-shortcodes'];
        $byName = array_column($shortcodes, null, 'name');

        expect($shortcodes)->toBe(Shortcodes::document())
            ->and(array_column($shortcodes, 'name'))->toBe(['grid-info', 'grid-status', 'avatar-profile', 'popular-places', 'web-search', 'destination-guide', 'new-avatars',
                'directory-info', 'motd', 'grid-map', 'login-uri', 'grid-name', 'base_url', 'getting-started', 'tp-link', 'hypergrid-visit'])
            // A block of the helpers, by the name the helpers have for it; one shortcode a block
            ->and(array_filter(array_column($shortcodes, 'block', 'name')))->toBe(['grid-info' => 'grid-info', 'grid-status' => 'grid-status', 'avatar-profile' => 'profile',
                'popular-places' => 'popular_places', 'web-search' => 'search', 'destination-guide' => 'destination_guide', 'new-avatars' => 'new_users',
                'directory-info' => 'directory_info', 'motd' => 'motd', 'grid-map' => 'map'])
            // A value, no block: what of the grid or of the site it says
            ->and(array_filter(array_column($shortcodes, 'value', 'name')))->toBe(['login-uri' => 'loginUri', 'grid-name' => 'gridName', 'base_url' => 'siteUrl'])
            // The other names a site of before wrote them by
            ->and(array_filter(array_column($shortcodes, 'aliases', 'name')))->toBe(['grid-info' => ['gridinfo'], 'grid-status' => ['gridstatus'], 'avatar-profile' => ['w4os_profile', 'gridprofile']])
            ->and(Shortcodes::named('gridprofile')['name'] ?? null)->toBe('avatar-profile')
            ->and(Shortcodes::named('popular-places')['block'] ?? null)->toBe('popular_places')
            ->and(Shortcodes::named('nothing'))->toBeNull()
            ->and($byName['web-search'])->toHaveKeys(['name', 'block', 'title', 'description', 'parameters']);
    });

    test('are parts every site draws too: the steps of a newcomer, a teleport link, the visit from another grid', function () {
        $byName = array_column(Shortcodes::document(), null, 'name');
        $parameters = static fn(string $name): array => array_column($byName[$name]['parameters'], null, 'name');

        // A part of the site, no block nor value: what it shows, drawn by the bridge from the shared views
        expect(array_filter(array_column(Shortcodes::document(), 'part', 'name')))->toBe(['getting-started' => 'start', 'tp-link' => 'teleport', 'hypergrid-visit' => 'hypergrid'])
            ->and(array_keys($parameters('getting-started')))->toBe(['title', 'content', 'footer'])
            ->and(array_keys($parameters('tp-link')))->toBe(['destination', 'label'])
            ->and(array_keys($parameters('hypergrid-visit')))->toBe(['title', 'level'])
            // The visit is a section of its own: its title an h2 by default
            ->and($parameters('hypergrid-visit')['level']['default'])->toBe('h2')
            ->and($parameters('grid-info')['level']['default'] ?? $parameters('popular-places')['level']['default'])->toBe('h3')
            ->and(array_diff([...array_column($byName['tp-link']['parameters'], 'label'), $byName['tp-link']['description'], $byName['getting-started']['description'], $byName['hypergrid-visit']['description']], array_keys(Catalog::MESSAGES)))->toBe([]);
    });

    test('say their parameters as they are written, each with its type, its default, what it is, and the argument of the block it gives', function () {
        $byName = array_column(Shortcodes::document(), null, 'name');
        $places = array_column($byName['popular-places']['parameters'], null, 'name');

        expect(array_keys($places))->toBe(['title', 'level', 'max', 'include-hypergrid', 'include-landsales'])
            ->and($places['title'])->toBe(['name' => 'title', 'default' => 'block_popular_places', 'type' => 'string', 'label' => 'shortcode_option_title'])
            ->and($places['level'])->toBe(['name' => 'level', 'type' => 'select', 'label' => 'shortcode_option_level', 'options' => ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'], 'default' => 'h3'])
            // Written max, the count of the block
            ->and($places['max'])->toBe(['name' => 'max', 'type' => 'integer', 'label' => 'shortcode_option_count', 'argument' => 'count', 'default' => 5])
            // Written alone, it is on
            ->and($places['include-hypergrid'])->toBe(['name' => 'include-hypergrid', 'type' => 'boolean', 'label' => 'shortcode_option_include_hypergrid', 'argument' => 'include_hypergrid'])
            ->and(array_column($byName['avatar-profile']['parameters'], 'name'))->toBe(['title', 'level', 'name'])
            ->and(array_column($byName['motd']['parameters'], 'name'))->toBe(['level'])
            ->and(array_column($byName['login-uri']['parameters'], 'name'))->toBe(['add-grid'])
            ->and($byName['grid-name']['parameters'])->toBe([])
            // What is written becomes the arguments of the block: its names, a flag on, nothing the shortcode has not
            ->and(Shortcodes::arguments('popular-places', ['max' => '3', 'include-hypergrid' => '', 'level' => 'h2', 'unknown' => 'x', 'title' => '']))
            ->toBe(['title' => '', 'level' => 'h2', 'count' => '3', 'include_hypergrid' => '1'])
            ->and(Shortcodes::arguments('gridinfo', ['title' => 'Our grid']))->toBe(['title' => 'Our grid'])
            // A block's title: its name the default an editor fills it with; not written, or emptied, none (never the default)
            ->and(array_column($byName['grid-map']['parameters'], null, 'name')['title'])->toMatchArray(['type' => 'string', 'label' => 'shortcode_option_title', 'default' => 'block_map'])
            ->and(W4OS\Engine\I18n\Catalog::MESSAGES['shortcode_option_title'])->toBe('Block title')
            ->and(Shortcodes::arguments('grid-map', []))->toBe(['title' => ''])
            ->and(Shortcodes::arguments('grid-map', ['title' => ' ']))->toBe(['title' => ''])
            ->and(Shortcodes::arguments('hypergrid-visit', []))->toBe(['title' => ''])
            // A value has no title of its own
            ->and(Shortcodes::arguments('login-uri', []))->toBe([])
            // A name in any case, a dash or an underscore, or the one of the block; a flag with a value keeps it
            ->and(Shortcodes::arguments('popular-places', ['COUNT' => '3', 'include_hypergrid' => '1', 'Include-Landsales' => '0', 'onclick' => 'x', 'name' => null]))
            ->toBe(['title' => '', 'count' => '3', 'include_hypergrid' => '1', 'include_landsales' => '0'])
            ->and(Shortcodes::arguments('nothing', ['title' => 'x']))->toBe([])
            // The same rule for a shortcode read from a contract, whatever engine gave it
            ->and(Shortcodes::argumentsOf(['name' => 'x', 'parameters' => [['name' => 'size', 'type' => 'integer', 'argument' => 'count'], ['name' => 'big', 'type' => 'boolean']]], ['size' => '9', 'big' => null]))
            ->toBe(['count' => '9', 'big' => '1']);
    });

    test('give the map the whole height left in the window unless the page says otherwise: the map is usually the page', function () {
        $fill = array_values(array_filter(Shortcodes::named('grid-map')['parameters'] ?? [], static fn(array $p): bool => $p['name'] === 'fill'))[0] ?? [];

        expect($fill)->toMatchArray(['type' => 'boolean', 'default' => true, 'label' => 'shortcode_option_fill']);
    });

    test('say what each is and how its page shows it: a text of the catalog each, the arguments of a short preview for the blocks that have one', function () {
        $shortcodes = Shortcodes::document();
        $texts = [];
        array_walk_recursive($shortcodes, static function ($value, $key) use (&$texts): void {
            in_array($key, ['title', 'description', 'label'], true) && is_string($value) && ($texts[] = $value);
        });
        $previews = array_filter(array_column($shortcodes, 'preview', 'name'), static fn($preview): bool => $preview !== null);

        expect(array_diff($texts, array_keys(Catalog::MESSAGES)))->toBe([])
            ->and(array_filter($shortcodes, static fn(array $shortcode): bool => !isset($shortcode['description'], $shortcode['title'])))->toBe([])
            // A search, a map, a profile and a guide are not previewed: they are whole pages
            ->and(array_keys($previews))->toBe(['grid-info', 'grid-status', 'popular-places', 'new-avatars', 'directory-info', 'motd'])
            ->and($previews['popular-places'])->toBe(['level' => 'h3', 'count' => 3])
            ->and(array_map(static fn(string $name): string => Catalog::MESSAGES[array_column($shortcodes, 'title', 'name')[$name]], ['grid-info', 'avatar-profile', 'popular-places', 'web-search', 'destination-guide', 'new-avatars']))
            ->toBe(['Grid info', 'Avatar profile', 'Popular places', 'Web search', 'Destinations guide', 'New avatars'])
            ->and(Contract::document()['info']['description'])->toContain('x-shortcodes');
    });
});
