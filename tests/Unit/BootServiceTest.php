<?php

declare(strict_types=1);

/**
 * The start at boot of the grids of an install (BootService): one definition of what the service does, written as the unit of
 * systemd of the package or of a clone, and as the agent of launchd of a person on macOS.
 */

use W4OS\Engine\Runtime\BootService;

describe('The start at boot', function () {
    test('does one thing wherever it runs: the launch master, the enabled instances started, stopped in order', function () {
        expect(BootService::does('/home/ada/w/opensim-cli/bin/opensim'))->toBe([
            'run' => '/home/ada/w/opensim-cli/bin/opensim service',
            'start' => '/home/ada/w/opensim-cli/bin/opensim start',
            'stop' => '/home/ada/w/opensim-cli/bin/opensim stop now',
        ]);
    });

    test('is the unit of the package for the command and the account of the package', function () {
        $unit = BootService::unit('/usr/bin/opensim', 'opensim', 'opensim');

        expect($unit)->toContain("[Unit]\nDescription=OpenSimulator instances\n")
            ->toContain("After=network-online.target mariadb.service mysql.service\nWants=network-online.target\n")
            ->toContain("Type=notify\nNotifyAccess=all\n")
            ->toContain("User=opensim\nGroup=opensim\nWorkingDirectory=~\nRuntimeDirectory=opensim\nRuntimeDirectoryMode=0750\n")
            ->toContain("ExecStart=/usr/bin/opensim service\n", "ExecStartPost=-/usr/bin/opensim start\n", "ExecStop=/usr/bin/opensim stop now\n")
            ->toContain("TimeoutStartSec=30min\nTimeoutStopSec=15min\n")
            ->toEndWith("[Install]\nWantedBy=multi-user.target\n");
    });

    test('is the same unit for a clone, with its command and the account of its instances', function () {
        $unit = BootService::unit('/home/ada/w/opensim-cli/bin/opensim', 'ada', 'ada');

        expect($unit)->toContain("User=ada\nGroup=ada\n")
            ->toContain("ExecStart=/home/ada/w/opensim-cli/bin/opensim service\n", "ExecStartPost=-/home/ada/w/opensim-cli/bin/opensim start\n", "ExecStop=/home/ada/w/opensim-cli/bin/opensim stop now\n")
            ->not->toContain('/usr/bin/opensim')
            // The same lines otherwise
            ->and(str_replace(['/home/ada/w/opensim-cli/bin/opensim', 'User=ada', 'Group=ada'], ['/usr/bin/opensim', 'User=opensim', 'Group=opensim'], $unit))
            ->toBe(BootService::unit('/usr/bin/opensim', 'opensim', 'opensim'));
    });

    test('is an agent of launchd on macOS: the enabled instances started when the person logs in', function () {
        $agent = BootService::agent('/Users/ada/w/opensim-cli/bin/opensim', '/Users/ada/Library/Logs/opensim-start.log');
        $xml = simplexml_load_string($agent);

        expect($xml)->not->toBeFalse()
            ->and($agent)->toStartWith('<?xml version="1.0" encoding="UTF-8"?>')
            ->toContain('<key>Label</key>' . "\n\t<string>" . BootService::AGENT . '</string>')
            ->toContain("<key>ProgramArguments</key>\n\t<array>\n\t\t<string>/Users/ada/w/opensim-cli/bin/opensim</string>\n\t\t<string>start</string>\n\t</array>")
            ->toContain("<key>RunAtLoad</key>\n\t<true/>")
            ->toContain('<string>/Users/ada/Library/Logs/opensim-start.log</string>')
            // No master on macOS: nothing to keep alive, the instances run in their own sessions
            ->not->toContain('KeepAlive')
            // launchd gives an agent the PATH of the system alone: the one the command needs (its bash, PHP, the runtime) is said
            ->not->toContain('EnvironmentVariables')
            ->and(BootService::agent('/Users/ada/w/opensim-cli/bin/opensim', '/Users/ada/Library/Logs/opensim-start.log', '/usr/local/bin:/usr/bin:/bin'))
            ->toContain("<key>EnvironmentVariables</key>\n\t<dict>\n\t\t<key>PATH</key>\n\t\t<string>/usr/local/bin:/usr/bin:/bin</string>\n\t</dict>");
    });

    test('refuses a command or an account that would break out of its line', function () {
        expect(fn() => BootService::unit("/usr/bin/opensim\nExecStart=/bin/sh", 'opensim', 'opensim'))->toThrow(InvalidArgumentException::class)
            ->and(fn() => BootService::unit('/usr/bin/opensim', 'open sim', 'opensim'))->toThrow(InvalidArgumentException::class)
            ->and(fn() => BootService::agent('relative/opensim', '/tmp/log'))->toThrow(InvalidArgumentException::class);
    });
});
