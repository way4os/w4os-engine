<?php

declare(strict_types=1);

/**
 * The search engine of the helpers (the search of the viewers and the simulators) and the web search page (chosen in the grid info):
 * two choices, apart, but the web search page of the helpers needs their search engine.
 */

use W4OS\Engine\I18n\Catalog;
use W4OS\Engine\Models\GridSettings;

describe('The search engine', function () {
    test('is its own choice, Provide search engine, on and not to be switched off while the web search page is the helpers\'', function () {
        $provide = array_column(GridSettings::form('search')['fields'], null, 'name')['provide'];

        expect(Catalog::MESSAGES[$provide['label']])->toBe('Provide search engine')
            ->and($provide['forcedOn'])->toBe(['condition' => ['webSearchUrl.way' => ['helpers']], 'reason' => 'search_engine_required'])
            ->and(Catalog::MESSAGES)->toHaveKey('search_engine_required');
    });

    test('is off with a web search page elsewhere; the web search page of the helpers is refused without it, and keeps it on', function () {
        [, $router] = provided_grid();
        $patch = static fn(string $page, array $attributes) => address_patch($router, $page, $attributes);

        // A web search page elsewhere: the engine switched off, kept
        $elsewhere = $patch('gridinfo', ['webSearchUrl' => ['way' => 'url', 'url' => 'https://search.example.org/']]);
        $off = $patch('search', ['provide' => false]);
        $read = $router->get('/grids/demo/settings/search')->document['data']['attributes'];
        // The page of the helpers without their engine: refused, nothing changed
        $refused = $patch('gridinfo', ['webSearchUrl' => ['way' => 'helpers']]);
        // The engine on, the page of the helpers taken; switching it off then refused
        $on = $patch('search', ['provide' => true]);
        $helpers = $patch('gridinfo', ['webSearchUrl' => ['way' => 'helpers']]);
        $kept = $patch('search', ['provide' => false]);

        expect([$elsewhere->status, $off->status])->toBe([200, 200])
            ->and($read['provide'])->toBeFalse()
            ->and($read['webSearchUrl'])->toMatchArray(['way' => 'url', 'url' => 'https://search.example.org/'])
            ->and($refused->status)->toBe(400)
            ->and($refused->document['detail'])->toContain('needs their search engine')
            // A code of its own, its text in the catalog for a site to say it in its language
            ->and($refused->document['code'])->toBe('search-engine-needed')
            ->and(Catalog::MESSAGES)->toHaveKey('error_search_engine_needed')
            ->and($kept->document['code'])->toBe('search-engine-needed')
            ->and([$on->status, $helpers->status])->toBe([200, 200])
            ->and($kept->status)->toBe(400)
            ->and($router->get('/grids/demo/settings/search')->document['data']['attributes']['provide'])->toBeTrue();
    });
});
