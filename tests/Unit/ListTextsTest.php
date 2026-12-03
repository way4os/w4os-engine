<?php

declare(strict_types=1);

/**
 * The texts of a list, as keys of the catalog the bridges translate (`x-list`): its title, its label in a menu, the placeholder of its
 * search, what it says when it is empty, how it counts its rows. The words of w4os-wp where it has them: the avatars, the regions,
 * the posts of Flux.
 */

use W4OS\Engine\Api\Contract;
use W4OS\Engine\I18n\Catalog;

/** @return array<string,mixed> the x-list of a list of a grid */
function list_of(string $type): array
{
    return Contract::document()['paths']["/grids/{grid}/$type"]['get']['x-list'];
}

describe('The texts of a list', function () {
    test('are the words of w4os-wp: the avatars, the regions, the posts of Flux', function () {
        $texts = static fn(string $type): array => array_map(
            static fn(string $key): string => Catalog::MESSAGES[$key],
            array_intersect_key(list_of($type), array_flip(['title', 'menu', 'placeholder', 'empty'])),
        );

        expect($texts('avatars'))->toBe(['title' => 'Avatars', 'menu' => 'Avatars', 'placeholder' => 'Search Avatars', 'empty' => 'No items found.'])
            ->and($texts('regions'))->toBe(['title' => 'Regions', 'menu' => 'Regions', 'placeholder' => 'Search Regions', 'empty' => 'No items found.'])
            ->and($texts('posts'))->toBe(['title' => 'Flux Posts', 'menu' => 'Flux', 'placeholder' => 'Search Flux Posts', 'empty' => 'No Flux Posts found'])
            // The simulators of the machine, said as the others
            ->and(array_map(static fn(string $key): string => Catalog::MESSAGES[$key], array_intersect_key(Contract::document()['paths']['/simulators']['get']['x-list'], array_flip(['title', 'menu', 'placeholder', 'empty', 'count']))))
                ->toBe(['title' => 'Simulators', 'menu' => 'Simulators', 'placeholder' => 'Search Simulators', 'empty' => 'No items found.', 'count' => '%d simulators'])
            ->and(Catalog::messages('fr_FR')[list_of('posts')['placeholder']])->toBe('Rechercher les publications Flux')
            // The parcels, as a list of its own and the tab of a region
            ->and($texts('parcels'))->toBe(['title' => 'Parcels', 'menu' => 'Parcels', 'placeholder' => 'Search Parcels', 'empty' => 'No items found.'])
            ->and(Catalog::plural('en', list_of('parcels')['count'], 2))->toBe('%d parcels');
    });

    test('name the page of one item of the list: a profile, a region, a simulator', function () {
        $simulators = Contract::document()['paths']['/simulators']['get']['x-list'];

        expect(Catalog::MESSAGES[list_of('avatars')['item']])->toBe('Profile')
            ->and(Catalog::MESSAGES[list_of('regions')['item']])->toBe('Region')
            ->and(Catalog::MESSAGES[$simulators['item']])->toBe('Simulator')
            ->and(Catalog::messages('fr_FR')[list_of('avatars')['item']])->toBe('Profil');
    });

    test('says the pages of one of its items: the one a manager changes it on, the one an avatar changes its own on', function () {
        $paths = Contract::document()['paths'];
        $avatars = list_of('avatars')['pages'];
        $en = static fn(string $key): string => Catalog::MESSAGES[$key];

        // Each: the label of its entry, the operation that says who reaches it and has its form, where a save leads (back where
        // one came from: the list, its filters too), the way back
        expect($avatars['edit'])->toBe([
            'label' => 'action_edit', 'title' => 'profile_title', 'method' => 'PATCH', 'path' => '/grids/{grid}/avatars/{id}', 'operation' => 'updateAvatar',
            'after' => 'back', 'back' => ['to' => 'list', 'label' => 'back_to_avatars'],
        ])
            ->and($avatars['mine'])->toBe([
                'label' => 'edit_profile', 'method' => 'PATCH', 'path' => '/grids/{grid}/avatars/{id}', 'operation' => 'updateAvatar', 'own' => true,
                'after' => 'profile', 'back' => ['to' => 'profile', 'label' => 'profile_title'],
                // A new email of one's own waits for its confirmation where the site confirms emails (its setting confirmEmail)
                'sends' => ['confirmEmail' => true, 'link' => ['form' => 'confirm']],
            ])
            ->and($avatars['edit'])->not->toHaveKey('sends')
            ->and([$en($avatars['edit']['label']), $en($avatars['edit']['back']['label']), $en($avatars['mine']['label']), $en($avatars['mine']['back']['label'])])
                ->toBe(['Edit', 'Back to avatars', 'Edit profile', 'Profile'])
            // The way back of each list says where it leads
            ->and(array_map($en, ['back_to_regions', 'back_to_simulators']))->toBe(['Back to regions', 'Back to simulators'])
            // The operation is one of the contract, the one of its path, whose access a visitor has on their own item for a page of their own
            ->and($paths['/grids/{grid}/avatars/{id}']['patch'])->toMatchArray(['operationId' => 'updateAvatar'])
            ->and($paths['/grids/{grid}/avatars/{id}']['patch']['x-access']['self'])->toBeTrue()
            // A region and a simulator: the page a manager changes them on, none of one's own
            ->and(array_keys(list_of('regions')['pages']))->toBe(['edit'])
            ->and(array_unique(array_column([list_of('regions')['pages']['edit'], $paths['/simulators']['get']['x-list']['pages']['edit']], 'after')))->toBe(['back'])
            ->and(list_of('regions')['pages']['edit'])->toMatchArray(['operation' => 'updateRegion', 'title' => 'column_region', 'back' => ['to' => 'list', 'label' => 'back_to_regions']])
            // The lists of its own the page of a region shows, as tabs: its parcels, the list of the parcels kept to the region
            ->and(list_of('regions')['pages']['edit']['lists'])->toBe([['type' => 'parcels', 'filter' => 'region']])
            ->and(array_column(list_of('parcels')['filters'], 'name'))->toContain('region')
            ->and(list_of('avatars')['pages']['edit'])->not->toHaveKey('lists')
            ->and($paths['/simulators']['get']['x-list']['pages']['edit'])->toMatchArray(['operation' => 'updateSimulator', 'path' => '/simulators/{id}', 'back' => ['to' => 'list', 'label' => 'back_to_simulators']])
            // A list whose items are not changed has none
            ->and(list_of('posts'))->not->toHaveKey('pages');
    });

    test('count the rows in the form of their number, in every language', function () {
        $count = static fn(string $type, string $locale, int $n): string => Catalog::plural($locale, list_of($type)['count'], $n);

        expect([$count('avatars', 'en', 1), $count('avatars', 'en', 3), $count('regions', 'fr_FR', 2), $count('posts', 'en', 1), $count('posts', 'fr_FR', 2)])
            ->toBe(['%d avatar', '%d avatars', '%d régions', '%d post', '%d publications']);
    });
});
