<?php

namespace W4OS\Engine\Provisioning;

use W4OS\Engine\Config\ConnectionString;
use W4OS\Engine\Runtime\ShellService;

/**
 * The database of a grid: OpenSim cannot run without it, so the setup checks
 * it can be used with the given credentials, and only goes on when it can.
 *
 * In this order, and only as far as needed:
 *  1. the account: does it log in with these credentials? If it does, nothing
 *     is created for it.
 *  2. the database: can this account use it?
 *  3. what is missing (the account, the database, the rights on it) is
 *     created one statement at a time after confirmation, with the
 *     administrator access to the server when there is one.
 *
 * A problem of access (wrong password, unreachable server, no administrator
 * access to check or fix) can be tried again. A creation that fails ends the
 * setup, with the commands to run from an administrator account.
 *
 * The administrator access is needed only for that. It is found silently when
 * the running user already has it (root, their own database account, e.g. in
 * their ~/.my.cnf, or sudo without a password); otherwise its credentials are
 * asked, once per session. They work for any server, on this machine or
 * another one. Someone with only a database they may use never needs it.
 *
 * The grid's account is always tried with its own credentials, and nothing
 * else, as OpenSim will: no option file of the running user is read for it.
 *
 * Every statement goes through PDO (see SqlRunner), no client program is run.
 * Robust uses a server database (PostgreSQL or MySQL). This setup provisions MySQL/MariaDB accounts; PostgreSQL provisioning is not
 * implemented here. OpenSim.exe can use SQLite for a simulator's own storage, joined to a grid or standalone; that path needs no server
 * account and returns before the MySQL provisioning below.
 */
final class DatabaseService
{
    /** The database is usable. */
    public const OK = 0;
    /** An access problem: the settings can be corrected and tried again. */
    public const RETRY = 1;
    /** A creation failed: nothing more to try from here. */
    public const ABORT = 2;

    /** @var array<string,string> passwords entered or generated during this session, by account */
    private static array $passwords = [];

    /** @var array<string,array{0:string,1:string}> administrator accounts entered during this session, [user, password] by server */
    private static array $admins = [];

    /** @var array<string,mixed>|false|null the access of the administrator (see SqlRunner): null until searched, false when there is no way */
    private array|false|null $adminAccess = null;

    /** @var string why there is no administrator access */
    private string $adminReason = '';

    public function __construct(private UiInterface $ui) {}

    /** Keep an administrator account of a server for the rest of the session: the person gave it. */
    public static function rememberAdmin(string $host, string $user, string $password): void
    {
        self::$admins[$host] = [$user, $password];
    }

    /** Whether an account manages the databases and the users of a server: it logs in and reads the accounts. */
    public static function manages(string $host, string $user, string $password): bool
    {
        $service = new self(new NullUi());

        return $service->works($service->explicitAccess($host, $user, $password), 'SELECT Host FROM mysql.user LIMIT 1');
    }

    /**
     * Whether the account running this code manages the databases and the users of a local server by itself: root, or a person
     * the server lets in by their own system account, through its socket. No user and no password are theirs to give then.
     */
    public static function managesByItself(string $host): bool
    {
        $service = new self(new NullUi());
        [$name] = explode(':', $host);

        return $service->isLocal($name) && $service->works(['own' => true], 'SELECT Host FROM mysql.user LIMIT 1');
    }

    /** Keep the password of an account for the rest of the session. */
    public static function remember(string $host, string $user, string $password): void
    {
        self::$passwords["$user@$host"] = $password;
    }

    /**
     * The account of a plan takes the password it was given earlier in this session: a plan made before it was entered (the quick
     * setup plans the simulator before it makes the database of the grid) holds another one, made at random.
     */
    public static function applyRemembered(GridPlan|SimulatorPlan $plan): void
    {
        $plan->dbPass = self::recall($plan->dbHost, $plan->dbUser) ?? $plan->dbPass;
    }

    /** The password entered or generated earlier in this session for this account, if any. */
    public static function recall(string $host, string $user): ?string
    {
        return self::$passwords["$user@$host"] ?? null;
    }

    /** @return int self::OK, self::RETRY or self::ABORT (with the reason and the way out shown) */
    public function ensure(GridPlan $plan): int
    {
        $this->adminAccess = null;
        if ($plan->dbDriver === 'sqlite') {
            if (!extension_loaded('pdo_sqlite')) {
                $this->ui->error(_('The PHP SQLite extension is missing: install php-sqlite3.'));

                return self::ABORT;
            }
            $this->ui->note(_('SQLite will initialize the simulator database when OpenSim starts.'));

            return self::OK;
        }
        if (!self::available()) {
            $this->ui->error(_('The PHP extension for MySQL is missing: install php-mysql.'));

            return self::ABORT;
        }
        if (!preg_match('/^[A-Za-z0-9_$]+$/', $plan->dbName)) {
            $this->ui->error(sprintf(_("Invalid database name '%s': letters, digits, _ and $ only."), $plan->dbName));

            return self::RETRY;
        }

        // 1. The account, before any database: valid credentials need no creation.
        [$code, , $err] = $this->run($plan, null);
        if ($code !== 0) {
            // Without a database, any "Access denied for user" is a refused
            // login: 1045 for a wrong password, 1698 for an account that does
            // not exist (MariaDB), or that has another authentication
            if (
                !in_array($this->errno($err), [1045, 1698], true) &&
                stripos($err, 'Access denied for user') === false
            ) {
                $this->ui->error(sprintf(_('Cannot reach the database server %s: %s'), $plan->dbHost, trim($err)));
                $this->ui->error(
                    _('OpenSim needs MySQL or MariaDB, on this machine (install default-mysql-server) or another one.'),
                );

                return self::RETRY;
            }
            $result = $this->account($plan);
            if ($result !== self::OK) {
                return $result;
            }
        }

        // 2. The database, with this account.
        [$code, , $err] = $this->run($plan, $plan->dbName);
        if ($code === 0) {
            $this->ui->note(sprintf(_('Database %s on %s: connection OK.'), $plan->dbName, $plan->dbHost));
            // An install of before: the databases of its simulators to come, when an administrator was given
            isset(self::$admins[$plan->dbHost]) && $this->grantGrid($plan, $this->quote($plan->dbUser) . '@' . $this->quote($this->accountHost($plan)));

            return self::OK;
        }
        // 1049 unknown database; 1044 what a server answers, for an account it
        // knows, about a database the account has no rights on, existing or not
        if (!in_array($this->errno($err), [1044, 1049], true)) {
            $this->ui->error(sprintf(_('Cannot use database %s: %s'), $plan->dbName, trim($err)));

            return self::RETRY;
        }
        // The user of a grid makes the databases named after it by itself (its grant): no administrator for a simulator added
        if ($this->run($plan, null, "CREATE DATABASE `{$plan->dbName}` CHARACTER SET utf8")[0] === 0 && $this->run($plan, $plan->dbName)[0] === 0) {
            $this->ui->note(sprintf(_('Database %s made on %s by its user %s.'), $plan->dbName, $plan->dbHost, $plan->dbUser));

            return self::OK;
        }

        return $this->database($plan);
    }

    /**
     * The lines a query gives on the database of the settings, with its own
     * account.
     *
     * @return list<string>|null null when the query cannot be run
     */
    public function select(GridPlan $plan, string $sql): ?array
    {
        return $this->query(ConnectionString::for($plan->dbHost, $plan->dbName, $plan->dbUser, $plan->dbPass), $sql);
    }

    /**
     * The lines a query gives on a database, with the account of its connection string.
     *
     * @return list<string>|null null when the query cannot be run
     */
    public function query(ConnectionString $db, string $sql): ?array
    {
        if (!self::available()) {
            return null;
        }
        [$code, $out] = $this->run($db, $db->database, $sql);

        return $code === 0
            ? array_values(array_filter(explode("\n", $out), static fn(string $line): bool => $line !== ''))
            : null;
    }

    /** Login refused: wrong password, or no such account for this host. */
    private function account(GridPlan $plan): int
    {
        $host = $this->accountHost($plan);
        $hosts = $this->accountHosts($plan);

        if ($hosts === null) {
            $this->ui->error(
                sprintf(
                    _(
                        "Login refused for user %s: the password is wrong, or the account does not exist for '%s'. The administrator access to the server, to check, is not available (%s).%s",
                    ),
                    $plan->dbUser,
                    $host,
                    $this->adminReason,
                    $this->adminHint(),
                ),
            );
            $this->showCommands($plan, $host, true, true);

            return self::RETRY;
        }
        if (in_array($host, $hosts, true)) {
            $this->ui->error(
                sprintf(
                    _("User '%s'@'%s' exists but the password is rejected: give the right password."),
                    $plan->dbUser,
                    $host,
                ),
            );

            return self::RETRY;
        }

        // An account of the name on another host is never made again for localhost: local logins would take the new one, and the
        // install whose grid uses the other ('opensim'@'%') would lose them. Its own password is the one to give
        if ($hosts !== [] && $host === 'localhost') {
            $this->ui->error(sprintf(
                _("User %s exists for %s, which the server takes for the logins from '%s' too: the password given is not its own. Give its own (the one the config of its grid keeps), or another user name; it is never made again for '%s'."),
                $plan->dbUser,
                implode(', ', $hosts),
                $host,
                $host,
            ));

            return self::RETRY;
        }

        // The setup can make it (the administrator access works): said as what is going to be done, not as a problem
        $this->ui->note(
            $hosts === []
                ? sprintf(_('User %s does not exist on %s.'), $plan->dbUser, $plan->dbHost)
                : sprintf(
                    _("User %s exists for %s, not for '%s' (the host it connects from)."),
                    $plan->dbUser,
                    implode(', ', $hosts),
                    $host,
                ),
        );
        if (
            !$this->ui->confirm(sprintf(_("Create user '%s'@'%s' on %s?"), $plan->dbUser, $host, $plan->dbHost), true)
        ) {
            return self::RETRY;
        }

        $account = $this->quote($plan->dbUser) . '@' . $this->quote($host);
        [$code, , $err] = $this->admin($plan, "CREATE USER $account IDENTIFIED BY " . $this->quote($plan->dbPass));
        if ($code !== 0) {
            return $this->failed('create the user', $err, $plan, $host, true, true);
        }
        [$code, , $err] = $this->run($plan, null);
        if ($code !== 0) {
            $this->ui->error(sprintf(_('The user was created but still cannot log in: %s'), trim($err)));

            return self::ABORT;
        }

        return self::OK;
    }

    /** The account works, the database does not: missing, or without rights. */
    private function database(GridPlan $plan): int
    {
        $host = $this->accountHost($plan);
        $exists = $this->databaseExists($plan);
        if ($exists === null) {
            $this->ui->warn(
                sprintf(
                    _(
                        'User %s can connect to %s, but has no access to database %s: it does not exist, or the user has no rights on it.',
                    ),
                    $plan->dbUser,
                    $plan->dbHost,
                    $plan->dbName,
                ),
            );
            $this->ui->error(
                sprintf(
                    _('The administrator access to the server, to check or create it, is not available (%s).%s'),
                    $this->adminReason,
                    $this->adminHint(),
                ),
            );
            $this->showCommands($plan, $host, false, true);

            return self::RETRY;
        }

        // The setup can make it: said as what is going to be done, not as a problem
        $this->ui->note(
            $exists
                ? sprintf(_('User %s has no access to database %s yet.'), $plan->dbUser, $plan->dbName)
                : sprintf(_('Database %s does not exist yet on %s.'), $plan->dbName, $plan->dbHost),
        );

        $question = $exists
            ? "Give user {$plan->dbUser} access to database {$plan->dbName} on {$plan->dbHost}?"
            : "Create database {$plan->dbName} on {$plan->dbHost} and give user {$plan->dbUser} access to it?";
        if (!$this->ui->confirm($question, true)) {
            return self::RETRY;
        }

        if (!$exists) {
            [$code, , $err] = $this->admin($plan, "CREATE DATABASE `{$plan->dbName}` CHARACTER SET utf8");
            if ($code !== 0) {
                return $this->failed('create the database', $err, $plan, $host, false, true);
            }
        }
        // The account the server logs the user in as: an existing 'opensim'@'%' is the one given the rights, never a new one
        [$code, $out] = $this->run($plan, null, 'SELECT CURRENT_USER()');
        $current = $code === 0 ? trim((string) $out) : '';
        $grantHost = str_contains($current, '@') ? substr($current, strrpos($current, '@') + 1) : $host;
        $account = $this->quote($plan->dbUser) . '@' . $this->quote($grantHost);
        [$code, , $err] = $this->admin($plan, "GRANT ALL ON `{$plan->dbName}`.* TO $account");
        if ($code !== 0) {
            return $this->failed('give the user access to the database', $err, $plan, $host, false, !$exists);
        }

        $this->grantGrid($plan, $account);
        [$code, , $err] = $this->run($plan, $plan->dbName);
        if ($code !== 0) {
            $this->ui->error(sprintf(_('Still cannot use database %s: %s'), $plan->dbName, trim($err)));

            return self::ABORT;
        }
        $this->ui->note(sprintf(_('Database %s ready on %s.'), $plan->dbName, $plan->dbHost));

        return self::OK;
    }

    /**
     * The user of a grid may make the databases named after it (`<grid>_…`, the underscore not a wildcard): a simulator added later
     * needs no administrator. Given with the database of its Robust; a refusal is said, nothing stops for it.
     */
    private function grantGrid(GridPlan $plan, string $account): void
    {
        $pattern = self::gridPattern($plan->dbName);
        if ($pattern === null) {
            return;
        }
        [$code, , $err] = $this->admin($plan, "GRANT ALL ON `$pattern`.* TO $account");
        $code === 0
            ? $this->ui->note(sprintf(_('User %s may make the databases of the grid (%s).'), $plan->dbUser, substr($plan->dbName, 0, -6) . '*'))
            : $this->ui->note(sprintf(_('User %s was not given the databases of the grid to come: %s'), $plan->dbUser, $this->errorLine($err)));
    }

    /** The databases of a grid, as a GRANT names them, from the one of its Robust (kimbe_test_robust: kimbe\_test\_%); null for another. */
    public static function gridPattern(string $database): ?string
    {
        return str_ends_with($database, '_robust') && strlen($database) > 7
            ? str_replace(['\\', '_', '%'], ['\\\\', '\\_', '\\%'], substr($database, 0, -6)) . '%'
            : null;
    }

    /** A creation failed: the setup ends here, with what to run from an administrator account. */
    private function failed(
        string $what,
        string $err,
        GridPlan $plan,
        string $host,
        bool $withUser,
        bool $withDatabase,
    ): int {
        $this->ui->error(sprintf(_('Could not %s: %s'), $what, $this->errorLine($err)));
        $this->showCommands($plan, $host, $withUser, $withDatabase);

        return self::ABORT;
    }

    /** The commands the administrator can run by hand, then the setup started again. */
    private function showCommands(GridPlan $plan, string $host, bool $withUser, bool $withDatabase): void
    {
        $account = $this->quote($plan->dbUser) . '@' . $this->quote($host);
        $lines = [];
        if ($withUser) {
            $lines[] = "CREATE USER $account IDENTIFIED BY '<password>';";
        }
        if ($withDatabase) {
            $lines[] = "CREATE DATABASE `{$plan->dbName}` CHARACTER SET utf8;";
        }
        $lines[] = "GRANT ALL ON `{$plan->dbName}`.* TO $account;";
        $this->ui->note(
            _('From an account with administrator rights on the database server, run what is missing:') .
                "\n  " .
                implode("\n  ", $lines),
        );
    }

    /**
     * The hosts the account exists for, or null when it cannot be told (no
     * administrator access).
     *
     * @return list<string>|null
     */
    public function accountHosts(GridPlan $plan): ?array
    {
        [$code, $out] = $this->admin($plan, 'SELECT Host FROM mysql.user WHERE User=' . $this->quote($plan->dbUser));

        return $code === 0 ? array_values(array_filter(array_map('trim', explode("\n", $out)))) : null;
    }

    /** Whether the database exists, or null when it cannot be told. */
    private function databaseExists(GridPlan $plan): ?bool
    {
        [$code, $out] = $this->admin(
            $plan,
            'SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=' . $this->quote($plan->dbName),
        );

        return $code === 0 ? trim($out) !== '' : null;
    }

    /** How to get the administrator access, for a user who is not root. */
    private function adminHint(): string
    {
        return function_exists('posix_geteuid') && posix_geteuid() !== 0 && ShellService::commandExists('sudo')
            ? ' Run as root (e.g. sudo opensim setup), the setup has that access.'
            : '';
    }

    /** The host part of the account: the server sees local connections as coming from localhost. */
    private function accountHost(GridPlan $plan): string
    {
        return $this->isLocal($plan->dbHost) ? 'localhost' : '%';
    }

    private function isLocal(string $host): bool
    {
        return in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    }

    /** Whether PHP can talk to MySQL and MariaDB. */
    private static function available(): bool
    {
        return extension_loaded('pdo_mysql');
    }

    /** SqlRunner reports "ERROR <number> (<state>): <message>". */
    private function errno(string $err): int
    {
        return preg_match('/ERROR (\d+)/', $err, $m) ? (int) $m[1] : 0;
    }

    /**
     * What went wrong, from the error: only its "ERROR <number>" line is shown,
     * as a failed statement may hold a password.
     */
    private function errorLine(string $err): string
    {
        if (preg_match('/^ERROR .*$/m', $err, $m)) {
            return $m[0];
        }

        return trim($err) !== '' && !str_contains($err, 'IDENTIFIED') ? trim($err) : 'failed.';
    }

    private function quote(string $value): string
    {
        return "'" . strtr($value, ['\\' => '\\\\', "'" => "\\'"]) . "'";
    }

    /**
     * A statement as the grid's account, with or without a database: its
     * credentials only, no option file.
     *
     * @return array{0:int,1:string,2:string} [exit code, rows, error]
     */
    private function run(ConnectionString|GridPlan $db, ?string $database, string $sql = 'SELECT 1'): array
    {
        if ($db instanceof GridPlan) {
            $db = ConnectionString::for($db->dbHost, $db->dbName, $db->dbUser, $db->dbPass);
        }

        return SqlRunner::run($this->credentials($db->host, $db->port, $db->user, $db->password), $sql, $database);
    }

    /**
     * A statement as the administrator of the server.
     *
     * @return array{0:int,1:string,2:string}
     */
    private function admin(GridPlan $plan, string $sql): array
    {
        $access = $this->adminAccess($plan);
        if ($access === false) {
            return [1, '', $this->adminReason];
        }

        return SqlRunner::run($access, $sql);
    }

    /**
     * How to run statements as an administrator, found once per check, in
     * this order: the account entered earlier in the session; on a local
     * server, what the running user already has (their own database account,
     * root through sudo without a password), tried silently; an account asked
     * to the user.
     *
     * @return array<string,mixed>|false
     */
    private function adminAccess(GridPlan $plan): array|false
    {
        if ($this->adminAccess !== null) {
            return $this->adminAccess;
        }
        $this->adminReason = 'no administrator account was given';

        if (isset(self::$admins[$plan->dbHost])) {
            $access = $this->explicitAccess($plan->dbHost, ...self::$admins[$plan->dbHost]);
            if ($this->works($access, 'SELECT 1')) {
                return $this->adminAccess = $access;
            }
        }

        if ($this->isLocal($plan->dbHost)) {
            $candidates = [['own' => true]];
            if (ShellService::commandExists('sudo')) {
                $candidates[] = ['own' => true, 'sudo' => true];
            }
            foreach ($candidates as $access) {
                // Reading the accounts tells an administrator from a user
                // who has only a database of their own
                if ($this->works($access, 'SELECT COUNT(*) FROM mysql.user')) {
                    return $this->adminAccess = $access;
                }
            }
        }

        return $this->adminAccess = $this->askAdmin($plan);
    }

    /**
     * Ask for an administrator account until one logs in, or the user gives up.
     *
     * @return array<string,mixed>|false
     */
    private function askAdmin(GridPlan $plan): array|false
    {
        $this->ui->note(
            sprintf(
                _(
                    'Creating what is missing needs an administrator account of the database server %s, one that may create users and databases.',
                ),
                $plan->dbHost,
            ) .
                ' ' .
                _('Its password is used for this setup only, kept in memory, never written.'),
        );
        if (
            !$this->ui->confirm(
                sprintf(_('Enter the credentials of an administrator account of %s?'), $plan->dbHost),
                true,
            )
        ) {
            return false;
        }

        do {
            $user = $this->ui->text(
                _('Administrator user'),
                'root',
                fn(string $value) => trim($value) === '' ? 'Required.' : null,
            );
            $access = $this->explicitAccess(
                $plan->dbHost,
                $user,
                $this->ui->secret(sprintf(_('Password of %s'), $user)),
            );
            [$code, , $err] = SqlRunner::run($access, 'SELECT 1');
            if ($code === 0) {
                self::$admins[$plan->dbHost] = [$user, $access['pass']];

                return $access;
            }
            $this->ui->error(
                sprintf(_('Login refused for %s on %s: %s'), $user, $plan->dbHost, $this->errorLine($err)),
            );
        } while ($this->ui->confirm(_('Try again with other credentials?'), false));

        return false;
    }

    /**
     * The access for an account given explicitly: no option file of the
     * running user.
     *
     * @return array<string,mixed>
     */
    private function explicitAccess(string $source, string $user, string $password): array
    {
        $db = ConnectionString::for($source, '', $user, $password);

        return $this->credentials($db->host, $db->port, $user, $password);
    }

    /** @return array<string,mixed> */
    private function credentials(string $host, ?int $port, string $user, string $password): array
    {
        return ['host' => $host, 'port' => $port, 'user' => $user, 'pass' => $password];
    }

    /** @param array<string,mixed> $access */
    private function works(array $access, string $sql): bool
    {
        return SqlRunner::run($access, $sql)[0] === 0;
    }
}
