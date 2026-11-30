<?php

describe('The files of a run of the suite', function () {
    test('are made in one folder of the run, removed when it ends: no test makes its own elsewhere', function () {
        $run = test_tmp();
        $machine = new W4OS\Engine\Testing\Machine();
        $direct = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__), FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = (string) $file;
            str_ends_with($path, '.php') && !str_ends_with($path, '/tests/Pest.php') && $path !== __FILE__ && str_contains((string) file_get_contents($path), 'sys_get_temp_dir()')
                && ($direct[] = basename($path));
        }

        expect(basename($run))->toStartWith('w4os-engine-tests-')
            ->and(is_dir($run))->toBeTrue()
            ->and(W4OS\Engine\Testing\Machine::$tmp)->toBe($run)
            ->and(str_starts_with($machine->root, "$run/"))->toBeTrue()
            ->and($direct)->toBe([]);
    });

    test('removes a folder whole, its links as links, never what they lead to', function () {
        $kept = test_tmp() . '/kept-' . bin2hex(random_bytes(3));
        $gone = test_tmp() . '/gone-' . bin2hex(random_bytes(3));
        mkdir("$kept", 0o755, true);
        file_put_contents("$kept/file", 'x');
        mkdir("$gone/deep/er", 0o755, true);
        file_put_contents("$gone/deep/er/file", 'x');
        symlink($kept, "$gone/link");

        test_remove($gone);

        expect(file_exists($gone))->toBeFalse()
            ->and(is_file("$kept/file"))->toBeTrue();
    });
});
