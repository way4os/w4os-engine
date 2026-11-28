<?php

declare(strict_types=1);

use W4OS\Engine\Provisioning\DatabaseService;

describe('The accounts of the machine', function () {
    test('are read before a person\'s own file, which wins; the administrator\'s only by who can read it', function () {
        $base = sys_get_temp_dir() . '/machine-rc-' . bin2hex(random_bytes(4));
        mkdir("$base/etc", 0o755, true);
        mkdir("$base/home");
        file_put_contents("$base/etc/database.rc", "export OPENSIM_DB_USER=machine_user\nexport OPENSIM_DB_PASS=machine-pass\n");
        file_put_contents("$base/etc/database-admin.rc", "export OPENSIM_DB_ADMIN_USER=machine_admin\n");
        file_put_contents("$base/home/.opensimrc", "export OPENSIM_DB_USER=my_user\n");
        $read = static function (string $more = '') use ($base): string {
            $script = 'unset OPENSIM_RC OPENSIM_DB_USER OPENSIM_DB_PASS OPENSIM_DB_ADMIN_USER W4OS_RC_GIVEN; ' . $more
                . 'source ' . escapeshellarg(dirname(__DIR__, 2) . '/lib/rc-helpers') . '; read_rc; echo "$OPENSIM_DB_USER ${OPENSIM_DB_PASS:-} ${OPENSIM_DB_ADMIN_USER:-none}"';

            return trim((string) shell_exec('HOME=' . escapeshellarg("$base/home") . ' W4OS_MACHINE_RC_DIR=' . escapeshellarg("$base/etc") . ' bash -c ' . escapeshellarg($script)));
        };
        $all = $read();
        chmod("$base/etc/database-admin.rc", 0);
        $hidden = $read();
        unlink("$base/home/.opensimrc");
        $machine = $read();

        expect($all)->toBe('my_user machine-pass machine_admin')
            ->and($machine)->toStartWith('machine_user machine-pass');
        // Root reads every file: the rest is for an account that cannot
        function_exists('posix_geteuid') && posix_geteuid() === 0 || expect($hidden)->toBe('my_user machine-pass none');
    });

    test('give way to what the run was given: a variable typed before the command wins over every file, the others are read from them', function () {
        $base = sys_get_temp_dir() . '/machine-rc-' . bin2hex(random_bytes(4));
        mkdir("$base/etc", 0o755, true);
        mkdir("$base/home");
        file_put_contents("$base/etc/database.rc", "export OPENSIM_DB_USER=machine_user\nexport OPENSIM_DB_PASS=machine-pass\n");
        file_put_contents("$base/home/.opensimrc", "export OPENSIM_DB_USER=my_user\nexport PATH=\"\$PATH:/opt/rc/bin\"\n");
        $read = static function (string $given = '') use ($base): string {
            $script = 'unset OPENSIM_RC OPENSIM_DB_USER OPENSIM_DB_PASS OPENSIM_DB_ADMIN_USER W4OS_RC_GIVEN; ' . $given
                . 'source ' . escapeshellarg(dirname(__DIR__, 2) . '/lib/rc-helpers') . '; read_rc; echo "$OPENSIM_DB_USER|${OPENSIM_DB_PASS-unset}|${W4OS_RC_GIVEN-unset}|${PATH##*:}"';

            return trim((string) shell_exec('HOME=' . escapeshellarg("$base/home") . ' W4OS_MACHINE_RC_DIR=' . escapeshellarg("$base/etc") . ' bash -c ' . escapeshellarg($script)));
        };
        // Nothing given: the files, the person's own last
        $files = $read();
        // Typed before the command (as the shell exports it): it wins over the person's file and the machine's
        $typed = $read('export OPENSIM_DB_USER=typed_user; ');
        $both = $read('export OPENSIM_DB_USER=typed_user OPENSIM_DB_PASS="typed pass \$1"; ');
        // Given empty is given
        $empty = $read('export OPENSIM_DB_PASS=; ');
        // A later reader of the same run (a command it starts, through sudo): what the first one took from a file is read from the
        // files again, which a step of the run may have written since; what was typed stays
        file_put_contents("$base/etc/database.rc", "export OPENSIM_DB_USER=machine_user\nexport OPENSIM_DB_PASS=new-pass\n");
        $later = $read('export W4OS_RC_GIVEN="OPENSIM_DB_USER " OPENSIM_DB_USER=typed_user OPENSIM_DB_PASS=machine-pass; ');
        $none = $read('export W4OS_RC_GIVEN="" OPENSIM_DB_USER=stale OPENSIM_DB_PASS=stale; ');
        exec('rm -rf ' . escapeshellarg($base));

        expect(array_slice(explode('|', $files), 0, 2))->toBe(['my_user', 'machine-pass'])
            // The first reader says what the run was given, to the ones after it
            ->and(explode('|', $files)[2])->not->toBe('unset')->not->toContain('OPENSIM_DB_')
            ->and(explode('|', $files)[3])->toBe('/opt/rc/bin')
            ->and(explode('|', $typed)[0])->toBe('typed_user')
            ->and(explode('|', $typed)[1])->toBe('machine-pass')
            ->and(explode('|', $typed)[2])->toContain('OPENSIM_DB_USER')->not->toContain('OPENSIM_DB_PASS')
            // The PATH a file sets is the file's business, whatever the run was given
            ->and(explode('|', $typed)[3])->toBe('/opt/rc/bin')
            ->and(array_slice(explode('|', $both), 0, 2))->toBe(['typed_user', 'typed pass $1'])
            ->and(array_slice(explode('|', $empty), 0, 2))->toBe(['my_user', ''])
            ->and(array_slice(explode('|', $later), 0, 3))->toBe(['typed_user', 'new-pass', 'OPENSIM_DB_USER '])
            ->and(array_slice(explode('|', $none), 0, 2))->toBe(['my_user', 'new-pass']);
    });

    test('give the user of a grid the databases named after it, the underscore of its name never a wildcard', function () {
        expect(DatabaseService::gridPattern('kimbe_test_robust'))->toBe('kimbe\\_test\\_%')
            ->and(DatabaseService::gridPattern('amy_robust'))->toBe('amy\\_%')
            ->and(DatabaseService::gridPattern('solo'))->toBeNull()
            ->and(DatabaseService::gridPattern('_robust'))->toBeNull();
    });
});
