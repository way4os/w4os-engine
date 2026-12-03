<?php

declare(strict_types=1);

namespace W4OS\Engine\Api;

/**
 * The shortcodes a site offers, said once for every site (`x-shortcodes` of the contract): each by its name (the one of w4os-wp),
 * the block of the helpers, the value or the part of the site it shows (`part`: start, teleport, hypergrid, drawn by the bridge
 * from the shared views), what it is, its parameters and the other names it was written by. A bridge
 * registers them with the conventions of its platform and renders their content with its own framework; it decides none of this.
 *
 *     Shortcodes::document();                                   // [{name, block|value, title, description, parameters, aliases?, preview?}, ...]
 *     Shortcodes::named('gridinfo');                            // the shortcode grid-info
 *     Shortcodes::arguments('popular-places', ['max' => '3']);  // ['count' => '3'], what the block takes
 *     Shortcodes::argumentsOf($shortcode, ['max' => '3']);       // the same, for a shortcode read from a contract
 *
 * A parameter is written by its `name` in the shortcode (`[popular-places max=3 include-hypergrid]`); `argument` is the name the
 * block takes it by when it is another. A `boolean` written alone is on. The labels are keys of the catalog. A platform adds the
 * shortcodes that are its own (the texts of its home page, its site title): they are not here.
 */
final class Shortcodes
{
    /** The parameters a shortcode may take, by the name they are written by. */
    private const PARAMETERS = [
        'title' => ['type' => 'string', 'label' => 'shortcode_option_title'],
        'level' => ['type' => 'select', 'label' => 'shortcode_option_level', 'options' => ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'], 'default' => 'h3'],
        'name' => ['type' => 'string', 'label' => 'shortcode_option_name'],
        'max' => ['type' => 'integer', 'label' => 'shortcode_option_count', 'argument' => 'count', 'default' => 5],
        'include-hypergrid' => ['type' => 'boolean', 'label' => 'shortcode_option_include_hypergrid', 'argument' => 'include_hypergrid'],
        'include-landsales' => ['type' => 'boolean', 'label' => 'shortcode_option_include_landsales', 'argument' => 'include_landsales'],
        'add-grid' => ['type' => 'boolean', 'label' => 'shortcode_option_add_grid', 'argument' => 'add_grid'],
        'fill' => ['type' => 'boolean', 'label' => 'shortcode_option_fill'],
        'content' => ['type' => 'string', 'label' => 'shortcode_option_content'],
        'footer' => ['type' => 'string', 'label' => 'shortcode_option_footer'],
        'destination' => ['type' => 'string', 'label' => 'shortcode_option_destination'],
        'label' => ['type' => 'string', 'label' => 'shortcode_option_label'],
    ];

    /**
     * The shortcodes, in the order their page lists them: the blocks first, one shortcode a block, then the values. `preview`,
     * the arguments of a short preview of a block on that page; none for a block that is a whole page (a search, a map).
     */
    private const SHORTCODES = [
        ['name' => 'grid-info', 'aliases' => ['gridinfo'], 'block' => 'grid-info', 'title' => 'block_grid_info', 'description' => 'block_grid_info_help', 'parameters' => ['title', 'level'], 'preview' => ['level' => 'h3']],
        ['name' => 'grid-status', 'aliases' => ['gridstatus'], 'block' => 'grid-status', 'title' => 'block_grid_status', 'description' => 'block_grid_status_help', 'parameters' => ['title', 'level'], 'preview' => ['level' => 'h3']],
        ['name' => 'avatar-profile', 'aliases' => ['w4os_profile', 'gridprofile'], 'block' => 'profile', 'title' => 'block_profile', 'description' => 'block_profile_help', 'parameters' => ['title', 'level', 'name']],
        ['name' => 'popular-places', 'block' => 'popular_places', 'title' => 'block_popular_places', 'description' => 'block_popular_places_help', 'parameters' => ['title', 'level', 'max', 'include-hypergrid', 'include-landsales'], 'preview' => ['level' => 'h3', 'count' => 3]],
        ['name' => 'web-search', 'block' => 'search', 'title' => 'block_search', 'description' => 'block_search_help', 'parameters' => ['title', 'level']],
        ['name' => 'destination-guide', 'block' => 'destination_guide', 'title' => 'block_destination_guide', 'description' => 'block_destination_guide_help', 'parameters' => ['title', 'level', 'include-hypergrid'], 'defaults' => ['include-hypergrid' => true]],
        ['name' => 'new-avatars', 'block' => 'new_users', 'title' => 'block_new_avatars', 'description' => 'block_new_avatars_help', 'parameters' => ['title', 'level'], 'preview' => ['level' => 'h3']],
        ['name' => 'directory-info', 'block' => 'directory_info', 'title' => 'block_directory_info', 'description' => 'block_directory_info_help', 'parameters' => ['title', 'level'], 'preview' => ['level' => 'h3']],
        ['name' => 'motd', 'block' => 'motd', 'title' => 'block_motd', 'description' => 'block_motd_help', 'parameters' => ['level'], 'preview' => ['level' => 'h3']],
        ['name' => 'grid-map', 'block' => 'map', 'title' => 'block_map', 'description' => 'block_map_help', 'parameters' => ['title', 'level', 'fill'], 'defaults' => ['fill' => true]],
        // What the grid or the site says of itself, as a text
        ['name' => 'login-uri', 'value' => 'loginUri', 'title' => 'setting_login', 'description' => 'shortcode_uri_help', 'parameters' => ['add-grid']],
        ['name' => 'grid-name', 'value' => 'gridName', 'title' => 'setting_grid_name', 'description' => 'shortcode_grid_name_help', 'parameters' => []],
        ['name' => 'base_url', 'value' => 'siteUrl', 'title' => 'shortcode_base_url', 'description' => 'shortcode_base_url_help', 'parameters' => []],
        // Parts of the site every bridge draws from the shared views: the steps of a newcomer (W4OS\Views\StartSteps), a teleport
        // link (TeleportLink), the visit from another grid (its gatekeeper; the grids named: hypergridExamples of x-admin.site)
        ['name' => 'getting-started', 'part' => 'start', 'title' => 'start_title', 'description' => 'shortcode_getting_started_help', 'parameters' => ['title', 'content', 'footer']],
        ['name' => 'tp-link', 'part' => 'teleport', 'title' => 'shortcode_tp_link', 'description' => 'shortcode_tp_link_help', 'parameters' => ['destination', 'label']],
        ['name' => 'hypergrid-visit', 'part' => 'hypergrid', 'title' => 'hg_visit_title', 'description' => 'shortcode_hypergrid_visit_help', 'parameters' => ['title', 'level'], 'defaults' => ['level' => 'h2']],
    ];

    /**
     * The shortcodes as the contract has them: each with its parameters whole (their name, type, label, and where they have
     * them their options, their default and the argument of the block).
     *
     * @return list<array<string,mixed>>
     */
    public static function document(): array
    {
        return array_map(static function (array $shortcode): array {
            // A default of its own for a parameter (the title of the visit an h2)
            // The title of a block or a part: its name for an editor to fill it with when it is added (a key of the catalog)
            $own = isset($shortcode['block']) || isset($shortcode['part']) ? ['title' => $shortcode['title']] : [];
            $shortcode['parameters'] = array_map(static fn(string $name): array => ['name' => $name] + (isset($shortcode['defaults'][$name]) ? ['default' => $shortcode['defaults'][$name]] : [])
                + (isset($own[$name]) ? ['default' => $own[$name]] : []) + self::PARAMETERS[$name], $shortcode['parameters']);
            unset($shortcode['defaults']);

            return $shortcode;
        }, self::SHORTCODES);
    }

    /** A shortcode by its name or one of its other names, null for none. @return ?array<string,mixed> */
    public static function named(string $name): ?array
    {
        foreach (self::document() as $shortcode) {
            if ($shortcode['name'] === $name || in_array($name, $shortcode['aliases'] ?? [], true)) {
                return $shortcode;
            }
        }

        return null;
    }

    /**
     * What is written in a shortcode as the arguments its block takes: each parameter it has by the name of the block (`max` is
     * `count`), one written alone on (`1`), an empty one and one it has not left out; in the order of its parameters. A name is
     * read in any case, with a dash or an underscore, and by the name of the block too (`count`). The title of a block or a part
     * is always given: the one written, else empty (no title, never its default).
     *
     * @param array<string,mixed> $written the parameters as they are written, by name
     * @return array<string,mixed>
     */
    public static function arguments(string $name, array $written): array
    {
        return self::argumentsOf(self::named($name) ?? [], $written);
    }

    /**
     * The same for a shortcode as a contract gives it (one of `x-shortcodes`: the one of the engine a site talks to).
     *
     * @param array<string,mixed> $shortcode
     * @param array<string,mixed> $written
     * @return array<string,mixed>
     */
    public static function argumentsOf(array $shortcode, array $written): array
    {
        // Written in any case, a dash or an underscore between its words, by its name or by the one of the block (max, count)
        $plain = static fn(string $name): string => str_replace('-', '_', strtolower($name));
        $given = [];
        foreach ($written as $name => $value) {
            $given[$plain((string) $name)] = $value;
        }
        $arguments = [];
        foreach ((array) ($shortcode['parameters'] ?? []) as $parameter) {
            $names = array_values(array_filter([$plain((string) $parameter['name']), isset($parameter['argument']) ? $plain((string) $parameter['argument']) : null], static fn(?string $name): bool => $name !== null && array_key_exists($name, $given)));
            if ($names === []) {
                // A block or a part written without its title: none, never its default
                $parameter['name'] === 'title' && (isset($shortcode['block']) || isset($shortcode['part'])) && ($arguments['title'] = '');
                continue;
            }
            $value = $given[$names[0]];
            $empty = $value === null || $value === '' || $value === true;
            if ($parameter['type'] === 'boolean') {
                $arguments[$parameter['argument'] ?? $parameter['name']] = $empty ? '1' : $value;
            } elseif ($parameter['name'] === 'title' && (isset($shortcode['block']) || isset($shortcode['part']))) {
                // Emptied: none
                $arguments['title'] = $value === true || $value === null ? '' : trim((string) $value);
            } elseif (!$empty) {
                $arguments[$parameter['argument'] ?? $parameter['name']] = $value;
            }
        }

        return $arguments;
    }
}
