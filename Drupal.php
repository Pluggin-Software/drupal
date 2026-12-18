<?php
declare(strict_types=0);

namespace estuaries_modules\Drupal;

use estuaries\Core;
use estuaries\Modules;
use estuaries\ModulesInterface;

/**
 * Drupal: a connector (core 2.113.0, module.json "type": "integration") — a
 * client class (DrupalAPI) and its declaration (config.php), nothing a
 * person can open. No pages, no admin screen, no widget: it is added from
 * the store (Add Module -> kind=integration) and managed from Admin ->
 * Integrations, where its "base_url", "username" and "password" are
 * entered. StaffWorkflow is its first user
 * (docs/architecture/integrations.md).
 *
 * The signatures below are copied from web/modules/_moduletemplate, with
 * its rout_ methods and page-building helpers removed: a connector has
 * none of either.
 *
 * probe() (core 2.113.0) is called static (config.php's 'probe_static' =>
 * true), so Admin -> Integrations' connection test never builds a Drupal
 * module instance just to ask it a question.
 */
class Drupal extends Modules implements ModulesInterface
{
    /** A connector answers no requests of its own (ModulePackage::integration_problems()). */
    public const REQUEST_METHODS = [];

    function __construct(Core $core, $get = [], $post = [], $session = [], $module_name = __CLASS__, $attachment_id = null, $alternate_url_up_to_module = null, $module_page_vars = null)
    {
        parent::__construct($core, $get, $post, $session, $module_name, $attachment_id, $alternate_url_up_to_module, $module_page_vars);

        $this->module_links(__CLASS__);
        $this->base_url  = $this->url_up_to_module;
        $this->url_array = $this->core->module_url_array;

        $this->loader();

        $this->module_page_vars = is_array($module_page_vars)
            ? $module_page_vars
            : (json_decode((string) $module_page_vars, true) ?? []);
    }

    public function process($get = [], $post = [])
    {
        return null;
    }

    public function add($get = [], $post = []) {}

    public function edit($id, $get = [], $post = []) {}

    public function delete($id, $get = [], $post = []) {}

    public function form_prep(array $vars_array)
    {
        return $vars_array;
    }

    /** Admin → Integrations' connection test: [true|false|null, sentence]; null = not set up yet. */
    public static function probe(Core $core, array $entry = []): array
    {
        $api = DrupalAPI::for_core($core);
        if ($api->site() === '') {
            return [null, 'No site address yet'];
        }

        $result = $api->test();

        return $result === 'connected'
            ? [true, 'Connected to ' . $api->site() . '.']
            : [false, $result];
    }
}
