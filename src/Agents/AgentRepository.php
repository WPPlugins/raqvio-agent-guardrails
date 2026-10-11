<?php
/**
 * Agent persistence.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Agents;

use Raqvio\AgentGuardrails\Policy\PolicyCache;

defined( 'ABSPATH' ) || exit;

/**
 * CRUD for `raqvio_ag_agents` and the per-agent ability matrix (`raqvio_ag_agent_abilities`).
 */
final class AgentRepository {

	public const BINDINGS      = array( 'app_password', 'user', 'internal' );
	public const STATUSES      = array( 'active', 'paused' );
	public const DEFAULT_MODES = array( 'deny', 'allow', 'risk' );
	public const MATRIX_MODES  = array( 'allow', 'deny', 'require_approval' );

	/**
	 * Hooks: an identity that disappears must never be inherited by a new user.
	 */
	public static function init(): void {
		add_action( 'deleted_user', array( self::class, 'orphan_user' ) );
		add_action( 'remove_user_from_blog', array( self::class, 'orphan_user' ) );
		add_action( 'wp_delete_application_password', array( self::class, 'orphan_app_password' ), 10, 2 );
	}

	/**
	 * Pause and unbind agents of a deleted user.
	 *
	 * @param int $user_id User.
	 */
	public static function orphan_user( $user_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$changed = $wpdb->update(
			self::table(),
			array(
				'status'      => 'paused',
				'wp_user_id'  => 0,
				'binding_ref' => '',
				'updated_at'  => current_time( 'mysql', true ),
			),
			array( 'wp_user_id' => (int) $user_id )
		);
		if ( $changed ) {
			PolicyCache::invalidate();
		}
	}

	/**
	 * Pause and unbind agents of a revoked application password.
	 *
	 * @param int                  $user_id User.
	 * @param array<string, mixed> $item    Application password item.
	 */
	public static function orphan_app_password( $user_id, $item ): void {
		if ( empty( $item['uuid'] ) ) {
			return;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$changed = $wpdb->update(
			self::table(),
			array(
				'status'      => 'paused',
				'binding_ref' => '',
				'updated_at'  => current_time( 'mysql', true ),
			),
			array(
				'binding_type' => 'app_password',
				'binding_ref'  => (string) $item['uuid'],
			)
		);
		if ( $changed ) {
			PolicyCache::invalidate();
		}
	}

	/**
	 * Table name.
	 */
	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'raqvio_ag_agents';
	}

	/**
	 * Matrix table name.
	 */
	private static function matrix_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'raqvio_ag_agent_abilities';
	}

	/**
	 * All agents.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function all(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table, cached by PolicyCache.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i ORDER BY binding_type = 'internal' DESC, id ASC", self::table() ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * One agent.
	 *
	 * @param int $id Id.
	 * @return array<string, mixed>|null
	 */
	public static function find( int $id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Number of non-built-in agents.
	 */
	public static function count_custom(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE binding_type <> 'internal'", self::table() ) );
	}

	/**
	 * Validate and normalize a payload.
	 *
	 * @param array<string, mixed>      $data     Input.
	 * @param array<string, mixed>|null $existing Existing row when updating.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function prepare( array $data, ?array $existing = null ) {
		$row = array();

		if ( array_key_exists( 'name', $data ) || ! $existing ) {
			$row['name'] = sanitize_text_field( (string) ( $data['name'] ?? '' ) );
			if ( '' === $row['name'] ) {
				return new \WP_Error( 'raqvio_ag_invalid', __( 'Agent name is required.', 'raqvio-agent-guardrails' ), array( 'status' => 400 ) );
			}
		}
		if ( array_key_exists( 'description', $data ) ) {
			$row['description'] = sanitize_textarea_field( (string) $data['description'] );
		}
		if ( array_key_exists( 'status', $data ) ) {
			$row['status'] = in_array( $data['status'], self::STATUSES, true ) ? $data['status'] : 'active';
		}
		if ( array_key_exists( 'default_mode', $data ) ) {
			$row['default_mode'] = in_array( $data['default_mode'], self::DEFAULT_MODES, true ) ? $data['default_mode'] : 'deny';
		}

		$is_internal = $existing && 'internal' === $existing['binding_type'];

		if ( ! $is_internal && ( array_key_exists( 'binding_type', $data ) || ! $existing ) ) {
			$type = (string) ( $data['binding_type'] ?? '' );
			if ( ! in_array( $type, array( 'app_password', 'user' ), true ) ) {
				return new \WP_Error( 'raqvio_ag_invalid', __( 'Choose an application password or a WordPress user as the agent identity.', 'raqvio-agent-guardrails' ), array( 'status' => 400 ) );
			}
			$user_id = absint( $data['wp_user_id'] ?? 0 );
			if ( ! $user_id || ! get_userdata( $user_id ) ) {
				return new \WP_Error( 'raqvio_ag_invalid', __( 'Choose a valid WordPress user.', 'raqvio-agent-guardrails' ), array( 'status' => 400 ) );
			}
			$ref = '';
			if ( 'app_password' === $type ) {
				$ref = sanitize_text_field( (string) ( $data['binding_ref'] ?? '' ) );
				if ( ! wp_is_uuid( $ref ) || ! \WP_Application_Passwords::get_user_application_password( $user_id, $ref ) ) {
					return new \WP_Error( 'raqvio_ag_invalid', __( 'Choose an application password belonging to the selected user.', 'raqvio-agent-guardrails' ), array( 'status' => 400 ) );
				}
			} else {
				$ref = (string) $user_id;
			}

			$conflict = self::find_by_binding( $type, $ref );
			if ( $conflict && ( ! $existing || (int) $conflict['id'] !== (int) $existing['id'] ) ) {
				return new \WP_Error( 'raqvio_ag_invalid', __( 'Another agent already uses this identity.', 'raqvio-agent-guardrails' ), array( 'status' => 409 ) );
			}

			$row['binding_type'] = $type;
			$row['binding_ref']  = $ref;
			$row['wp_user_id']   = $user_id;
		}

		return $row;
	}

	/**
	 * Create an agent.
	 *
	 * @param array<string, mixed> $data Payload.
	 * @return int|\WP_Error New id.
	 */
	public static function create( array $data ) {
		$row = self::prepare( $data );
		if ( is_wp_error( $row ) ) {
			return $row;
		}

		global $wpdb;
		$now = current_time( 'mysql', true );
		$row = array_merge(
			array(
				'description'  => '',
				'status'       => 'active',
				'default_mode' => 'deny',
			),
			$row,
			array(
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert( self::table(), $row );
		$id = (int) $wpdb->insert_id;
		PolicyCache::invalidate();
		do_action( 'raqvio_ag_agent_saved', $id );
		return $id;
	}

	/**
	 * Update an agent.
	 *
	 * @param int                  $id   Id.
	 * @param array<string, mixed> $data Payload.
	 * @return true|\WP_Error
	 */
	public static function update( int $id, array $data ) {
		$existing = self::find( $id );
		if ( ! $existing ) {
			return new \WP_Error( 'raqvio_ag_not_found', __( 'Agent not found.', 'raqvio-agent-guardrails' ), array( 'status' => 404 ) );
		}
		$row = self::prepare( $data, $existing );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		$row['updated_at'] = current_time( 'mysql', true );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( self::table(), $row, array( 'id' => $id ) );
		PolicyCache::invalidate();
		do_action( 'raqvio_ag_agent_saved', $id );
		return true;
	}

	/**
	 * Delete an agent (built-in agents cannot be deleted).
	 *
	 * @param int $id Id.
	 * @return true|\WP_Error
	 */
	public static function delete( int $id ) {
		$existing = self::find( $id );
		if ( ! $existing ) {
			return new \WP_Error( 'raqvio_ag_not_found', __( 'Agent not found.', 'raqvio-agent-guardrails' ), array( 'status' => 404 ) );
		}
		if ( 'internal' === $existing['binding_type'] ) {
			return new \WP_Error( 'raqvio_ag_forbidden', __( 'The built-in Site AI agent cannot be deleted. Pause it instead.', 'raqvio-agent-guardrails' ), array( 'status' => 400 ) );
		}
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( self::table(), array( 'id' => $id ) );
		$wpdb->delete( self::matrix_table(), array( 'agent_id' => $id ) );
		// phpcs:enable
		PolicyCache::invalidate();
		do_action( 'raqvio_ag_agent_deleted', $id );
		return true;
	}

	/**
	 * Agent by binding.
	 *
	 * @param string $type Binding type.
	 * @param string $ref  Binding ref.
	 * @return array<string, mixed>|null
	 */
	public static function find_by_binding( string $type, string $ref ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE binding_type = %s AND binding_ref = %s', self::table(), $type, $ref ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Create the built-in "Site AI" agent if missing.
	 */
	public static function ensure_site_ai(): void {
		if ( self::find_by_binding( 'internal', 'site_ai' ) ) {
			return;
		}
		global $wpdb;
		$now = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			self::table(),
			array(
				'name'         => __( 'Site AI', 'raqvio-agent-guardrails' ),
				'description'  => __( 'Built-in agent for AI features running inside WordPress through the AI Client.', 'raqvio-agent-guardrails' ),
				'binding_type' => 'internal',
				'binding_ref'  => 'site_ai',
				'wp_user_id'   => 0,
				'status'       => 'active',
				'default_mode' => 'risk',
				'created_at'   => $now,
				'updated_at'   => $now,
			)
		);
		PolicyCache::invalidate();
	}

	/**
	 * Matrix for one agent.
	 *
	 * @param int $agent_id Agent.
	 * @return array<string, string> ability => mode
	 */
	public static function get_matrix( int $agent_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ability, mode FROM %i WHERE agent_id = %d', self::matrix_table(), $agent_id ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ $row['ability'] ] = $row['mode'];
		}
		return $out;
	}

	/**
	 * All matrices (for the compiled cache).
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function all_matrices(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT agent_id, ability, mode FROM %i', self::matrix_table() ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['agent_id'] ][ $row['ability'] ] = $row['mode'];
		}
		return $out;
	}

	/**
	 * Replace an agent's matrix. Modes: allow | deny | require_approval | inherit (removes the row).
	 *
	 * @param int                   $agent_id Agent.
	 * @param array<string, string> $matrix   ability => mode.
	 * @return true|\WP_Error
	 */
	public static function set_matrix( int $agent_id, array $matrix ) {
		if ( ! self::find( $agent_id ) ) {
			return new \WP_Error( 'raqvio_ag_not_found', __( 'Agent not found.', 'raqvio-agent-guardrails' ), array( 'status' => 404 ) );
		}
		$allowed = self::MATRIX_MODES;
		if ( ! apply_filters( 'raqvio_ag_approvals_available', false ) ) {
			$allowed = array( 'allow', 'deny' );
		}

		global $wpdb;
		$table = self::matrix_table();
		foreach ( $matrix as $ability => $mode ) {
			$ability = sanitize_text_field( (string) $ability );
			if ( '' === $ability || ! preg_match( '#^[a-z0-9-]+/[a-z0-9-/]+$#', $ability ) ) {
				continue;
			}
			// phpcs:disable WordPress.DB.DirectDatabaseQuery
			if ( in_array( $mode, $allowed, true ) ) {
				$wpdb->replace(
					$table,
					array(
						'agent_id' => $agent_id,
						'ability'  => $ability,
						'mode'     => $mode,
					)
				);
			} else {
				$wpdb->delete(
					$table,
					array(
						'agent_id' => $agent_id,
						'ability'  => $ability,
					)
				);
			}
			// phpcs:enable
		}
		PolicyCache::invalidate();
		do_action( 'raqvio_ag_agent_matrix_saved', $agent_id, $matrix );
		return true;
	}

	/**
	 * Public representation (no secrets; binding label resolved).
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, mixed>
	 */
	public static function to_api( array $row ): array {
		$label = '';
		$user  = $row['wp_user_id'] ? get_userdata( (int) $row['wp_user_id'] ) : null;
		if ( 'app_password' === $row['binding_type'] && $user ) {
			$item  = \WP_Application_Passwords::get_user_application_password( $user->ID, (string) $row['binding_ref'] );
			$label = sprintf(
				/* translators: 1: app password name, 2: user login */
				__( 'App password “%1$s” of %2$s', 'raqvio-agent-guardrails' ),
				$item ? $item['name'] : __( '(deleted)', 'raqvio-agent-guardrails' ),
				$user->user_login
			);
		} elseif ( 'user' === $row['binding_type'] && $user ) {
			/* translators: %s: user login */
			$label = sprintf( __( 'User %s', 'raqvio-agent-guardrails' ), $user->user_login );
		} elseif ( 'internal' === $row['binding_type'] ) {
			$label = __( 'In-site AI Client calls', 'raqvio-agent-guardrails' );
		}

		return array(
			'id'            => (int) $row['id'],
			'name'          => (string) $row['name'],
			'description'   => (string) $row['description'],
			'binding_type'  => (string) $row['binding_type'],
			'binding_ref'   => 'app_password' === $row['binding_type'] ? (string) $row['binding_ref'] : '',
			'binding_label' => $label,
			'wp_user_id'    => (int) $row['wp_user_id'],
			'status'        => (string) $row['status'],
			'default_mode'  => (string) $row['default_mode'],
			'built_in'      => 'internal' === $row['binding_type'],
			'created_at'    => \Raqvio\AgentGuardrails\Core\Time::iso( (string) $row['created_at'] ),
			'updated_at'    => \Raqvio\AgentGuardrails\Core\Time::iso( (string) $row['updated_at'] ),
		);
	}
}
