<?php

namespace W4OS\Engine\Client;

/**
 * The API of the engine as a site asks it, the client every bridge shares: JSON:API documents, problems (RFC 9457) thrown as
 * EngineException, the API key of the site sent as a Bearer token. Plain PHP: the transport is given (the HTTP client of the site,
 * the engine it bundles called as a library, a fake one in the tests).
 *
 *     $engine = new Engine('https://yourgrid.org/api', $key, '', $send);
 *     [$avatars, $meta] = $engine->items('avatars', ['search' => 'ada']);
 *
 * The address is the one of the engine API, its own (`https://yourgrid.org/api`, setting api_url). A host that serves one
 * grid answers without `/grids/{grid}`; one that serves several needs the nick of the grid.
 */
final class Engine
{
    /** @var ?array<string,mixed> */
    private ?array $info = null;

    /**
     * @param string $url the address of the API
     * @param string $key the API key of the site (`opensim api-key create`)
     * @param string $grid the nick of the grid, when the API serves several
     * @param \Closure(string $method, string $url, array<string,string> $headers, ?string $body): array{0: int, 1: string, 2?: array<string,mixed>} $send
     *        the status, the body, and the headers of the answer when it has them
     * @param bool $local the engine the plugin bundles, called as a library: no address, no key
     * @param string $assets the public address of the pictures of the grid, when it is not the one of the API
     * @param ?string $version the version of the engine as it was last known
     * @param ?\Closure(string $version): void $saw told the version an answer says when it is not the one known
     */
    public function __construct(
        private string $url,
        private string $key,
        private string $grid,
        private \Closure $send,
        private bool $local = false,
        private string $assets = '',
        private ?string $version = null,
        private ?\Closure $saw = null,
    ) {
        $this->url = rtrim($url, '/');
    }

    /** The header of every answer of the engine that says its version, the one of its contract (`info.version`). */
    public const VERSION_HEADER = \W4OS\Engine\Api\Router::VERSION_HEADER;

    /** The version of the engine: the one its last answer said, else the one last known; null for an engine that says none. */
    public function version(): ?string
    {
        return $this->version;
    }

    /**
     * Keep the version an answer says, and tell it when it changed.
     *
     * @param array<string,mixed> $headers the headers of an answer, a value or a list of values each
     */
    private function note(array $headers): void
    {
        foreach ($headers as $name => $value) {
            if (strcasecmp((string) $name, self::VERSION_HEADER) !== 0) {
                continue;
            }
            $said = trim((string) (is_array($value) ? ($value[0] ?? '') : $value));
            if ($said !== '' && $said !== $this->version) {
                $this->version = $said;
                $this->saw === null || ($this->saw)($said);
            }
        }
    }

    /** The address of its API, empty for the bundled engine. */
    public function address(): string
    {
        return $this->local ? '' : $this->url;
    }

    /** Whether the site can talk to the engine: the bundled one, or an API with its address and key. */
    public function ready(): bool
    {
        return $this->local || ($this->url !== '' && $this->key !== '');
    }

    /** The public address of a picture of the grid (a model, a profile), by its asset UUID. */
    public function assetUrl(string $uuid, string $format = 'jpg'): string
    {
        return $this->assetsUrl().'/'.rawurlencode($uuid).'.'.$format;
    }

    /**
     * A picture of the grid as the engine gives it (its open operation, GET /assets/{id}.{format}), for the site to serve.
     *
     * @return array{int, string, array<string,string>} the status, the body, its headers (type, length, cache)
     */
    public function picture(string $id, string $format): array
    {
        $answer = ($this->send)('GET', $this->url.$this->path('/assets/'.rawurlencode($id).'.'.$format), $this->key === '' ? [] : ['Authorization' => 'Bearer '.$this->key], null);
        $headers = array_change_key_case((array) ($answer[2] ?? []));

        return [(int) $answer[0], (string) $answer[1], array_map(fn ($values) => implode(', ', (array) $values),
            array_intersect_key($headers, array_flip(['content-type', 'content-length', 'cache-control', 'etag', 'last-modified'])))];
    }

    /**
     * A tile of the map of the grid as the engine gives it (its open operation, GET /map/{z}/{x}/{y}.jpg), for the site to serve.
     *
     * @return array{int, string, array<string,string>} the status, the body, its headers (type, length, cache)
     */
    public function mapTile(int $zoom, int $x, int $y): array
    {
        $answer = ($this->send)('GET', $this->url.$this->path("/map/$zoom/$x/$y.jpg"), $this->key === '' ? [] : ['Authorization' => 'Bearer '.$this->key], null);
        $headers = array_change_key_case((array) ($answer[2] ?? []));

        return [(int) $answer[0], (string) $answer[1], array_map(fn ($values) => implode(', ', (array) $values),
            array_intersect_key($headers, array_flip(['content-type', 'content-length', 'cache-control', 'etag', 'last-modified'])))];
    }

    /** The address the pictures of the grid are under (<UUID>.<format>). */
    public function assetsUrl(): string
    {
        return $this->assets !== '' ? rtrim($this->assets, '/') : $this->url.$this->path('/assets');
    }

    /** The address of the grid's own logo, as its helpers have it (LogoURL), null when it has none. */
    public function gridLogo(): ?string
    {
        return ($this->info()['logo'] ?? null) ?: null;
    }

    /**
     * Sign an avatar in: its name (`First Last`) or email, and its password.
     *
     * @return array<string,mixed> the attributes of the avatar
     */
    public function signIn(string $login, string $password): array
    {
        $key = str_contains($login, '@') ? 'email' : 'name';

        return $this->resource($this->call('POST', '/sign-ins', ['type' => 'sign-ins', 'attributes' => [$key => trim($login), 'password' => $password]]));
    }

    /** The name of the grid, as its grid info says it (`gridname`). */
    public function gridName(): string
    {
        return (string) ($this->info()['elements']['gridname'] ?? ($this->info()['name'] ?? ''));
    }

    /** The nick of the grid: the one the site asks, else the one the engine of one grid says it has (its gridnick). */
    public function gridNick(): string
    {
        return $this->grid !== '' ? $this->grid : (string) ($this->info()['elements']['gridnick'] ?? '');
    }

    /** The login URI of the grid as a viewer takes it (host:port), as the engine writes it. */
    public function loginUri(): string
    {
        return (string) ($this->info()['login'] ?? '');
    }

    /**
     * A destination as a site shows a link to it (GET /grids/{grid}/place of the engine): its address (`tpUri`) and its links for
     * a browser and for the viewer (`browser`, `viewer`: each `format`, `link`, `label`, the one AUTO gives first).
     *
     * @return array{tpUri?: string, browser?: list<array{format:int,link:string,label:string}>, viewer?: list<array{format:int,link:string,label:string}>}
     */
    public function place(string $destination): array
    {
        return $this->resource($this->call('GET', '/place', null, ['destination' => $destination]));
    }

    /** The gatekeeper of the grid, as its grid info says it (the address another grid's avatars come in at), '' for none. */
    public function gatekeeper(): string
    {
        return (string) ($this->info()['elements']['gatekeeper'] ?? '');
    }

    /** @return array{hop: string, secondlife: string}|null the links that add the grid to a viewer, as the engine writes them */
    public function addGrid(): ?array
    {
        $links = $this->info()['addGrid'] ?? null;

        return is_array($links) && isset($links['hop'], $links['secondlife']) ? ['hop' => (string) $links['hop'], 'secondlife' => (string) $links['secondlife']] : null;
    }

    /** @return array<string,mixed> what the engine says of the grid (/info) */
    private function info(): array
    {
        return $this->info ??= $this->resource($this->call('GET', '/info'));
    }

    /**
     * The avatar models of the grid, or the ones another rule picks (its filters: `match`, `pattern`, `list`, what is not given being
     * the grid's).
     *
     * @param array<string,string> $rule
     * @return list<array<string,mixed>> their attributes
     */
    public function models(array $rule = []): array
    {
        $query = [];
        foreach ($rule as $name => $value) {
            $query["filter[$name]"] = $value;
        }
        try {
            $document = $this->call('GET', '/avatar-models', query: $query);
        } catch (EngineException $e) {
            // A grid without models
            if ($e->status === 404) {
                return [];
            }
            throw $e;
        }

        return array_map(fn (array $item) => (array) $item['attributes'] + ['id' => $item['id'] ?? null], (array) ($document['data'] ?? []));
    }

    /**
     * Make an avatar.
     *
     * @param array<string,mixed> $attributes name, email, password, model, confirmEmail, link, active
     * @return array{array<string,mixed>, array<string,mixed>} the attributes of the avatar and the meta of the answer
     */
    public function createAvatar(array $attributes): array
    {
        $document = $this->call('POST', '/avatars', ['type' => 'avatars', 'attributes' => array_filter($attributes, fn ($v) => $v !== null && $v !== '')]);

        return [$this->resource($document), (array) ($document['meta'] ?? [])];
    }

    /** @return array<string,mixed> the attributes of an avatar, by UUID or name */
    public function avatar(string $id): array
    {
        $document = $this->call('GET', '/avatars/'.rawurlencode($id));

        // What the item says beside its attributes (meta: the settings of its grid, its form as its grid has it)
        return $this->resource($document) + (isset($document['meta']) ? ['meta' => (array) $document['meta']] : []);
    }

    /** @return array<string,mixed> the settings of the grid of a group (models...), as the grid says them, else their defaults */
    public function settings(string $group): array
    {
        return $this->settingsPage($group)['values'];
    }

    /**
     * The settings of a group and what the engine says of them: the lines of the files of the grid each field shows (`snippets`),
     * who handles the service (`service`: its base, handledBy, block).
     *
     * @return array{values: array<string,mixed>, meta: array<string,mixed>}
     */
    public function settingsPage(string $group): array
    {
        $document = $this->call('GET', '/settings/'.rawurlencode($group));

        return ['values' => $this->resource($document), 'meta' => (array) ($document['meta'] ?? [])];
    }

    /**
     * @param array<string,mixed> $values the settings changed
     * @return array<string,mixed> the settings of the group now
     */
    public function updateSettings(string $group, array $values): array
    {
        return $this->resource($this->call('PATCH', '/settings/'.rawurlencode($group), ['type' => 'settings', 'id' => $group, 'attributes' => $values]));
    }

    /** @return array<string,mixed> a page of the grid its site serves, as the grid has it: its url, whether the site declared it, who serves it */
    public function sitePage(string $page): array
    {
        return $this->resource($this->call('GET', '/site-pages/'.rawurlencode($page)));
    }

    /**
     * Declare a page of the grid the site serves, at its address on the site (`page-set-elsewhere` when the grid has it from
     * elsewhere: nothing written).
     *
     * @return array<string,mixed> the document: the page now, what is left to do (meta.reminders), the address it replaced
     */
    public function declareSitePage(string $page, string $url): array
    {
        return $this->call('PUT', '/site-pages/'.rawurlencode($page), ['type' => 'site-pages', 'id' => $page, 'attributes' => ['url' => $url]]);
    }

    /** @return array<string,mixed> what the engine of the grid's machine says of it for the helpers of a site (its grid, its config, its destinations, checkedAt) */
    public function siteDescription(): array
    {
        return $this->resource($this->call('GET', '/site-description'));
    }

    /** @return list<array<string,mixed>> the tasks the engine runs now and then, each its id, name, scope (its grid), last run */
    public function tasks(): array
    {
        return array_map(fn (array $task) => self::attributes($task), array_values((array) ($this->call('GET', '/tasks', grid: false)['data'] ?? [])));
    }

    /** @return array<string,mixed> the task once it ran, as the engine says it */
    public function runTask(string $id): array
    {
        return $this->resource($this->call('POST', '/tasks/'.rawurlencode($id).'/runs', [], grid: false));
    }

    /** @return array<string,mixed> the health of the grid: checked now (refresh), else as the engine last checked it; its level, its time (checkedAt), its groups of rows */
    public function health(bool $refresh = false): array
    {
        return $this->resource($this->call('GET', '/health', query: $refresh ? ['refresh' => 1] : []));
    }

    /** @return array<string,mixed> one line of the health of the grid, checked now (its id), as the report gives it */
    public function healthCheck(string $id): array
    {
        return $this->resource($this->call('GET', '/health/'.rawurlencode($id)));
    }

    /** @return array<string,mixed> the addresses of the grid, where each comes from and who serves the pages */
    public function addresses(): array
    {
        return $this->resource($this->call('GET', '/addresses'));
    }

    /** Whether the grid has a web map (its open operation GET /map, `meta.hasMap`). */
    public function hasMap(): bool
    {
        return (bool) ($this->call('GET', '/map')['meta']['hasMap'] ?? false);
    }

    /**
     * The OpenAPI document of the engine (`/openapi.json`, at the root of the API): what it gives, its lists among them (W4OS\Views\Contract).
     *
     * @return array<string,mixed>
     */
    public function openapi(): array
    {
        return $this->call('GET', '/openapi.json', grid: false);
    }

    /**
     * The picks or the classifieds of an avatar (`picks`, `classifieds`), as its profile shows them: name, description, picture,
     * parcel, region, position, teleport (and created, expires for a classified).
     *
     * @return list<array<string,mixed>>
     */
    public function avatarItems(string $id, string $kind): array
    {
        $document = $this->call('GET', '/avatars/'.rawurlencode($id).'/'.rawurlencode($kind));

        return array_values(array_map(fn ($resource) => (array) ($resource['attributes'] ?? []), (array) ($document['data'] ?? [])));
    }

    /**
     * Change an avatar. Its email with `confirmEmail` (and `link`, `send`) changes only once the new address is confirmed.
     *
     * @param array<string,mixed> $attributes email, password, active, about, profileUrl, wants, skills, languages, firstLife
     * @return array{array<string,mixed>, array<string,mixed>} the attributes of the avatar and the meta of the answer
     */
    public function updateAvatar(string $id, array $attributes): array
    {
        $document = $this->call('PATCH', '/avatars/'.rawurlencode($id), ['type' => 'avatars', 'id' => $id, 'attributes' => $attributes]);

        return [$this->resource($document), (array) ($document['meta'] ?? [])];
    }

    /**
     * A page of the items of a type (avatars, regions...).
     *
     * @param array<string,scalar> $query search, sort, filter[...], page[number], page[size]
     * @return array{list<array<string,mixed>>, array<string,mixed>} the attributes of each, and the meta (total, page, perPage)
     */
    public function items(string $type, array $query = [], bool $grid = true): array
    {
        $document = $this->call('GET', '/'.rawurlencode($type), null, $query, $grid);

        return [array_map(fn (array $item) => self::attributes($item), (array) ($document['data'] ?? [])), (array) ($document['meta'] ?? [])];
    }

    /** @return array<string,mixed> the state of the grid: its level, its simulators (regions, online), its regions (total, online) */
    public function monitor(): array
    {
        return $this->resource($this->call('GET', '/monitor'));
    }

    /** @return array<string,mixed> the attributes of an item of a type */
    public function item(string $type, string $id, bool $grid = true): array
    {
        return $this->resource($this->call('GET', '/'.rawurlencode($type).'/'.rawurlencode($id), null, [], $grid));
    }

    /** The nick of the grid the site asks, empty for an API of one grid. */
    public function grid(): string
    {
        return $this->grid;
    }

    /**
     * Mail a link to choose a new password to the avatar a name or an email is. The same answer whether it is someone's or not.
     *
     * @return ?array<string,mixed> what the engine says it did (its notice), null when it says nothing
     * @param string $link the page that takes the token, `{token}` in it
     */
    public function requestPasswordReset(string $login, string $link, bool $send = true): ?array
    {
        $key = str_contains($login, '@') ? 'email' : 'name';
        $document = $this->call('POST', '/password-resets', ['type' => 'password-resets', 'attributes' => [$key => trim($login), 'link' => $link] + ($send ? [] : ['send' => false])]);

        return self::notice($document);
    }

    /**
     * What the engine says it did, to tell the visitor (its notice: code, params, English detail), null when it says nothing.
     *
     * @param array<string,mixed> $document
     * @return ?array<string,mixed>
     */
    private static function notice(array $document): ?array
    {
        $notice = $document['meta']['notice'] ?? null;

        return is_array($notice) && isset($notice['code']) ? $notice : null;
    }

    /** @return array<string,mixed> the avatar whose password changed */
    public function resetPassword(string $token, string $password): array
    {
        return $this->resource($this->call('POST', '/password-resets/complete', ['type' => 'password-resets', 'attributes' => ['token' => $token, 'password' => $password]]));
    }

    /**
     * Mail a new link to confirm its email to an avatar that waits for it.
     *
     * @return array<string,mixed> the token given (token, link, expires) when it is not mailed, else what the engine says (notice)
     */
    public function requestEmailConfirmation(string $avatar, string $link, bool $send = true): array
    {
        $document = $this->call('POST', '/email-confirmations', ['type' => 'email-confirmations', 'attributes' => ['avatar' => $avatar, 'link' => $link] + ($send ? [] : ['send' => false])]);

        return $send ? ['notice' => self::notice($document)] : (array) ($document['data'][0]['attributes'] ?? []);
    }

    /** @return array<string,mixed> the avatar, now active */
    public function confirmEmail(string $token): array
    {
        return $this->resource($this->call('POST', '/email-confirmations/complete', ['type' => 'email-confirmations', 'attributes' => ['token' => $token]]));
    }

    /**
     * A call to the API.
     *
     * @param ?array<string,mixed> $data the primary data of the body (JSON:API `data`)
     * @param array<string,scalar> $query
     * @param bool $grid under the grid of the site (`/grids/{grid}`, when the API serves several), else at the root of the API
     * @return array<string,mixed> the document answered (empty for 204)
     * @throws EngineException the problem the API answered, or the API cannot be reached
     */
    public function call(string $method, string $path, ?array $data = null, array $query = [], bool $grid = true): array
    {
        if (! $this->ready()) {
            throw new EngineException(503, 'The site is not connected to the engine: it needs the bundled one, or an API address and a key.', connected: false);
        }
        $url = $this->url.($grid ? $this->path($path) : $path).($query === [] ? '' : '?'.http_build_query($query));
        $headers = ['Accept' => 'application/vnd.api+json, application/problem+json'] + ($this->key === '' ? [] : ['Authorization' => 'Bearer '.$this->key]);
        $body = null;
        if ($data !== null) {
            $headers['Content-Type'] = 'application/vnd.api+json';
            $body = (string) json_encode(['data' => $data], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        try {
            [$status, $answer, $said] = ($this->send)($method, $url, $headers, $body) + [2 => []];
        } catch (\Throwable $e) {
            throw new EngineException(503, 'The engine API cannot be reached: '.$e->getMessage(), previous: $e);
        }
        $this->note((array) $said);
        $document = $answer === '' ? [] : json_decode($answer, true);
        if (! is_array($document)) {
            throw new EngineException($status >= 400 ? $status : 502, "The engine API answered $status with no JSON document.");
        }
        if ($status >= 400) {
            throw new EngineException($status, (string) ($document['detail'] ?? $document['title'] ?? "Error $status"), $document);
        }

        return $document;
    }

    /** The path of the API, under the grid when it serves several. */
    private function path(string $path): string
    {
        return $this->grid === '' ? $path : '/grids/'.rawurlencode($this->grid).$path;
    }

    /** @return array<string,mixed> the attributes of the primary resource of a document */
    private function resource(array $document): array
    {
        return isset($document['data']) && is_array($document['data']) ? self::attributes($document['data']) : [];
    }

    /**
     * The attributes of a resource, with its id when they have none of their own (a simulator, `host:port`).
     *
     * @param array<string,mixed> $resource
     * @return array<string,mixed>
     */
    private static function attributes(array $resource): array
    {
        $attributes = (array) ($resource['attributes'] ?? []);

        return $attributes + (isset($resource['id']) && ! isset($attributes['uuid']) ? ['id' => (string) $resource['id']] : []);
    }
}
