<?php

declare(strict_types=1);

namespace W4OS\Engine\Console;

use W4OS\Engine\Exceptions\InvalidValue;

/**
 * The remote consoles of the simulators of a grid that run on other machines, kept by the grid: each its own host, port, user and
 * password, and the name of its instance on its machine when it gave it (`speculoos.lab`), by the address of the simulator
 * (`host:port`, as the regions of the grid name it). The simulator gives them (its import,
 * its setup) or a manager types them in its page; the engine of the grid reaches its console with them. The file is in the folder
 * of the grid, mode 640 for the group of the web server, as the files of the grid that hold a console password.
 *
 *     $consoles = SimulatorConsoles::in($grid->directory());
 *     $consoles->put('sim.example.org:9000', ['port' => 9004, 'user' => 'admin', 'password' => 's3cret']);
 *     $consoles->get('SIM.example.org:9000');   // ['host' => 'sim.example.org', 'port' => 9004, 'user' => 'admin', 'password' => 's3cret']
 */
final class SimulatorConsoles
{
    /** The name of the file in the folder of the grid. */
    public const FILE = 'simulator-consoles.json';

    public function __construct(
        private readonly string $file,
        private readonly string $group = \W4OS\Engine\Security\ApiKeys::WEB_GROUP,
    ) {}

    /** The consoles kept by the grid of this folder. */
    public static function in(string $directory): self
    {
        return new self(rtrim($directory, '/') . '/' . self::FILE);
    }

    /**
     * The address of a simulator as a key: `host:port`, lower case; a URL gives its host and port.
     *
     * @throws InvalidValue when it is not one
     */
    public static function key(string $simulator): string
    {
        $simulator = trim($simulator);
        $parts = parse_url(str_contains($simulator, '://') ? $simulator : "http://$simulator");
        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = (int) ($parts['port'] ?? 0);
        ($host !== '' && $port > 0 && $port < 65536) || throw InvalidValue::because('invalid-request', "'$simulator' is not the address of a simulator (host:port)");

        return "$host:$port";
    }

    /**
     * The console of a simulator, null when the grid has none for it.
     *
     * @return ?array{host:string,port:int,user:string,password:string,instance?:string,updated:int}
     */
    public function get(string $simulator): ?array
    {
        return $this->read()[self::key($simulator)] ?? null;
    }

    /**
     * Keep the console of a simulator: its `port`, `user` and `password`, its `host` (by default the one of its address), the name
     * of its `instance` on its machine. A password left out, empty or masked keeps the one kept, an instance left out the one kept.
     *
     * @param array<string,mixed> $console
     * @return array{host:string,port:int,user:string,password:string,instance?:string,updated:int} what is kept
     * @throws InvalidValue for a port that is not one, no user, no password, an instance name that is not one
     */
    public function put(string $simulator, array $console, ?int $now = null): array
    {
        $key = self::key($simulator);
        $all = $this->read();
        $kept = $all[$key] ?? null;
        $host = strtolower(trim((string) ($console['host'] ?? '')));
        $port = trim((string) ($console['port'] ?? $kept['port'] ?? ''));
        $user = trim((string) ($console['user'] ?? $kept['user'] ?? ''));
        $password = (string) ($console['password'] ?? '');
        $instance = strtolower(trim((string) ($console['instance'] ?? $kept['instance'] ?? '')));
        if ($password === '' || $password === \W4OS\Engine\Config\Settings::MASK) {
            $password = (string) ($kept['password'] ?? '');
        }
        (ctype_digit($port) && (int) $port > 0 && (int) $port < 65536) || throw InvalidValue::because('invalid-request', "'$port' is not a port (port)");
        $user !== '' || throw InvalidValue::because('invalid-request', 'the console needs its user (user)');
        $password !== '' || throw InvalidValue::because('invalid-request', 'the console needs its password (password)');
        ($instance === '' || preg_match('/^[a-z0-9][a-z0-9._-]{0,127}$/', $instance) === 1) || throw InvalidValue::because('invalid-request', "'$instance' is not the name of an instance (instance)");
        $all[$key] = [
            'host' => $host !== '' ? $host : ($kept['host'] ?? substr($key, 0, (int) strrpos($key, ':'))),
            'port' => (int) $port,
            'user' => $user,
            'password' => $password,
        ] + ($instance !== '' ? ['instance' => $instance] : []) + [
            'updated' => $now ?? time(),
        ];
        $this->write($all);

        return $all[$key];
    }

    /** Forget the console of a simulator; false when the grid had none. */
    public function remove(string $simulator): bool
    {
        $all = $this->read();
        $key = self::key($simulator);
        if (!isset($all[$key])) {
            return false;
        }
        unset($all[$key]);
        $this->write($all);

        return true;
    }

    /** @return array<string,array{host:string,port:int,user:string,password:string,updated:int}> */
    private function read(): array
    {
        $kept = is_file($this->file) ? json_decode((string) @file_get_contents($this->file), true) : null;

        return array_filter(
            is_array($kept['consoles'] ?? null) ? $kept['consoles'] : [],
            static fn(mixed $console): bool => is_array($console) && isset($console['host'], $console['port'], $console['user'], $console['password']),
        );
    }

    /** @param array<string,array<string,mixed>> $all */
    private function write(array $all): void
    {
        ksort($all);
        $json = json_encode(['consoles' => $all], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        // Never readable by others, not even for a moment
        $old = umask(0o027);
        try {
            if (@file_put_contents($this->file, $json, LOCK_EX) === false) {
                throw \W4OS\Engine\Exceptions\ChannelUnavailable::for("write the consoles of the simulators in {$this->file}", "the folder of the grid is not writable");
            }
        } finally {
            umask($old);
        }
        @chmod($this->file, 0o640);
        if ($this->group !== '' && function_exists('posix_getgrnam') && ($group = posix_getgrnam($this->group)) !== false) {
            \W4OS\Engine\Config\GridFileService::giveGroup($this->file, (int) $group['gid']);
        }
    }
}
