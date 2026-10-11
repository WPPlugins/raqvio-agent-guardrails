<?php
/**
 * Admin menu and asset loading.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Admin;

use Raqvio\AgentGuardrails\Core\AbilitiesBridge;
use Raqvio\AgentGuardrails\Core\Capabilities;
use Raqvio\AgentGuardrails\Core\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Top-level "Raqvio Agent Guardrails" menu. Every page mounts the same React app with a page id.
 */
final class Menu {

	public const SLUG = 'raqvio-ag';

	/**
	 * Hook suffixes of our pages.
	 *
	 * @var string[]
	 */
	private static array $hooks = array();

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( self::class, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Pages: slug => [menu title, page id, position]. Pro adds Rules and Approvals.
	 *
	 * @return array<string, array{title: string, page: string, position: int}>
	 */
	public static function pages(): array {
		$pages = array(
			self::SLUG                => array(
				'title'    => __( 'Dashboard', 'raqvio-agent-guardrails' ),
				'page'     => 'dashboard',
				'position' => 0,
			),
			self::SLUG . '-abilities' => array(
				'title'    => __( 'Abilities', 'raqvio-agent-guardrails' ),
				'page'     => 'abilities',
				'position' => 10,
			),
			self::SLUG . '-agents'    => array(
				'title'    => __( 'Agents', 'raqvio-agent-guardrails' ),
				'page'     => 'agents',
				'position' => 20,
			),
			self::SLUG . '-audit'     => array(
				'title'    => __( 'Audit Log', 'raqvio-agent-guardrails' ),
				'page'     => 'audit',
				'position' => 50,
			),
			self::SLUG . '-settings'  => array(
				'title'    => __( 'Settings', 'raqvio-agent-guardrails' ),
				'page'     => 'settings',
				'position' => 70,
			),
		);
		if ( Plugin::has_woocommerce() ) {
			$pages[ self::SLUG . '-readiness' ] = array(
				'title'    => __( 'Readiness', 'raqvio-agent-guardrails' ),
				'page'     => 'readiness',
				'position' => 60,
			);
		}

		/**
		 * Admin pages. Pro registers Rules and Approvals here.
		 *
		 * @param array<string, array{title: string, page: string, position: int}> $pages Pages.
		 */
		$pages = (array) apply_filters( 'raqvio_ag_admin_pages', $pages );
		uasort( $pages, static fn( $a, $b ) => $a['position'] <=> $b['position'] );
		return $pages;
	}

	/**
	 * Menu icon: the Raqvio Agent Guardrails mark as a single-colour SVG so WordPress can tint it to the admin colour scheme.
	 */
	public static function icon(): string {
		$svg = (string) file_get_contents( RAQVIO_AG_DIR . 'assets/img/menu-icon.svg' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local plugin file.
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Data URI for the menu icon.
	}

	/**
	 * Register menu pages.
	 */
	public static function register(): void {
		self::$hooks[] = (string) add_menu_page(
			__( 'Raqvio Agent Guardrails', 'raqvio-agent-guardrails' ),
			// Short menu label: the full name wraps in the admin sidebar.
			__( 'Agent Guardrails', 'raqvio-agent-guardrails' ),
			Capabilities::MANAGE,
			self::SLUG,
			array( self::class, 'render' ),
			self::icon(),
			56
		);

		foreach ( self::pages() as $slug => $page ) {
			$hook = add_submenu_page(
				self::SLUG,
				$page['title'] . ' ‹ ' . __( 'Raqvio Agent Guardrails', 'raqvio-agent-guardrails' ),
				$page['title'],
				Capabilities::MANAGE,
				$slug,
				array( self::class, 'render' )
			);
			if ( $hook ) {
				self::$hooks[] = $hook;
			}
		}
	}

	/**
	 * Mount point.
	 */
	public static function render(): void {
		$slug  = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : self::SLUG; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing only.
		$pages = self::pages();
		$page  = $pages[ $slug ]['page'] ?? 'dashboard';
		printf(
			'<div class="wrap raqvio-ag-wrap"><div id="raqvio-ag-root" data-page="%1$s"><p class="raqvio-ag-loading">%2$s</p></div><noscript>%3$s</noscript></div>',
			esc_attr( $page ),
			esc_html__( 'Loading Raqvio Agent Guardrails…', 'raqvio-agent-guardrails' ),
			esc_html__( 'Raqvio Agent Guardrails requires JavaScript.', 'raqvio-agent-guardrails' )
		);
	}

	/**
	 * Enqueue the admin app on our pages only.
	 *
	 * @param string $hook_suffix Hook suffix.
	 */
	public static function enqueue( string $hook_suffix ): void {
		if ( ! in_array( $hook_suffix, self::$hooks, true ) ) {
			return;
		}
		$asset_file = RAQVIO_AG_DIR . 'build/free/index.asset.php';
		if ( ! is_readable( $asset_file ) ) {
			return;
		}
		$asset = require $asset_file;

		wp_enqueue_script( 'raqvio-ag-admin', RAQVIO_AG_URL . 'build/free/index.js', $asset['dependencies'], $asset['version'], true );
		wp_set_script_translations( 'raqvio-ag-admin', 'raqvio-agent-guardrails', RAQVIO_AG_DIR . 'languages' );
		wp_enqueue_style( 'wp-components' );
		if ( is_readable( RAQVIO_AG_DIR . 'build/free/index.css' ) ) {
			wp_enqueue_style( 'raqvio-ag-admin', RAQVIO_AG_URL . 'build/free/index.css', array( 'wp-components' ), $asset['version'] );
			wp_style_add_data( 'raqvio-ag-admin', 'rtl', 'replace' );
		}

		$is_pro = Plugin::has_pro();
		$config = array(
			'version'       => RAQVIO_AG_VERSION,
			'isPro'         => $is_pro,
			'showUpsell'    => ! $is_pro && raqvio_ag_fs()->is_not_paying(),
			'upgradeUrl'    => raqvio_ag_fs()->get_upgrade_url(),
			'enforced'      => AbilitiesBridge::supports_enforcement(),
			'apiReady'      => AbilitiesBridge::api_available(),
			'hasWoo'        => Plugin::has_woocommerce(),
			'adminUrl'      => admin_url(),
			'pages'         => array_map(
				static fn( $slug, $page ) => array(
					'slug'  => $slug,
					'page'  => $page['page'],
					'title' => $page['title'],
				),
				array_keys( self::pages() ),
				array_values( self::pages() )
			),
			'dismissed'     => array_values( (array) get_user_meta( get_current_user_id(), 'raqvio_ag_dismissed_notices', true ) ),
			'canApprove'    => current_user_can( Capabilities::APPROVE ),
			'connectorsUrl' => admin_url( 'options-connectors.php' ),
		);
		wp_add_inline_script( 'raqvio-ag-admin', 'window.raqvioAgAdmin = ' . wp_json_encode( $config ) . ';', 'before' );

		/**
		 * Fires after the free admin app is enqueued. Pro enqueues build/pro here.
		 */
		do_action( 'raqvio_ag_enqueue_admin_assets' );
	}
}
