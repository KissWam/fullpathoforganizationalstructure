<?php

namespace GlpiPlugin\Fullpathoforganizationalstructure\Controller;

use Config;
use Glpi\Controller\AbstractController;
use Session;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Configuration page for the plugin (wrench button in plugin list).
 */
final class ConfigController extends AbstractController
{
    private const CONTEXT = 'plugin:fullpathoforganizationalstructure';

    #[Route('/config', name: 'fpos_config', methods: ['GET', 'POST'])]
    public function __invoke(Request $request): Response
    {
        // Saving plugin settings is a configuration write.
        Session::checkRight('config', UPDATE);

        $message = null;

        if ($request->isMethod('POST')) {
            // CSRF is validated by GLPI core globally for same-origin POSTs.
            Config::setConfigurationValues(self::CONTEXT, [
                'enabled'                => $request->request->get('enabled') === '1' ? '1' : '0',
                'create_missing_parents' => $request->request->get('create_missing_parents') === '1' ? '1' : '0',
                'skip_dc_levels'         => $request->request->get('skip_dc_levels') === '1' ? '1' : '0',
                'root_search_base'       => trim((string) $request->request->get('root_search_base', '')),
            ]);
            $message = __('Configuration saved.', 'fullpathoforganizationalstructure');
        }

        $cfg = Config::getConfigurationValues(self::CONTEXT);

        return $this->render('@fullpathoforganizationalstructure/config.html.twig', [
            'config'  => [
                'enabled'                => (string) ($cfg['enabled'] ?? '1'),
                'create_missing_parents' => (string) ($cfg['create_missing_parents'] ?? '1'),
                'skip_dc_levels'         => (string) ($cfg['skip_dc_levels'] ?? '1'),
                'root_search_base'       => (string) ($cfg['root_search_base'] ?? ''),
            ],
            'message' => $message,
        ]);
    }
}
