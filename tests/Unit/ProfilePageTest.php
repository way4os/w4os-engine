<?php

declare(strict_types=1);

/**
 * The page of a profile as data, said once by the engine for every site: its banner, its sections in the order of the tabs of
 * the viewers, each with what it shows (the fields of a group of the form of an avatar, or a list of its own), the one it
 * opens on. A site draws the tabs with its own framework; it decides nothing of what they hold.
 */

use W4OS\Engine\I18n\Catalog;
use W4OS\Engine\Models\Avatar;
use W4OS\Engine\Models\Profile;

/** An avatar as Avatar::detail() gives it. */
function profile_detail(array $more = []): array
{
    return $more + [
        'uuid' => '11111111-1111-4111-8111-111111111111', 'name' => 'Ada Love', 'title' => 'Mathematician', 'created' => 1_700_000_000, 'role' => 'resident',
        'published' => true, 'profileImage' => 'aaaaaaaa-0000-4000-8000-000000000001', 'about' => "Hello\nworld", 'partner' => '22222222-2222-4222-8222-222222222222',
        'profileUrl' => 'https://example.org/ada', 'wantsList' => ['build', 'explore'], 'wants' => 'chess', 'skillsList' => [], 'skills' => '', 'languages' => 'English',
        'firstImage' => null, 'firstLife' => '', 'email' => 'ada@example.org', 'status' => 'active', 'lastSeen' => 1_700_000_100,
    ];
}

/** The lists of a profile, each asked only when its section shows. */
function profile_lists(array &$asked = []): array
{
    $list = static function (string $name, array $rows) use (&$asked): Closure {
        return static function () use ($name, $rows, &$asked): array {
            $asked[] = $name;

            return $rows;
        };
    };

    return [
        'posts' => $list('posts', [['id' => 'p1', 'content' => 'First post', 'created' => 1_700_000_050]]),
        'picks' => $list('picks', [['id' => 'k1', 'name' => 'My place', 'description' => 'Nice', 'region' => 'Welcome', 'parcel' => 'Plaza', 'position' => [1, 2, 3], 'teleport' => 'hop://play.example.org:8002/Welcome/1/2/3', 'picture' => null]]),
        'classifieds' => $list('classifieds', []),
        'groups' => $list('groups', [['id' => 'g1', 'name' => 'Builders', 'local' => true], ['id' => 'g2', 'name' => 'Friends', 'local' => false, 'grid' => 'Other Grid']]),
        'avatar' => static fn(string $uuid): ?string => $uuid === '22222222-2222-4222-8222-222222222222' ? 'Bob Root' : null,
    ];
}

describe('The page of a profile, by the API', function () {
    test('is given whole for an avatar by its name or its key, to anybody; none for an avatar that has no page', function () {
        avatars_in(avatar_database());
        $router = new W4OS\Engine\Api\Router(machine_api(avatar_grid()));
        $ada = $router->get('/grids/demo/avatars/Ada.Love/profile');
        $attributes = $ada->document['data']['attributes'] ?? [];

        expect($ada->status)->toBe(200)
            ->and($ada->document['data']['type'])->toBe('profiles')
            ->and($ada->document['data']['id'])->toBe('11111111-1111-1111-1111-111111111111')
            ->and(array_keys($attributes))->toBe(['name', 'published', 'banner', 'sections', 'open'])
            ->and($attributes['name'])->toBe('Ada Love')
            ->and($router->get('/grids/demo/avatars/11111111-1111-1111-1111-111111111111/profile', ['client' => 'viewer'])->status)->toBe(200)
            // Not active, or unknown: no page
            ->and($router->get('/grids/demo/avatars/Cy.Gone/profile')->status)->toBe(404)
            ->and($router->get('/grids/demo/avatars/No.Body/profile')->status)->toBe(404)
            // Anybody reads it through a site
            ->and(W4OS\Engine\Api\Contract::document()['paths']['/grids/{grid}/avatars/{id}/profile']['get']['x-access'])->toBe(['level' => null, 'self' => false]);
    });
});

describe('The page of a profile', function () {
    test('has its banner over every tab: its picture, its name, and what the form marks for it, a value that reads alone without a label', function () {
        $page = Profile::page(Avatar::itemForm(), profile_detail(), profile_lists());

        expect($page['name'])->toBe('Ada Love')
            ->and($page['published'])->toBeTrue()
            ->and($page['banner'])->toBe([
                'picture' => 'aaaaaaaa-0000-4000-8000-000000000001',
                'title' => 'Mathematician',
                'fields' => [
                    ['name' => 'created', 'label' => 'born', 'type' => 'datetime', 'value' => 1_700_000_000],
                    ['name' => 'role', 'label' => null, 'type' => 'select', 'value' => 'resident', 'text' => Catalog::roleKey('resident')],
                ],
            ]);
    });

    test('has the sections of the form of an avatar, in the order of the tabs of the viewers, each with what it shows', function () {
        $page = Profile::page(Avatar::itemForm(), profile_detail(), profile_lists());
        $sections = array_column($page['sections'], null, 'name');

        expect(array_keys($sections))->toBe(['feed', 'about', 'web', 'interests', 'picks', 'classifieds', 'real-life'])
            ->and(array_column($page['sections'], 'label', 'name')['real-life'])->toBe('profile_tab_real_life')
            // A list of its own
            ->and($sections['feed'])->toMatchArray(['items' => 'posts', 'rows' => [['id' => 'p1', 'content' => 'First post', 'created' => 1_700_000_050]], 'empty' => false])
            ->and($sections['picks']['rows'][0])->toMatchArray(['name' => 'My place', 'region' => 'Welcome', 'teleport' => 'hop://play.example.org:8002/Welcome/1/2/3'])
            ->and($sections['classifieds'])->toMatchArray(['items' => 'classifieds', 'rows' => [], 'empty' => true])
            // The fields of a group: what the banner has not, never its key nor what is for its account, an empty one left out
            ->and($sections['about']['fields'])->toBe([
                ['name' => 'partner', 'label' => 'partner', 'type' => 'avatar', 'value' => '22222222-2222-4222-8222-222222222222', 'text' => 'Bob Root'],
                ['name' => 'about', 'label' => 'about', 'type' => 'text', 'value' => "Hello\nworld"],
                // Its groups under its about, as the viewer lists them; one of another grid with the name of that grid
                ['name' => 'groups', 'label' => 'profile_groups', 'type' => 'list', 'value' => [['text' => 'Builders'], ['text' => 'Friends', 'note' => 'Other Grid']]],
            ])
            ->and($sections['web']['fields'])->toBe([['name' => 'profileUrl', 'label' => 'profile_url', 'type' => 'url', 'value' => 'https://example.org/ada']])
            // Boxes checked: their names, and the key of the text of each
            ->and($sections['interests']['fields'][0])->toBe(['name' => 'wantsList', 'label' => 'wants', 'type' => 'checkboxes', 'value' => ['build', 'explore'], 'texts' => ['build' => 'want_build', 'explore' => 'want_explore']])
            ->and(array_column($sections['interests']['fields'], 'name'))->toBe(['wantsList', 'wants', 'languages'])
            ->and($sections['real-life'])->toMatchArray(['fields' => [], 'empty' => true])
            // It opens on the first that has something
            ->and($page['open'])->toBe('feed')
            ->and(array_diff(array_column($page['sections'], 'label'), array_keys(Catalog::MESSAGES)))->toBe([]);
    });

    test('opens on the first section that has something, the first when none has; a web address that is none is not shown', function () {
        $none = static fn(): array => [];
        $empty = ['posts' => $none, 'picks' => $none, 'classifieds' => $none, 'groups' => $none];
        $page = Profile::page(Avatar::itemForm(), profile_detail(['about' => '', 'partner' => null, 'profileUrl' => 'javascript:alert(1)']), $empty);
        $bare = Profile::page(Avatar::itemForm(), profile_detail(['about' => '', 'partner' => null, 'profileUrl' => null, 'wantsList' => [], 'wants' => '', 'languages' => '']), $empty);

        expect($page['open'])->toBe('interests')
            ->and(array_column($page['sections'], 'empty', 'name'))->toBe(['feed' => true, 'about' => true, 'web' => true, 'interests' => false, 'picks' => true, 'classifieds' => true, 'real-life' => true])
            ->and($bare['open'])->toBe('feed');
    });

    test('shows nothing of a profile its avatar did not publish, and asks none of its lists', function () {
        $asked = [];
        $page = Profile::page(Avatar::itemForm(), profile_detail(['published' => false]), profile_lists($asked));

        expect($page['published'])->toBeFalse()
            ->and($page['sections'])->toBe([])
            ->and($page['banner'])->toBe(['picture' => null, 'title' => '', 'fields' => []])
            ->and($page['name'])->toBe('Ada Love')
            ->and($asked)->toBe([]);
    });

    test('shows a viewer its stream, About and the interests only, its own windows showing the rest; the stream alone when asked so', function () {
        $asked = [];
        $viewer = Profile::page(Avatar::itemForm(), profile_detail(), profile_lists($asked), ['client' => 'viewer']);
        $feed = Profile::page(Avatar::itemForm(), profile_detail(), profile_lists(), ['feedOnly' => true]);

        expect(array_column($viewer['sections'], 'name'))->toBe(['feed', 'about', 'interests'])
            // The lists of the sections it does not show are not asked
            ->and($asked)->toBe(['posts', 'groups'])
            ->and(array_column($feed['sections'], 'name'))->toBe(['feed'])
            // The sections a grid does not allow are not there: the web address of a profile
            ->and(array_column(Profile::page(Avatar::itemForm()->for(['allowUserProfileWebUrls' => false]), profile_detail(), profile_lists())['sections'], 'name'))->not->toContain('web');
    });
});
