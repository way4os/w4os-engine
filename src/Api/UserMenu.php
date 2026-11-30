<?php

declare(strict_types=1);

namespace W4OS\Engine\Api;

/**
 * The menu of the visitor, said once for every site (`x-menu` of the contract): signed in, the name of the avatar to its profile,
 * the edit of the profile and sign out under it; not signed in, sign in, with the registration and the lost password under it. A
 * site draws it its own way (a block of a navigation, a classic menu, the top bar of a theme) from the shared views
 * (W4OS\Views\UserMenu), and may add items of its own in the same shape.
 *
 * Each item: its `name`; its `label`, a key of the catalog, or `@avatar` for the name of the visitor signed in (their avatar's,
 * else their account's); the `page` it leads to, a page the site resolves to its own (PAGES), the item left out when the site has
 * none; `when` it is shown, all of it met (conditions(): `signedIn`, `avatar`: the account has an avatar, `level`: the lowest user
 * level, as `x-access` has them); its `children`. An item of a site has its `text` as it was typed in place of a `label`.
 *
 *     UserMenu::document();   // ['pages' => [...], 'items' => [['name' => 'me', 'label' => '@avatar', 'page' => 'profile', ...], ...]]
 */
final class UserMenu
{
    /** The pages an item leads to, each a page of the site (`register` while it takes new avatars), and what each is. */
    public const PAGES = [
        'profile' => 'the profile page of the avatar signed in',
        'edit' => 'the page where the avatar signed in edits its profile',
        'logout' => 'the address that signs the visitor out',
        'login' => 'the sign-in page',
        'register' => 'the registration page (the making of an avatar for an account without one), while the grid takes new avatars',
        'forgot' => 'the page of a forgotten password',
    ];

    /** The label of an item that is the name of the avatar signed in. */
    public const AVATAR = '@avatar';

    /**
     * The conditions an item may have (`when`), for a site to offer them on its own items: each its name, its label, the values it
     * takes with theirs (`level`: the roles, by the lowest user level of each).
     *
     * @return list<array{name: string, label: string, values: list<array{value: bool|int, label: string}>}>
     */
    public static function conditions(): array
    {
        return [
            ['name' => 'signedIn', 'label' => 'menu_when_signed_in', 'values' => [['value' => true, 'label' => 'menu_signed_in'], ['value' => false, 'label' => 'menu_signed_out']]],
            ['name' => 'avatar', 'label' => 'menu_when_avatar', 'values' => [['value' => true, 'label' => 'menu_with_avatar'], ['value' => false, 'label' => 'menu_without_avatar']]],
            ['name' => 'level', 'label' => 'menu_when_level', 'values' => array_map(
                static fn(string $role, int $level): array => ['value' => $level, 'label' => 'role_' . str_replace('-', '_', $role)],
                array_keys(\W4OS\Engine\Models\Avatar::ROLES),
                array_values(\W4OS\Engine\Models\Avatar::ROLES),
            )],
        ];
    }

    /** @return array{title: string, pages: array<string,string>, conditions: list<array<string,mixed>>, items: list<array<string,mixed>>} */
    public static function document(): array
    {
        return [
            // Its name, where a site names it (a block of its editor, an entry of a classic menu)
            'title' => 'account_menu',
            'pages' => self::PAGES,
            'conditions' => self::conditions(),
            'items' => [
                ['name' => 'me', 'label' => self::AVATAR, 'page' => 'profile', 'when' => ['signedIn' => true], 'children' => [
                    // An account without an avatar yet (a site's own account): where it makes one
                    ['name' => 'create', 'label' => 'register_title', 'page' => 'register', 'when' => ['avatar' => false]],
                    ['name' => 'edit', 'label' => 'edit_profile', 'page' => 'edit', 'when' => ['avatar' => true]],
                    ['name' => 'logout', 'label' => 'logout', 'page' => 'logout'],
                ]],
                ['name' => 'login', 'label' => 'log_in', 'page' => 'login', 'when' => ['signedIn' => false], 'children' => [
                    ['name' => 'register', 'label' => 'register', 'page' => 'register'],
                    ['name' => 'forgot', 'label' => 'forgot_title', 'page' => 'forgot'],
                ]],
            ],
        ];
    }
}
