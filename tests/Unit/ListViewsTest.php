<?php

declare(strict_types=1);

/**
 * The views of a list, the row of links above it in w4os-wp (All (n) | Default Model (n) | ...): the filters a site shows that way,
 * in their order, each value with the label of its filter and its count in `meta.counts`.
 */

use W4OS\Engine\Api\Contract;
use W4OS\Engine\I18n\Catalog;
use W4OS\Engine\Models\Avatar;
use W4OS\Engine\Models\Region;

describe('The views of a list', function () {
    test('are the ones of the avatars, in their order and their words: the type, active in 30 days, online', function () {
        $listing = Avatar::listing(true);
        $filters = array_column($listing->filters, null, 'name');
        $label = static fn(array $texts, string $filter): array => array_map(static fn(array $value): string => $texts[$value['label']], $filters[$filter]['values']);
        $en = Catalog::MESSAGES;
        $fr = Catalog::messages('fr_FR');

        expect($listing->document()['views'])
            ->toBe(['type', 'recent', 'online'])
            ->and([$en['all'], ...$label($en, 'type'), ...$label($en, 'recent'), ...$label($en, 'online')])
            ->toBe(['All', 'Resident', 'Default Model', 'Service Account', 'Active (30 days)', 'Inactive (30 days)', 'Online', 'Offline'])
            ->and([$fr['all'], ...$label($fr, 'type'), ...$label($fr, 'online')])
            ->toBe(['Tout', 'Résident', 'Modèle par défaut', 'Compte de service', 'En ligne', 'Hors ligne'])
            // A list without the visits has no presence nor logins, nor their views
            ->and(Avatar::listing(false)->document()['views'])
            ->toBe(['type'])
            ->and(array_diff($listing->keys(), array_keys($en)))
            ->toBe([]);
    });

    test('are the status and the size of the regions, in the contract', function () {
        expect(Region::listing()->document()['views'])
            ->toBe(['status', 'size'])
            ->and(Contract::document()['paths']['/grids/{grid}/regions']['get']['x-list']['views'] ?? null)
            ->toBe(['status', 'size'])
            ->and(Contract::document()['paths']['/grids/{grid}/avatars']['get']['x-list']['views'] ?? null)
            ->toBe(['type', 'recent', 'online']);
    });

    test('count the user avatars only for active, recent and online, as w4os-wp shows them', function () {
        avatars_in(avatar_database());
        $counts = Avatar::all(avatar_grid())->counts();
        $users = Avatar::all(avatar_grid(), ['filters' => ['type' => 'user']])->total();

        expect(($counts['active']['yes'] ?? 0) + ($counts['active']['no'] ?? 0))
            ->toBe($users)
            ->and(($counts['online']['online'] ?? 0) + ($counts['online']['offline'] ?? 0))
            ->toBe($users)
            ->and(($counts['recent']['yes'] ?? 0) + ($counts['recent']['no'] ?? 0))
            ->toBe($users)
            ->and(array_sum($counts['type']))
            ->toBe(Avatar::all(avatar_grid())->total());
    });

    test('list what each type counts: the filter of a type gives as many rows as its count says, the service accounts among them', function () {
        $pdo = avatar_database();
        $pdo->exec("INSERT INTO UserAccounts (PrincipalID, FirstName, LastName, Email, Created, UserLevel, UserFlags, active) VALUES ('99999999-0000-0000-0000-000000000001', 'GRID', 'SERVICES', '', 1, 0, 0, 1)");
        avatars_in($pdo);
        $counts = Avatar::all(avatar_grid())->counts()['type'];
        $listed = [];
        foreach (array_keys($counts) as $type) {
            $list = Avatar::all(avatar_grid(), ['filters' => ['type' => $type], 'perPage' => 1]);
            $listed[$type] = $list->total();
            // Sorted by type too: the parameters of the models are given once, wherever they are used
            Avatar::all(avatar_grid(), ['filters' => ['type' => $type], 'sort' => 'type']);
        }

        expect($counts['service'])->toBe(1)
            ->and($listed)->toBe($counts)
            ->and(array_column(Avatar::all(avatar_grid(), ['filters' => ['type' => 'service']])->array(), 'name'))->toBe(['GRID SERVICES']);
    });
});
