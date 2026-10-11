<?php
/**
 * Activation, migrations, deactivation and uninstall.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Schema is versioned by the `raqvio_ag_db_version` option and applied with dbDelta().
 */
final class Installer {

	public const DB_VERSION        = '1.3.1';
	public const DB_VERSION_OPTION = 'raqvio_ag_db_version';

	/**
	 * All custom table suffixes (without prefix).
	 */
	public const TABLES = array(
		'raqvio_ag_agents',
		'raqvio_ag_agent_abilities',
		'raqvio_ag_rules',
		'raqvio_ag_ability_meta',
		'raqvio_ag_audit',
		'raqvio_ag_approvals',
		'raqvio_ag_snapshots',
		'raqvio_ag_counters',
		'raqvio_ag_readiness',
		'raqvio_ag_suggestions',
	);

	/**
	 * Activation hook.
	 *
	 * @param bool $network_wide Network activation.
	 */
	public static function activate( $network_wide = false ): void {
		if ( is_multisite() && $network_wide ) {
			// v1 governs per site: each site has its own agents, policies and audit log.
			wp_die(
				esc_html__( 'Raqvio Agent Guardrails must be activated on each site individually, not network-wide.', 'raqvio-agent-guardrails' ),
				esc_html__( 'Plugin activation', 'raqvio-agent-guardrails' ),
				array( 'back_link' => true )
			);
		}
		self::migrate();
		Capabilities::install();
		if ( false === get_option( Settings::OPTION ) ) {
			add_option( Settings::OPTION, Settings::defaults(), '', true );
		}
		// Recurring jobs are (re)scheduled on the next request once Action Scheduler is loaded.
		update_option( 'raqvio_ag_needs_schedule', 1, false );
		delete_transient( 'raqvio_ag_inventory' );
	}

	/**
	 * Deactivation hook: stop background jobs, keep data.
	 */
	public static function deactivate(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			foreach ( Jobs::recurring_hooks() as $hook ) {
				as_unschedule_all_actions( $hook ); // Hook only: also cancels batch jobs carrying args.
			}
		}
	}

	/**
	 * Run migrations when the stored schema version is older than the code.
	 */
	public static function maybe_upgrade(): void {
		$installed = (string) get_option( self::DB_VERSION_OPTION, '' );
		if ( self::DB_VERSION !== $installed ) {
			self::migrate();
		}
	}

	/**
	 * Create / update tables with dbDelta.
	 */
	public static function migrate(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$c = $wpdb->get_charset_collate();
		$p = $wpdb->prefix;

		// dbDelta is whitespace sensitive: two spaces after PRIMARY KEY, one field per line.
		$sql = array();

		$sql[] = "CREATE TABLE {$p}raqvio_ag_agents (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(190) NOT NULL,
  description text NULL,
  binding_type varchar(20) NOT NULL DEFAULT 'user',
  binding_ref varchar(190) NOT NULL DEFAULT '',
  wp_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  status varchar(20) NOT NULL DEFAULT 'active',
  default_mode varchar(20) NOT NULL DEFAULT 'deny',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY binding (binding_type,binding_ref),
  KEY wp_user_id (wp_user_id)
) $c;";

		// Per-agent ability matrix (allow / deny / require_approval).
		$sql[] = "CREATE TABLE {$p}raqvio_ag_agent_abilities (
  agent_id bigint(20) unsigned NOT NULL,
  ability varchar(190) NOT NULL,
  mode varchar(20) NOT NULL,
  PRIMARY KEY  (agent_id,ability)
) $c;";

		$sql[] = "CREATE TABLE {$p}raqvio_ag_rules (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  agent_id bigint(20) unsigned NULL,
  name varchar(190) NOT NULL DEFAULT '',
  ability_match varchar(190) NOT NULL,
  match_type varchar(10) NOT NULL DEFAULT 'exact',
  conditions longtext NULL,
  decision varchar(20) NOT NULL,
  priority int(11) NOT NULL DEFAULT 10,
  enabled tinyint(1) NOT NULL DEFAULT 1,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY priority (enabled,priority)
) $c;";

		$sql[] = "CREATE TABLE {$p}raqvio_ag_ability_meta (
  ability_name varchar(190) NOT NULL,
  risk_override varchar(20) NULL,
  is_sensitive tinyint(1) NOT NULL DEFAULT 0,
  notes text NULL,
  PRIMARY KEY  (ability_name)
) $c;";

		$sql[] = "CREATE TABLE {$p}raqvio_ag_audit (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  request_id char(36) NOT NULL,
  created_at datetime NOT NULL,
  agent_id bigint(20) unsigned NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  channel varchar(20) NOT NULL,
  ability varchar(190) NOT NULL,
  risk varchar(20) NOT NULL,
  decision varchar(20) NOT NULL,
  rule_id bigint(20) unsigned NULL,
  reason varchar(255) NOT NULL DEFAULT '',
  input_redacted longtext NULL,
  result_summary text NULL,
  status varchar(20) NOT NULL,
  enforced tinyint(1) NOT NULL DEFAULT 1,
  duration_ms decimal(10,2) NOT NULL DEFAULT 0,
  snapshot_id bigint(20) unsigned NULL,
  approval_id bigint(20) unsigned NULL,
  PRIMARY KEY  (id),
  KEY created_at (created_at),
  KEY agent_created (agent_id,created_at),
  KEY ability_created (ability,created_at),
  KEY status (status),
  KEY decision_created (decision,created_at),
  KEY approval_id (approval_id)
) $c;";

		$sql[] = "CREATE TABLE {$p}raqvio_ag_approvals (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  audit_id bigint(20) unsigned NULL,
  agent_id bigint(20) unsigned NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  app_password_uuid varchar(36) NOT NULL DEFAULT '',
  ability varchar(190) NOT NULL,
  input_enc longblob NULL,
  input_hash char(64) NOT NULL,
  preview longtext NULL,
  status varchar(20) NOT NULL DEFAULT 'pending',
  requested_at datetime NOT NULL,
  expires_at datetime NOT NULL,
  decided_by bigint(20) unsigned NULL,
  decided_at datetime NULL,
  note text NULL,
  result_enc longblob NULL,
  result_audit_id bigint(20) unsigned NULL,
  PRIMARY KEY  (id),
  KEY status_expires (status,expires_at),
  KEY requested_at (requested_at)
) $c;";

		$sql[] = "CREATE TABLE {$p}raqvio_ag_snapshots (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  audit_id bigint(20) unsigned NULL,
  request_id char(36) NOT NULL DEFAULT '',
  object_type varchar(20) NOT NULL,
  object_id bigint(20) unsigned NOT NULL,
  data longtext NOT NULL,
  after_data longtext NULL,
  object_modified_at datetime NULL,
  after_modified_at datetime NULL,
  rolled_back_at datetime NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY audit_id (audit_id),
  KEY request_id (request_id),
  KEY object (object_type,object_id),
  KEY created_at (created_at)
) $c;";

		$sql[] = "CREATE TABLE {$p}raqvio_ag_counters (
  agent_id bigint(20) unsigned NOT NULL,
  ability varchar(190) NOT NULL,
  window_start int(10) unsigned NOT NULL,
  count int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (agent_id,ability,window_start)
) $c;";

		$sql[] = "CREATE TABLE {$p}raqvio_ag_readiness (
  product_id bigint(20) unsigned NOT NULL,
  score tinyint(3) unsigned NOT NULL DEFAULT 0,
  issues longtext NULL,
  scanned_at datetime NOT NULL,
  PRIMARY KEY  (product_id),
  KEY score (score)
) $c;";

		$sql[] = "CREATE TABLE {$p}raqvio_ag_suggestions (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  product_id bigint(20) unsigned NOT NULL,
  field varchar(50) NOT NULL,
  current_value longtext NULL,
  suggested_value longtext NULL,
  status varchar(20) NOT NULL DEFAULT 'pending',
  created_at datetime NOT NULL,
  applied_audit_id bigint(20) unsigned NULL,
  PRIMARY KEY  (id),
  KEY product_status (product_id,status),
  KEY status_created (status,created_at)
) $c;";

		foreach ( $sql as $statement ) {
			dbDelta( $statement );
		}

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
		// Derived caches may have an older shape after an update.
		delete_transient( 'raqvio_ag_inventory' );
		\Raqvio\AgentGuardrails\Policy\PolicyCache::invalidate();

		\Raqvio\AgentGuardrails\Agents\AgentRepository::ensure_site_ai();
	}

	/**
	 * Freemius `after_uninstall` handler. Removes data only when the admin opted in.
	 */
	public static function uninstall(): void {
		global $wpdb;

		$settings = get_option( Settings::OPTION, array() );

		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			foreach ( Jobs::recurring_hooks() as $hook ) {
				as_unschedule_all_actions( $hook ); // Hook only: also cancels batch jobs carrying args.
			}
		}

		if ( empty( $settings['delete_data_on_uninstall'] ) ) {
			return;
		}

		// Every table with the plugin prefix, including tables created by Raqvio Agent Guardrails Pro.
		$tables = array_unique( array_merge( array_map( static fn( $t ) => $wpdb->prefix . $t, self::TABLES ), (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'raqvio_ag_' ) . '%' ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Uninstall: listing the plugin's own tables.
		foreach ( $tables as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Uninstall: dropping the plugin's own tables; nothing to cache.
		}

		// Every option with the plugin prefix (both editions), then the known transients.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'raqvio_ag_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Uninstall cleanup.
		wp_cache_flush();
		foreach ( array( 'raqvio_ag_inventory', 'raqvio_ag_readiness_summary', 'raqvio_ag_jobs_checked', 'raqvio_ag_audit_total', 'raqvio_ag_pending_approvals' ) as $transient ) {
			delete_transient( $transient );
		}
		// Compiled-policy transients are keyed by generation.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_raqvio_ag_' ) . '%', $wpdb->esc_like( '_transient_timeout_raqvio_ag_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		delete_metadata( 'user', 0, 'raqvio_ag_dismissed_notices', '', true );

		// Generated feed files.
		$uploads = wp_upload_dir( null, false );
		$dir     = trailingslashit( $uploads['basedir'] ) . 'raqvio-ag';
		if ( is_dir( $dir ) ) {
			foreach ( (array) glob( $dir . '/*' ) as $file ) {
				wp_delete_file( (string) $file );
			}
			rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}

		Capabilities::uninstall();
	}
}
