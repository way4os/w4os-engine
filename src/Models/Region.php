<?php

declare(strict_types=1);

namespace W4OS\Engine\Models;

use W4OS\Engine\I18n\Catalog;
use W4OS\Engine\Forms\ItemForm;
use W4OS\Engine\Text\Uuid;
use W4OS\Engine\Config\ConfigReader;
use W4OS\Engine\Config\GridConfig;
use W4OS\Engine\Config\GridFileService;
use W4OS\Engine\Config\IniEditor;
use W4OS\Engine\Data\Collection;
use W4OS\Engine\Data\Connections;
use W4OS\Engine\Data\Database;
use W4OS\Engine\Data\Listing;
use W4OS\Engine\Data\OSPDO;
use W4OS\Engine\Data\Stats;
use W4OS\Engine\Console\InstanceConsoleService;
use W4OS\Engine\Controllers\AbstractController;
use W4OS\Engine\Exceptions\ChannelUnavailable;
use W4OS\Engine\Exceptions\InvalidValue;
use W4OS\Engine\Hypergrid\Destination;
use W4OS\Engine\Hypergrid\Reachable;
use W4OS\Engine\Hypergrid\TeleportLinks;
use W4OS\Engine\Provisioning\Slug;
use W4OS\Engine\Runtime\Environment;
use W4OS\Engine\Text\Notice;

/**
 * A region: a square of the map of a grid. It is one object wherever it is known from, with the same properties (name, slug,
 * place, size, address, validation of its name...); what differs is which of its methods can answer:
 *
 *  - the grid: its row in the regions table of the grid services (`all()`, `find()`): flags, owner, when it was last seen;
 *  - the config: the file of the simulator that runs it (`configured()`): its simulator, its port, whether the simulator loads it
 *    (it is enabled while the file ends in .ini). A region only the config knows was never started, or fails;
 *  - the search: its row in the tables of OpenSimSearch (`indexed()`).
 *
 * `merged()` has the regions of the grid with what the config says of them, then the ones only the config knows. A method that needs
 * a source the region does not come from answers what it can (nothing known: 0, null) or, for a change, is refused with
 * ChannelUnavailable. `in()` tells.
 *
 * The fields of a region are defined here, for whoever shows them: the setup of a grid, its administration, the page of the owner
 * of a region (see Forms\FieldSet).
 *
 * The flags are those of the regions table, named as in OpenSimulator (opensimulator.org/wiki/Regions_(database_table)). The ones a
 * region can be given are its roles; in the config of Robust they are written by name (see roles() and flagNames()).
 */
final class Region extends Model implements Reachable, \W4OS\Engine\Assets\Pictured
{
    use TeleportLinks;
    use \W4OS\Engine\Assets\Pictures;

    protected function pictureAsset(): ?string
    {
        $asset = trim((string) ($this->row['regionMapTexture'] ?? ''));

        return $asset === '' || \W4OS\Engine\Text\Uuid::isNullKey($asset) ? null : $asset;
    }


    use HasName;

    /**
     * The rule of the name of a region, from the one of Second Life (Linden Lab, naming private regions): letters and digits, three
     * words at most, 3 characters at least (the map search needs 3), 128 at most (what the database holds; Second Life has 25). No
     * punctuation: the chat links of the viewers stop at it, and Robust takes the underscore for a space (Ma Region and Ma_Region
     * would be the same Region_Ma_Region).
     */
    private const NAME = ['punctuation' => '', 'min' => 3, 'max' => 128, 'words' => 3];

    public const DEFAULT_REGION = 1;
    public const FALLBACK_REGION = 2;
    public const REGION_ONLINE = 4;
    public const NO_DIRECT_LOGIN = 8;
    public const PERSISTENT = 16;
    public const LOCKED_OUT = 32;
    public const NO_MOVE = 64;
    public const RESERVATION = 128;
    public const AUTHENTICATE = 256;
    public const HYPERLINK = 512;
    public const DEFAULT_HGREGION = 1024;

    /**
     * Every flag of the regions table, by its value, named as OpenSimulator names it (OpenSim.Framework.RegionFlags, the table of
     * opensimulator.org/wiki/Regions_(database_table)); not the REGION_FLAG_* of LSL, which are other values.
     */
    public const NAMES = [
        self::DEFAULT_REGION => 'DefaultRegion',
        self::FALLBACK_REGION => 'FallbackRegion',
        self::REGION_ONLINE => 'RegionOnline',
        self::NO_DIRECT_LOGIN => 'NoDirectLogin',
        self::PERSISTENT => 'Persistent',
        self::LOCKED_OUT => 'LockedOut',
        self::NO_MOVE => 'NoMove',
        self::RESERVATION => 'Reservation',
        self::AUTHENTICATE => 'Authenticate',
        self::HYPERLINK => 'Hyperlink',
        self::DEFAULT_HGREGION => 'DefaultHGRegion',
    ];

    /** The flags a region can be given, its roles, written by name in the config of Robust: all but what Robust sets itself. */
    private const ROLES = (self::DEFAULT_HGREGION * 2 - 1) & ~(self::REGION_ONLINE | self::HYPERLINK);

    /** Where a region is known from. */
    public const GRID = 'grid';
    public const CONFIG = 'config';
    public const SEARCH = 'search';

    /** The suffix that disables the file of a region: the simulator loads the .ini ones only. */
    private const DISABLED = '.disabled';

    /** @var array<string,mixed> what the config says: simulator, file, enabled, name and the settings of the file */
    private array $local = [];

    /** @var array<string,mixed> the row of the search tables */
    private array $indexed = [];

    /** @var ?array{members:int,visitors:int} who is in it (Stats::presence()), null when it is not known */
    private ?array $present = null;

    /** @var ?array{prims:int,scripts:int} what it holds (Stats::content()), null when it is not known */
    private ?array $content = null;

    /** The roles that make a region a place of the grid: Robust keeps them in its config (Region_<Name>), read when it starts. */
    private const GRID_ROLES = self::DEFAULT_REGION | self::DEFAULT_HGREGION | self::FALLBACK_REGION;

    /** What a region has that its file says, changed there by its operator: refused by update(). */
    private const FILE_FIELDS = ['name', 'uuid', 'location', 'x', 'y', 'size', 'width', 'height', 'internalPort', 'file', 'simulator'];

    /** @var list<array{code:string,params:array<string,string|int>,detail:string}> what is left to do after the last change (update()) */
    private array $reminders = [];

    private const COLUMNS = 'r.uuid, r.regionName, r.regionHandle, r.locX, r.locY, r.sizeX, r.sizeY, r.serverIP, r.serverPort, r.serverURI, r.flags, r.last_seen, r.owner_uuid, r.access, r.ScopeID, r.regionMapTexture';

    /** The columns a list can be sorted on, by their name in the collection: the expressions they are sorted by. */
    private const SORTS = [
        'name' => ['r.regionName'],
        'location' => ['r.locX', 'r.locY'],
        'size' => ['r.sizeX', 'r.sizeY'],
        'lastSeen' => ['r.last_seen'],
        'flags' => ['r.flags'],
    ];

    /** The sorts on what the table of the regions does not hold, by their name: the attribute of the detail they sort by. */
    private const SORTS_OF_DETAIL = [
        'type' => 'type',
        'owner' => 'ownerName',
        'simulator' => 'serverName',
        'avatars' => 'avatars',
        'prims' => 'prims',
        'scripts' => 'scripts',
    ];

    /** Its UUID, else the simulator and the name for a region that has none yet. */
    public function id(): string
    {
        return $this->uuid() ?? ($this->local['simulator'] ?? '') . ':' . $this->name();
    }

    /** Its UUID, null while none was given (a region configured and never started has one in its file). */
    public function uuid(): ?string
    {
        $uuid = (string) ($this->row['uuid'] ?? ($this->local['RegionUUID'] ?? ($this->indexed['regionuuid'] ?? '')));

        return $uuid !== '' ? strtolower($uuid) : null;
    }

    public function name(): string
    {
        return (string) ($this->row['regionName'] ?? ($this->local['name'] ?? ($this->indexed['regionname'] ?? '')));
    }

    /** The sources that know it: grid, config, search. */
    public function sources(): array
    {
        return array_keys(
            array_filter([
                self::GRID => $this->row !== [],
                self::CONFIG => $this->local !== [],
                self::SEARCH => $this->indexed !== [],
            ]),
        );
    }

    /** Whether this source knows the region (see GRID, CONFIG, SEARCH). */
    public function in(string $source): bool
    {
        return in_array($source, $this->sources(), true);
    }

    /** The simulator whose file describes it, empty when the config does not know it. */
    public function simulator(): string
    {
        return (string) ($this->local['simulator'] ?? '');
    }

    /** Its hop:// address on the grid (tpLink() in HOP), null for a link to a region of another grid or when the grid is not known. */
    public function teleport(): ?string
    {
        return $this->tpLink(Destination::HOP);
    }

    /** Where it is (its URI), null for a link to a region of another grid or when the address of the grid is not known. */
    public function tpUri(): ?string
    {
        $uri = $this->isHyperlink() ? null : $this->uri();

        return $uri === '' ? null : $uri;
    }

    protected function tpLogin(): ?string
    {
        return $this->config->gridUri();
    }

    protected function tpFormats(): array
    {
        return Destination::linkFormats($this->config);
    }

    /** The size of a region that says none, and the unit of every size: a region is a square of 256 meters, or of a multiple of it. */
    public const SIZE = 256;

    /** The width and the height of a region in the table, the standard size when it does not say it. */
    private const SIZE_X = 'COALESCE(NULLIF(r.sizeX, 0), 256)';

    private const SIZE_Y = 'COALESCE(NULLIF(r.sizeY, 0), 256)';

    /** The size of a region: a multiple of 256 meters, 256 to 8192 (a region of more than 256 meters is a var region). */
    public static function validateSize(mixed $value): ?string
    {
        $size = filter_var($value, FILTER_VALIDATE_INT);

        return $size !== false && $size >= self::SIZE && $size <= 8192 && $size % self::SIZE === 0
            ? null
            : _('invalid: a multiple of 256 meters, 256 to 8192');
    }

    /** The name of the file of a region in the regions folder of its simulator, without .ini: its name without spaces. */
    public static function fileName(string $name): string
    {
        return (string) preg_replace('/[^A-Za-z0-9._-]/', '', $name) ?: 'region';
    }

    /** The file that describes it in its simulator, empty when the config does not know it. */
    public function file(): string
    {
        return (string) ($this->local['file'] ?? '');
    }

    /** The address its simulator announces for it (ExternalHostName), null when its file does not say it. */
    public function externalHost(): ?string
    {
        $host = (string) ($this->local['ExternalHostName'] ?? '');

        return $host !== '' ? $host : null;
    }

    /** The port its simulator gives it, null when the config does not know it. */
    public function internalPort(): ?int
    {
        return isset($this->local['InternalPort']) ? (int) $this->local['InternalPort'] : null;
    }

    /** Its type as its file says it (RegionType: Mainland, Residences...), null where the engine has no file of it, or none says it. */
    public function type(): ?string
    {
        $type = trim((string) ($this->local['RegionType'] ?? ''));

        return $type === '' ? null : $type;
    }

    public function slug(): string
    {
        return Slug::slug($this->name());
    }

    /**
     * Its URI, where it is reached from other grids: host:port/Region Name, the name as it is (its spaces too). Read in either form,
     * host:port/Region or host:port:Region (Destination).
     */
    public function uri(): ?string
    {
        $grid = $this->config->gridUri();

        return $grid === null ? null : Destination::uri($grid . '/' . $this->name());
    }

    /**
     * The owner of the region: the owner of its estate, which the grid copies when the region registers (`owner_uuid`; the
     * `PrincipalID` of the table is who may register a reserved place, not its owner).
     */
    public function owner(): ?string
    {
        $owner = (string) ($this->row['owner_uuid'] ?? '');

        return $owner !== '' && $owner !== '00000000-0000-0000-0000-000000000000' ? $owner : null;
    }

    /** The name of its owner, when the grid has its account (all() reads them), null otherwise. */
    public function ownerName(): ?string
    {
        $name = trim((string) ($this->row['ownerName'] ?? ''));

        return $name === '' ? null : $name;
    }

    public function flags(): int
    {
        return (int) ($this->row['flags'] ?? 0);
    }

    public function has(int $flag): bool
    {
        return ($this->flags() & $flag) !== 0;
    }

    /**
     * The roles of the region: the names, in the config of Robust, of its flags that can be given there.
     *
     * @return list<string>
     */
    public function roles(): array
    {
        return self::flagNames($this->flags());
    }

    /** Whether visitors arrive here when they do not say where (the default region, or the one of the visitors of other grids). */
    public function isDefault(): bool
    {
        return $this->has(self::DEFAULT_REGION | self::DEFAULT_HGREGION);
    }

    public function isFallback(): bool
    {
        return $this->has(self::FALLBACK_REGION);
    }

    /** Whether the region is registered as running. */
    public function isOnline(): bool
    {
        return $this->has(self::REGION_ONLINE);
    }

    /** Whether it is a link to a region of another grid, not a region of this one. */
    public function isHyperlink(): bool
    {
        return $this->has(self::HYPERLINK);
    }

    public function lastSeen(): ?\DateTimeImmutable
    {
        return self::date($this->row['last_seen'] ?? 0);
    }

    /** Its place on the map, in regions of 256 meters. */
    public function x(): int
    {
        return isset($this->row['locX']) ? intdiv((int) $this->row['locX'], self::SIZE) : $this->place()[0];
    }

    public function y(): int
    {
        return isset($this->row['locY']) ? intdiv((int) $this->row['locY'], self::SIZE) : $this->place()[1];
    }

    /** @return array{0:int,1:int} the place its file gives, in regions */
    /** Whether it says where it is (a Location in its file, or its place in the table of the grid). */
    public function hasPlace(): bool
    {
        return isset($this->row['locX']) || trim((string) ($this->local['Location'] ?? '')) !== '';
    }

    private function place(): array
    {
        return array_map('intval', explode(',', (string) ($this->local['Location'] ?? '0,0'))) + [0, 0];
    }

    /** The size in meters, 256 when nothing says it. */
    public function width(): int
    {
        return (int) ($this->row['sizeX'] ?? ($this->local['SizeX'] ?? 0)) ?: self::SIZE;
    }

    public function height(): int
    {
        return (int) ($this->row['sizeY'] ?? ($this->local['SizeY'] ?? ($this->local['SizeX'] ?? 0))) ?:
            self::SIZE;
    }

    public function detail(): array
    {
        $row = $this->row;
        $server = $this->isHyperlink() ? null : self::server((string) ($row['serverURI'] ?? ''));

        return [
            'id' => $this->id(),
            'uuid' => $this->uuid(),
            'name' => $this->name(),
            'slug' => $this->slug(),
            'uri' => $this->uri(),
            // A space after the comma, where a narrow column breaks the line
            'location' => $this->x() . ', ' . $this->y(),
            'x' => $this->x(),
            'y' => $this->y(),
            'size' => $this->width() . 'x' . $this->height(),
            'width' => $this->width(),
            'height' => $this->height(),
            'ip' => $row['serverIP'] ?? null,
            'port' => isset($row['serverPort']) ? (int) $row['serverPort'] : null,
            'serverUri' => $row['serverURI'] ?? null,
            'server' => $server,
            'serverName' => $row['serverName'] ??
                ($this->simulator() !== ''
                    ? Simulator::displayNameOf($this->simulator(), $this->config->find('GridInfoService', 'gridnick'))
                    : $server),
            'handle' => $row['regionHandle'] ?? null,
            'owner' => $this->owner(),
            'ownerName' => $row['ownerName'] ?? null,
            'ownerProfile' => ($row['ownerName'] ?? null) === null
                ? null
                : Avatar::profilePage($this->config, (string) $row['ownerName']),
            'flags' => $this->flags(),
            'roles' => $this->roles(),
            'flagNames' => self::flagNames($this->flags() & ~self::REGION_ONLINE, true),
            'flagLabels' => array_values(self::flagLabels($this->flags())),
            'isDefault' => $this->isDefault(),
            'isFallback' => $this->isFallback(),
            'online' => $this->isOnline(),
            'hyperlink' => $this->isHyperlink(),
            'lastSeen' => ((int) ($row['last_seen'] ?? 0)) ?: null,
            'access' => isset($row['access']) ? (int) $row['access'] : null,
            'mapImage' => $row['regionMapTexture'] ?? null,
            // Its map, else the image of its name (Pictured)
            'picture' => $this->picture(),
            // The people in it, members of the grid and visitors of other grids, never a NPC (null when it is not known)
            'avatars' => $this->present === null ? null : $this->present['members'] + $this->present['visitors'],
            'members' => $this->present['members'] ?? null,
            'visitors' => $this->present['visitors'] ?? null,
            // What it holds, in the database of its simulator (null when it is not known)
            'prims' => $this->content['prims'] ?? null,
            'scripts' => $this->content['scripts'] ?? null,
            'teleport' => $this->teleport(),
            // Its links for both clients: the teleport link a site draws, in a list too
            'links' => $this->tpPlace(),
            'sources' => $this->sources(),
            'simulator' => $this->simulator() ?: null,
            'file' => $this->file() ?: null,
            'internalPort' => $this->internalPort(),
            'type' => $this->type(),
            'local' => $this->in(self::CONFIG),
            'enabled' => $this->in(self::CONFIG) ? $this->isEnabled() : null,
        ];
    }

    /**
     * Change what a region lets change: its roles (`roles`, the flags a region can be given, by name; the ones Robust sets itself,
     * RegionOnline and Hyperlink, are left as they are) and its owner (`owner`, a UUID: the owner of its estate). What its file says
     * (its name, its place, its size) is changed there by its operator: refused. What is left to do is said by reminders().
     *
     * @param array<string,mixed> $values
     * @throws InvalidValue `field-read-only`, `field-unknown`, `flag-unknown`, `owner-unknown`, `estate-shared`
     * @throws ChannelUnavailable when nothing can make the change now
     */
    public function update(array $values): void
    {
        $this->reminders = [];
        foreach (array_keys($values) as $name) {
            if (in_array($name, ['roles', 'owner', 'estate'], true)) {
                continue;
            }
            throw in_array($name, self::FILE_FIELDS, true)
                ? InvalidValue::because('field-read-only', "the $name of a region is the one of its file, changed there by its operator")
                : InvalidValue::because('field-unknown', "a region has no changeable '$name'");
        }
        array_key_exists('roles', $values) && $this->changeRoles($values['roles']);
        array_key_exists('owner', $values) && $this->changeOwner(trim((string) $values['owner']));
        array_key_exists('estate', $values) && $this->changeEstate(trim((string) $values['estate']));
    }

    /**
     * Take it out of its simulator, so that another one can be given it (opensim region add ... --existing): its section removed from
     * its file, the file set aside (`<file>.removed`) when it describes no other region. What it holds stays in the database of its
     * simulator. Refused while its simulator runs: it would keep it, and register it again. What is left to do is said by reminders().
     *
     * @throws ChannelUnavailable when no simulator of this machine describes it
     * @throws InvalidValue while its simulator runs
     */
    public function delete(): void
    {
        $this->reminders = [];
        $file = $this->file();
        $simulator = $this->simulator();
        $action = 'take ' . $this->name() . ' out of its simulator';
        $file !== '' && is_file($file) || throw ChannelUnavailable::for($action, 'no simulator of this machine describes it');
        InstanceConsoleService::running((string) $this->config->file("simulators/$simulator")) &&
            throw InvalidValue::because('invalid-request', "its simulator $simulator runs: stop it first (opensim stop $simulator)");
        $sections = array_keys(ConfigReader::file($file));
        $section = array_values(array_filter($sections, fn(string $name): bool => strcasecmp(trim($name), $this->name()) === 0))[0] ?? null;
        $section !== null || throw ChannelUnavailable::for($action, "$file does not describe it");
        if (count($sections) === 1) {
            $kept = "$file.removed";
            file_exists($kept) && ($kept = "$file.removed-" . date('YmdHis'));
            @rename($file, $kept) || throw ChannelUnavailable::for($action, "$file cannot be set aside");
        } else {
            $ini = IniEditor::load($file);
            $ini->removeSection($section);
            $ini->save($file);
            $kept = $file;
        }
        $grid = $this->robustInstance();
        $this->reminders[] = Notice::of('region-removed', [
            'region' => $this->name(),
            'simulator' => $simulator,
            'file' => $kept,
            'command' => sprintf('opensim region add %s SIMULATOR --name %s --existing', $grid, escapeshellarg($this->name())),
        ]);
    }

    /**
     * Put it in another estate (its number, or its id: `demo.alpha:102`), one of the database of the estates of its simulator: by the
     * console of its simulator when it runs (`estate link region`, at once), else in the map of the estates, which it reads when it
     * starts.
     *
     * @throws InvalidValue for an estate its simulator does not have
     * @throws ChannelUnavailable
     */
    private function changeEstate(string $id): void
    {
        $simulator = $this->simulator();
        $action = 'change the estate of ' . $this->name();
        $simulator !== '' || throw ChannelUnavailable::for($action, 'its simulator is not on this machine');
        $number = (string) (str_contains($id, ':') ? substr($id, (int) strrpos($id, ':') + 1) : $id);
        $estate = ctype_digit($number) ? Estate::find($this->config, $number) : null;
        // The estates of the database its simulator reads
        $estate !== null && ($estate->simulator() === null || $estate->simulator() === $simulator) ||
            throw InvalidValue::because('invalid-request', "the simulator of {$this->name()} has no estate '$id'");
        if (!InstanceConsoleService::send($simulator, "estate link region {$estate->number()} {$this->uuid()}")) {
            InstanceConsoleService::running((string) $this->config->file("simulators/$simulator")) &&
                throw ChannelUnavailable::for($action, "the simulator $simulator runs and its console cannot be reached");
            $pdo = self::connect($this->config, Database::Estate, $estate->simulator() ?? $simulator, $action);
            $pdo->prepareAndExecute('DELETE FROM estate_map WHERE LOWER(RegionID) = :region', ['region' => (string) $this->uuid()]);
            $pdo->insert('estate_map', ['RegionID' => (string) $this->uuid(), 'EstateID' => $estate->number()]);
        }
    }

    /** The roles and the owner are changed in the databases of the grid when no console can (update()). */
    public function channels(): array
    {
        return Connections::pdo($this->config, 'GridService') === null ? [] : ['database'];
    }

    /** @return list<array{code:string,params:array<string,string|int>,detail:string}> what is left to do after the last change (Text\Notice), none when nothing is */
    public function reminders(): array
    {
        return $this->reminders;
    }

    /**
     * Give a region these roles and only them: through the console of Robust (`set region flags`, which writes the regions table),
     * else in the regions table as it does. The roles of a place of the grid are also kept in the config of Robust (GRID_ROLES), a
     * role taken away taken from there too: Robust gives the region the ones it says each time the region registers.
     *
     * @param mixed $roles names, a list or separated by commas
     */
    private function changeRoles(mixed $roles): void
    {
        $names = is_array($roles) ? $roles : preg_split('/[\s,]+/', (string) $roles, -1, PREG_SPLIT_NO_EMPTY);
        $wanted = 0;
        foreach ($names as $name) {
            $flag = self::flagValue((string) $name);
            $flag !== 0 || throw InvalidValue::because('flag-unknown', "'$name' is not a flag of a region: " . implode(', ', self::NAMES));
            $wanted |= $flag;
        }
        $current = $this->flags() & self::ROLES;
        $wanted &= self::ROLES;
        $add = $wanted & ~$current;
        $remove = $current & ~$wanted;
        if ($add === 0 && $remove === 0) {
            return;
        }
        $this->isHyperlink() && throw InvalidValue::because('invalid-request', 'a link to a region of another grid has the flags of its grid');
        $changes = implode(',', [
            ...array_map(static fn(string $name): string => "+$name", self::flagNames($add)),
            ...array_map(static fn(string $name): string => "-$name", self::flagNames($remove)),
        ]);
        $robust = $this->robustInstance();
        $sent = $robust !== '' && InstanceConsoleService::send($robust, sprintf('set region flags "%s" %s', $this->name(), $changes));
        if (!$sent) {
            self::connect($this->config, 'GridService', null, 'change the flags of ' . $this->name())->prepareAndExecute(
                'UPDATE regions SET flags = (flags | :add) & ~:remove WHERE LOWER(uuid) = :uuid',
                ['add' => $add, 'remove' => $remove, 'uuid' => (string) $this->uuid()],
            );
        }
        $this->keepRoles($add, $remove);
    }

    /** The roles of a place of the grid given, and every role taken away, in the Region_<Name> key of the config of Robust. */
    private function keepRoles(int $add, int $remove): void
    {
        $file = $this->config->file('Robust');
        $key = self::configKey($this->name());
        if ($file === null) {
            ($add & self::GRID_ROLES) === 0 ||
                ($this->reminders[] = Notice::of('robust-config-elsewhere', [
                    'section' => 'GridService',
                    'line' => sprintf('%s = "%s"', $key, implode(', ', self::flagNames($add & self::GRID_ROLES))),
                ]));

            return;
        }
        $ini = IniEditor::load($file);
        $before = array_values(array_filter(array_map('trim', explode(',', trim((string) $ini->get('GridService', $key), " \t\"")))));
        $taken = self::flagNames($remove);
        $after = array_values(array_filter($before, static fn(string $flag): bool => !in_array(ltrim($flag, '+-'), $taken, true)));
        foreach (self::flagNames($add & self::GRID_ROLES) as $role) {
            in_array($role, $after, true) || ($after[] = $role);
        }
        if ($after === $before) {
            return;
        }
        // The config of Robust belongs to the user of the grid: what cannot be written here is said, the console did the rest
        if (!is_writable($file)) {
            $restart = 'opensim restart ' . $this->robustInstance();
            $this->reminders[] = $after === []
                ? Notice::of('robust-config-remove', ['file' => $file, 'section' => 'GridService', 'key' => $key, 'restart' => $restart])
                : Notice::of('robust-config-line', [
                    'file' => $file,
                    'section' => 'GridService',
                    'line' => sprintf('%s = "%s"', $key, implode(', ', $after)),
                    'restart' => $restart,
                ]);

            return;
        }
        $after === [] ? $ini->remove('GridService', $key) : $ini->set('GridService', $key, '"' . implode(', ', $after) . '"', 'Region_');
        $ini->save($file);
        $this->reminders[] = Notice::of('robust-restart-roles', ['key' => $key, 'restart' => 'opensim restart ' . $this->robustInstance()]);
    }

    /** The instance of the Robust of the grid: the nick of its folder on this machine (Grid::robustInstance()), else the one it says. */
    private function robustInstance(): string
    {
        $file = $this->config->file('Robust');

        return AbstractController::cleanName(
            $file !== null ? basename(dirname($file)) : (string) $this->config->find('GridInfoService', 'gridnick'),
        );
    }

    /**
     * Give a region another owner: the owner of its estate, through the console of its simulator (`estate set owner`, which the
     * simulators of the estate reload at once), else in the database of the estate when the simulator is stopped (it reads it when it
     * starts; a running one would write back what it holds). The regions table of the grid is changed too, so its list follows at
     * once, as the region would say when it registers again. Refused for an estate that has other regions: they would change owner.
     */
    private function changeOwner(string $owner): void
    {
        Uuid::isValid($owner) || throw InvalidValue::because('invalid-request', "the owner is the UUID of an avatar, not '$owner'");
        $owner = strtolower($owner);
        if ($owner === $this->owner()) {
            return;
        }
        Avatar::find($this->config, $owner) ?? throw InvalidValue::because('owner-unknown', "the grid has no avatar $owner");
        $simulator = $this->simulator();
        $action = 'change the owner of ' . $this->name();
        $simulator !== '' || throw ChannelUnavailable::for($action, 'its simulator is not on this machine');
        $estate = Estate::all($this->config, ['filters' => ['region' => (string) $this->uuid()]])->items()[0] ??
            throw ChannelUnavailable::for($action, 'no estate of this machine holds it');
        count($estate->regions()) > 1 &&
            throw InvalidValue::because(
                'estate-shared',
                sprintf('the owner of %s is the one of its estate %s, which has %d regions: they would all change owner', $this->name(), $estate->name(), count($estate->regions())),
            );
        if (!InstanceConsoleService::send($simulator, "estate set owner {$estate->number()} $owner")) {
            InstanceConsoleService::running((string) $this->config->file("simulators/$simulator")) &&
                throw ChannelUnavailable::for($action, "the simulator $simulator runs and its console cannot be reached");
            self::connect($this->config, Database::Estate, $estate->simulator() ?? $simulator, $action)->prepareAndExecute(
                'UPDATE estate_settings SET EstateOwner = :owner WHERE EstateID = :id',
                ['owner' => $owner, 'id' => $estate->number()],
            );
        }
        self::connect($this->config, 'GridService', null, $action)->prepareAndExecute(
            'UPDATE regions SET owner_uuid = :owner WHERE LOWER(uuid) = :uuid',
            ['owner' => $owner, 'uuid' => (string) $this->uuid()],
        );
    }

    /** A region from its file in the regions folder of a simulator. */
    public static function fromConfig(
        GridConfig $config,
        string $simulator,
        string $file,
        string $name,
        array $values,
        bool $enabled,
    ): static {
        return (new static($config, []))->withConfig(
            ['name' => $name, 'simulator' => $simulator, 'file' => $file, 'enabled' => $enabled] + $values,
        );
    }

    /** A region from a row of the search tables. */
    public static function fromSearch(GridConfig $config, array $row): static
    {
        return (new static($config, []))->withSearch($row);
    }

    /**
     * The same region, with what its config says of it (see fromConfig()).
     *
     * @param array<string,mixed> $local
     */
    public function withConfig(array $local): static
    {
        $region = clone $this;
        $region->local = $local;

        return $region;
    }

    /** The same region, with its row of the search tables (its columns by their name in lower case). */
    public function withSearch(array $row): static
    {
        $region = clone $this;
        $region->indexed = array_change_key_case($row);

        return $region;
    }

    /**
     * The table of the search that holds the regions it knows: `regions`, unless the database is shared with Robust, whose `regions`
     * is another table (the search then keeps its own in `regionsregister`).
     */
    public static function searchTable(OSPDO $pdo): string
    {
        $robust = false;
        try {
            $robust = $pdo->query('SELECT uuid FROM regions LIMIT 1') !== false;
        } catch (\Throwable) {
        }

        return $pdo->table_exists('regions') && !$robust ? 'regions' : 'regionsregister';
    }

    /**
     * A region as the search engine knows it, null when the search has not got it or cannot be read. The search has its own
     * database (see Database::Search), which is not the grid's.
     */
    public static function inSearch(GridConfig $config, string $uuid): ?static
    {
        $pdo = Connections::pdo($config, Database::Search);
        if ($pdo === null) {
            return null;
        }
        $rows = $pdo->get_results(
            'SELECT * FROM ' . self::searchTable($pdo) . ' WHERE LOWER(regionUUID) = :id',
            ['id' => strtolower($uuid)],
            \PDO::FETCH_ASSOC,
        );

        return isset($rows[0]) ? static::fromSearch($config, $rows[0]) : null;
    }

    /**
     * The regions the files of a folder describe (a region folder of a simulator): one file each, named after the region, the section
     * of the file being its name. Those that end in .ini.disabled are the disabled ones.
     *
     * @return list<static> by name
     */
    public static function inDirectory(string $regionsDir, ?GridConfig $config = null, string $simulator = ''): array
    {
        $regions = [];
        $files = array_merge(glob("$regionsDir/*.ini") ?: [], glob("$regionsDir/*.ini" . self::DISABLED) ?: []);
        sort($files);
        foreach ($files as $file) {
            foreach (static::inFile($file, $config, $simulator) as $region) {
                $regions[$region->name()] = $region;
            }
        }
        ksort($regions);

        return array_values($regions);
    }

    /**
     * The regions one file describes (usually one).
     *
     * @return list<static>
     */
    public static function inFile(string $file, ?GridConfig $config = null, string $simulator = ''): array
    {
        $config ??= new GridConfig();
        $regions = [];
        foreach (ConfigReader::parse(GridFileService::read($file)) as $name => $values) {
            $name = trim((string) $name);
            $regions[] = static::fromConfig(
                $config,
                $simulator,
                $file,
                $name,
                $values,
                !str_ends_with($file, self::DISABLED),
            );
        }

        return $regions;
    }

    /**
     * The regions described by the files of the simulators of the grid that are on this machine, the ones its Robust does not know
     * included (never started, or failing).
     *
     * @param ?string $simulator only the ones of this simulator
     * @return list<static>
     */
    public static function configured(GridConfig $config, ?string $simulator = null): array
    {
        $regions = [];
        foreach ($config->tree()['simulators'] ?? [] as $name => $sections) {
            $dir = rtrim((string) ($sections['Startup']['regionload_regionsdir'] ?? ''), '/');
            if ($dir === '' || ($simulator !== null && $simulator !== '' && (string) $name !== $simulator)) {
                continue;
            }
            array_push($regions, ...static::inDirectory($dir, $config, (string) $name));
        }

        return $regions;
    }

    /**
     * A region by its key: its UUID, or the simulator and the name of one that has none yet. The grid's, with what the config says of
     * it; else the one only the config knows.
     */
    public static function locate(GridConfig $config, string $key): ?static
    {
        $configured = null;
        foreach (static::configured($config) as $region) {
            if (strcasecmp($region->id(), $key) === 0) {
                $configured = $region;
                break;
            }
        }
        $uuid = $configured?->uuid() ?? $key;
        $registered = null;
        if (Uuid::isValid($uuid)) {
            try {
                $registered = static::find($config, $uuid);
            } catch (ChannelUnavailable) {
                $registered = null;
            }
        }

        return $registered !== null && $configured !== null
            ? $registered->withConfig($configured->local)
            : $registered ?? $configured;
    }

    /**
     * The regions of the grid with what the config says of them, then the ones only the config knows. However many there are, a page
     * asks for its own. Options as all()'s, and `simulator` (only the regions its files describe). When the grid cannot be read,
     * only what is configured here is known and the collection says why (problem()).
     *
     * @param array{search?:string,sort?:string,filters?:array<string,string>,page?:int,perPage?:int,simulator?:string} $options
     */
    public static function merged(GridConfig $config, array $options = []): Collection
    {
        $simulator = (string) ($options['simulator'] ?? '');
        $local = static::configured($config, $simulator !== '' ? $simulator : null);
        $byUuid = [];
        foreach ($local as $region) {
            $region->uuid() === null || ($byUuid[$region->uuid()] = $region);
        }
        $perPage = max(1, (int) ($options['perPage'] ?? 25));
        $page = max(1, (int) ($options['page'] ?? 1));
        $filters = (array) ($options['filters'] ?? []);
        $search = (string) ($options['search'] ?? '');
        $request = [
            'search' => $search,
            'sort' => (string) ($options['sort'] ?? 'name'),
            'filters' => $filters,
            'page' => $page,
            'perPage' => $perPage,
        ];
        if ($simulator !== '') {
            $request['uuids'] = array_keys($byUuid);
        }

        $registered = [];
        $total = 0;
        $problem = null;
        $known = [];
        $meta = [];
        try {
            $list = static::all($config, $request);
            $registered = $list->items();
            $total = $list->total();
            $known = array_flip(static::known($config, array_keys($byUuid)));
            $meta = [
                'sort' => $list->sort(),
                'columns' => $list->columns(),
                'filters' => $list->filters(),
                'applied' => $list->applied(),
                'available' => $list->available(),
            ];
        } catch (ChannelUnavailable $e) {
            $problem = $e->getMessage();
        }

        $unknown = array_values(
            array_filter(
                $local,
                static fn(self $region): bool => ($region->uuid() === null || !isset($known[$region->uuid()])) &&
                    $region->matches($search, $filters),
            ),
        );
        usort($unknown, static fn(self $a, self $b): int => strcasecmp($a->name(), $b->name()));

        $items = array_map(
            static fn(self $region): self => isset($byUuid[$region->uuid()])
                ? $region->withConfig($byUuid[$region->uuid()]->local)
                : $region,
            $registered,
        );
        $take = $perPage - count($items);
        if ($take > 0) {
            array_push($items, ...array_slice($unknown, max(0, ($page - 1) * $perPage - $total), $take));
        }

        return new Collection(
            $items,
            [
                'total' => $total + count($unknown),
                'page' => $page,
                'perPage' => $perPage,
                'search' => trim($search),
                'problem' => $problem,
            ] + $meta,
        );
    }

    /**
     * Whether a region that only the config knows is in a search and the filters: its name has the words, and a filter on what only a
     * registered region has (its flags) keeps it when it asks for "no".
     *
     * @param array<string,mixed> $filters
     */
    private function matches(string $search, array $filters): bool
    {
        foreach (preg_split('/\s+/', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (stripos($this->name(), $word) === false) {
                return false;
            }
        }
        foreach ($filters as $name => $filter) {
            $asked = trim((string) $filter);
            $kept = match ($name) {
                // What only the grid knows of a region: its owner
                'owner', 'flags' => $asked === '',
                // A region only the config knows is not running in the grid
                'status' => $asked !== 'online',
                // What only the grid knows of a region: the address of its simulator
                'simulator' => $asked === '',
                'type' => $asked === '' || strcasecmp((string) $this->type(), $asked) === 0,
                default => $asked !== 'yes',
            };
            if (!$kept) {
                return false;
            }
        }

        return true;
    }

    /** The estate it is in, null when none is known (no estate database can be reached, or none holds it). */
    public function estate(): ?Estate
    {
        $uuid = $this->uuid();
        if ($uuid === null) {
            return null;
        }
        try {
            return Estate::all($this->config, ['filters' => ['region' => $uuid]])->first();
        } catch (ChannelUnavailable) {
            return null;
        }
    }

    /** Whether the simulator loads it: its file ends in .ini. A region the config does not know is not one this machine disables. */
    public function isEnabled(): bool
    {
        return (bool) ($this->local['enabled'] ?? true);
    }

    /**
     * Have its simulator load it at its next start.
     *
     * @throws ChannelUnavailable when the config does not know it, or its file cannot be renamed
     */
    public function enable(): bool
    {
        $file = $this->file();
        if ($file === '') {
            throw ChannelUnavailable::for('enable ' . $this->name(), 'no file of a simulator describes it');
        }
        if (!str_ends_with($file, self::DISABLED)) {
            return true;
        }
        $enabled = substr($file, 0, -strlen(self::DISABLED));
        self::canRename($file, 'enable ' . $this->name());
        if (is_file($enabled) || !@rename($file, $enabled)) {
            throw ChannelUnavailable::for('enable ' . $this->name(), "$file cannot be renamed");
        }
        $this->local['file'] = $enabled;
        $this->local['enabled'] = true;

        return true;
    }

    /**
     * Refused before anything changes when the file of a region cannot be renamed by this process (its folder belongs to the user of
     * the grid; a web server reads it only).
     *
     * @throws InvalidValue `config-not-writable`
     */
    private static function canRename(string $file, string $action): void
    {
        is_writable(dirname($file)) ||
            throw InvalidValue::because(
                'config-not-writable',
                sprintf('cannot %s: this process cannot write in the folder %s, where the file %s is renamed', $action, dirname($file), basename($file)),
            );
    }

    /**
     * Stop its simulator from loading it at its next start. Its file keeps its description, and its UUID.
     *
     * @throws ChannelUnavailable when the config does not know it, or its file cannot be renamed
     */
    public function disable(): void
    {
        $file = $this->file();
        if ($file === '') {
            throw ChannelUnavailable::for('disable ' . $this->name(), 'no file of a simulator describes it');
        }
        if (str_ends_with($file, self::DISABLED)) {
            return;
        }
        self::canRename($file, 'disable ' . $this->name());
        if (!@rename($file, $file . self::DISABLED)) {
            throw ChannelUnavailable::for('disable ' . $this->name(), "$file cannot be renamed");
        }
        $this->local['file'] = $file . self::DISABLED;
        $this->local['enabled'] = false;
    }

    /**
     * The regions of the grid. A link to a region of another grid is not one of them unless asked.
     *
     * Options: `search` (words of the name), `sort` ("name", "lastSeen desc"...), `filters` (`online`, `default`, `fallback`,
     * `hyperlink`: yes or no; `hyperlink` is no unless given), `uuids` (only these regions), `page` and `perPage`.
     *
     * @throws ChannelUnavailable when the database of the grid service cannot be reached
     */
    public static function all(GridConfig $config, array $options = [], ?Environment $environment = null): Collection
    {
        self::listing()->check($options);
        $pdo = self::connect($config, 'GridService', null, 'read the regions');
        $silent = self::silent($pdo, $environment);
        [$sortName, $direction] = array_pad(
            preg_split('/\s+/', trim((string) ($options['sort'] ?? 'name'))) ?: [],
            2,
            'asc',
        );
        if (!isset(self::SORTS[$sortName]) && !isset(self::SORTS_OF_DETAIL[$sortName])) {
            [$sortName, $direction] = ['name', 'asc'];
        }
        $direction = strtolower((string) $direction) === 'desc' ? 'desc' : 'asc';

        $where = [];
        $params = [];
        $words = preg_split('/\s+/', trim((string) ($options['search'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($words as $i => $word) {
            $where[] = "r.regionName LIKE :w$i ESCAPE '!'";
            $params["w$i"] = self::contains($word);
        }
        if (isset($options['uuids'])) {
            $uuids = array_values(
                array_unique(array_map('strtolower', array_map('strval', (array) $options['uuids']))),
            );
            foreach ($uuids as $i => $uuid) {
                $params["u$i"] = $uuid;
            }
            $where[] =
                $uuids === []
                    ? '0 = 1'
                    : 'LOWER(r.uuid) IN (' .
                        implode(', ', array_map(static fn(int $i): string => ":u$i", array_keys($uuids))) .
                        ')';
        }
        $asked = (array) ($options['filters'] ?? []);
        $applied = [];
        // The conditions of the filters a list is counted by (counts()), by filter then value
        $counted = ['status' => self::statusConditions($pdo, $silent)];
        // Online or offline: the flag RegionOnline, as isOnline() reads it, and its simulator answering when it was asked
        $status = (string) ($asked['status'] ?? '');
        $filtered = [];
        if ($status !== '') {
            $filtered['status'] = $counted['status'][$status];
            $applied['status'] = $status;
        }
        // Its size, the standard one when the table does not say it (width())
        $size = trim((string) ($asked['size'] ?? ''));
        if ($size !== '') {
            $filtered['size'] = self::sizeCondition($size);
            $applied['size'] = $size;
        }
        // The regions that have any of the flags asked (DefaultRegion,DefaultHGRegion); the links to other grids only when asked
        $flags = self::listing()->asked('flags', $asked['flags'] ?? '');
        $mask = array_sum(array_map(static fn(string $name): int => self::flagValue($name), $flags));
        if ($flags !== []) {
            $where[] = "(r.flags & $mask) <> 0";
            $applied['flags'] = implode(',', $flags);
        }
        ($mask & self::HYPERLINK) !== 0 || ($where[] = '(r.flags & ' . self::HYPERLINK . ') = 0');
        $owner = strtolower(trim((string) ($asked['owner'] ?? '')));
        if ($owner !== '') {
            $where[] = 'LOWER(r.owner_uuid) = :owner';
            $params['owner'] = $owner;
            $applied['owner'] = $owner;
        }
        // Its type, as the files of the regions here say it
        $types = [];
        foreach (static::configured($config) as $local) {
            $local->type() === null || $local->uuid() === null || ($types[strtolower($local->uuid())] = $local->type());
        }
        $type = trim((string) ($asked['type'] ?? ''));
        if ($type !== '') {
            $typed = array_keys(array_filter($types, static fn(string $of): bool => strcasecmp($of, $type) === 0));
            foreach ($typed as $i => $uuid) {
                $params["t$i"] = $uuid;
            }
            $where[] = $typed === [] ? '0 = 1' : 'LOWER(r.uuid) IN (' . implode(', ', array_map(static fn(int $i): string => ":t$i", array_keys($typed))) . ')';
            $applied['type'] = $type;
        }
        // The simulators asked, by the address the grid has of them (host:port of serverURI): the regions of any of them
        $servers = self::servers($config, $pdo);
        $simulators = self::listing()->asked('simulator', $asked['simulator'] ?? '');
        if ($simulators !== []) {
            $uris = array_merge(...array_map(static fn(string $id): array => $servers[$id]['uris'] ?? [], $simulators));
            foreach ($uris as $i => $uri) {
                $params["s$i"] = $uri;
            }
            $where[] = $uris === []
                ? '0 = 1'
                : 'r.serverURI IN (' . implode(', ', array_map(static fn(int $i): string => ":s$i", array_keys($uris))) . ')';
            $applied['simulator'] = implode(',', $simulators);
        }
        $clause = ($where === [] && $filtered === []) ? '' : ' WHERE ' . implode(' AND ', [...$where, ...array_values($filtered)]);

        $total = (int) $pdo->get_var("SELECT COUNT(*) FROM regions r$clause", $params);
        // The sizes the regions of the grid have, smallest first: the values of the size filter that give something
        $sizes = [];
        foreach ($pdo->get_results('SELECT DISTINCT ' . self::SIZE_X . ' AS w, ' . self::SIZE_Y . ' AS h FROM regions r WHERE (r.flags & ' . self::HYPERLINK . ') = 0', [], \PDO::FETCH_ASSOC) as $row) {
            $sizes[(int) $row['w'] . 'x' . (int) $row['h']] = (int) $row['w'] * (int) $row['h'];
        }
        uksort($sizes, static fn(string $a, string $b): int => [$sizes[$a], $a] <=> [$sizes[$b], $b]);
        $counted['size'] = array_combine(array_keys($sizes), array_map(self::sizeCondition(...), array_keys($sizes)));
        $counts = self::counts($pdo, $where, $filtered, $counted, $params);
        // A sort on what the table does not hold orders all of them before a page is taken
        $ofDetail = self::SORTS_OF_DETAIL[$sortName] ?? null;
        $order =
            implode(
                ', ',
                array_map(static fn(string $e): string => $e . ' ' . strtoupper($direction), self::SORTS[$ofDetail === null ? $sortName : 'name']),
            ) . ', r.uuid';
        $sql = 'SELECT ' . self::COLUMNS . " FROM regions r$clause ORDER BY $order";
        $perPage = max(0, (int) ($options['perPage'] ?? 0));
        $page = max(1, (int) ($options['page'] ?? 1));
        if ($perPage > 0 && $ofDetail === null) {
            $sql .= ' LIMIT ' . $perPage . ' OFFSET ' . ($page - 1) * $perPage;
        }
        $rows = self::withServerNames(self::withOwnerNames($config, self::offline($pdo->get_results($sql, $params, \PDO::FETCH_ASSOC), $silent)), $servers);
        $regions = self::withFiles($config, array_map(static fn(array $row): self => new self($config, $row), $rows));
        if ($ofDetail !== null) {
            $regions = self::sortedBy($regions, $ofDetail, $direction);
            $perPage > 0 && ($regions = array_slice($regions, ($page - 1) * $perPage, $perPage));
        }

        return new Collection($regions, [
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
            'sort' => "$sortName $direction",
            'search' => trim((string) ($options['search'] ?? '')),
            'columns' => self::columns(),
            'filters' => self::listing()->filterValues(),
            'counts' => $counts,
            // The flags the regions of the grid have now: the values of the filter that give something
            'available' => [
                'type' => array_map(static fn(string $type): array => ['value' => $type, 'label' => $type], self::distinct($types)),
                'owner' => self::owners($config, $pdo),
                'size' => array_map(static fn(string $size): array => ['value' => $size, 'label' => $size], array_keys($sizes)),
                'simulator' => array_values(
                    array_map(static fn(array $server): array => ['value' => $server['id'], 'label' => $server['label']], $servers),
                ),
                'flags' => array_keys(
                    array_intersect_key(
                        self::shownFlagKeys(),
                        array_flip(
                            self::flagNames(
                                array_reduce(
                                    $pdo->get_results('SELECT DISTINCT flags FROM regions', [], \PDO::FETCH_COLUMN),
                                    static fn(int $all, mixed $flags): int => $all | (int) $flags,
                                    0,
                                ),
                                true,
                            ),
                        ),
                    ),
                ),
            ],
            'applied' => $applied,
        ]);
    }

    /**
     * The regions in the order of an attribute of their detail, the ones without it last whatever the direction, then by name.
     *
     * @param list<self> $regions
     * @return list<self>
     */
    private static function sortedBy(array $regions, string $attribute, string $direction): array
    {
        $rows = array_map(static fn(self $region): array => [$region, $region->detail()[$attribute] ?? null, $region->name()], $regions);
        usort($rows, static function (array $a, array $b) use ($direction): int {
            if (($a[1] === null || $a[1] === '') !== ($b[1] === null || $b[1] === '')) {
                return $a[1] === null || $a[1] === '' ? 1 : -1;
            }
            $order = is_string($a[1]) ? strnatcasecmp((string) $a[1], (string) $b[1]) : $a[1] <=> $b[1];

            return ($direction === 'desc' ? -$order : $order) ?: strnatcasecmp($a[2], $b[2]);
        });

        return array_column($rows, 0);
    }

    /**
     * The values of a list once each, however written, in their natural order.
     *
     * @param array<string> $values
     * @return list<string>
     */
    private static function distinct(array $values): array
    {
        $once = [];
        foreach ($values as $value) {
            $once[strtolower($value)] ??= $value;
        }
        usort($once, strnatcasecmp(...));

        return $once;
    }

    /**
     * The owners of the regions of the grid, the values of the owner filter that give something: by their name, else their UUID.
     *
     * @return list<array{value:string,label:string}>
     */
    private static function owners(GridConfig $config, OSPDO $pdo): array
    {
        $rows = array_map(
            static fn(mixed $id): array => ['owner_uuid' => strtolower((string) $id)],
            $pdo->get_results('SELECT DISTINCT owner_uuid FROM regions r WHERE (r.flags & ' . self::HYPERLINK . ') = 0 AND owner_uuid IS NOT NULL AND owner_uuid NOT IN (\'\', :zero)', ['zero' => Uuid::NULL_KEYS[0]], \PDO::FETCH_COLUMN),
        );
        $owners = array_map(static fn(array $row): array => ['value' => $row['owner_uuid'], 'label' => $row['ownerName'] ?? $row['owner_uuid']], self::withOwnerNames($config, $rows));
        usort($owners, static fn(array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));

        return array_values(array_unique($owners, SORT_REGULAR));
    }

    /**
     * @param list<string> $silent the addresses of the simulators that do not answer (silent())
     * @return array{online:string,offline:string} the condition of each status: the flag RegionOnline, its simulator answering
     */
    private static function statusConditions(\PDO $pdo, array $silent = []): array
    {
        $online = '(r.flags & ' . self::REGION_ONLINE . ') <> 0';
        if ($silent !== []) {
            $online .= ' AND r.serverURI NOT IN (' . implode(', ', array_map(static fn(string $uri): string => (string) $pdo->quote($uri), $silent)) . ')';
        }

        return ['online' => $online, 'offline' => "NOT ($online)"];
    }

    /**
     * The addresses of the simulators the grid says have regions online and that do not answer: stopped without saying it. None
     * when there is no environment to ask them from.
     *
     * @return list<string>
     */
    private static function silent(\PDO $pdo, ?Environment $environment): array
    {
        if ($environment === null) {
            return [];
        }
        $uris = array_values(array_filter(array_map('strval', $pdo->query(
            'SELECT DISTINCT serverURI FROM regions WHERE (flags & ' . self::REGION_ONLINE . ') <> 0 AND (flags & ' . self::HYPERLINK . ') = 0',
        )->fetchAll(\PDO::FETCH_COLUMN))));

        return array_keys(array_filter(Simulator::answering($environment, $uris), static fn(bool $answers): bool => !$answers));
    }

    /**
     * The rows with the flag RegionOnline taken off where their simulator does not answer.
     *
     * @param list<array<string,mixed>> $rows
     * @param list<string> $silent
     * @return list<array<string,mixed>>
     */
    private static function offline(array $rows, array $silent): array
    {
        if ($silent === []) {
            return $rows;
        }

        return array_map(static function (array $row) use ($silent): array {
            in_array((string) ($row['serverURI'] ?? ''), $silent, true) && ($row['flags'] = (int) ($row['flags'] ?? 0) & ~self::REGION_ONLINE);

            return $row;
        }, $rows);
    }

    /**
     * The condition of a size, width x height (256x256), the standard one when the table does not say it.
     *
     * @throws InvalidValue for what is not a size (`filter-value-unknown`)
     */
    private static function sizeCondition(string $size): string
    {
        preg_match('/^(\d{1,6})x(\d{1,6})$/', $size, $m) === 1 ||
            throw InvalidValue::because('filter-value-unknown', "'$size' is not a size of a region: width x height in meters, like 256x256");

        return '(' . self::SIZE_X . ' = ' . (int) $m[1] . ' AND ' . self::SIZE_Y . ' = ' . (int) $m[2] . ')';
    }

    /**
     * How many regions each value of a filter gives, with the search and the other filters asked, not its own: one query.
     *
     * @param list<string> $where the conditions of the list that are not a filter counted
     * @param array<string,string> $filtered the condition of each filter asked, by its name
     * @param array<string,array<string,string>> $counted the condition of each value, by filter
     * @param array<string,mixed> $params
     * @return array<string,array<string,int>>
     */
    private static function counts(OSPDO $pdo, array $where, array $filtered, array $counted, array $params): array
    {
        $sums = [];
        $keys = [];
        foreach ($counted as $name => $values) {
            $others = array_values(array_diff_key($filtered, [$name => 1]));
            foreach ($values as $value => $condition) {
                $sums[] = 'SUM(CASE WHEN ' . implode(' AND ', [$condition, ...$others]) . ' THEN 1 ELSE 0 END) AS c' . count($keys);
                $keys[] = [$name, (string) $value];
            }
        }
        if ($sums === []) {
            return [];
        }
        $row = $pdo->get_results('SELECT ' . implode(', ', $sums) . ' FROM regions r' . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where)), $params, \PDO::FETCH_NUM)[0] ?? [];
        $counts = [];
        foreach ($keys as $i => [$name, $value]) {
            $counts[$name][$value] = (int) ($row[$i] ?? 0);
        }

        return $counts;
    }

    /**
     * The regions of the grid with what their files say, for the ones on this machine: their simulator, whether they are enabled.
     *
     * @param list<self> $regions
     * @return list<self>
     */
    private static function withFiles(GridConfig $config, array $regions): array
    {
        $files = [];
        foreach (static::configured($config) as $local) {
            $local->uuid() === null || ($files[$local->uuid()] ??= $local->local);
        }
        foreach ($regions as $region) {
            isset($files[(string) $region->uuid()]) && ($region->local = $files[(string) $region->uuid()]);
        }
        // Who is in each, read once for them
        $here = Stats::presence(static fn(string $service): ?OSPDO => Connections::pdo($config, $service));
        foreach ($here === null ? [] : $regions as $region) {
            $region->present = $here[strtolower((string) $region->uuid())] ?? ['members' => 0, 'visitors' => 0];
        }
        // What each holds, read once for them in the databases of the simulators
        $content = \W4OS\Engine\Data\Stats::content(Parcel::simulatorDatabases($config));
        foreach ($content === [] ? [] : $regions as $region) {
            $region->content = $content[strtolower((string) $region->uuid())] ?? ['prims' => 0, 'scripts' => 0];
        }

        return $regions;
    }

    /** The simulator an address of the regions table is (http://host:port/): host:port, null for none. */
    public static function server(string $uri): ?string
    {
        $parts = parse_url(trim($uri));
        $host = (string) ($parts['host'] ?? '');

        return $host === '' || !isset($parts['port']) ? null : "$host:{$parts['port']}";
    }

    /**
     * The simulators of the regions of the grid, by the address it has of them (host:port, `server`), each with the addresses of the
     * table that are it and its name: the one of its files on this machine, else its address. The links to other grids left out.
     *
     * @return array<string,array{id:string,label:string,uris:list<string>}> by id, in the order of their names
     */
    private static function servers(GridConfig $config, OSPDO $pdo): array
    {
        $here = [];
        $nick = $config->find('GridInfoService', 'gridnick');
        foreach (static::configured($config) as $region) {
            $region->uuid() === null ||
                $region->simulator() === '' ||
                ($here[$region->uuid()] = Simulator::displayNameOf($region->simulator(), $nick));
        }
        $servers = [];
        $rows = $pdo->get_results(
            'SELECT uuid, serverURI FROM regions WHERE (flags & ' . self::HYPERLINK . ') = 0',
            [],
            \PDO::FETCH_ASSOC,
        );
        foreach ($rows as $row) {
            $uri = (string) ($row['serverURI'] ?? '');
            $id = self::server($uri);
            if ($id === null) {
                continue;
            }
            $servers[$id] ??= ['id' => $id, 'label' => $id, 'uris' => []];
            in_array($uri, $servers[$id]['uris'], true) || ($servers[$id]['uris'][] = $uri);
            $name = $here[strtolower((string) $row['uuid'])] ?? '';
            $name === '' || ($servers[$id]['label'] = $name);
        }
        uasort($servers, static fn(array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));

        return $servers;
    }

    /**
     * The simulators the grid has regions of that no simulator of this machine runs (a region of another machine registered with its
     * Robust): their address (host:port) and whether one of their regions is online. The links to other grids left out.
     *
     * @return list<array{id:string,uri:string,online:bool,regions:int,area:int,uuids:list<string>,names:list<string>}> in the order of their addresses, with their regions
     * @throws ChannelUnavailable when the database of the grid service cannot be reached
     */
    public static function elsewhere(GridConfig $config): array
    {
        $pdo = self::connect($config, 'GridService', null, 'read the regions');
        $servers = array_filter(self::servers($config, $pdo), static fn(array $server): bool => $server['label'] === $server['id']);
        $online = [];
        $sizes = [];
        $uuids = [];
        $names = [];
        $uris = [];
        foreach ($pdo->get_results('SELECT uuid, regionName, serverURI, flags, sizeX, sizeY FROM regions WHERE (flags & ' . self::HYPERLINK . ') = 0', [], \PDO::FETCH_ASSOC) as $row) {
            $id = self::server((string) ($row['serverURI'] ?? ''));
            if ($id === null) {
                continue;
            }
            $online[$id] = ($online[$id] ?? false) || ((int) ($row['flags'] ?? 0) & self::REGION_ONLINE) !== 0;
            $uuids[$id][] = strtolower((string) $row['uuid']);
            $names[$id][] = (string) ($row['regionName'] ?? '');
            $uris[$id] ??= (string) $row['serverURI'];
            // A size the table does not say is the one of a region, 256 meters
            $sizes[$id][] = ((int) ($row['sizeX'] ?? 0) ?: self::SIZE) * ((int) ($row['sizeY'] ?? 0) ?: self::SIZE);
        }
        $found = array_map(static fn(array $server): array => [
            'id' => $server['id'],
            'online' => $online[$server['id']] ?? false,
            'regions' => count($sizes[$server['id']] ?? []),
            'area' => (int) array_sum($sizes[$server['id']] ?? []),
            'uuids' => $uuids[$server['id']] ?? [],
            'names' => $names[$server['id']] ?? [],
            'uri' => $uris[$server['id']] ?? "http://{$server['id']}/",
        ], array_values($servers));
        usort($found, static fn(array $a, array $b): int => strnatcasecmp($a['id'], $b['id']));

        return $found;
    }

    /**
     * The rows with the name of their simulator (`serverName`): the one of its files here, else the address the grid has of it.
     *
     * @param list<array<string,mixed>> $rows
     * @param array<string,array{id:string,label:string,uris:list<string>}> $servers servers()
     * @return list<array<string,mixed>>
     */
    private static function withServerNames(array $rows, array $servers): array
    {
        $names = array_column($servers, 'label', 'id');
        foreach ($rows as &$row) {
            $server = self::server((string) ($row['serverURI'] ?? ''));
            $row['serverName'] = $server === null ? null : $names[$server] ?? $server;
        }
        unset($row);

        return $rows;
    }

    /**
     * Which of these regions the grid knows (registered or linked).
     *
     * @param list<string> $uuids
     * @return list<string> lower case UUIDs
     * @throws ChannelUnavailable
     */
    public static function known(GridConfig $config, array $uuids): array
    {
        $pdo = self::connect($config, 'GridService', null, 'read the regions');
        $found = [];
        foreach (array_chunk(array_values(array_unique(array_map('strtolower', $uuids))), 500) as $group) {
            $marks = implode(',', array_fill(0, count($group), '?'));
            foreach (
                $pdo->get_results("SELECT uuid FROM regions WHERE LOWER(uuid) IN ($marks)", $group, \PDO::FETCH_COLUMN)
                as $uuid
            ) {
                $found[] = strtolower((string) $uuid);
            }
        }

        return $found;
    }

    /** A region by its UUID or its name. */
    public static function find(GridConfig $config, string $id, ?Environment $environment = null): ?static
    {
        $pdo = self::optional($config, 'GridService', null, "read the region $id");
        if ($pdo === null) {
            return null;
        }
        $isUuid = Uuid::isValid($id);
        $rows = $pdo->get_results(
            'SELECT ' .
                self::COLUMNS .
                ' FROM regions r WHERE ' .
                ($isUuid ? 'r.uuid = :id' : 'r.regionName = :id') .
                ' ORDER BY r.flags & ' .
                self::HYPERLINK .
                ', r.uuid',
            ['id' => $isUuid ? strtolower($id) : $id],
            \PDO::FETCH_ASSOC,
        );
        $rows = $rows === [] ? [] : self::withServerNames(self::withOwnerNames($config, self::offline($rows, self::silent($pdo, $environment))), self::servers($config, $pdo));
        if (!isset($rows[0])) {
            return null;
        }
        [$region] = self::withFiles($config, [new self($config, $rows[0])]);

        return $region;
    }

    /** What the list of the regions shows (Listing). */
    public static function listing(): Listing
    {
        [$method, $path] = ['PATCH', '/grids/{grid}/regions/{id}'];
        // Whether it is enabled is known, and changed, only where its file is
        $known = ['local' => [true]];

        return new Listing(
            [
                // The columns of w4os-wp in its order and its words, its address under its name and its status last (the control of
                // w4os-wp in it); the location after the size, the flags before the status
                // Its address (host:port/name) under its name, linked to the teleport there
                Listing::column('name', 'column_region_name', sort: 'name', more: ['picture' => 'picture', 'default' => 'place', 'subtitle' => ['uri'], 'subtitleLink' => 'teleport']),
                Listing::column('ownerName', 'column_owner', 'link', 'owner', ['link' => 'ownerProfile', 'mirrors' => 'owner']),
                // Its type, as its file says it (RegionType)
                Listing::column('type', 'column_type', sort: 'type', more: ['mirrors' => 'type']),
                Listing::column('serverName', 'filter_simulator', sort: 'simulator', more: ['mirrors' => 'simulator']),
                // What it holds, each sorted on: the avatars in it, its prims and its scripts; folded, 0 av., 3 prims
                Listing::column('avatars', 'column_presence_short', 'number', 'avatars', ['count' => 'count_avatars_short']),
                Listing::column('prims', 'column_prims_short', 'number', 'prims', ['count' => 'count_prims']),
                Listing::column('scripts', 'column_scripts_short', 'number', 'scripts', ['count' => 'count_scripts']),
                // Where it is on the map and how large
                Listing::group('place', 'profile_location', [['location', 'profile_location', 'text', ['bare' => true]], ['size', 'column_size', 'dimensions']], 'location'),
                Listing::column('lastSeen', 'last_activity', 'datetime', 'lastSeen'),
                // Every flag but RegionOnline, which the column of the status shows
                Listing::column('flagNames', 'column_flags', 'list', 'flags', ['values' => Listing::values(self::shownFlagKeys()), 'bare' => true]),
                // Enabled, the button that changes it where its file is (the control of w4os-wp), then online
                Listing::column('status', 'column_status', 'indicators', more: ['indicators' => [
                    Listing::indicator('enabled', 'power', 'column_enabled', [[true, 'state_enabled', 'ok'], [false, 'state_disabled', 'off']], ['enable', 'disable']),
                    Listing::indicator('online', 'world-check', 'online', [[true, 'online', 'ok', 'world-check'], [false, 'offline', 'off', 'world-x']]),
                ]]),
            ],
            [
                Listing::filter('status', 'status', ['online' => 'online', 'offline' => 'offline']),
                Listing::filter(
                    'flags',
                    'column_flags',
                    self::shownFlagKeys(),
                    more: ['multiple' => true, 'dynamic' => true],
                ),
                // The owners of its regions: meta.available.owner, by their name
                Listing::filter('owner', 'column_owner', [], 'uuid', ['dynamic' => true]),
                // The types the files of its regions say: meta.available.type
                Listing::filter('type', 'column_type', [], 'string', ['dynamic' => true]),
                Listing::filter('simulator', 'filter_simulator', [], 'simulator', ['multiple' => true, 'dynamic' => true]),
                // Its size, width x height in meters (256x256): the sizes of the regions of the grid are the values that give something
                Listing::filter('size', 'column_size', [], 'size', ['dynamic' => true]),
            ],
            ['name'],
            [
                Listing::action('enable', 'action_enable', $method, $path, ['enabled' => true], $known + ['enabled' => [false]]),
                Listing::action('disable', 'action_disable', $method, $path, ['enabled' => false], $known + ['enabled' => [true]]),
            ],
            // The size, in the column of the location, still sorts the list
            moreSorts: ['size'],
            // The views: the status, then the size (the ones the grid has, meta.available.size)
            views: ['status', 'size'],
            texts: ['title' => 'regions_title', 'menu' => 'regions_menu', 'placeholder' => 'regions_search', 'empty' => 'list_empty', 'count' => 'regions_count', 'item' => 'column_region'],
            // Its page shows its parcels too, the list of the parcels kept to it
            pages: ['edit' => Listing::page('action_edit', 'PATCH', '/grids/{grid}/regions/{id}', 'updateRegion', 'back', 'list', 'back_to_regions', 'column_region', lists: [['type' => 'parcels', 'filter' => 'region']])],
            // The presence, the prims and the scripts on the widest screens only, the type in place of them on the others
            priorities: ['ownerName' => 2, 'type' => 2, 'serverName' => 3, 'avatars' => 4, 'prims' => 4, 'scripts' => 4, 'place' => 3, 'lastSeen' => 3, 'flagNames' => 4],
        );
    }

    /**
     * The columns of a list.
     *
     * @return list<array{name:string,label:string,sortable:bool}>
     */
    public static function columns(): array
    {
        return self::listing()->columns();
    }

    /**
     * What the page of a region shows and lets change (ItemForm): what the grid knows of it, and the name of its simulator. Its roles
     * are changed, and its owner and whether it is enabled for a region whose file is on this machine (update()); its name, its
     * place and its size are its file's.
     */
    public static function itemForm(): ItemForm
    {
        return new ItemForm(
            [
                ItemForm::shown('mapImage', 'column_map', 'map', 'region', ['default' => 'place']),
                ItemForm::shown('name', 'column_name', 'text', 'region'),
                ItemForm::shown('uuid', 'profile_key', 'text', 'region'),
                ItemForm::shown('location', 'profile_location', 'text', 'region'),
                ItemForm::shown('size', 'column_size', 'dimensions', 'region'),
                // The port of the region on its simulator (InternalPort of its file), where its file is
                ItemForm::shown('internalPort', 'column_internal_port', 'number', 'region', ['description' => 'internal_port_help']),
                // The owner is the one of its estate, changed where its simulator is
                ItemForm::shown('ownerName', 'column_owner', 'link', 'region', ['link' => 'ownerProfile', 'condition' => ['local' => [false]]]),
                ItemForm::field('owner', 'column_owner', 'avatar', 'region', more: ['condition' => ['local' => [true]]]),
                ItemForm::shown('serverName', 'filter_simulator', 'text', 'region'),
                // The flags a region can be given, changed; a link to another grid has the ones of its grid
                ItemForm::field(
                    'roles',
                    'column_flags',
                    'checkboxes',
                    'region',
                    array_map(static fn(array $keys): string => $keys[0], self::roleKeys(true)),
                    ['condition' => ['hyperlink' => [false]]],
                ),
                ItemForm::shown('flagNames', 'column_flags', 'list', 'region', [
                    'values' => Listing::values(self::shownFlagKeys()),
                    'condition' => ['hyperlink' => [true]],
                ]),
                ItemForm::shown('online', 'online', 'boolean', 'region'),
                ItemForm::shown('lastSeen', 'last_seen', 'datetime', 'region'),
                ItemForm::shown('uri', 'column_uri', 'link', 'region', ['link' => 'teleport']),
                // Whether the simulator loads its file: known only where the file is, hidden otherwise, with the actions that change it
                ItemForm::field('enabled', 'column_enabled', 'boolean', 'region', more: ['condition' => ['local' => [true]]]),
            ],
            [ItemForm::group('region', 'column_region')],
            self::listing()->actions,
        );
    }

    /**
     * The flags of the regions table (NAMES), with the keys of their texts in the catalog: `region_flag_` and the name in snake case
     * (DefaultHGRegion: region_flag_default_hg_region), and with `_help` what it means, as OpenSimulator says it.
     *
     * @param bool $help the keys of what they mean too
     * @return array<string,string|array{0:string,1:string}> name => key, or [key, key of what it means]
     */
    public static function flagKeys(bool $help = false): array
    {
        $keys = [];
        foreach (self::NAMES as $name) {
            $key = 'region_flag_' . strtolower((string) preg_replace('/(?<=[a-z])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '_', $name));
            $keys[$name] = $help ? [$key, $key . '_help'] : $key;
        }

        return $keys;
    }

    /**
     * The roles a region can have (the flags the config of Robust gives), with the keys of their texts in the catalog.
     *
     * @param bool $help the keys of what they mean too
     * @return array<string,string|array{0:string,1:string}> name => key, or [key, key of what it means]
     */
    public static function roleKeys(bool $help = false): array
    {
        return array_intersect_key(self::flagKeys($help), array_flip(self::flagNames(self::ROLES)));
    }

    /** What a flag is called for a person ("Default Region"). */
    public static function label(int $flag): string
    {
        return self::flagLabels($flag)[$flag] ?? self::flagName($flag);
    }

    /** The name of a flag in the config of Robust (DefaultRegion for DEFAULT_REGION). */
    public static function flagName(int $flag): string
    {
        return ($flag & self::ROLES) === $flag && isset(self::NAMES[$flag])
            ? self::NAMES[$flag]
            : throw new \InvalidArgumentException("$flag is not a flag a region can be given");
    }

    /** The flag a name stands for (DefaultRegion, Hyperlink...), 0 for a name that is not one. */
    public static function flagValue(string $name): int
    {
        return (int) array_search($name, self::NAMES, true);
    }

    /**
     * The flags of a value, with a label to show.
     *
     * @return array<int,string> flag => label
     */
    public static function flagLabels(int $flags): array
    {
        $labels = [];
        foreach (self::flagKeys() as $name => $key) {
            $flag = self::flagValue($name);
            ($flags & $flag) === 0 || ($labels[$flag] = Catalog::MESSAGES[$key]);
        }

        return $labels;
    }

    /**
     * The names, in the config of Robust, of the flags of a value that can be given there (DefaultRegion, DefaultHGRegion,
     * FallbackRegion, NoDirectLogin, Persistent, LockedOut, Reservation, NoMove, Authenticate), or of all its flags.
     *
     * @param bool $all every flag of the table, RegionOnline and Hyperlink too
     * @return list<string>
     */
    public static function flagNames(int $flags, bool $all = false): array
    {
        return \W4OS\Engine\Support\Bitmask::names($all ? $flags : $flags & self::ROLES, self::NAMES);
    }

    /**
     * The flags a list shows and filters on, with the keys of their texts: all but RegionOnline, which the status gives (online,
     * offline).
     *
     * @return array<string,array{0:string,1:string}> name => [key, key of what it means], in the order of the table
     */
    public static function shownFlagKeys(): array
    {
        return array_diff_key(self::flagKeys(true), [self::NAMES[self::REGION_ONLINE] => true]);
    }

    /**
     * The flags the regions of a Robust config have: the values of its Region_<Name> keys, read as Robust reads them (quotes around the
     * value or not, a comment after it, the examples that are commented left out).
     *
     * @return list<string> their names
     */
    public static function rolesIn(string $text): array
    {
        $found = [];
        foreach (ConfigReader::parse($text) as $section) {
            foreach ($section as $key => $value) {
                if (!str_starts_with((string) $key, 'Region_')) {
                    continue;
                }
                foreach (explode(',', (string) $value) as $flag) {
                    $flag = trim($flag);
                    $flag === '' || ($found[$flag] = true);
                }
            }
        }

        return array_keys($found);
    }

    /**
     * Give flags to a region in the Robust config, the ones it has already kept. The line goes where the config shows an example of
     * it, and a flag given to another region is not asked twice.
     *
     * @param list<string> $roles names
     */
    public static function giveRoles(string $robustIni, string $region, array $roles): void
    {
        $ini = IniEditor::load($robustIni);
        $key = self::configKey($region);
        $flags = array_filter(array_map('trim', explode(',', (string) $ini->get('GridService', $key))));
        $flags = array_values(array_unique([...$flags, ...$roles, self::flagName(self::PERSISTENT)]));
        $ini->set('GridService', $key, '"' . implode(', ', $flags) . '"', 'Region_');
        $ini->save($robustIni);
    }

    /**
     * The names of the owners of a page of regions, from the database of the user accounts.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private static function withOwnerNames(GridConfig $config, array $rows): array
    {
        $ids = array_values(
            array_unique(
                array_filter(array_column($rows, 'owner_uuid'), static fn($id): bool => $id !== null && $id !== ''),
            ),
        );
        $accounts = $ids === [] ? null : Connections::pdo($config, 'UserAccountService');
        if ($accounts === null) {
            return $rows;
        }
        $names = [];
        $found = $accounts->get_results(
            'SELECT PrincipalID, FirstName, LastName FROM UserAccounts WHERE PrincipalID IN (' .
                implode(',', array_fill(0, count($ids), '?')) .
                ')',
            $ids,
            \PDO::FETCH_ASSOC,
        );
        foreach ($found as $row) {
            $names[strtolower((string) $row['PrincipalID'])] = trim($row['FirstName'] . ' ' . $row['LastName']);
        }
        foreach ($rows as &$row) {
            $row['ownerName'] = $names[strtolower((string) ($row['owner_uuid'] ?? ''))] ?? null;
        }

        return $rows;
    }

    /**
     * The fields of a region, in the standard format.
     *
     * @param array{optional?:bool,roles?:array<string,string>,pool?:array<string,string>,fixed?:bool} $options
     *        optional: the first region of a simulator, which can be left out (asked first); roles: the roles no region of the grid
     *        has yet (role => name); pool: the simulators that can take the region (instance => name), with a new one by default;
     *        fixed: a region that exists, which only moves (its name, its roles and its simulator stay)
     * @return list<array<string,mixed>>
     */
    public static function fields(array $options = []): array
    {
        $optional = ($options['optional'] ?? false) === true;
        $roles = $options['roles'] ?? [];
        $pool = $options['pool'] ?? [];
        $fixed = ($options['fixed'] ?? false) === true;
        // The fields of a region that is made are only there when it is
        $made = $optional ? ['create' => true] : [];

        return [
            [
                'name' => 'create',
                'group' => 'region',
                'type' => 'boolean',
                'label' => _('Create the first region of this simulator?'),
                'enable' => $optional,
            ],
            [
                'name' => 'existing',
                'group' => 'region',
                'type' => 'boolean',
                'default' => false,
                'label' => _('Take over a region the grid has already (restored or moved here: its UUID, place and owner kept)'),
                'condition' => $made,
                'enable' => !$fixed,
            ],
            [
                'name' => 'name',
                'group' => 'region',
                'type' => 'string',
                'required' => true,
                'label' => _('Region name'),
                'callback' => [self::class, 'validateName'],
                'normalize' => [self::class, 'normalizeName'],
                'condition' => $made,
                'enable' => !$fixed,
            ],
            [
                'name' => 'roles',
                'group' => 'region',
                'type' => 'checkbox',
                'multiple' => true,
                'label' => _('Role of this region'),
                'options' => $roles,
                'condition' => $made,
                'enable' => $roles !== [] && !$fixed,
            ],
            [
                'name' => 'location',
                'group' => 'region',
                'type' => 'string',
                'required' => true,
                'label' => _('Region location (x,y)'),
                'callback' => [Grid::class, 'validateCenter'],
                'condition' => $made,
            ],
            [
                'name' => 'size',
                'group' => 'region',
                'type' => 'integer',
                'default' => self::SIZE,
                'label' => _('Region size (meters, a multiple of 256)'),
                'callback' => [self::class, 'validateSize'],
                'condition' => $made,
                'enable' => !$fixed,
            ],
            [
                'name' => 'simulator',
                'group' => 'region',
                'type' => 'select',
                'label' => _('Simulator'),
                'options' => ['+' => _('Auto (add new)')] + $pool,
                'condition' => $made,
                'enable' => $pool !== [] && !$fixed,
            ],
            [
                'name' => 'port',
                'group' => 'region',
                'type' => 'integer',
                'required' => true,
                'follows' => ['simulator'],
                'label' => _('Region port'),
                'callback' => [Grid::class, 'validatePort'],
                // The port of a region of a new simulator is in its block, known when the simulator is
                'condition' => $made + ($pool !== [] ? ['simulator' => array_keys($pool)] : []),
            ],
        ];
    }

    /** The key of [GridService] giving the flags of a region: Robust looks for its name with the spaces replaced by underscores. */
    public static function configKey(string $name): string
    {
        return 'Region_' . str_replace(' ', '_', trim($name));
    }

    /** The name a key of [GridService] stands for (an underscore of the key may be a space of the name). */
    public static function fromConfigKey(string $key): string
    {
        return str_replace('_', ' ', (string) preg_replace('/^Region_/', '', $key));
    }

    /**
     * Whether a region of this name is among those known, the way Robust compares them (a space and an underscore are the same
     * character).
     *
     * @param array<string,mixed> $known the names as keys
     */
    public static function nameIsIn(string $name, array $known): bool
    {
        $same = static fn(string $value): string => strtolower(str_replace(' ', '_', trim($value)));
        $wanted = $same($name);
        foreach (array_keys($known) as $other) {
            if ($same((string) $other) === $wanted) {
                return true;
            }
        }

        return false;
    }
}
