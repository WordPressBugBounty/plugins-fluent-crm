<?php

namespace FluentCrm\App\Http\Controllers;

use FluentCrm\App\Modules\MCP\AbilitiesRegistrar;
use FluentCrm\App\Modules\MCP\MCPInit;
use FluentCrm\Framework\Http\Request\Request;
use FluentCrm\Framework\Support\Arr;

/**
 * Settings > MCP endpoints: status, adapter install, enable toggle and client config snippets.
 */
class MCPSettingsController extends Controller
{
    const ADAPTER_PLUGIN_FILE = 'mcp-adapter/mcp-adapter.php';
    const TOOLKIT_PLUGIN_FILE = 'fluent-toolkit/fluent-toolkit.php';

    /**
     * Returns adapter, toolkit and ability status for the MCP settings page.
     */
    public function status()
    {
        if (!function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $adapterInstalled    = $this->isAdapterPresent();
        $toolkitInstalled    = $this->isToolkitPresent();
        $adapterRuntimeAvailable = $this->isAdapterRuntimeAvailable();
        $standaloneActive    = is_plugin_active(self::ADAPTER_PLUGIN_FILE) && $adapterRuntimeAvailable;
        $toolkitActive       = $this->isToolkitLoaded();
        $toolkitAdapterActive = $toolkitActive && $this->isToolkitAdapterAvailable();
        $adapterActive       = $standaloneActive || $toolkitAdapterActive;
        $adapterProvider     = $standaloneActive ? 'plugin' : ($toolkitAdapterActive ? 'toolkit' : '');
        $abilitiesAvailable  = function_exists('wp_register_ability');
        $canAutoInstall      = (bool) apply_filters('fluent_toolkit/can_auto_install', false);

        $toolsCount = $abilitiesAvailable ? $this->countAbilities() : 0;

        $currentUser = wp_get_current_user();

        $isLocalDev = self::detectLocalDevEnvironment();

        return [
            'adapter_installed'    => $adapterInstalled || $toolkitInstalled,
            'adapter_active'       => $adapterActive,
            'adapter_provider'     => $adapterProvider,
            'standalone_adapter_installed' => $adapterInstalled,
            'toolkit_installed'    => $toolkitInstalled,
            'toolkit_active'       => $toolkitActive,
            'toolkit_adapter_available' => $toolkitAdapterActive,
            'adapter_runtime_available' => $adapterRuntimeAvailable,
            'adapter_version'      => $this->detectAdapterVersion(),
            'toolkit_version'      => $this->detectToolkitVersion(),
            'abilities_api_loaded' => $abilitiesAvailable,
            'endpoint_url'         => MCPInit::getEndpointUrl(),
            'tools_count'          => $toolsCount,
            'mcp_enabled'          => fluentcrm_get_option('mcp_enabled', 'yes') === 'yes',
            'pro_active'           => defined('FLUENTCAMPAIGN'),
            'app_passwords_url'    => admin_url('profile.php#application-passwords-section'),
            'plugins_url'          => admin_url('plugins.php'),
            'can_auto_install_adapter' => $canAutoInstall,
            'toolkit_download_url' => 'https://github.com/WPManageNinja/fluent-toolkit',
            'current_user_login'   => $currentUser ? $currentUser->user_login : '',
            'is_local_dev'         => $isLocalDev,
            // null when FluentHub is absent or speaks another contract version: the screen stays as it was.
            'hub'                  => $this->hubState(),
        ];
    }

    /**
     * Turn on the FluentHub MCP server, or another Fluent plugin's MCP on it.
     *
     * Only "on" exists here; switching anything off stays on the FluentHub page. FluentHub
     * checks the user (manage_options) and runs the target plugin's own switch handler.
     * `target` is "hub" or a plugin slug from the hub state's product list.
     */
    public function enableHub(Request $request)
    {
        $target = sanitize_key((string) $request->get('target', 'hub')) ?: 'hub';

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- FluentHub's hook
        $result = apply_filters('fluent_kit/mcp_hub_enable', null, 'fluent-crm', $target);
        $status = is_array($result) ? Arr::get($result, 'status') : null;
        $reason = is_array($result) ? (string) Arr::get($result, 'reason') : '';

        if ($status === 'done') {
            return [
                'hub'     => $this->hubState(),
                'message' => $target === 'hub'
                    ? __('The FluentHub MCP server is on.', 'fluent-crm')
                    : __('On. Your AI app sees it the next time it loads its tools.', 'fluent-crm'),
            ];
        }

        if ($status === 'forbidden') {
            $refusal = $reason === 'product_refused' ? sanitize_text_field((string) Arr::get($result, 'message', '')) : '';

            return $this->sendError([
                'message' => $refusal ?: __('Only a site administrator can turn this on.', 'fluent-crm'),
            ], 403);
        }

        $messages = [
            'adapter_missing'  => __('FluentHub needs a newer MCP adapter before this can be turned on.', 'fluent-crm'),
            'adapter_outdated' => __('FluentHub needs a newer MCP adapter before this can be turned on.', 'fluent-crm'),
            'unknown_product'  => __('FluentHub does not know this plugin.', 'fluent-crm'),
            'not_active'       => __('This plugin is not active on the site.', 'fluent-crm'),
            'no_handler'       => __('This plugin cannot be turned on from here. Use its own MCP settings.', 'fluent-crm'),
        ];

        return $this->sendError([
            'message' => isset($messages[$reason]) ? $messages[$reason] : __('FluentHub is not active on this site.', 'fluent-crm'),
        ], 422);
    }

    /**
     * What the "Connect with one URL" card needs, read from FluentHub through its filter
     * (fluent-toolkit docs/mcp-product-connect.md, contract version 1). No FluentHub class is
     * named here. The per-app instructions are passed on as FluentHub wrote them.
     *
     * @return array|null null when FluentHub is not active or the contract version is unknown
     */
    private function hubState()
    {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- FluentHub's hook
        $state = apply_filters('fluent_kit/mcp_hub_state', null, 'fluent-crm');

        if (!is_array($state) || (int) Arr::get($state, 'version') !== 1 || empty($state['hub']) || empty($state['sign_in']) || empty($state['product'])) {
            return null;
        }

        $clients = [];
        foreach ((array) Arr::get($state, 'clients', []) as $client) {
            if (!is_array($client) || empty($client['key']) || empty($client['snippet'])) {
                continue;
            }
            $clients[] = [
                'key'     => sanitize_key($client['key']),
                'label'   => sanitize_text_field((string) Arr::get($client, 'label', $client['key'])),
                'note'    => sanitize_text_field((string) Arr::get($client, 'note', '')),
                'snippet' => (string) $client['snippet'],
            ];
        }

        $products = [];
        foreach ((array) Arr::get($state, 'products', []) as $product) {
            if (!is_array($product) || empty($product['slug'])) {
                continue;
            }
            $products[] = [
                'slug'       => sanitize_key($product['slug']),
                'name'       => sanitize_text_field((string) Arr::get($product, 'name', $product['slug'])),
                'served'     => !empty($product['served']),
                'can_enable' => !empty($product['can_enable']),
            ];
        }

        return [
            'ready'            => !empty($state['ready']) && $clients,
            'hub_reason'       => sanitize_key((string) Arr::get($state, 'hub.reason', '')),
            'sign_in_reason'   => sanitize_key((string) Arr::get($state, 'sign_in.reason', '')),
            'included'         => !empty($state['product']['included']),
            'user_can_connect' => !empty($state['user_can_connect']),
            'can_manage'       => !empty($state['can_manage']),
            'manage_url'       => esc_url_raw((string) Arr::get($state, 'manage_url', '')),
            'profile_url'      => esc_url_raw((string) Arr::get($state, 'profile_url', '')),
            'clients'          => $clients,
            'products'         => $products,
        ];
    }

    /**
     * Toggles the MCP kill switch (mcp_enabled option), applied on the next request.
     */
    public function toggle(Request $request)
    {
        $value = $request->get('mcp_enabled');
        $enabled = is_string($value) ? ($value === 'yes' || $value === 'true' || $value === '1') : (bool) $value;

        fluentcrm_update_option('mcp_enabled', $enabled ? 'yes' : 'no');

        return [
            'ok'          => true,
            'mcp_enabled' => $enabled,
            'message'     => $enabled
                ? __('MCP tools enabled. New requests will see the FluentCRM abilities.', 'fluent-crm')
                : __('MCP tools disabled. The adapter will no longer report FluentCRM abilities.', 'fluent-crm'),
        ];
    }

    /**
     * One-click FluentHub install, available only when fluent_toolkit/can_auto_install allows it.
     */
    public function installAdapter()
    {
        if (!current_user_can('install_plugins')) {
            return $this->sendError([
                'message' => __('Sorry, you do not have permission to install plugins', 'fluent-crm'),
            ]);
        }

        $canAutoInstall = (bool) apply_filters('fluent_toolkit/can_auto_install', false);
        if (!$canAutoInstall) {
            return $this->sendError([
                'message' => __('Please install FluentHub from GitHub, then reload this page to connect FluentCRM with AI agents.', 'fluent-crm'),
                'toolkit_download_url' => 'https://github.com/WPManageNinja/fluent-toolkit',
            ]);
        }

        do_action('fluent_toolkit/do_auto_install');

        wp_clean_plugins_cache();

        if (!function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $toolkitInstalled = $this->isToolkitPresent();
        $toolkitActive = $this->isToolkitLoaded();
        $adapterRuntimeAvailable = $this->isAdapterRuntimeAvailable();
        $toolkitAdapterAvailable = $toolkitActive && $this->isToolkitAdapterAvailable();
        $isInstalled = $this->isAdapterPresent() || $toolkitInstalled;
        $isActive = (is_plugin_active(self::ADAPTER_PLUGIN_FILE) && $adapterRuntimeAvailable) || $toolkitAdapterAvailable;

        if ($isInstalled && $isActive) {
            $message = __('FluentHub installed and activated. Reload the page to register FluentCRM MCP tools.', 'fluent-crm');
        } elseif ($toolkitInstalled && $toolkitActive) {
            $message = __('FluentHub is installed and active, but this version does not include the bundled MCP adapter yet. Please update FluentHub when the MCP-ready build is available, then reload this page.', 'fluent-crm');
        } elseif ($toolkitInstalled) {
            $message = __('FluentHub is installed but could not be activated automatically. Please activate FluentHub from the Plugins page, then reload this page.', 'fluent-crm');
        } else {
            $message = __('Could not install FluentHub automatically. Please install FluentHub manually, then reload this page.', 'fluent-crm');
        }

        return [
            'is_installed' => $isInstalled,
            'adapter_active' => $isActive,
            'toolkit_active' => $toolkitActive,
            'toolkit_adapter_available' => $toolkitAdapterAvailable,
            'message'      => $message,
        ];
    }

    /**
     * Generates a copy-paste MCP config snippet for the requested client.
     * All clients authenticate with WordPress Application Passwords.
     */
    public function getConfigSnippet(Request $request)
    {
        $client = sanitize_key((string) $request->get('client', 'claude-code'));
        $endpoint = MCPInit::getEndpointUrl();
        // Carries the site address, so an owner of two sites can add both to one app.
        $serverName = MCPInit::clientServerName();
        // local_dev overrides auto-detection in either direction.
        $forceLocalDev = $request->get('local_dev');
        if ($forceLocalDev === 'yes' || $forceLocalDev === '1' || $forceLocalDev === 'true') {
            $isLocalDev = true;
        } elseif ($forceLocalDev === 'no' || $forceLocalDev === '0' || $forceLocalDev === 'false') {
            $isLocalDev = false;
        } else {
            $isLocalDev = self::detectLocalDevEnvironment();
        }

        // The Vue page substitutes these exact tokens with the user's credentials.
        $basicPlaceholder    = '<base64(your-username:application-password)>';
        $usernamePlaceholder = '<your-username>';
        $passwordPlaceholder = '<your-application-password>';

        $appPasswordsUrl = admin_url('profile.php#application-passwords-section');

        switch ($client) {
            case 'codex':
                $snippet = sprintf(
                    "Settings → Connect to a custom MCP\n\nName:        %s\nTransport:   Streamable HTTP   ← click this tab first\n\nURL:         %s\n\nHeader:\n  Key:       Authorization\n  Value:     Basic %s\n\nClick Save.",
                    $serverName,
                    $endpoint,
                    $basicPlaceholder
                );
                $instructions = sprintf(
                    /* translators: %s: link to WP user profile application passwords section */
                    __('Open OpenAI Codex → Settings → Connect to a custom MCP. Click the "Streamable HTTP" tab. Generate a WordPress application password from %s, then paste your username and application password into the fields above. The Value field fills in automatically with the encoded Basic auth string.', 'fluent-crm'),
                    $appPasswordsUrl
                );
                break;

            case 'cursor':
                $snippet = wp_json_encode([
                    'mcpServers' => [
                        $serverName => [
                            'url'     => $endpoint,
                            'type'    => 'http',
                            'headers' => [
                                'Authorization' => 'Basic ' . $basicPlaceholder,
                            ],
                        ],
                    ],
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                $instructions = __('Cursor speaks HTTP MCP natively. Fill in your username and application password above and the snippet will be ready to paste into Cursor → Settings → MCP. Restart Cursor afterwards.', 'fluent-crm');
                break;

            case 'generic':
                $snippet = sprintf(
                    "URL:   %s\nAuth:  Authorization: Basic %s\n\n# Quick test (curl handles the base64 for you)\ncurl -s -u '%s:%s' \\\n  -X POST %s \\\n  -H 'Content-Type: application/json' \\\n  -d '{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"tools/list\"}'",
                    $endpoint,
                    $basicPlaceholder,
                    $usernamePlaceholder,
                    $passwordPlaceholder,
                    $endpoint
                );
                $instructions = __('Use the URL + Basic Auth header with any HTTP MCP client. The endpoint uses the standard MCP protocol (initialize, tools/list, tools/call) over JSON-RPC.', 'fluent-crm');
                break;

            case 'claude-desktop':
                // Claude Desktop goes through the mcp-wordpress-remote stdio proxy, which takes plain credentials.
                $env = [
                    'WP_API_URL'      => $endpoint,
                    'WP_API_USERNAME' => $usernamePlaceholder,
                    'WP_API_PASSWORD' => $passwordPlaceholder,
                    'OAUTH_ENABLED'   => 'false',
                ];

                if ($isLocalDev) {
                    // Node rejects self-signed local dev certificates otherwise.
                    $env['NODE_TLS_REJECT_UNAUTHORIZED'] = '0';
                }

                $snippet = wp_json_encode([
                    'mcpServers' => [
                        $serverName => [
                            'command' => 'npx',
                            'args'    => ['-y', '@automattic/mcp-wordpress-remote@latest'],
                            'env'     => $env,
                        ],
                    ],
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

                $localDevNote = $isLocalDev
                    ? ' ' . __('Local dev mode is on, so NODE_TLS_REJECT_UNAUTHORIZED is included. The npx proxy needs it to connect to self-signed Valet/MAMP/Local SSL certificates.', 'fluent-crm')
                    : '';
                $instructions = __('Paste into ~/Library/Application Support/Claude/claude_desktop_config.json (macOS) or %APPDATA%\\Claude\\claude_desktop_config.json (Windows), then restart Claude Desktop.', 'fluent-crm') . $localDevNote;
                break;

            case 'claude-code':
            default:
                $snippet = sprintf(
                    "claude mcp add \\\n  --transport http \\\n  %s %s \\\n  --header \"Authorization: Basic %s\"",
                    $serverName,
                    $endpoint,
                    $basicPlaceholder
                );
                $instructions = __('Fill in your username and application password above, then paste the command into your terminal. Run `claude` and the FluentCRM tools will appear under MCP servers.', 'fluent-crm');
                $client = 'claude-code';
                break;
        }

        return [
            'client'              => $client,
            'snippet'             => $snippet,
            'instructions'        => $instructions,
            'endpoint'            => $endpoint,
            'app_passwords_url'   => $appPasswordsUrl,
            'is_local_dev'        => $isLocalDev,
        ];
    }

    /**
     * Guesses whether the site is a local dev install (dev TLD, localhost or private IP).
     *
     * @return bool
     */
    private static function detectLocalDevEnvironment()
    {
        $host = wp_parse_url(home_url(), PHP_URL_HOST);
        $host = strtolower((string) $host);

        $isDev = false;

        $devTlds = ['.test', '.lab', '.local', '.localhost', '.docker', '.dev'];
        foreach ($devTlds as $tld) {
            $len = strlen($tld);
            if ($len > 0 && substr($host, -$len) === $tld) {
                $isDev = true;
                break;
            }
        }

        if (!$isDev && ($host === 'localhost' || $host === '127.0.0.1' || $host === '::1')) {
            $isDev = true;
        }

        if (!$isDev && filter_var($host, FILTER_VALIDATE_IP)) {
            $isPrivate = !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
            if ($isPrivate) {
                $isDev = true;
            }
        }

        /**
         * Override the local-dev detection. Useful when the heuristic gets
         * it wrong (e.g. a public site on a `.local` mDNS hostname).
         *
         * @since 2.10.0
         *
         * @param bool   $isDev Whether the install looks like local dev.
         * @param string $host  The detected hostname.
         */
        return (bool) apply_filters('fluent_crm/mcp_is_local_dev', $isDev, $host);
    }

    // ---------------------------------------------------------------------
    // helpers
    // ---------------------------------------------------------------------

    private function isAdapterPresent()
    {
        return $this->isPluginPresent(self::ADAPTER_PLUGIN_FILE);
    }

    private function isToolkitPresent()
    {
        return $this->isToolkitLoaded() || $this->isPluginPresent(self::TOOLKIT_PLUGIN_FILE);
    }

    private function detectAdapterVersion()
    {
        return $this->detectPluginVersion(self::ADAPTER_PLUGIN_FILE);
    }

    private function detectToolkitVersion()
    {
        if ($this->isToolkitLoaded()) {
            return (string) FLUENT_TOOLKIT_VERSION;
        }

        return $this->detectPluginVersion(self::TOOLKIT_PLUGIN_FILE);
    }

    private function isToolkitLoaded()
    {
        return defined('FLUENT_TOOLKIT_VERSION');
    }

    private function isPluginPresent($pluginFile)
    {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $plugins = get_plugins();
        return isset($plugins[$pluginFile]);
    }

    private function detectPluginVersion($pluginFile)
    {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $plugins = get_plugins();
        if (!isset($plugins[$pluginFile])) {
            return null;
        }
        return $plugins[$pluginFile]['Version'] ?? null;
    }

    private function isToolkitAdapterAvailable()
    {
        if (!$this->isToolkitLoaded()) {
            return false;
        }

        if (class_exists('\FluentToolkit\Mcp\AdapterBootstrap') && method_exists('\FluentToolkit\Mcp\AdapterBootstrap', 'available')) {
            return (bool) \FluentToolkit\Mcp\AdapterBootstrap::available();
        }

        return $this->isAdapterRuntimeAvailable();
    }

    private function isAdapterRuntimeAvailable()
    {
        return defined('WP_MCP_VERSION')
            && class_exists('\WP\MCP\Core\McpAdapter')
            && function_exists('wp_register_ability');
    }

    private function countAbilities()
    {
        $count = count(AbilitiesRegistrar::getDefinitions());

        // Pro adds its tools through this filter.
        $names = apply_filters('fluent_crm/mcp_ability_names', array_keys(AbilitiesRegistrar::getDefinitions()));
        if (is_array($names)) {
            $count = count(array_unique($names));
        }
        return $count;
    }
}
