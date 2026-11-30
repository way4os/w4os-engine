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
            ->toBe([['register_title', 'register', ['avatar' => false]], ['edit_profile', 'edit', ['avatar' => true]], ['logout', 'logout', []]])
            ->and($items['login'])->toMatchArray(['label' => 'log_in', 'page' => 'login', 'when' => ['signedIn' => false]])
            ->and(array_map(static fn(array $child): array => [$child['label'], $child['page']], $items['login']['children']))
            ->toBe([['register', 'register'], ['forgot_title', 'forgot']]);
    });

    test('is in the contract, each label a text of the catalog, each page one it says', function () {
        $menu = Contract::document()['x-menu'];
        $all = user_menu_items($menu['items']);
        $labels = array_values(array_filter(array_column($all, 'label'), static fn(string $label): bool => $label !== UserMenu::AVATAR));

        expect($menu)->toBe(UserMenu::document())
            ->and(Catalog::MESSAGES[$menu['title']])->toBe('Account menu')
            ->and(array_diff($labels, array_keys(Catalog::MESSAGES)))->toBe([])
            ->and(array_diff(array_column($all, 'page'), array_keys($menu['pages'])))->toBe([])
            ->and(array_keys($menu['pages']))->toBe(['profile', 'edit', 'logout', 'login', 'register', 'forgot']);
    });

    test('lists the conditions an item may have, each with its label and the values it takes, for a site to offer them', function () {
        $conditions = array_column(UserMenu::document()['conditions'], null, 'name');
        $labels = [...array_column($conditions, 'label'), ...array_column(array_merge(...array_column($conditions, 'values')), 'label')];

        expect(array_keys($conditions))->toBe(['signedIn', 'avatar', 'level'])
            ->and(array_column($conditions['signedIn']['values'], 'value'))->toBe([true, false])
            ->and(array_column($conditions['level']['values'], 'label', 'value'))->toBe([0 => 'role_resident', 1 => 'role_god_like', 100 => 'role_customer_service', 150 => 'role_liaison', 200 => 'role_god', 250 => 'role_maintenance'])
            ->and(array_diff($labels, array_keys(Catalog::MESSAGES)))->toBe([]);
    });
});
