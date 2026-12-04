<?php

declare(strict_types=1);

use W4OS\Engine\Support\Folders;

describe('A folder the engine makes', function () {
    test('is made with the parents it lacks, each level said, so that each is given to the account', function () {
        $base = test_tmp() . '/folders-' . bin2hex(random_bytes(4));
        mkdir("$base/data", 0o755, true);

        $made = Folders::make("$base/data/grid/simulator/registry", 'nobody-here');
        $again = Folders::make("$base/data/grid/simulator/registry", 'nobody-here');
        exec('rm -rf ' . escapeshellarg($base));

        expect($made)->toBe(["$base/data/grid/simulator/registry", "$base/data/grid/simulator", "$base/data/grid"])
            ->and($again)->toBe([]);
    });
});
