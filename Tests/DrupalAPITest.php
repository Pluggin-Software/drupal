<?php

declare(strict_types=1);

namespace estuaries_modules\Drupal\Tests;

use estuaries\Core;
use estuaries\Integrations;
use estuaries_modules\Drupal\DrupalAPI;
use estuaries_modules\Drupal\DrupalError;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Tests\Support\FakeDB;

/**
 * estuaries_modules\Drupal\DrupalAPI (ported from core's DrupalClient in
 * 1.0.0, the Drupal connector package; built core 2.112.0/2.112.1): the
 * generic JSON:API calls — no Sea Grant specifics (mdsg_departments,
 * field_department, field_mdsg_team, the CAS username route) — those are
 * StaffWorkflow's own, composed through createAccount()'s and
 * listUsers()'s caller-supplied/raw relationships. Nothing here reaches the
 * network: every call goes through the transport seam.
 */
final class DrupalAPITest extends TestCase
{
    /** @var list<array{method:string,url:string,headers:array,body:?string}> */
    private array $calls = [];

    protected function setUp(): void
    {
        $this->calls = [];
        Integrations::reset();
    }

    protected function tearDown(): void
    {
        Integrations::reset();
    }

    /** @param list<array{status:int, body?:string, redirect?:string, error?:string}> $answers */
    private function api(array $answers, string $site = 'https://www.example.org/'): DrupalAPI
    {
        return new DrupalAPI($site, 'intranet-api', 's3cret', function (string $method, string $url, array $headers, ?string $body) use (&$answers) {
            $this->calls[] = compact('method', 'url', 'headers', 'body');

            return array_shift($answers) + ['body' => '', 'redirect' => '', 'error' => ''];
        });
    }

    /* ── request() ───────────────────────────────────────────────────── */

    public function testARequestSendsBasicAuthAndJsonApiHeadersToTheSite(): void
    {
        $api = $this->api([['status' => 200, 'body' => '{}']]);

        $api->request('GET', '/jsonapi');

        self::assertSame('https://www.example.org/jsonapi', $this->calls[0]['url']);
        self::assertContains('Authorization: Basic ' . base64_encode('intranet-api:s3cret'), $this->calls[0]['headers']);
        self::assertContains('Accept: application/vnd.api+json', $this->calls[0]['headers']);
    }

    /**
     * A caller with a non-JSON:API route (StaffWorkflow's CAS username PATCH
     * is a plain REST endpoint, not a JSON:API resource) passes its own
     * $accept, which must replace JSON:API's media type in both the Accept
     * and Content-Type headers, not merely add to it.
     */
    public function testRequestSendsTheGivenAcceptInsteadOfJsonApis(): void
    {
        $api = $this->api([['status' => 200, 'body' => '{}']]);

        $api->request('PATCH', '/api/cas/username/42', ['cas_username' => 'jdoe'], 'application/json');

        self::assertContains('Accept: application/json', $this->calls[0]['headers']);
        self::assertContains('Content-Type: application/json', $this->calls[0]['headers']);
        self::assertNotContains('Accept: application/vnd.api+json', $this->calls[0]['headers']);
    }

    public function testARedirectNamesTheNewAddressAndIsNotFollowed(): void
    {
        $api = $this->api([['status' => 301, 'redirect' => 'https://www.example.org/jsonapi']], 'https://example.org');

        try {
            $api->request('GET', '/jsonapi');
            self::fail('expected a DrupalError');
        } catch (DrupalError $e) {
            self::assertSame(
                'Drupal answered 301: the site has moved from https://example.org to https://www.example.org. '
                . 'Set the Drupal site address on Admin → Integrations → Drupal to https://www.example.org.',
                $e->getMessage()
            );
        }

        self::assertCount(1, $this->calls);
    }

    public function testATransportFailureIsAnErrorNotAnEmptyAnswer(): void
    {
        $api = $this->api([['status' => 0, 'error' => 'Could not resolve host']]);

        try {
            $api->request('GET', '/jsonapi');
            self::fail('expected a DrupalError');
        } catch (DrupalError $e) {
            self::assertStringStartsWith('Could not reach Drupal at https://www.example.org: Could not resolve host', $e->getMessage());
        }
    }

    public function testA404OnJsonApiSaysToEnableTheModule(): void
    {
        $api = $this->api([['status' => 404]]);

        try {
            $api->request('GET', '/jsonapi/user/user');
            self::fail('expected a DrupalError');
        } catch (DrupalError $e) {
            self::assertStringContainsString('enable the core "jsonapi" module', $e->getMessage());
            self::assertSame(404, $e->getCode());
        }
    }

    public function testAnErrorEnvelopeBecomesItsTitleAndDetail(): void
    {
        $api = $this->api([[
            'status' => 422,
            'body'   => json_encode(['errors' => [['title' => 'Unprocessable', 'detail' => 'name taken']]]),
        ]]);

        try {
            $api->request('POST', '/jsonapi/user/user', ['data' => []]);
            self::fail('expected a DrupalError');
        } catch (DrupalError $e) {
            self::assertStringContainsString('failed (422): Unprocessable name taken', $e->getMessage());
            self::assertSame(422, $e->getCode());
        }
    }

    public function testNoSecretIsEverInAMessage(): void
    {
        $cases = [
            fn() => $this->api([['status' => 301, 'redirect' => 'https://www.example.org/jsonapi']], 'https://example.org'),
            fn() => $this->api([['status' => 0, 'error' => 'Could not resolve host']]),
            fn() => $this->api([['status' => 404]]),
            fn() => $this->api([[
                'status' => 422,
                'body'   => json_encode(['errors' => [['title' => 'Unprocessable', 'detail' => 'name taken']]]),
            ]]),
        ];

        $secret = base64_encode('intranet-api:s3cret');

        foreach ($cases as $make) {
            try {
                $make()->request('GET', '/jsonapi');
                self::fail('expected a DrupalError');
            } catch (DrupalError $e) {
                self::assertStringNotContainsString('s3cret', $e->getMessage());
                self::assertStringNotContainsString($secret, $e->getMessage());
            }
        }
    }

    /* ── test() ──────────────────────────────────────────────────────── */

    public function testTestIsConnectedOnlyWhenTheLoginWasAccepted(): void
    {
        $connected = $this->api([[
            'status' => 200,
            'body'   => json_encode(['meta' => ['links' => ['me' => ['meta' => ['id' => 'u1']]]]]),
        ]]);
        self::assertSame('connected', $connected->test());

        $anonymous = $this->api([[
            'status' => 200,
            'body'   => json_encode(['meta' => ['links' => []]]),
        ]]);
        self::assertStringContainsString('did not accept the API username and password', $anonymous->test());
    }

    /* ── findUser() ──────────────────────────────────────────────────── */

    public function testFindUserByEmailThenUsername(): void
    {
        $api = $this->api([
            ['status' => 200, 'body' => json_encode(['data' => []])],
            ['status' => 200, 'body' => json_encode([
                'data' => [[
                    'type'       => 'user--user',
                    'id'         => 'uuid-1',
                    'attributes' => [
                        'drupal_internal__uid' => 7,
                        'name'                 => 'jdoe',
                        'mail'                 => 'jdoe@example.org',
                        'status'               => true,
                    ],
                    'relationships' => ['roles' => ['data' => [['id' => 'role-uuid']]]],
                ]],
                'included' => [[
                    'type'       => 'user_role--user_role',
                    'id'         => 'role-uuid',
                    'attributes' => ['drupal_internal__id' => 'editor'],
                ]],
            ])],
        ]);

        $user = $api->findUser('jdoe@example.org');

        self::assertSame([
            'uid'    => 7,
            'uuid'   => 'uuid-1',
            'name'   => 'jdoe',
            'mail'   => 'jdoe@example.org',
            'status' => true,
            'roles'  => ['editor'],
        ], $user);

        self::assertStringContainsString('filter[mail]=', $this->calls[0]['url']);
        self::assertStringContainsString('filter[name]=', $this->calls[1]['url']);
    }

    /**
     * Kevin 2026-12-18 (Task 1 review): "cannot tell" is not "blocked" —
     * an absent `status` attribute must read as null, never default to
     * false, which once reported a live admin account as blocked.
     */
    public function testFindUserStatusIsNullWhenDrupalDidNotDiscloseIt(): void
    {
        $api = $this->api([
            ['status' => 200, 'body' => json_encode(['data' => []])],
            ['status' => 200, 'body' => json_encode([
                'data' => [[
                    'type'       => 'user--user',
                    'id'         => 'uuid-1',
                    'attributes' => [
                        'drupal_internal__uid' => 7,
                        'name'                 => 'jdoe',
                        'mail'                 => 'jdoe@example.org',
                        // no 'status': Drupal withheld it.
                    ],
                    'relationships' => ['roles' => ['data' => []]],
                ]],
            ])],
        ]);

        $user = $api->findUser('jdoe@example.org');

        self::assertNull($user['status']);
        self::assertSame([], $user['roles']);
    }

    /**
     * Kevin 2026-12-18 (Task 1 review): an unreadable role list is not an
     * empty one — the roles relationship simply being absent must read as
     * null, never [], so a caller's "remove role" diff cannot wipe
     * everything the person has by mistake.
     */
    public function testFindUserRolesAreNullWhenTheRelationshipIsAbsent(): void
    {
        $api = $this->api([
            ['status' => 200, 'body' => json_encode(['data' => []])],
            ['status' => 200, 'body' => json_encode([
                'data' => [[
                    'type'       => 'user--user',
                    'id'         => 'uuid-1',
                    'attributes' => [
                        'drupal_internal__uid' => 7,
                        'name'                 => 'jdoe',
                        'mail'                 => 'jdoe@example.org',
                        'status'               => true,
                    ],
                    // no 'relationships' key: roles were not disclosed.
                ]],
            ])],
        ]);

        $user = $api->findUser('jdoe@example.org');

        self::assertTrue($user['status']);
        self::assertNull($user['roles']);
    }

    /**
     * Drupal refuses to filter on `mail` unless the API account can read
     * other people's email addresses. That is reported, but only if the
     * username filter ALSO turns up nothing — it should not stop the
     * fallback from finding the account.
     */
    public function testFindUserFallsBackToUsernameWhenTheMailFilterIsRefused(): void
    {
        $api = $this->api([
            ['status' => 403, 'body' => json_encode(['errors' => [[
                'title'  => 'Forbidden',
                'detail' => 'The current user is not authorized to filter by mail on this resource.',
            ]]])],
            ['status' => 200, 'body' => json_encode(['data' => [[
                'type'       => 'user--user',
                'id'         => 'uuid-1',
                'attributes' => ['drupal_internal__uid' => 7, 'name' => 'jdoe', 'mail' => 'jdoe@example.org', 'status' => true],
                'relationships' => ['roles' => ['data' => []]],
            ]]])],
        ]);

        $user = $api->findUser('jdoe');

        self::assertSame('jdoe', $user['name']);
        self::assertCount(2, $this->calls);
    }

    public function testFindUserThrowsTheFilterRefusalWhenNothingMatchesAtAll(): void
    {
        $api = $this->api([
            ['status' => 403, 'body' => json_encode(['errors' => [[
                'title'  => 'Forbidden',
                'detail' => 'The current user is not authorized to filter by mail on this resource.',
            ]]])],
            ['status' => 200, 'body' => json_encode(['data' => []])],
        ]);

        try {
            $api->findUser('jdoe@example.org');
            self::fail('expected a DrupalError');
        } catch (DrupalError $e) {
            self::assertStringContainsString('not authorized to filter', $e->getMessage());
            self::assertStringContainsString('Administer users', $e->getMessage());
        }
    }

    /* ── listUsers() ─────────────────────────────────────────────────── */

    public function testListUsersFollowsANextLinkOnlyOnThisSite(): void
    {
        $api = $this->api([
            ['status' => 200, 'body' => json_encode([
                'data' => [[
                    'type'          => 'user--user',
                    'id'            => 'uuid-1',
                    'attributes'    => ['drupal_internal__uid' => 1, 'name' => 'alice', 'mail' => 'alice@example.org', 'status' => true],
                    'relationships' => ['roles' => ['data' => []]],
                ]],
                'links' => ['next' => ['href' => 'https://www.example.org/jsonapi/user/user?page[offset]=50']],
            ])],
            ['status' => 200, 'body' => json_encode([
                'data' => [[
                    'type'          => 'user--user',
                    'id'            => 'uuid-2',
                    'attributes'    => ['drupal_internal__uid' => 2, 'name' => 'bob', 'mail' => 'bob@example.org', 'status' => true],
                    'relationships' => ['roles' => ['data' => []]],
                ]],
                'links' => ['next' => ['href' => 'https://evil.example/jsonapi/user/user?page[offset]=100']],
            ])],
        ]);

        $result = $api->listUsers();

        self::assertCount(2, $this->calls);
        self::assertFalse($result['complete']);
        self::assertArrayHasKey('alice', $result['accounts']);
        self::assertArrayHasKey('bob', $result['accounts']);
        self::assertArrayHasKey('relationships', $result['accounts']['alice']);
        self::assertArrayHasKey('relationships', $result['accounts']['bob']);
    }

    /**
     * Final review (2026-12-18): a bare prefix match (str_starts_with($next,
     * $this->site)) let a look-alike host through —
     * https://www.example.org.evil.com/… starts with https://www.example.org
     * too. The next link must start with this site's own address PLUS a
     * slash, which a different host sharing the same prefix never does.
     */
    public function testListUsersRefusesALookAlikeHostOnTheNextLink(): void
    {
        $api = $this->api([
            ['status' => 200, 'body' => json_encode([
                'data' => [[
                    'type'          => 'user--user',
                    'id'            => 'uuid-1',
                    'attributes'    => ['drupal_internal__uid' => 1, 'name' => 'alice', 'mail' => 'alice@example.org', 'status' => true],
                    'relationships' => ['roles' => ['data' => []]],
                ]],
                'links' => ['next' => ['href' => 'https://www.example.org.evil.com/jsonapi/user/user?page[offset]=50']],
            ])],
        ]);

        $result = $api->listUsers();

        self::assertCount(1, $this->calls, 'the look-alike host must never be fetched');
        self::assertFalse($result['complete']);
        self::assertStringContainsString('which is not this site', $result['error']);
    }

    public function testListUsersStopsAtMaxPagesAndReportsIncomplete(): void
    {
        $page = static fn(int $n): array => [
            'status' => 200,
            'body'   => json_encode([
                'data' => [[
                    'type'          => 'user--user',
                    'id'            => "uuid-{$n}",
                    'attributes'    => ['drupal_internal__uid' => $n, 'name' => "user{$n}", 'mail' => "user{$n}@example.org", 'status' => true],
                    'relationships' => ['roles' => ['data' => []]],
                ]],
                'links' => ['next' => ['href' => 'https://www.example.org/jsonapi/user/user?page[offset]=' . ($n * 50)]],
            ]),
        ];

        $api = $this->api([$page(1), $page(2), $page(3)]);

        $result = $api->listUsers(50, 3);

        self::assertCount(3, $this->calls, 'the runaway cursor must stop at max_pages');
        self::assertFalse($result['complete']);
        self::assertStringContainsString('Stopped after 3 pages', $result['error']);
    }

    /** Kevin 2026-12-18 (Task 1 review): same null meanings as findUser(). */
    public function testListUsersStatusAndRolesAreNullWhenUndisclosed(): void
    {
        $api = $this->api([
            ['status' => 200, 'body' => json_encode([
                'data' => [[
                    'type'       => 'user--user',
                    'id'         => 'uuid-1',
                    'attributes' => ['drupal_internal__uid' => 1, 'name' => 'alice', 'mail' => 'alice@example.org'],
                    // no 'status' attribute, no 'relationships' key.
                ]],
            ])],
        ]);

        $result = $api->listUsers();

        self::assertNull($result['accounts']['alice']['status']);
        self::assertNull($result['accounts']['alice']['roles']);
    }

    /* ── roles ───────────────────────────────────────────────────────── */

    public function testSetRolesPatchesTheRelationship(): void
    {
        $api = $this->api([
            ['status' => 200, 'body' => json_encode(['data' => [[
                'type'       => 'user_role--user_role',
                'id'         => 'editor-uuid',
                'attributes' => ['drupal_internal__id' => 'editor'],
            ]]])],
            ['status' => 200, 'body' => '{}'],
        ]);

        $roles = $api->setRoles('u1', ['editor']);

        self::assertSame(['editor'], $roles);
        self::assertSame('PATCH', $this->calls[1]['method']);
        self::assertSame('https://www.example.org/jsonapi/user/user/u1', $this->calls[1]['url']);
        self::assertStringContainsString('user_role--user_role', (string) $this->calls[1]['body']);
    }

    public function testGetRolesIsNullWhenTheRelationshipIsAbsent(): void
    {
        $api = $this->api([
            ['status' => 200, 'body' => json_encode(['data' => [
                'type'       => 'user--user',
                'id'         => 'u1',
                'attributes' => ['name' => 'alice'],
                // no 'relationships' key: roles were not disclosed.
            ]])],
        ]);

        self::assertNull($api->getRoles('u1'));
    }

    public function testGetRolesIsAListWhenDisclosed(): void
    {
        $api = $this->api([
            ['status' => 200, 'body' => json_encode([
                'data' => [
                    'type'          => 'user--user',
                    'id'            => 'u1',
                    'attributes'    => ['name' => 'alice'],
                    'relationships' => ['roles' => ['data' => [['id' => 'role-uuid']]]],
                ],
                'included' => [[
                    'type'       => 'user_role--user_role',
                    'id'         => 'role-uuid',
                    'attributes' => ['drupal_internal__id' => 'editor'],
                ]],
            ])],
        ]);

        self::assertSame(['editor'], $api->getRoles('u1'));
    }

    /**
     * Kevin 2026-12-18 (Task 1 review): setting roles replaces the whole
     * relationship, so working from a role set we were not allowed to read
     * could strip everything the person has — addRoles()/removeRoles()
     * must refuse rather than guess, and write nothing.
     */
    public function testAddRolesRefusesWhenRolesAreUndisclosed(): void
    {
        $api = $this->api([
            ['status' => 200, 'body' => json_encode(['data' => []])],
            ['status' => 200, 'body' => json_encode(['data' => [[
                'type'       => 'user--user',
                'id'         => 'uuid-1',
                'attributes' => ['drupal_internal__uid' => 1, 'name' => 'alice', 'mail' => 'alice@example.org', 'status' => true],
                // no 'relationships' key: roles were not disclosed.
            ]]])],
        ]);

        try {
            $api->addRoles('alice', ['editor']);
            self::fail('expected a DrupalError');
        } catch (DrupalError $e) {
            self::assertStringContainsString('did not disclose the current roles', $e->getMessage());
        }

        //Only the two findUser lookups (mail, then name) — no PATCH was sent.
        self::assertCount(2, $this->calls);
    }

    public function testRemoveRolesRefusesWhenRolesAreUndisclosed(): void
    {
        $api = $this->api([
            ['status' => 200, 'body' => json_encode(['data' => []])],
            ['status' => 200, 'body' => json_encode(['data' => [[
                'type'       => 'user--user',
                'id'         => 'uuid-1',
                'attributes' => ['drupal_internal__uid' => 1, 'name' => 'alice', 'mail' => 'alice@example.org', 'status' => true],
                // no 'relationships' key: roles were not disclosed.
            ]]])],
        ]);

        try {
            $api->removeRoles('alice', ['editor']);
            self::fail('expected a DrupalError');
        } catch (DrupalError $e) {
            self::assertStringContainsString('did not disclose the current roles', $e->getMessage());
        }

        //Only the two findUser lookups (mail, then name) — no PATCH was sent.
        self::assertCount(2, $this->calls);
    }

    /* ── block / unblock ─────────────────────────────────────────────── */

    public function testBlockSetsStatusFalse(): void
    {
        $api = $this->api([
            ['status' => 200, 'body' => json_encode(['data' => []])],
            ['status' => 200, 'body' => json_encode(['data' => [[
                'type'       => 'user--user',
                'id'         => 'uuid-1',
                'attributes' => ['drupal_internal__uid' => 1, 'name' => 'alice', 'mail' => 'alice@example.org', 'status' => true],
            ]]])],
            ['status' => 200, 'body' => '{}'],
        ]);

        $message = $api->block('alice');

        self::assertSame('alice deactivated!', $message);
        self::assertSame('PATCH', $this->calls[2]['method']);
        self::assertStringContainsString('"status":false', (string) $this->calls[2]['body']);
    }

    public function testUnblockSetsStatusTrue(): void
    {
        $api = $this->api([
            ['status' => 200, 'body' => json_encode(['data' => []])],
            ['status' => 200, 'body' => json_encode(['data' => [[
                'type'       => 'user--user',
                'id'         => 'uuid-1',
                'attributes' => ['drupal_internal__uid' => 1, 'name' => 'alice', 'mail' => 'alice@example.org', 'status' => false],
            ]]])],
            ['status' => 200, 'body' => '{}'],
        ]);

        $message = $api->unblock('alice');

        self::assertSame('alice reactivated!', $message);
        self::assertSame('PATCH', $this->calls[2]['method']);
        self::assertStringContainsString('"status":true', (string) $this->calls[2]['body']);
    }

    /* ── terms ───────────────────────────────────────────────────────── */

    public function testTermsListsAVocabularyWithParents(): void
    {
        $api = $this->api([
            ['status' => 200, 'body' => json_encode(['data' => [
                [
                    'type'       => 'taxonomy_term--tags',
                    'id'         => 'parent-uuid',
                    'attributes' => ['drupal_internal__tid' => 1, 'name' => 'Parent'],
                ],
                [
                    'type'          => 'taxonomy_term--tags',
                    'id'            => 'child-uuid',
                    'attributes'    => ['drupal_internal__tid' => 2, 'name' => 'Child'],
                    'relationships' => ['parent' => ['data' => [['id' => 'parent-uuid']]]],
                ],
            ]])],
        ]);

        $terms = $api->terms('tags');

        self::assertSame([
            ['tid' => 1, 'uuid' => 'parent-uuid', 'name' => 'Parent', 'parent' => null],
            ['tid' => 2, 'uuid' => 'child-uuid', 'name' => 'Child', 'parent' => 'parent-uuid'],
        ], $terms);
    }

    /* ── createAccount() ─────────────────────────────────────────────── */

    public function testCreateAccountPostsAttributesRelationshipsAndRoles(): void
    {
        $api = $this->api([
            ['status' => 200, 'body' => json_encode(['data' => [[
                'type'       => 'user_role--user_role',
                'id'         => 'editor-uuid',
                'attributes' => ['drupal_internal__id' => 'editor'],
            ]]])],
            ['status' => 201, 'body' => json_encode(['data' => [
                'type'       => 'user--user',
                'id'         => 'new-uuid',
                'attributes' => ['drupal_internal__uid' => 9, 'name' => 'newperson', 'mail' => 'new@example.org', 'status' => true],
            ]])],
        ]);

        $created = $api->createAccount(
            ['name' => 'newperson', 'mail' => 'new@example.org'],
            ['field_department' => ['data' => ['type' => 'taxonomy_term--tags', 'id' => 'dept-uuid']]],
            ['editor']
        );

        self::assertSame([
            'uid'    => 9,
            'uuid'   => 'new-uuid',
            'name'   => 'newperson',
            'mail'   => 'new@example.org',
            'status' => true,
            'roles'  => ['editor'],
        ], $created);

        self::assertSame('POST', $this->calls[1]['method']);
        self::assertStringContainsString('field_department', (string) $this->calls[1]['body']);
        self::assertStringContainsString('user_role--user_role', (string) $this->calls[1]['body']);
    }

    /* ── for_core() ──────────────────────────────────────────────────── */

    public function testForCoreReadsTheStoredValues(): void
    {
        $cache = new ReflectionProperty(Integrations::class, 'declared');
        $cache->setValue(null, [
            'drupal' => Integrations::normalize([
                'label'   => 'Drupal',
                'kind'    => 'none',
                'secrets' => [
                    'base_url' => ['label' => 'Site', 'legacy_config' => 'api.drupal_base_url'],
                    'username' => ['label' => 'User', 'legacy_config' => 'api.drupal_admin_un'],
                    'password' => ['label' => 'Pass', 'legacy_config' => 'api.drupal_admin_pw'],
                ],
            ], 'drupal', 'core'),
        ]);

        $core = (new ReflectionClass(Core::class))->newInstanceWithoutConstructor();
        $core->db          = new FakeDB();   // nothing stored, so config answers
        $core->config_root = sys_get_temp_dir();
        $core->app_root    = sys_get_temp_dir();
        $core->config      = ['api' => [
            'drupal_base_url' => 'https://www.example.org/',
            'drupal_admin_un' => 'intranet-api',
            'drupal_admin_pw' => 's3cret',
        ]];

        $api = DrupalAPI::for_core($core);

        self::assertSame('https://www.example.org', $api->site());
    }
}
