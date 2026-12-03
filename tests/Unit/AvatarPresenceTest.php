<?php

declare(strict_types=1);

/**
 * Whether an avatar is in the world and whether it is active: one definition each, the same for the list of the avatars, its
 * counts, an avatar alone and the numbers of the grid. The database is the one of AvatarTest (Ada, Bob, Cy), in memory.
 */

use W4OS\Engine\Data\OSPDO;
use W4OS\Engine\Data\Stats;
use W4OS\Engine\Models\Avatar;

/** The avatars of AvatarTest, three more GridUser still says online since a simulator crashed, and who Presence says is where. */
function presence_database(bool $presence = true): OSPDO
{
    $pdo = avatar_database();
    $pdo->exec("INSERT INTO UserAccounts (PrincipalID, FirstName, LastName, Email, Created, UserLevel, UserFlags, active) VALUES
        ('44444444-0000-4000-8000-000000000001', 'Wolfman', 'Ferraris', 'w@example.org', 1300000000, 0, 0, 1),
        ('44444444-0000-4000-8000-000000000002', 'onox', 'xono', 'o@example.org', 1300000000, 0, 0, 1),
        ('44444444-0000-4000-8000-000000000003', 'Grimley', 'Graves', 'g@example.org', 1300000000, 0, 0, 1)");
    // Last seen in 2013, the flag of GridUser left at true
    $pdo->exec("INSERT INTO GridUser (UserID, HomeRegionID, LastRegionID, Online, Login, Logout) VALUES
        ('44444444-0000-4000-8000-000000000001', 'aaaa', 'aaaa', 'true', '1369872000', '1369800000'),
        ('44444444-0000-4000-8000-000000000002', 'aaaa', 'aaaa', 'true', '1357516800', '1357500000'),
        ('44444444-0000-4000-8000-000000000003', 'aaaa', 'aaaa', 'true', '1359072000', '1359000000')");
    $pdo->exec('DROP TABLE Presence');
    if ($presence) {
        // Bob is in a region, Ada's session is a login not finished (the null region): only Bob is in the world
        $pdo->exec('CREATE TABLE Presence (UserID VARCHAR(255), RegionID CHAR(36))');
        $pdo->exec("INSERT INTO Presence VALUES ('22222222-2222-2222-2222-222222222222', 'r1'), ('11111111-1111-1111-1111-111111111111', '00000000-0000-0000-0000-000000000000')");
    }

    return $pdo;
}

describe('Whether an avatar is in the world', function () {
    test('is what Presence says, never the flag GridUser keeps: the list, its count, its filter, the avatar and the grid agree', function () {
        $pdo = presence_database();
        avatars_in($pdo);
        $online = array_keys(array_filter(array_column(Avatar::all(avatar_grid())->array(), 'online', 'name')));
        $filtered = array_column(Avatar::all(avatar_grid(), ['filters' => ['online' => 'online']])->array(), 'name');
        $counts = Avatar::all(avatar_grid())->counts()['online'];
        $grid = Stats::counts(static fn() => $pdo, time());

        expect($online)->toBe(['Bob Root'])
            ->and($filtered)->toBe(['Bob Root'])
            ->and($counts['online'])->toBe(1)
            ->and($counts['offline'])->toBe(5)
            ->and(Avatar::find(avatar_grid(), '44444444-0000-4000-8000-000000000001')?->isOnline())->toBeFalse()
            ->and(Avatar::find(avatar_grid(), '22222222-2222-2222-2222-222222222222')?->isOnline())->toBeTrue()
            ->and($grid['members_in_world'])->toBe($counts['online']);
    })->skip(fn() => !extension_loaded('pdo_sqlite'), 'pdo_sqlite is missing');

    test('is nobody when the grid has no Presence to ask, whatever GridUser says', function () {
        avatars_in(presence_database(false));

        expect(array_filter(array_column(Avatar::all(avatar_grid())->array(), 'online', 'name')))->toBe([])
            ->and(Avatar::all(avatar_grid())->counts()['online']['online'])->toBe(0);
    })->skip(fn() => !extension_loaded('pdo_sqlite'), 'pdo_sqlite is missing');
});

describe('Whether an avatar is active', function () {
    test('is a login in the last 30 days, the view of the list counting as the active members of the grid', function () {
        $pdo = presence_database();
        $pdo->exec("UPDATE GridUser SET Login = '" . (time() - 86400) . "' WHERE UserID = '11111111-1111-1111-1111-111111111111'");
        avatars_in($pdo);
        $counts = Avatar::all(avatar_grid())->counts()['recent'];
        $filtered = array_column(Avatar::all(avatar_grid(), ['filters' => ['recent' => 'yes']])->array(), 'name');

        expect(Avatar::listing(true)->document()['views'])->toBe(['type', 'recent', 'online'])
            ->and($filtered)->toBe(['Ada Love'])
            ->and($counts)->toBe(['yes' => 1, 'no' => 5])
            ->and(Stats::counts(static fn() => $pdo, time())['active_members'])->toBe($counts['yes']);
    })->skip(fn() => !extension_loaded('pdo_sqlite'), 'pdo_sqlite is missing');
});
