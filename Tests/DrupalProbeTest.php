<?php

declare(strict_types=1);

namespace estuaries_modules\Drupal\Tests;

use estuaries\Core;
use estuaries\Integrations;
use estuaries_modules\Drupal\Drupal;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Tests\Support\FakeDB;

/**
 * Drupal::probe() (core 2.113.0): Admin -> Integrations' connection test for
 * the Drupal card. It composes DrupalAPI::for_core(), DrupalAPI::site() and
 * DrupalAPI::test() — no subclass hook, no fake transport reachable through
 * probe() itself, so this is a composition test:
 *
 *  - no site address yet (for_core() yields an empty site()) -> [null, ...]
 *  - an address that for_core() yields but the real transport cannot reach
 *    -> [false, DrupalAPI::test()'s own "Could not reach Drupal..." message]
 *
 * A reachable/connected case belongs to DrupalAPITest (test() itself is
 * tested there against a fake transport); probe() only needs to be shown it
 * reads the right methods in the right order.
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

    public function testNoSiteAddressYetAnswersNullNotFalse(): void
    {
        $this->declareDrupal();

        self::assertSame([null, 'No site address yet'], Drupal::probe($this->core()));
    }

    /**
     * for_core() yields an address (so site() is not empty), but nothing is
     * listening at it: a closed local port fails fast rather than hanging
     * on the 10s connect timeout, so this stays a quick unit test while
     * still going through the real transport, never a fake one.
     */
    public function testAnUnreachableSiteAnswersFalseWithTheTransportsReason(): void
    {
        $this->declareDrupal();

        $core = $this->core([
            'drupal_base_url' => 'https://127.0.0.1:9',
            'drupal_admin_un' => 'intranet-api',
            'drupal_admin_pw' => 's3cret',
        ]);

        [$ok, $message] = Drupal::probe($core);

        self::assertFalse($ok);
        self::assertStringStartsWith('Could not reach Drupal', $message);
    }
}
