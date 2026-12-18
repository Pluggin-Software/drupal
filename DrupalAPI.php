<?php

declare(strict_types=1);

namespace estuaries_modules\Drupal;

use estuaries\Core;
use estuaries\Integrations;
use InvalidArgumentException;

/**
 * Talks to a Drupal site's JSON:API to read and manage user accounts:
 * find, create, block, unblock, set or remove roles, and read taxonomy
 * terms.
 *
 * Moved here from core (web/core/classes/DrupalClient.php) in 1.0.0, the
 * Drupal connector package: a connector more than one module can use, added
 * from the store rather than living in core. Anything one site's own —
 * fields, vocabularies, custom routes — stays out of this generic class:
 * it only composes what the caller gives it
 * (createAccount($attributes, $relationships, $roles)) and hands back
 * whatever JSON:API included ($listUsers()'s raw `relationships`), so a
 * caller with site-specific fields can read and write them without this
 * class knowing their names.
 *
 * JSON:API rather than the older REST module because it does reads AND
 * writes, so the Drupal side needs one core module enabled (plus
 * basic_auth) instead of rest + serialization + per-resource configuration
 * + REST UI.
 *
 * Two things about JSON:API shape this code:
 *
 *  - Resources are addressed by UUID, not by the integer id. Every write
 *    needs the user's UUID, so lookups return it alongside the uid.
 *  - Relationships reference other resources by UUID too, so setting a
 *    role means resolving its machine name ('editor') to that role's UUID
 *    first. roleUuid() does it and caches the map for the request.
 *
 * No CSRF token is sent. Drupal enforces CSRF only for cookie-authenticated
 * sessions; these requests use HTTP basic auth, which is stateless.
 *
 * The transport is a constructor seam (fn(method,url,headers,body):array{
 * status,body,redirect,error?}), so no test here ever reaches the network.
 */
final class DrupalAPI
{
    private string $site;
    private string $username;
    private string $password;

    /** @var callable(string,string,array,?string):array{status:int,body:string,redirect:string,error?:string} */
    private $transport;

    /** role machine name => UUID, filled on first use. */
    private array $roleUuids = [];

    /** vocabulary => list of term rows, filled on first use. */
    private array $terms = [];

    public function __construct(string $site, string $username, string $password, ?callable $transport = null)
    {
        $this->site     = rtrim(trim($site), '/');
        $this->username = $username;
        $this->password = $password;
        $this->transport = $transport ?? self::curl(...);
    }

    /**
     * Built from the values stored on the Drupal card, Admin → Integrations
     * (Integrations::secret()), with config's legacy api.drupal_* keys
     * answering on a server where they have not been migrated yet — so this
     * reads the same values either way and needs no coordination with a
     * deploy.
     */
    public static function for_core(Core $core, ?string $for = null): static
    {
        $get = static fn(string $name): string => trim((string) (Integrations::secret($core, 'drupal', $name, for: $for) ?? ''));

        return new static($get('base_url'), $get('username'), $get('password'));
    }

    /** The site address this client is talking to, with no trailing slash. */
    public function site(): string
    {
        return $this->site;
    }

    /** Whether the site address, username and password have all been entered. */
    public function is_configured(): bool
    {
        return $this->site !== '' && $this->username !== '' && $this->password !== '';
    }

    /**
     * One request to JSON:API. Everything goes through here so transport
     * failures, HTTP errors and JSON:API's error envelope are handled once.
     *
     * @param string     $path e.g. '/jsonapi/user/user?filter[mail]=x'
     * @param array|null $body decoded; encoded here
     * @return array decoded response ([] for an empty body)
     * @throws DrupalError on anything that is not a success
     */
    public function request(string $method, string $path, ?array $body = null, string $accept = 'application/vnd.api+json'): array
    {
        if ($this->site === '') {
            throw new DrupalError('The Drupal site address is not set (Admin → Integrations → Drupal).');
        }

        $headers = [
            'Authorization: Basic ' . base64_encode($this->username . ':' . $this->password),
            'Accept: ' . $accept,
            'Content-Type: ' . $accept,
        ];

        $encoded = $body !== null ? json_encode($body, JSON_UNESCAPED_SLASHES) : null;

        $answer = ($this->transport)($method, $this->site . $path, $headers, $encoded);

        $status   = (int) ($answer['status'] ?? 0);
        $raw      = (string) ($answer['body'] ?? '');
        $redirect = (string) ($answer['redirect'] ?? '');
        $error    = (string) ($answer['error'] ?? '');

        //A transport failure returns status 0. Left unchecked it slips past
        //the status checks below and reads as an empty-but-valid answer —
        //which once made an unreachable Drupal look like "no such account",
        //so an offboard reported success for a revoke it never performed.
        if ($status === 0) {
            throw new DrupalError('Could not reach Drupal at ' . $this->site . ($error !== '' ? ': ' . $error : ''));
        }

        if ($status === 404 && str_starts_with($path, '/jsonapi')) {
            throw new DrupalError(
                'Drupal JSON:API is not available at ' . $this->site . '/jsonapi — enable the core "jsonapi" module.',
                404
            );
        }

        if (($why = self::movedMessage($status, $redirect, $this->site)) !== null) {
            throw new DrupalError($why, $status);
        }

        $data = json_decode($raw, true);

        if ($status >= 300) {
            throw new DrupalError(
                'Drupal ' . $method . ' ' . $path . ' failed (' . $status . '): '
                . self::errorText(is_array($data) ? $data : null, $raw),
                $status
            );
        }

        return is_array($data) ? $data : [];
    }

    /**
     * Pull something readable out of JSON:API's error envelope,
     * {"errors":[{"status":..,"title":..,"detail":..}]}. Falls back to the
     * raw body so nothing is ever swallowed.
     */
    private static function errorText(?array $data, string $raw): string
    {
        if (!empty($data['errors']) && is_array($data['errors'])) {
            $parts = [];
            foreach ($data['errors'] as $e) {
                $parts[] = trim(($e['title'] ?? '') . ' ' . ($e['detail'] ?? '')) ?: json_encode($e);
            }

            return implode(' | ', $parts);
        }

        return $raw !== '' ? mb_strimwidth($raw, 0, 400, '…') : 'no response body';
    }

    /**
     * A redirect, said in words. Requests never follow one — that would
     * carry the login to wherever it points — so the site address must be
     * the one the site answers on. When the redirect names it, the message
     * says what to enter. Null for anything that is not a redirect.
     */
    private static function movedMessage(int $code, string $moved, string $base): ?string
    {
        if (!in_array($code, [301, 302, 303, 307, 308], true)) {
            return null;
        }

        $to = parse_url($moved);
        if (!is_array($to) || empty($to['scheme']) || empty($to['host'])) {
            return 'Drupal answered ' . $code . ' (moved) from ' . $base . ' without saying where. Check the Drupal '
                 . 'site address on Admin → Integrations → Drupal: it must be the exact address the site answers on.';
        }

        $site = $to['scheme'] . '://' . $to['host'] . (isset($to['port']) ? ':' . $to['port'] : '')
              . rtrim((string) (parse_url($base, PHP_URL_PATH) ?? ''), '/');

        return 'Drupal answered ' . $code . ': the site has moved from ' . $base . ' to ' . $site . '. Set the '
             . 'Drupal site address on Admin → Integrations → Drupal to ' . $site . '.';
    }

    /**
     * Connection test: did the site answer, AND were our credentials
     * accepted?
     *
     * The second half is the point. Reading one user record and calling a
     * 200 a success would not do it, because JSON:API answers an anonymous
     * request just as happily — a wrong password could keep this test green
     * through an outage where basic_auth was rejecting every call and every
     * write silently ran as anonymous.
     *
     * /jsonapi carries meta.links.me only for an authenticated user —
     * JSON:API's EntryPoint controller adds it with the current user's UUID
     * and omits it entirely for anonymous. Nothing else in a response
     * reliably separates the two: bodies are byte-identical when the
     * account holds no extra permissions, and a wrong password returns 403
     * rather than the 401 challenge (basic_auth applied, it just failed).
     *
     * Never throws: a failure is the string to show, not an exception.
     */
    public function test(): string
    {
        try {
            $root = $this->request('GET', '/jsonapi');
        } catch (\Throwable $e) {
            return $e->getMessage();
        }

        if (!isset($root['meta']['links']['me'])) {
            return 'the site answered, but it did not accept the API username and password, so requests run '
                . 'as anonymous. Check on the Drupal site that the account exists under that exact username, '
                . 'is not blocked, and that the API password is its login password (not the "api_key" field). '
                . 'Repeated failures lock the account out for a while, so after fixing it, test once.';
        }

        return 'connected';
    }

    /**
     * Find an account by email address or username.
     *
     * Email first — it is what the systems that use this key people on, and
     * it is unique in Drupal. Username second, for accounts whose mail
     * differs.
     *
     * @return array|null ['uid'=>int,'uuid'=>string,'name'=>string,'mail'=>string,'status'=>?bool,'roles'=>?string[]]
     */
    public function findUser(string $email_or_username): ?array
    {
        $needle = trim($email_or_username);

        if ($needle === '') {
            return null;
        }

        $blocked = null;

        foreach (['mail', 'name'] as $field) {
            try {
                $res = $this->request(
                    'GET',
                    '/jsonapi/user/user?include=roles&filter[' . $field . ']=' . rawurlencode($needle)
                );
            } catch (DrupalError $e) {
                //Drupal refuses to filter on `mail` unless the account can
                //read other people's email addresses ("Administer users").
                //That is a permission gap worth reporting, but it should not
                //stop us trying the username — which is often enough.
                //Remember it and only surface it if nothing matches at all.
                if (str_contains($e->getMessage(), 'not authorized to filter')) {
                    $blocked = $e;
                    continue;
                }

                throw $e;
            }

            $row = $res['data'][0] ?? null;

            if (!$row) {
                continue;
            }

            //Map the included role resources back to machine names.
            //
            //null, not [], when the roles relationship is absent. Drupal
            //omits fields the caller may not read, and an unreadable role
            //list is not an empty one — treating it as empty would let a
            //"remove role" diff wipe every role the person has.
            $roles = null;

            if (isset($row['relationships']['roles'])) {
                $roles = [];
                //'authenticated' is stripped: every account has it, so
                //carrying it would say nothing.
                foreach ($res['included'] ?? [] as $inc) {
                    if (($inc['type'] ?? '') === 'user_role--user_role') {
                        $name = $inc['attributes']['drupal_internal__id'] ?? null;
                        if ($name && $name !== 'authenticated') {
                            $roles[] = $name;
                        }
                    }
                }
            }

            $attrs = $row['attributes'] ?? [];

            return [
                'uid'    => (int) ($attrs['drupal_internal__uid'] ?? 0),
                'uuid'   => (string) ($row['id'] ?? ''),
                'name'   => (string) ($attrs['name'] ?? ''),
                'mail'   => (string) ($attrs['mail'] ?? ''),
                //null when Drupal did not return it — "cannot tell" is not
                //the same as "blocked". Defaulting absent to false once
                //reported a live admin account as blocked.
                'status' => array_key_exists('status', $attrs) ? (bool) $attrs['status'] : null,
                'roles'  => $roles,
            ];
        }

        //Nothing matched. If a filter was refused on the way, that is the
        //more useful answer — "not found" would be misleading when we were
        //never allowed to look properly.
        if ($blocked) {
            throw new DrupalError(
                $blocked->getMessage()
                . ' — grant the API account "Administer users" so it can look people up by email address.'
            );
        }

        return null;
    }

    /**
     * Every Drupal account, with its roles and raw relationships — one
     * paginated sweep.
     *
     * The bulk alternative to calling findUser() once per person. $include
     * is passed straight to JSON:API's `include` parameter, so a caller
     * that needs more than roles back (a site-specific taxonomy field, say)
     * asks for it there and reads it from the account's `relationships` —
     * this class does not know those field names.
     *
     * Keyed by username — that is what a caller resolves people against,
     * and the key this class's own findUser() searches on.
     *
     * `complete` is the load-bearing part of the return. Absence from this
     * index is only evidence of "no such account" if the sweep actually
     * finished — a truncated one, or one where Drupal would not disclose
     * the mail column, must send the caller back to per-person lookups
     * rather than let it conclude that nobody has an account.
     *
     * Roles are resolved per user through relationships.roles.data, NOT
     * from the flat `included` array the way the single lookup does. On a
     * LIST the included set holds every role used by anybody in the page,
     * so reading it wholesale would give each account the union of
     * everyone's roles — which is the most dangerous possible wrong answer
     * here: it reads as "everybody is an administrator".
     *
     * A next link is only followed when it starts with this site's own
     * address. JSON:API hands back an absolute next link, and a cursor
     * pointing elsewhere is not a page of our users — following it would
     * send the API credentials with it. That case stops the sweep and
     * reports it as incomplete rather than silently truncating.
     *
     * `status` and `roles` carry the same null meanings as findUser(): null
     * when Drupal did not disclose them, never defaulted to false/[] —
     * "cannot tell" is not "blocked", and an unreadable role list is not an
     * empty one.
     *
     * @param int $limit     accounts per request
     * @param int $max_pages hard stop, so a runaway cursor cannot loop forever
     * @return array{complete:bool, error:string, accounts:array<string,array>}
     */
    public function listUsers(int $limit = 50, int $max_pages = 200, string $include = 'roles'): array
    {
        $out = ['complete' => false, 'error' => '', 'accounts' => []];

        if ($this->site === '') {
            $out['error'] = 'The Drupal site address is not set (Admin → Integrations → Drupal).';
            return $out;
        }

        $path = '/jsonapi/user/user?include=' . rawurlencode($include) . '&page%5Blimit%5D=' . max(1, $limit);
        $seen = 0;

        while ($path !== '' && $seen < $max_pages) {
            $seen++;

            try {
                $res = $this->request('GET', $path);
            } catch (DrupalError $e) {
                $out['error'] = $e->getMessage();
                return $out;
            }

            //Assigned one by one rather than array_merge()d: a numeric
            //username is a numeric-string KEY, and array_merge() renumbers
            //those, which would quietly move an account to an index nobody
            //looks up.
            foreach (self::parseUserPage($res) as $username => $account) {
                $out['accounts'][$username] = $account;
            }

            $next = (string) ($res['links']['next']['href'] ?? '');

            if ($next === '') {
                $path = '';
                break;
            }

            if (!str_starts_with($next, $this->site . '/')) {
                $out['error'] = 'Drupal pointed the next page at ' . $next
                    . ', which is not this site — stopped there rather than follow it.';
                return $out;
            }

            $path = substr($next, strlen($this->site));
        }

        if ($seen >= $max_pages && $path !== '') {
            $out['error'] = 'Stopped after ' . $max_pages . ' pages of Drupal accounts; the list is incomplete.';
            return $out;
        }

        //No account carried a readable name. Almost certainly a permission
        //problem rather than a site with no users, and either way the index
        //cannot answer anything.
        if (!$out['accounts']) {
            $out['error'] = 'Drupal returned no readable accounts — check the API account has "Administer users".';
            return $out;
        }

        $out['complete'] = true;

        return $out;
    }

    /**
     * One JSON:API page of users, turned into account rows keyed by username.
     *
     * Split out from listUsers() so the parsing can be tested without a
     * Drupal — the fetching is a transport call, and the part that can be
     * subtly, dangerously wrong is here.
     *
     * The danger is roles. On a LIST, `included` holds every role
     * referenced by anybody on the page, so resolving roles from it
     * wholesale — which is what the single-account lookup legitimately does
     * — would give every account the union of everyone's. That failure
     * reads as "everybody is an administrator". Roles are therefore
     * resolved per row through relationships.roles.data, with `included`
     * used only as a uuid => machine-name dictionary.
     *
     * @return array<string,array> username => account
     */
    private static function parseUserPage(array $res): array
    {
        $accounts = [];

        //uuid => machine name, for this page's relationships to resolve
        //against. Rebuilt per page: JSON:API only includes what this
        //page's rows actually reference.
        $role_names = [];
        foreach ($res['included'] ?? [] as $inc) {
            if (($inc['type'] ?? '') === 'user_role--user_role') {
                $role_names[(string) ($inc['id'] ?? '')] = (string) ($inc['attributes']['drupal_internal__id'] ?? '');
            }
        }

        foreach ($res['data'] ?? [] as $row) {
            $attrs = $row['attributes'] ?? [];
            $name  = (string) ($attrs['name'] ?? '');

            //Nothing to key on — the anonymous row (uid 0) has no name.
            if ($name === '') {
                continue;
            }

            //null, not [], when the relationship is absent — the same rule
            //as the single lookup. An unreadable role list is not an empty
            //one, and the caller has a separate answer for "cannot tell".
            $roles = null;

            if (isset($row['relationships']['roles'])) {
                $roles = [];
                foreach ($row['relationships']['roles']['data'] ?? [] as $ref) {
                    $machine = $role_names[(string) ($ref['id'] ?? '')] ?? '';
                    //'authenticated' is stripped for the same reason the single
                    //lookup strips it: every account has it, so carrying it
                    //would say nothing.
                    if ($machine !== '' && $machine !== 'authenticated') {
                        $roles[] = $machine;
                    }
                }
            }

            $accounts[$name] = [
                'uid'           => (int) ($attrs['drupal_internal__uid'] ?? 0),
                'uuid'          => (string) ($row['id'] ?? ''),
                'name'          => $name,
                'mail'          => (string) ($attrs['mail'] ?? ''),
                //null when Drupal did not return it — "cannot tell" is not
                //the same as "blocked". Defaulting absent to false once
                //reported a live admin account as blocked.
                'status'        => array_key_exists('status', $attrs) ? (bool) $attrs['status'] : null,
                'roles'         => $roles,
                //Raw, so a caller with site-specific fields (a taxonomy
                //relationship this class does not know the name of) can
                //read them without this class knowing what they are.
                'relationships' => $row['relationships'] ?? [],
            ];
        }

        return $accounts;
    }

    /**
     * Resolve a role machine name to its UUID, which is how JSON:API
     * relationships reference it. The role list is small, so it is fetched
     * once and cached for the life of this instance.
     */
    private function roleUuid(string $machine_name): ?string
    {
        if (!$this->roleUuids) {
            $res = $this->request('GET', '/jsonapi/user_role/user_role?page[limit]=100');

            foreach ($res['data'] ?? [] as $row) {
                $id = $row['attributes']['drupal_internal__id'] ?? null;
                if ($id) {
                    $this->roleUuids[$id] = (string) $row['id'];
                }
            }
        }

        return $this->roleUuids[$machine_name] ?? null;
    }

    /** Build a JSON:API relationship array from role machine names. */
    private function roleRelationship(array $roles): array
    {
        $data = [];

        foreach ($roles as $role) {
            //'authenticated' is implicit on every account and Drupal
            //rejects being told about it explicitly.
            if (!is_string($role) || $role === '' || $role === 'authenticated') {
                continue;
            }

            $uuid = $this->roleUuid($role);

            if (!$uuid) {
                throw new DrupalError("No Drupal role with the machine name '{$role}'.");
            }

            $data[] = ['type' => 'user_role--user_role', 'id' => $uuid];
        }

        return $data;
    }

    /**
     * Create an account.
     *
     * $attributes and $relationships are the caller's: this class adds no
     * site-specific fields (no field_department, no CAS username — those
     * belong to the module that knows about them). $roles is a convenience
     * — role machine names, merged into $relationships['roles'] — because
     * every caller needs roles and resolving a role's UUID is this class's
     * job (roleUuid()).
     *
     * @param array $attributes    JSON:API attributes (name, mail, and whatever
     *                             profile fields the caller's Drupal site has);
     *                             'status' and 'pass' are filled in if absent
     * @param array $relationships JSON:API relationships, caller-built (e.g.
     *                             field_department => ['data' => [...]])
     * @param array $roles         role machine names
     * @return array the created user, in the shape findUser() returns
     */
    public function createAccount(array $attributes, array $relationships = [], array $roles = []): array
    {
        $attributes += [
            'status' => true,
            //These accounts commonly authenticate some other way (CAS,
            //SSO), so the local password is often never used — but Drupal
            //wants one, so it gets an unguessable one unless the caller
            //supplied its own.
            'pass'   => bin2hex(random_bytes(16)),
        ];

        $role_data = $this->roleRelationship($roles);
        if ($role_data) {
            $relationships['roles'] = ['data' => $role_data];
        }

        $body = ['data' => ['type' => 'user--user', 'attributes' => $attributes]];

        if ($relationships) {
            $body['data']['relationships'] = $relationships;
        }

        $res = $this->request('POST', '/jsonapi/user/user', $body);
        $row = $res['data'] ?? null;

        if (!$row) {
            throw new DrupalError('Drupal accepted the account creation but returned no user.');
        }

        $attrs = $row['attributes'] ?? [];

        return [
            'uid'    => (int) ($attrs['drupal_internal__uid'] ?? 0),
            'uuid'   => (string) ($row['id'] ?? ''),
            'name'   => (string) ($attrs['name'] ?? ($attributes['name'] ?? '')),
            'mail'   => (string) ($attrs['mail'] ?? ($attributes['mail'] ?? '')),
            'status' => (bool) ($attrs['status'] ?? true),
            'roles'  => array_values(array_filter($roles, static fn($r) => $r !== 'authenticated')),
        ];
    }

    /**
     * The roles currently on an account, found by its JSON:API UUID.
     *
     * null, not [], when the roles relationship is absent — the same rule
     * as findUser()/listUsers(): an unreadable role list is not an empty
     * one.
     *
     * @return string[]|null
     */
    public function getRoles(string $uuid): ?array
    {
        $res = $this->request('GET', '/jsonapi/user/user/' . rawurlencode($uuid) . '?include=roles');

        if (!isset($res['data']['relationships']['roles'])) {
            return null;
        }

        $roles = [];

        foreach ($res['included'] ?? [] as $inc) {
            if (($inc['type'] ?? '') === 'user_role--user_role') {
                $name = $inc['attributes']['drupal_internal__id'] ?? null;
                if ($name && $name !== 'authenticated') {
                    $roles[] = $name;
                }
            }
        }

        return $roles;
    }

    /**
     * Replace an account's roles outright.
     *
     * @param string $uuid  the user's JSON:API id
     * @param array  $roles machine names
     * @return string[] the roles now set
     */
    public function setRoles(string $uuid, array $roles): array
    {
        $roles = array_values(array_unique(array_filter(
            $roles,
            static fn($r) => is_string($r) && $r !== '' && $r !== 'authenticated'
        )));

        $this->request('PATCH', '/jsonapi/user/user/' . $uuid, [
            'data' => [
                'type'          => 'user--user',
                'id'            => $uuid,
                'relationships' => ['roles' => ['data' => $this->roleRelationship($roles)]],
            ],
        ]);

        return $roles;
    }

    /**
     * Add roles, keeping the ones already there.
     *
     * Reads the current set first: a PATCH replaces the whole relationship,
     * so sending only the new role would silently strip the rest.
     */
    public function addRoles(string $email_or_username, array $roles): array
    {
        $user = $this->findUser($email_or_username);

        if (!$user) {
            throw new DrupalError('No Drupal account found for: ' . $email_or_username);
        }

        //Refuse rather than guess. Setting roles replaces the whole list,
        //so working from a role set we were not allowed to read could strip
        //everything the person has.
        if ($user['roles'] === null) {
            throw new DrupalError(
                'Cannot add roles for ' . $email_or_username . ': Drupal did not disclose the current roles. '
                . 'The API account needs "Administer users" and "Administer permissions", and basic_auth must be enabled.'
            );
        }

        return $this->setRoles($user['uuid'], array_merge($user['roles'], $roles));
    }

    /** Remove roles, keeping the rest. */
    public function removeRoles(string $email_or_username, array $roles): array
    {
        $user = $this->findUser($email_or_username);

        if (!$user) {
            throw new DrupalError('No Drupal account found for: ' . $email_or_username);
        }

        //Refuse rather than guess. Setting roles replaces the whole list,
        //so working from a role set we were not allowed to read could strip
        //everything the person has.
        if ($user['roles'] === null) {
            throw new DrupalError(
                'Cannot remove roles for ' . $email_or_username . ': Drupal did not disclose the current roles. '
                . 'The API account needs "Administer users" and "Administer permissions", and basic_auth must be enabled.'
            );
        }

        return $this->setRoles($user['uuid'], array_values(array_diff($user['roles'], $roles)));
    }

    /** Set status on an account found by email or username. */
    private function setStatus(string $email_or_username, bool $active): string
    {
        $user = $this->findUser($email_or_username);

        if (!$user) {
            throw new DrupalError('No Drupal account found for: ' . $email_or_username);
        }

        $this->request('PATCH', '/jsonapi/user/user/' . $user['uuid'], [
            'data' => [
                'type'       => 'user--user',
                'id'         => $user['uuid'],
                'attributes' => ['status' => $active],
            ],
        ]);

        return $user['name'] . ($active ? ' reactivated!' : ' deactivated!');
    }

    /*
     * Block an account. Never deletes: deleting a Drupal user destroys or
     * reassigns their content, which is not a call an automated job should
     * make.
     * */
    public function block(string $email_or_username): string
    {
        return $this->setStatus($email_or_username, false);
    }

    public function unblock(string $email_or_username): string
    {
        return $this->setStatus($email_or_username, true);
    }

    /**
     * The selectable terms in a vocabulary, for building a form control.
     *
     * Read these rather than hardcoding UUIDs. Term ids are stable across
     * environments but **UUIDs are not** — dev, test and live hold separate
     * databases, so a UUID copied from one refers to nothing on another.
     * Anything stored long-term should key on the tid and resolve the UUID
     * at send time (termUuidByTid()).
     *
     * @param  string $vocabulary machine name, e.g. 'tags'
     * @return list<array{tid:int,uuid:string,name:string,parent:?string}> sorted by name
     */
    public function terms(string $vocabulary): array
    {
        $vocabulary = trim($vocabulary);

        if ($vocabulary === '') {
            throw new InvalidArgumentException('terms() needs a vocabulary machine name.');
        }

        if (isset($this->terms[$vocabulary])) {
            return $this->terms[$vocabulary];
        }

        //200 is comfortably above most vocabularies' size while staying
        //under JSON:API's default 50-per-page ceiling being a surprise.
        $res = $this->request(
            'GET',
            '/jsonapi/taxonomy_term/' . rawurlencode($vocabulary) . '?page[limit]=200&sort=name'
        );

        $options = [];

        foreach ($res['data'] ?? [] as $row) {
            $uuid = (string) ($row['id'] ?? '');

            if ($uuid === '') {
                continue;
            }

            //JSON:API answers the parent of a ROOT term with the reserved
            //id 'virtual' rather than omitting the relationship, so an
            //untested `isset` reads every top-level term as having a parent
            //it does not have. Normalised to null here, once, so no caller
            //has to know.
            $parent = $row['relationships']['parent']['data'][0]['id'] ?? null;

            $options[] = [
                'tid'    => (int) ($row['attributes']['drupal_internal__tid'] ?? 0),
                'uuid'   => $uuid,
                'name'   => (string) ($row['attributes']['name'] ?? ''),
                'parent' => ($parent === null || $parent === 'virtual') ? null : (string) $parent,
            ];
        }

        return $this->terms[$vocabulary] = $options;
    }

    /**
     * The UUID of one term, found by its integer id.
     *
     * The bridge for anything that stored a tid — a roster row, a form
     * value — and now needs the UUID a JSON:API relationship wants.
     */
    public function termUuidByTid(string $vocabulary, int $tid): ?string
    {
        foreach ($this->terms($vocabulary) as $term) {
            if ($term['tid'] === $tid) {
                return $term['uuid'];
            }
        }

        return null;
    }

    /** @return array{status:int, body:string, redirect:string, error?:string} */
    private static function curl(string $method, string $url, array $headers, ?string $body): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS | CURLPROTO_HTTP,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $resp     = curl_exec($ch);
        $status   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $redirect = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        $error    = curl_error($ch);

        return ['status' => $resp === false ? 0 : $status, 'body' => (string) $resp, 'redirect' => $redirect, 'error' => $error];
    }
}
