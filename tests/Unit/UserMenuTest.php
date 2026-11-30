<?php

declare(strict_types=1);

/**
 * The menu of the visitor (x-menu): one definition for every site, drawn by each its own way from the shared views.
 */

use W4OS\Engine\Api\Contract;
use W4OS\Engine\Api\UserMenu;
use W4OS\Engine\I18n\Catalog;

/** @return list<array<string,mixed>> every item of a tree, its children after it */
function user_menu_items(array $items): array
{
    $all = [];
    foreach ($items as $item) {
        $all = [...$all, $item, ...user_menu_items($item['children'] ?? [])];
    }

    return $all;
}

describe('The menu of the visitor', function () {
    test('signed in, the name of the avatar to its profile, Edit profile (with an avatar) and Logout under it; not, Log in, Register and Forgotten password', function () {
        $items = array_column(UserMenu::document()['items'], null, 'name');

        expect(array_keys($items))->toBe(['me', 'login'])
            ->and($items['me'])->toMatchArray(['label' => '@avatar', 'page' => 'profile', 'when' => ['signedIn' => true]])
            ->and(array_map(static fn(array $child): array => [$child['label'], $child['page'], $child['when'] ?? []], $items['me']['children']))
            ->toBe([['edit_profile', 'edit', ['avatar' => true]], ['logout', 'logout', []]])
            ->and($items['login'])->toMatchArray(['label' => 'log_in', 'page' => 'login', 'when' => ['signedIn' => false]])
            ->and(array_map(static fn(array $child): array => [$child['label'], $child['page']], $items['login']['children']))
            ->toBe([['register', 'register'], ['forgot_title', 'forgot']]);
    });

    test('is in the contract, each label a text of the catalog, each page one it says', function () {
        $menu = Contract::document()['x-menu'];
        $all = user_menu_items($menu['items']);
        $labels = array_values(array_filter(array_column($all, 'label'), static fn(string $label): bool => $label !== UserMenu::AVATAR));

        expect($menu)->toBe(UserMenu::document())
            ->and(array_diff($labels, array_keys(Catalog::MESSAGES)))->toBe([])
            ->and(array_diff(array_column($all, 'page'), array_keys($menu['pages'])))->toBe([])
            ->and(array_keys($menu['pages']))->toBe(['profile', 'edit', 'logout', 'login', 'register', 'forgot']);
    });
});
