<?php

namespace W4OS\Engine\Provisioning;

use W4OS\Engine\Console\InstanceConsoleService;
use W4OS\Engine\Models\Avatar;
use W4OS\Engine\Models\Grid;
use W4OS\Engine\Runtime\ShellService;

/**
 * The user accounts of a grid, kept by its Robust: read from its database,
 * created through its console (Robust makes the account, its inventory and its
 * password, which a row in the database would not).
 */
final class GridAccounts
{
    /** The home position of a new account: just above the sea level. */
    public const HOME_POSITION = '<128,128,22>';

    /** The level of the first account of a grid, the one of its administrator: the viewers show the tools of a god from 200. */
    public const FIRST_LEVEL = 200;

    /**
     * The system folders a viewer expects under the root of an inventory that Robust does not make (name, FolderType). Firestorm
     * makes the missing ones at the first login and, while it waits for them, may update the outfit without knowing the Current
     * Outfit folder: it then removes the body parts of the account and crashes.
     *
     * @var list<array{0:string,1:int}>
     */
    public const VIEWER_FOLDERS = [['My Outfits', 48], ['Received Items', 50], ['Materials', 57]];

    /** The home position Robust gives to a new account. */
    private const ROBUST_HOME_POSITION = '<128,128,0>';

    public function __construct(private DatabaseService $database, private UiInterface $ui) {}

    /**
     * The accounts of people ("First Last"), oldest first (none while its Robust never ran: no table yet), or null when the
     * database of the grid cannot be read.
     *
     * @return list<string>|null
     */
    public function names(Grid $grid): ?array
    {
        if ($grid->isPlanned()) {
            return []; // not made yet: no account
        }

        $plan = $grid->databasePlan('UserAccountService');
        $names = $this->database->select(
            $plan,
            "SELECT CONCAT(FirstName, ' ', LastName) FROM UserAccounts WHERE NOT (FirstName = 'GRID' AND LastName = 'SERVICES') ORDER BY Created",
        );

        return $names ?? self::withoutTable($this->database->select($plan, "SHOW TABLES LIKE 'UserAccounts'"));
    }

    /**
     * The accounts of a grid whose table of the accounts could not be read, by what its database says of that table: none when it
     * has no such table yet (its Robust never ran), unknown when the database cannot be read, or has the table and refuses it.
     *
     * @param list<string>|null $tables
     * @return list<string>|null
     */
    public static function withoutTable(?array $tables): ?array
    {
        return $tables === [] ? [] : null;
    }

    /** Whether an account exists, or null when it cannot be told. */
    public function exists(Grid $grid, string $name): ?bool
    {
        if (Avatar::validateName($name) !== null) {
            return false;
        }
        [$first, $last] = explode(' ', $name);
        $rows = $this->database->select(
            $grid->databasePlan('UserAccountService'),
            "SELECT 1 FROM UserAccounts WHERE FirstName = '$first' AND LastName = '$last'",
        );

        return $rows === null ? null : $rows !== [];
    }

    /**
     * The statement that gives an account a home: the row of GridUser, with the names as Robust
     * creates the table. The position is HOME_POSITION, the look-at the one Robust gives to the home it sets.
     */
    public static function homeSql(string $userId, string $regionId): string
    {
        return "INSERT INTO GridUser (UserID, HomeRegionID, HomePosition, HomeLookAt) VALUES ('$userId', '$regionId', '" .
            self::HOME_POSITION .
            "', '<0,1,0>') " .
            'ON DUPLICATE KEY UPDATE HomeRegionID = VALUES(HomeRegionID), HomePosition = VALUES(HomePosition), HomeLookAt = VALUES(HomeLookAt)';
    }

    /**
     * Make a region the home of an account that has none: Robust sets the home of a new account
     * from its default region, which does not exist yet for the owner of the first estate (the
     * region needs its estate, the estate needs its owner). A home the user has is kept.
     *
     * @return bool|null whether the account has that home or one of its own, null when it cannot be told
     */
    public function setHome(Grid $grid, string $name, string $regionId): ?bool
    {
        if (Avatar::validateName($name) !== null || preg_match('/^[0-9a-fA-F-]{36}$/', $regionId) !== 1) {
            return false;
        }
        [$first, $last] = explode(' ', $name);
        $accounts = $grid->databasePlan('UserAccountService');
        $users = $grid->databasePlan('GridUserService');
        $id = $this->database->select(
            $accounts,
            "SELECT PrincipalID FROM UserAccounts WHERE FirstName = '$first' AND LastName = '$last'",
        );
        if ($id === null) {
            return null;
        }
        if ($id === []) {
            return false;
        }
        $home = $this->database->select($users, "SELECT HomeRegionID FROM GridUser WHERE UserID = '{$id[0]}'");
        if ($home === null) {
            return null;
        }
        if ($home !== [] && trim($home[0]) !== '00000000-0000-0000-0000-000000000000') {
            return true;
        }

        return $this->database->select($users, self::homeSql($id[0], $regionId)) !== null;
    }

    /**
     * The level a new account is given: the first of a grid is its administrator, a god (FIRST_LEVEL); the others, and any when the
     * accounts cannot be read, a user (0).
     *
     * @param ?list<string> $names the accounts the grid has (names()), null when they cannot be read
     */
    public static function levelFor(?array $names): int
    {
        return $names === [] ? self::FIRST_LEVEL : 0;
    }

    /** The statement that gives an account a level (the names are those of an avatar: letters, digits and hyphens). */
    public static function levelSql(string $first, string $last, int $level): string
    {
        return "UPDATE UserAccounts SET UserLevel = $level WHERE FirstName = '$first' AND LastName = '$last'";
    }

    /**
     * Give an account a level (see FIRST_LEVEL).
     *
     * @return bool|null whether it could be written, null when it cannot be told
     */
    /** The statement that publishes the profile of an account ("show in search": the first bit of UserFlags, Avatar::PUBLISHED_FLAG). */
    public static function publishSql(string $first, string $last): string
    {
        return 'UPDATE UserAccounts SET UserFlags = UserFlags | ' . Avatar::PUBLISHED_FLAG . " WHERE FirstName = '$first' AND LastName = '$last'";
    }

    /** Publish the profile of an account: a new one is public. */
    public function publish(Grid $grid, string $name): ?bool
    {
        if (Avatar::validateName($name) !== null) {
            return false;
        }
        [$first, $last] = explode(' ', $name);

        return $this->database->select($grid->databasePlan('UserAccountService'), self::publishSql($first, $last)) !== null;
    }

    public function setLevel(Grid $grid, string $name, int $level): ?bool
    {
        if (Avatar::validateName($name) !== null) {
            return false;
        }
        [$first, $last] = explode(' ', $name);

        return $this->database->select($grid->databasePlan('UserAccountService'), self::levelSql($first, $last, $level)) !==
            null;
    }

    /**
     * Replace the home position Robust gave to an account by HOME_POSITION; any other position is kept.
     *
     * @return bool|null whether it could be written, null when it cannot be told
     */
    public function raiseHome(Grid $grid, string $name): ?bool
    {
        if (Avatar::validateName($name) !== null) {
            return false;
        }
        [$first, $last] = explode(' ', $name);
        $id = $this->database->select(
            $grid->databasePlan('UserAccountService'),
            "SELECT PrincipalID FROM UserAccounts WHERE FirstName = '$first' AND LastName = '$last'",
        );
        if ($id === null || $id === []) {
            return $id === null ? null : false;
        }

        return $this->database->select($grid->databasePlan('GridUserService'), self::raiseHomeSql($id[0])) !== null;
    }

    /**
     * The line that makes an account in the console of Robust, and the password it gives it: the one asked, when the console can take
     * it, else one of its own that setPassword() replaces. The console cuts a line at the spaces, except between double quotes, which
     * end a quoted value: it has no escape for a double quote, and a line break ends the command. The answers of the prompts that follow: the email, a random ID, the
     * default model, an empty line each.
     *
     * @return array{0:string,1:string} the line, the password it gives
     */
    public static function consoleLine(string $name, string $password, string $email): array
    {
        $typed = preg_match('/["\r\n]/', $password) === 1 ? AccountImporter::password(16) : $password;
        $word = preg_match('/\s/', $typed) === 1 ? '"' . $typed . '"' : $typed;

        return ["create user $name $word $email\n\n\n\n", $typed];
    }

    /** The statement that gives an account the password asked, as Robust keeps it (AccountWriter::passwordHash()). */
    public static function passwordSql(string $id, string $password, string $salt): string
    {
        return 'UPDATE auth SET passwordHash = ' . AccountWriter::quote(AccountWriter::passwordHash($password, $salt)) . ', passwordSalt = ' .
            AccountWriter::quote($salt) . ' WHERE UUID = ' . AccountWriter::quote($id);
    }

    /** The password of an account set in the database of its grid, as Robust keeps it; false when the account is not found. */
    public function setPassword(Grid $grid, string $name, string $password): ?bool
    {
        if (Avatar::validateName($name) !== null) {
            return false;
        }
        [$first, $last] = explode(' ', $name);
        $id = $this->database->select(
            $grid->databasePlan('UserAccountService'),
            'SELECT PrincipalID FROM UserAccounts WHERE FirstName = ' . AccountWriter::quote($first) . ' AND LastName = ' . AccountWriter::quote($last),
        );
        if ($id === null || $id === []) {
            return $id === null ? null : false;
        }

        return $this->database->select($grid->databasePlan('AuthenticationService'), self::passwordSql($id[0], $password, AccountWriter::salt())) !== null;
    }

    /**
     * The statements that give an account the VIEWER_FOLDERS it lacks under the root of its inventory; a folder of that type it
     * has is kept.
     *
     * @param \Closure():string $uuid a new UUID
     */
    public static function viewerFoldersSql(string $userId, \Closure $uuid): string
    {
        $user = AccountWriter::quote($userId);
        $sql = [];
        foreach (self::VIEWER_FOLDERS as [$name, $type]) {
            $sql[] = 'INSERT INTO inventoryfolders (folderName, type, version, folderID, agentID, parentFolderID) SELECT ' .
                AccountWriter::quote($name) . ", $type, 1, " . AccountWriter::quote($uuid()) . ', r.agentID, r.folderID ' .
                "FROM inventoryfolders r WHERE r.agentID = $user AND r.type = 8 AND r.parentFolderID = '00000000-0000-0000-0000-000000000000' " .
                "AND NOT EXISTS (SELECT 1 FROM inventoryfolders f WHERE f.agentID = $user AND f.type = $type AND f.parentFolderID = r.folderID)";
        }

        return implode(";\n", $sql);
    }

    /**
     * Give an account the VIEWER_FOLDERS it lacks.
     *
     * @return bool|null whether it could be written, false when the account is not found, null when it cannot be told
     */
    public function addViewerFolders(Grid $grid, string $name): ?bool
    {
        if (Avatar::validateName($name) !== null) {
            return false;
        }
        [$first, $last] = explode(' ', $name);
        $id = $this->database->select(
            $grid->databasePlan('UserAccountService'),
            'SELECT PrincipalID FROM UserAccounts WHERE FirstName = ' . AccountWriter::quote($first) . ' AND LastName = ' . AccountWriter::quote($last),
        );
        if ($id === null || $id === []) {
            return $id === null ? null : false;
        }

        return $this->database->select($grid->databasePlan('InventoryService'), self::viewerFoldersSql($id[0], AccountWriter::uuid(...))) !== null;
    }

    /** The statement that moves a home from the position Robust gives to HOME_POSITION, and leaves any other home. */
    public static function raiseHomeSql(string $userId): string
    {
        return "UPDATE GridUser SET HomePosition = '" .
            self::HOME_POSITION .
            "' WHERE UserID = '$userId' AND HomePosition = '" .
            self::ROBUST_HOME_POSITION .
            "'";
    }

    /**
     * Create an account, through the console of the grid's Robust, which is
     * started when it is not running. Runs as the user of the instances.
     *
     * @param int $level the level the account is given, none (the level of a user) when 0
     */
    public function create(Grid $grid, string $name, string $password, string $email, int $level = 0): bool
    {
        $instance = $grid->robustInstance();
        [$lines, $typed] = self::consoleLine($name, $password, $email);

        if (!InstanceConsoleService::send($instance, $lines)) {
            $this->ui->note(sprintf(_("Starting the grid '%s' to create the account."), $grid->nick()));
            [$code] = InstanceControl::run($this->ui, 'start', $grid->nick());
            // A start that failed told why: nothing more to say of its console
            if ($code !== 0) {
                return false;
            }
            if (!InstanceConsoleService::send($instance, $lines)) {
                $this->ui->error(
                    sprintf(_("Could not reach the console of the grid '%s' to create the account."), $grid->nick()),
                );

                return false;
            }
        }

        // The console answers nothing to tell: look for the account. A Robust that has just started may not
        // take the command yet: it is sent again, a few times, before giving up (an account that exists
        // is refused by the console, which does no harm)
        for ($i = 0; $i < 24; $i++) {
            if ($this->exists($grid, $name) === true) {
                $this->raiseHome($grid, $name);
                $this->addViewerFolders($grid, $name);
                $this->publish($grid, $name);
                $level > 0 && $this->setLevel($grid, $name, $level);
                $typed === $password || $this->setPassword($grid, $name, $password);

                return true;
            }
            sleep(1);
            if ($i % 8 === 7) {
                InstanceConsoleService::send($instance, $lines);
            }
        }
        $this->ui->error(sprintf(_("The account %s was not created.\nopensim console %s"), $name, $instance));

        return false;
    }
}
