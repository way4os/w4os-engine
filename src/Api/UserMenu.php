<?php

declare(strict_types=1);

namespace W4OS\Engine\Api;

/**
 * The menu of the visitor, said once for every site (`x-menu` of the contract): signed in, the name of the avatar to its profile,
 * the edit of the profile and sign out under it; not signed in, sign in, with the registration and the lost password under it. A
 * site draws it its own way (a block of a navigation, a classic menu, the top bar of a theme) from the shared views
 * (W4OS\Views\UserMenu), and may add items of its own in the same shape.
 *
 * Each item: its `name`; its `label`, a key of the catalog, or `@avatar` for the name of the avatar signed in; the `page` it leads
 * to, a page the site resolves to its own (PAGES), the item left out when the site has none; `when` it is shown, all of it met
 * (`signedIn`, `avatar`: the account has an avatar, `level`: the lowest user level, as `x-access` has them); its `children`.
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
        'register' => 'the registration page, while the grid takes new avatars',
        'forgot' => 'the page of a forgotten password',
    ];

    /** The label of an item that is the name of the avatar signed in. */
    public const AVATAR = '@avatar';

    /** @return array{pages: array<string,string>, items: list<array<string,mixed>>} */
    public static function document(): array
    {
        return [
            'pages' => self::PAGES,
            'items' => [
                ['name' => 'me', 'label' => self::AVATAR, 'page' => 'profile', 'when' => ['signedIn' => true], 'children' => [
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
