<?php

/**
 * Plugin bootstrap.
 *
 * @package RaqvioAgentGuardrails
 */
namespace Raqvio\AgentGuardrails\Core;

use Raqvio\AgentGuardrails\Admin\AdminBar;
use Raqvio\AgentGuardrails\Admin\Menu;
use Raqvio\AgentGuardrails\Admin\Notices;
use Raqvio\AgentGuardrails\Agents\AgentResolver;
use Raqvio\AgentGuardrails\Agents\Channel;
use Raqvio\AgentGuardrails\Policy\Governor;
use Raqvio\AgentGuardrails\Risk\Inventory;
use Raqvio\AgentGuardrails\Rest\Routes;
defined( 'ABSPATH' ) || exit;
/**
 * Wires the free core. Pro attaches to the `raqvio_ag_loaded` action (see raqvio-agent-guardrails.php).
 */
final class Plugin {
    /**
     * Whether boot() already ran.
     *
     * @var bool
     */
    private static bool $booted = false;

    /**
     * Boot on plugins_loaded.
     */
    public static function boot() : void {
        if ( self::$booted ) {
            return;
        }
        self::$booted = true;
        // On `init`: the upgrade creates the built-in agent with a translated name.
        add_action( 'init', array(Installer::class, 'maybe_upgrade'), 1 );
        Capabilities::init();
        Jobs::init();
        AgentResolver::init();
        \Raqvio\AgentGuardrails\Agents\AgentRepository::init();
        \Raqvio\AgentGuardrails\Audit\ConfigAuditor::init();
        Channel::init();
        Inventory::init();
        \Raqvio\AgentGuardrails\Abilities\WooCommerce\McpAbilities::init();
        AbilitiesBridge::init( Governor::instance() );
        Routes::init();
        if ( is_admin() ) {
            Menu::init();
            Notices::init();
        }
        AdminBar::init();
        /**
         * Fires once the free core is wired. Pro hooks in here.
         */
        do_action( 'raqvio_ag_loaded' );
    }

    /**
     * Whether WooCommerce is active.
     */
    public static function has_woocommerce() : bool {
        return class_exists( 'WooCommerce' );
    }

    /**
     * Whether Pro code is loaded and licensed. Safe in the free build (returns false).
     */
    public static function has_pro() : bool {
        return (bool) apply_filters( 'raqvio_ag_has_pro', false );
    }

}
