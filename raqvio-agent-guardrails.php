<?php

/**
 * Plugin Name:       Raqvio Agent Guardrails for WooCommerce
 * Plugin URI:        https://guardrails.raqvio.com
 * Description:       Control what AI agents can do on your store: per-agent permissions, kill switch, audit log, credential hardening and catalog readiness.
 * Version:           1.0.1
 * Requires at least: 6.9
 * Requires PHP:      8.1
 * Author:            Raqvio
 * Author URI:        https://raqvio.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       raqvio-agent-guardrails
 * Domain Path:       /languages
 * WC requires at least: 10.0
 * WC tested up to:   11.2
 *
 *
 * @package RaqvioAgentGuardrails
 */
defined( 'ABSPATH' ) || exit;
if ( defined( 'RAQVIO_AG_VERSION' ) ) {
    // Another copy (free vs premium) is already loaded.
    return;
}
define( 'RAQVIO_AG_VERSION', '1.0.1' );
define( 'RAQVIO_AG_FILE', __FILE__ );
define( 'RAQVIO_AG_DIR', plugin_dir_path( __FILE__ ) );
define( 'RAQVIO_AG_URL', plugin_dir_url( __FILE__ ) );
define( 'RAQVIO_AG_MIN_PHP', '8.1' );
if ( version_compare( PHP_VERSION, RAQVIO_AG_MIN_PHP, '<' ) ) {
    add_action( 'admin_notices', static function () {
        printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html__( 'Raqvio Agent Guardrails requires PHP 8.1 or newer.', 'raqvio-agent-guardrails' ) );
    } );
    return;
}
// Composer autoloader when present (dev / release builds), PSR-4 fallback otherwise.
if ( is_readable( RAQVIO_AG_DIR . 'vendor/autoload.php' ) ) {
    require_once RAQVIO_AG_DIR . 'vendor/autoload.php';
} else {
    spl_autoload_register( static function ( string $class_name ) : void {
        $prefix = 'Raqvio\\AgentGuardrails\\';
        if ( 0 !== strpos( $class_name, $prefix ) ) {
            return;
        }
        $file = RAQVIO_AG_DIR . 'src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
        if ( is_readable( $file ) ) {
            require_once $file;
        }
    } );
}
// Bundled Action Scheduler fallback (WooCommerce ships its own; AS resolves the newest copy).
if ( is_readable( RAQVIO_AG_DIR . 'vendor/woocommerce/action-scheduler/action-scheduler.php' ) ) {
    require_once RAQVIO_AG_DIR . 'vendor/woocommerce/action-scheduler/action-scheduler.php';
}
if ( !function_exists( 'raqvio_ag_fs' ) ) {
    /**
     * Freemius SDK accessor.
     *
     * Replace the id / public_key with the values from the Freemius Developer Dashboard
     * (Product → SDK Integration). They can also be supplied via the RAQVIO_AG_FS_ID and
     * RAQVIO_AG_FS_PUBLIC_KEY constants in wp-config.php for local development.
     *
     * @return Freemius
     */
    function raqvio_ag_fs() {
        global $raqvio_ag_fs;
        if ( !isset( $raqvio_ag_fs ) ) {
            require_once RAQVIO_AG_DIR . 'freemius/start.php';
            $raqvio_ag_fs = fs_dynamic_init( array(
                'id'               => ( defined( 'RAQVIO_AG_FS_ID' ) ? RAQVIO_AG_FS_ID : '40144' ),
                'slug'             => 'raqvio-agent-guardrails',
                'premium_slug'     => 'raqvio-agent-guardrails-pro',
                'type'             => 'plugin',
                'public_key'       => ( defined( 'RAQVIO_AG_FS_PUBLIC_KEY' ) ? RAQVIO_AG_FS_PUBLIC_KEY : 'pk_7011389aa6a86652e0aea8f5e281d' ),
                'is_premium'       => false,
                'premium_suffix'   => 'Pro',
                'has_addons'       => false,
                'has_paid_plans'   => true,
                'is_org_compliant' => true,
                'trial'            => array(
                    'days'               => 14,
                    'is_require_payment' => false,
                ),
                'menu'             => array(
                    'slug'       => 'raqvio-ag',
                    'first-path' => 'admin.php?page=raqvio-ag',
                    'contact'    => true,
                    'support'    => true,
                    'addons'     => false,
                ),
                'is_live'          => true,
            ) );
        }
        return $raqvio_ag_fs;
    }

    raqvio_ag_fs();
    // Freemius promotions (trial and affiliate offers) only appear on Raqvio Agent Guardrails's own screens.
    raqvio_ag_fs()->add_filter(
        'show_admin_notice',
        static function ( $show, $msg ) {
            if ( !$show || 'promotion' !== ($msg['type'] ?? '') ) {
                return $show;
            }
            $screen = ( function_exists( 'get_current_screen' ) ? get_current_screen() : null );
            return $screen && str_contains( (string) $screen->id, 'raqvio-ag' );
        },
        10,
        2
    );
    do_action( 'raqvio_ag_fs_loaded' );
}
raqvio_ag_fs()->add_action( 'after_uninstall', array(\Raqvio\AgentGuardrails\Core\Installer::class, 'uninstall') );
register_activation_hook( __FILE__, array(\Raqvio\AgentGuardrails\Core\Installer::class, 'activate') );
register_deactivation_hook( __FILE__, array(\Raqvio\AgentGuardrails\Core\Installer::class, 'deactivate') );
add_action( 'before_woocommerce_init', static function () {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
    }
} );
add_action( 'plugins_loaded', array(\Raqvio\AgentGuardrails\Core\Plugin::class, 'boot'), 5 );