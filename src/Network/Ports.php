<?php

namespace W4OS\Engine\Network;

use W4OS\Engine\Config\GridFileService;
use W4OS\Engine\Runtime\Environment;

/**
 * The next free ports, shared by the setup and `opensim next port`: a port is
 * "in use" if it appears (even commented) in any OpenSim config .ini under the
 * roots of the environment (every grid of the machine) — as InternalPort / PublicPort /
 * PrivatePort / http_listener_port / console_port — or as the port of the engine API of a
 * grid (ApiPort of its <nick>.conf), if a socket of this machine
 * listens on it (the process table of the environment), or if the caller says so: the regions the grids of
 * this machine know on other machines (GridRegistry::knownPorts), which are no
 * problem for this one but easier to maintain when every port is different.
 * next()/nextFree() then return the first free port(s) at or above $min.
 *
 * The ports of an instance are a block of ten, the same wherever it runs, so an
 * instance can move to another machine without changing any port. The console
 * (REST) is always x4. Robust has a public port (x2) and a private one (x3):
 * 8002, 8003 and 8004. A simulator has one HTTP port, the first of its block, and
 * its regions take the others: 9000, its console 9004, its regions 9001, 9002,
 * 9003 and 9005-9009, the next simulator 9010... nextBlock() returns the first
 * free block, where "in use" includes what the caller knows of other machines (the
 * regions registered in the grid).
 */
final class Ports
{
    public function __construct(private readonly Environment $environment) {}

    /**
     * Where the simulators of a grid are looked for: the thousand above the grid, in
     * its hundred, which is where the users are used to find them (Robust on 8002:
     * simulators from 9000; a grid on 8102: from 9100).
     */
    public static function simulatorsFrom(int $gridPublicPort): int
    {
        return intdiv($gridPublicPort + 1000, 100) * 100;
    }

    public function next(int $min = 9010, array $exclude = []): int
    {
        return $this->nextFree($min, 1, $exclude)[0];
    }

    /**
     * The first block of ports (ten from a multiple of ten, at or above $min)
     * where none is in use.
     *
     * @param list<int> $exclude ports to treat as used: those of other machines
     */
    public function nextBlock(int $min = 9010, array $exclude = []): int
    {
        $inUse = $this->inUse($exclude);
        for ($base = (int) (ceil($min / 10) * 10); ; $base += 10) {
            $free = true;
            for ($port = $base; $port < $base + 10; $port++) {
                if (in_array($port, $inUse, true)) {
                    $free = false;
                    break;
                }
            }
            if ($free) {
                return $base;
            }
        }
    }

    /** Whether a port is free: not in a config file, not bound here, not in the list. */
    public function isFree(int $port, array $exclude = []): bool
    {
        return !in_array($port, $this->inUse($exclude), true);
    }

    /**
     * The block a simulator belongs to, from its HTTP port: x0 (the convention) or x2
     * (the way simulators were first made), null for any other port.
     */
    public static function simulatorBlock(int $httpPort): ?int
    {
        return in_array($httpPort % 10, [0, 2], true) ? intdiv($httpPort, 10) * 10 : null;
    }

    /**
     * The next free port for a region of a simulator, in its block: x1 to x3 then x5 to x9
     * (x4 is the console). A simulator on x2 keeps what it had: x5 to x9, then x3.
     * Null when the block has none left, or the port is not one of a block.
     *
     * @param list<int> $exclude
     */
    public function nextRegion(int $httpPort, array $exclude = []): ?int
    {
        $base = self::simulatorBlock($httpPort);
        if ($base === null) {
            return null;
        }

        $inUse = $this->inUse($exclude);
        foreach ($httpPort % 10 === 0 ? [1, 2, 3, 5, 6, 7, 8, 9] : [5, 6, 7, 8, 9, 3] as $offset) {
            if (!in_array($base + $offset, $inUse, true)) {
                return $base + $offset;
            }
        }

        return null;
    }

    /**
     * @param list<int> $exclude
     * @return list<int>
     */
    public function nextFree(int $min = 9010, int $count = 1, array $exclude = []): array
    {
        $inUse = $this->inUse($exclude);

        $found = [];
        for ($port = $min; count($found) < $count; $port++) {
            if (!in_array($port, $inUse, true)) {
                $found[] = $port;
            }
        }

        return $found;
    }

    /**
     * @param list<int> $exclude
     * @return list<int>
     */
    private function inUse(array $exclude): array
    {
        $ports = array_map('intval', $exclude);

        if ($this->environment->occupiedPorts !== null) {
            return array_values(array_unique([...$ports, ...$this->environment->occupiedPorts]));
        }

        $layout = $this->environment->layout;
        foreach (self::configFiles($layout->etcRoot(), $layout->dataRoot()) as $file) {
            $text = GridFileService::read($file);
            if (
                preg_match_all(
                    '/^[\s;]*(?:InternalPort|PublicPort|PrivatePort|http_listener_port|http_listener_sslport|console_port|ConsolePort)\s*=\s*"?(\d+)/im',
                    $text,
                    $m,
                )
            ) {
                foreach ($m[1] as $p) {
                    $ports[] = (int) $p;
                }
            }
        }

        // The port of the engine API of each grid, in its <nick>.conf (ApiPort)
        foreach ([...(glob(rtrim($layout->etcRoot(), '/') . '/grids/*/*.conf') ?: []), ...array_filter([(string) $layout->file()])] as $conf) {
            preg_match_all('/^\s*' . ApiPort::KEY . '\s*=\s*"?(\d+)/m', (string) @file_get_contents($conf), $m);
            array_push($ports, ...array_map('intval', $m[1]));
        }
        foreach ($this->environment->processes->listening() as $p) {
            $ports[] = $p;
        }

        return array_values(array_unique($ports));
    }

    /** @return list<string> every .ini under the OpenSim config roots */
    private static function configFiles(string $etcRoot, string $dataRoot): array
    {
        $roots = [];
        foreach (\W4OS\Engine\Provisioning\ResourceRegistry::roots() as $base) {
            array_push($roots, "$base/etc", "$base/config");
        }
        $roots = array_filter([...$roots, $etcRoot, $dataRoot]);

        $files = [];
        foreach ($roots as $root) {
            if (!is_dir($root)) {
                continue;
            }
            // A folder this user cannot list (the backups, the caches of the system user in the data root) has no config of an
            // instance to find: it is skipped, the folders of the configuration are all listable
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY,
                \RecursiveIteratorIterator::CATCH_GET_CHILD,
            );
            foreach ($it as $file) {
                $path = $file->getPathname();
                if (
                    $file->isFile() &&
                    str_ends_with($path, '.ini') &&
                    !\W4OS\Engine\Config\ForeignFiles::is($path) &&
                    !str_contains($path, '#') &&
                    !self::isDefaults($path)
                ) {
                    $files[] = $path;
                }
            }
        }

        return $files;
    }

    /**
     * Whether a file is a copy of what OpenSim ships, which describes no instance: its
     * OpenSimDefaults.ini sets http_listener_port = 9000 for the simulator nobody configured, and so does the master of a grid
     * (see SimulatorMaster), which is made of it.
     */
    private static function isDefaults(string $path): bool
    {
        return in_array(
            basename($path),
            ['OpenSim.ini', 'OpenSimDefaults.ini', \W4OS\Engine\Provisioning\SimulatorMaster::FILE],
            true,
        ) || str_contains($path, '/config-include/');
    }
}
