<?php

declare(strict_types=1);

namespace estuaries_modules\Drupal\Tests;

use estuaries\Core;
use estuaries\Integrations;
use estuaries_modules\Drupal\Drupal;
use estuaries_modules\Drupal\DrupalAPI;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Tests\Support\FakeDB;

/**
 * Drupal::probe() (core 2.113.0): Admin -> Integrations' connection test for
 * the Drupal card. Its own logic lives in probe_with(DrupalAPI $api), a test
 * seam so this reaches no network: probe() just builds the API through
 * DrupalAPI::for_core() and calls probe_with(), which DrupalAPITest's
 * testForCoreReadsTheStoredValues already pins.
 *
 * Final review (2026-12-18): is_configured() rather than site() alone — a
 * site address with no username or password is still "not set up yet", not
 * a connection attempt against empty credentials — and a failure keeps the
 * old core probe's "Drupal responded: …" wording.
 */
final class DrupalProbeTest extends TestCase
{
    protected function setUp(): void
    {
        Integrations::reset();
    }

    protected function tearDown(): void
    {
        Integrations::reset();
    }

    /** @param list<array{status:int, body?:string, redirect?:string, error?:string}> $answers */
    private function api(string $site, string $username, string $password, array $answers = []): DrupalAPI
    {
        return new DrupalAPI($site, $username, $password, function (string $method, string $url, array $headers, ?string $body) use (&$answers) {
            return array_shift($answers) + ['body' => '', 'redirect' => '', 'error' => ''];
        });
    }

    /** declared('drupal') primed with the real secret definitions, cache only — no file on disk. */
    private function declareDrupal(): void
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
    }

    /** A Core built the way DrupalAPITest's for_core() test builds one — no real Core, ever (NoRealCoreInTestsTest). */
    private function core(array $api = []): Core
    {
        $core = (new ReflectionClass(Core::class))->newInstanceWithoutConstructor();
        $core->db          = new FakeDB();
        $core->config_root = sys_get_temp_dir();
        $core->app_root    = sys_get_temp_dir();
        $core->config      = ['api' => $api];

        return $core;
    }

    /**
     * probe() itself, not just probe_with(): an empty config means
     * for_core() yields an empty site/username/password, so is_configured()
     * answers false before any transport call — this stays network-free
     * while still exercising probe()'s own composition.
     */
    public function testProbeDelegatesToProbeWithThroughForCore(): void
    {
        $this->declareDrupal();

        self::assertSame(
            [null, 'Not set up yet: the site address, API username and password are all needed.'],
            Drupal::probe($this->core())
        );
    }

    public function testNoSiteAddressYetAnswersNullNotSetUpYet(): void
    {
        self::assertSame(
            [null, 'Not set up yet: the site address, API username and password are all needed.'],
            Drupal::probe_with($this->api('', 'intranet-api', 's3cret'))
        );
    }

    public function testNoUsernameYetAnswersNullNotSetUpYet(): void
    {
        self::assertSame(
            [null, 'Not set up yet: the site address, API username and password are all needed.'],
            Drupal::probe_with($this->api('https://www.example.org', '', 's3cret'))
        );
    }

    public function testNoPasswordYetAnswersNullNotSetUpYet(): void
    {
        self::assertSame(
            [null, 'Not set up yet: the site address, API username and password are all needed.'],
            Drupal::probe_with($this->api('https://www.example.org', 'intranet-api', ''))
        );
    }

    public function testConnectedWhenTheLoginWasAccepted(): void
    {
        $api = $this->api('https://www.example.org', 'intranet-api', 's3cret', [[
            'status' => 200,
            'body'   => json_encode(['meta' => ['links' => ['me' => ['meta' => ['id' => 'u1']]]]]),
        ]]);

        self::assertSame([true, 'Connected to https://www.example.org.'], Drupal::probe_with($api));
    }

    public function testFailedCarriesTheOldProbesWording(): void
    {
        $api = $this->api('https://www.example.org', 'intranet-api', 'wrong', [[
            'status' => 200,
            'body'   => json_encode(['meta' => ['links' => []]]),
        ]]);

        [$ok, $message] = Drupal::probe_with($api);

        self::assertFalse($ok);
        self::assertStringStartsWith('Drupal responded: ', $message);
        self::assertStringContainsString('did not accept the API username and password', $message);
    }
}
