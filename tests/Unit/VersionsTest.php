<?php

declare(strict_types=1);

/**
 * The versions of what matters on a machine: the projects (the package that installed them, else their git version, else the one
 * being worked on), the cores of OpenSimulator, the runtimes.
 */

use W4OS\Engine\Support\Versions;
use W4OS\Engine\Testing\Machine;

describe('The version of a project', function () {
    $git = static fn(string $root, string $command): string => trim((string) shell_exec('git -C ' . escapeshellarg($root) . " -c user.email=t@example.org -c user.name=t $command 2>&1"));

    test('is its git version in a clone, the one being worked on without git, unknown without anything', function () use ($git) {
        $root = test_tmp() . '/versions-' . bin2hex(random_bytes(4));
        mkdir($root, 0o755, true);
        expect(Versions::of($root, 'nothing-of-the-kind'))->toBe('unknown');

        file_put_contents("$root/.version", "3.0.0-beta.9\n");
        expect(Versions::of($root, 'nothing-of-the-kind'))->toBe('3.0.0-beta.9 (development)');

        $git($root, 'init -q');
        $git($root, 'commit -q --allow-empty -m first');
        $hash = $git($root, 'rev-parse --short HEAD');
        // Before any version tag: the version being worked on, with all its commits
        expect(Versions::of($root, 'nothing-of-the-kind'))->toBe("3.0.0-beta.9+1.g$hash");
    });

    test('in a clone is the one a build of that commit has: the tag, else the tag with the commits since and the hash', function () use ($git) {
        $root = test_tmp() . '/versions-' . bin2hex(random_bytes(4));
        mkdir($root, 0o755, true);
        $git($root, 'init -q');
        $git($root, 'commit -q --allow-empty -m first');
        $git($root, 'tag 1.2.3-beta.4');
        $git($root, 'tag a-step');
        $tagged = Versions::of($root, 'nothing-of-the-kind');
        $git($root, 'commit -q --allow-empty -m second');
        $git($root, 'commit -q --allow-empty -m third');
        $hash = $git($root, 'rev-parse --short HEAD');
        $after = Versions::of($root, 'nothing-of-the-kind');
        // Asked again: kept, no call to git; another commit: read again
        $kept = Versions::of($root, 'nothing-of-the-kind');
        $git($root, 'commit -q --allow-empty -m fourth');

        expect($tagged)->toBe('1.2.3-beta.4')
            ->and($after)->toBe("1.2.3-beta.4+2.g$hash")
            ->and($kept)->toBe($after)
            ->and(Versions::of($root, 'nothing-of-the-kind'))->toStartWith('1.2.3-beta.4+3.g');
    });

    test('in the folder of its package is the one its build wrote there, as it is: no call to the system', function () {
        $root = test_tmp() . '/versions-' . bin2hex(random_bytes(4));
        mkdir($root, 0o755, true);
        file_put_contents("$root/.version", "3.0.0~beta.15+53.g0f8693d\n");

        expect(Versions::of($root, 'nothing-of-the-kind', true, $root))->toBe('3.0.0~beta.15+53.g0f8693d')
            // Elsewhere, the same file is a copy being worked on
            ->and(Versions::of($root, 'nothing-of-the-kind'))->toBe('3.0.0~beta.15+53.g0f8693d (development)');
    });

    test('of the engine itself is known, the same each time', function () {
        expect(Versions::engine())->not->toBe('unknown')->toBe(Versions::engine());
    });

    test('of the engine is said by its API: the version of its contract, and a header of every answer, a refusal too', function () {
        $router = new W4OS\Engine\Api\Router(new W4OS\Engine\Api\Api((new Machine())->environment));
        $version = Versions::engine();
        $contract = $router->get('/openapi.json');

        expect($contract->document['info']['version'])->toBe($version)
            ->and($contract->headers['X-Engine-Version'] ?? null)->toBe($version)
            ->and($router->get('/grids')->headers['X-Engine-Version'] ?? null)->toBe($version)
            ->and($router->get('/nothing-there')->headers['X-Engine-Version'] ?? null)->toBe($version)
            ->and($router->route('PUT', '/grids')->headers['X-Engine-Version'] ?? null)->toBe($version)
            // The contract says the header
            ->and($contract->document['info']['description'])->toContain('X-Engine-Version')
            // The pages of the documentation are of no build
            ->and(W4OS\Engine\Api\Contract::document()['info']['version'])->toBe('1');
    });

    test('is written in the package by its build: the version dpkg has for it', function () {
        $build = (string) file_get_contents(dirname(__DIR__, 2) . '/packaging/build');

        expect($build)->toContain('build/w4os-engine/.version')->toContain('DEB_VERSION');
    })->skip(fn() => !is_file(dirname(__DIR__, 2) . '/packaging/build'), 'no packaging here');
});

describe('The versions of a machine', function () {
    test('list the engine, rest-php, the cores and PHP', function () {
        $machine = new Machine();
        $all = Versions::all($machine->environment, ['w4os-cli' => '3.0.0-test']);

        expect(array_key_first($all))
            ->toBe('w4os-cli')
            ->and($all)
            ->toHaveKeys(['w4os-cli', 'w4os-engine', 'opensim-rest-php', 'OpenSimulator 0.9.3.0', 'PHP'])
            ->and($all['PHP'])
            ->toBe(PHP_VERSION);
    });
});
