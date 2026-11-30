<?php

declare(strict_types=1);

/**
 * The page of the destinations guide (provided_grid() of ProvideChoicesTest): its source is 2do.directory's guide by default, the
 * help of the field says only what it takes, the format of a list is the help of the page, and the example of a list is shown
 * apart, at the bottom, as what it is. The lines of a file are named as such.
 */

use W4OS\Engine\I18n\Catalog;
use W4OS\Engine\Models\GridSettings;

describe('The page of the guide', function () {
    test('has the guide of 2do.directory as its source by default, the help of the field about what it takes only', function () {
        [, $router] = provided_grid();
        $source = provided_fields('guide')['guideSource'];

        $read = $router->get('/grids/demo/settings/guide')->document;

        expect($read['data']['attributes']['guideSource'])->toBe('https://2do.directory/destinations/guide')
            ->and($source['default'])->toBe('https://2do.directory/destinations/guide')->and($source)->not->toHaveKey('placeholder')
            ->and($source['description'])->toBe(['guide_source_help_where', 'guide_source_help_name'])
            // What the guide is in one sentence at its top; its format is told with its example, not in its description
            ->and(GridSettings::form('guide')['intro'])->toBe('guide_help_feature')
            ->and(GridSettings::form('guide')['description'])->toBe(['guide_help_places'])
            ->and($read['meta']['examples'][0]['description'] ?? [])->toBe(['guide_source_help_file', 'guide_source_help_pipe', 'guide_source_help_categories', 'guide_source_help_comments', 'guide_source_help_board'])
            // The example of a list, apart; the lines of a file, named
            ->and($read['meta']['examples'] ?? [])->toHaveCount(1)
            ->and($read['meta']['examples'][0]['label'])->toBe('guide_example')
            ->and($read['meta']['examples'][0]['text'])->toContain('Display Name|yourgrid.org:8002/Region Name')
            ->and(array_column($read['meta']['snippets'], 'file'))->toBe(['Robust.HG.ini', 'Helpers.ini'])
            ->and(Catalog::MESSAGES['guide_example'])->toBe('Example of a destinations file')
            ->and(Catalog::messages('fr_FR', false)['guide_source_help_name'] ?? '')->not->toBe('');
    });
});

describe('The guide of a grid that sets no source', function () {
    test('has the guide of 2do.directory, the default of its source', function () {
        $machine = new W4OS\Engine\Testing\Machine();
        $machine->http['https://2do.directory/destinations/guide'] = "Hypergrid\nPlace|hg.example.org:8002/Place\n";
        $guide = W4OS\Engine\Models\Grid::find($machine->environment, 'demo')->destinations();

        expect(array_keys($guide))->toBe(['Hypergrid'])
            ->and(array_column($guide['Hypergrid'], 'name'))->toBe(['Place']);
    });

    test('gets the guide of 2do.directory when it is saved empty, its page having no Provide', function () {
        [$machine, $router] = provided_grid();
        $patch = static fn(array $attributes) => $router->patch('/grids/demo/settings/guide', ['data' => ['type' => 'settings', 'id' => 'guide', 'attributes' => $attributes]]);

        $on = $patch(['guideSource' => '']);
        $onIni = file_get_contents($machine->grid . '/Helpers.ini');
        $patch(['guideSource' => 'https://guide.example.org/list.txt']);
        $empty = $patch(['guideSource' => '']);

        expect(provided_fields('guide')['guideSource'])->not->toHaveKey('required')
            ->and($on->status)->toBe(200)
            ->and($onIni)->toContain('GuideSource = "https://2do.directory/destinations/guide"')
            ->and($empty->document['data']['attributes']['guideSource'])->toBe('https://2do.directory/destinations/guide')
            ->and(file_get_contents($machine->grid . '/Helpers.ini'))->toContain('GuideSource = "https://2do.directory/destinations/guide"');
    });
});

describe('A block of the guide', function () {
    test('shows this grid\'s destinations alone without the hypergrid ones: a category without any left out', function () {
        $machine = new W4OS\Engine\Testing\Machine();
        $machine->write($machine->grid . '/Helpers.ini', "[Helpers]\nGuideSource = \"destinations.txt\"\n");
        $machine->write($machine->grid . '/destinations.txt', "Visit\nHome|Welcome/128/128/25\nFar beach|far.example.net:8002/Far/10/20/30\nAway\nFar hill|far.example.net:8002/Far/128/128/25\n");
        $grid = W4OS\Engine\Models\Grid::find($machine->environment, 'demo');
        $shortcode = array_column(W4OS\Engine\Api\Shortcodes::document(), null, 'name')['destination-guide'];

        expect(array_map(static fn(array $section): array => array_column($section['destinations'], 'name'), $grid->guide()))->toBe(['Visit' => ['Home', 'Far beach'], 'Away' => ['Far hill']])
            ->and(array_map(static fn(array $section): array => array_column($section['destinations'], 'name'), $grid->guide(local: true)))->toBe(['Visit' => ['Home']])
            // Every bridge offers it: Include Hypergrid, as the popular places have it, on by default for the guide
            ->and(array_column($shortcode['parameters'], null, 'name')['include-hypergrid'] ?? null)->toMatchArray(['type' => 'boolean', 'default' => true, 'argument' => 'include_hypergrid']);
    });
});
