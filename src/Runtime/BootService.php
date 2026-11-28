<?php

declare(strict_types=1);

namespace W4OS\Engine\Runtime;

/**
 * The start at boot of the grids of an install: what the service does, said once, and written as what each system runs: the unit
 * of systemd (the one of the package, with the command and the account of the install: a clone has its own), and on macOS an
 * agent of launchd of the person who runs the grids.
 */
final class BootService
{
    /** The unit of systemd. */
    public const UNIT = 'opensim.service';

    /** The label of the agent of launchd, and the name of its file (<label>.plist). */
    public const AGENT = 'org.w4os.opensim';

    /**
     * What the service does, by the command of the suite: its main process (the launch master, which the instances it starts
     * belong to), the enabled instances started once it listens, and stopped in order before it ends.
     *
     * @return array{run:string,start:string,stop:string}
     */
    public static function does(string $command): array
    {
        return ['run' => "$command service", 'start' => "$command start", 'stop' => "$command stop now"];
    }

    /**
     * The unit of systemd: the instances of the install, as the account they run as.
     *
     * @param string $command the command of the suite, by its full path (/usr/bin/opensim, <clone>/bin/opensim)
     * @throws \InvalidArgumentException for a command that is not a full path, or an account that is not a name
     */
    public static function unit(string $command, string $user, string $group): string
    {
        self::check($command, $user, $group);
        $does = self::does($command);

        return <<<UNIT
            [Unit]
            Description=OpenSimulator instances
            Documentation=https://github.com/way4os/w4os-cli
            After=network-online.target mariadb.service mysql.service
            Wants=network-online.target

            [Service]
            # The main process is the launch master: it listens on /run/opensim/launch.sock, and what it starts, whoever asks (a shell, the
            # engine API, the start at boot), is the service's and stops with it. It is ready once it listens
            Type=notify
            NotifyAccess=all
            # The default account: the one of the install (SystemUser of /etc/w4os/w4os.conf) is set by w4os-system-user.conf in
            # the folder of drop-ins of this unit, which the engine writes
            User=$user
            Group=$group
            WorkingDirectory=~
            RuntimeDirectory=opensim
            RuntimeDirectoryMode=0750
            ExecStart={$does['run']}
            # The enabled instances, Robust first, each once the one before is up: one that does not start leaves the others running
            ExecStartPost=-{$does['start']}
            # The instances stopped in order, the simulators before their Robust, each within a minute, before the master ends
            ExecStop={$does['stop']}
            TimeoutStartSec=30min
            TimeoutStopSec=15min

            [Install]
            WantedBy=multi-user.target

            UNIT;
    }

    /**
     * The agent of launchd of a person on macOS: the enabled instances started when the person logs in. No master there: the
     * instances run in sessions of their own, the agent only starts them.
     *
     * @param string $log where what the start says is kept
     * @param string $path the PATH the command needs (its shell, PHP, the runtime): launchd gives an agent the one of the system alone
     * @throws \InvalidArgumentException for a command or a log that is not a full path
     */
    public static function agent(string $command, string $log, string $path = ''): string
    {
        // A text of a property list: a path may hold spaces there, never a line break
        foreach ([$command, $log] as $file) {
            if (preg_match('#^/[^\r\n]+$#', $file) !== 1) {
                throw new \InvalidArgumentException("not a full path: $file");
            }
        }
        $text = static fn(string $value): string => htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $label = self::AGENT;
        $environment = $path === '' || str_contains($path, "\n") ? '' : "\n\t<key>EnvironmentVariables</key>\n\t<dict>\n\t\t<key>PATH</key>\n\t\t<string>{$text($path)}</string>\n\t</dict>";

        return <<<PLIST
            <?xml version="1.0" encoding="UTF-8"?>
            <!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
            <plist version="1.0">
            <dict>
            \t<key>Label</key>
            \t<string>$label</string>
            \t<key>ProgramArguments</key>
            \t<array>
            \t\t<string>{$text($command)}</string>
            \t\t<string>start</string>
            \t</array>
            \t<key>RunAtLoad</key>
            \t<true/>$environment
            \t<key>StandardOutPath</key>
            \t<string>{$text($log)}</string>
            \t<key>StandardErrorPath</key>
            \t<string>{$text($log)}</string>
            </dict>
            </plist>

            PLIST;
    }

    /** A full path with nothing that ends a line or an argument; an account by its name. */
    private static function check(string $path, ?string ...$accounts): void
    {
        if (preg_match('#^/[^\s"\'\\\\]+$#', $path) !== 1) {
            throw new \InvalidArgumentException("not a full path: $path");
        }
        foreach ($accounts as $account) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*\$?$/', (string) $account) !== 1) {
                throw new \InvalidArgumentException("not an account: $account");
            }
        }
    }
}
