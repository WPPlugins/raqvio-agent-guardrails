<?php
/**
 * Resolves the governed agent for the current request.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Agents;

use Raqvio\AgentGuardrails\Core\Capabilities;
use Raqvio\AgentGuardrails\Core\Settings;
use Raqvio\AgentGuardrails\Policy\PolicyCache;

defined( 'ABSPATH' ) || exit;

/**
 * Resolution order: application password → dedicated WP user → Site AI (internal) →
 * unknown agent (app-password auth, MCP channel, agent role, or "govern all") → ungoverned human.
 */
final class AgentResolver {

	/**
	 * UUID of the application password that authenticated this request.
	 *
	 * @var string|null
	 */
	private static ?string $app_password_uuid = null;

	/**
	 * Forced identity during approval re-execution.
	 *
	 * @var array{agent_id: int|null}|null
	 */
	private static ?array $override = null;

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_action( 'application_password_did_authenticate', array( self::class, 'capture_app_password' ), 10, 2 );
	}

	/**
	 * Capture the app-password UUID (never the password itself).
	 *
	 * @param \WP_User             $user User.
	 * @param array<string, mixed> $item Application password item.
	 */
	public static function capture_app_password( $user, $item ): void {
		if ( is_array( $item ) && ! empty( $item['uuid'] ) ) {
			self::$app_password_uuid = (string) $item['uuid'];
		}
	}

	/**
	 * UUID of the authenticating application password, if any.
	 */
	public static function app_password_uuid(): ?string {
		return self::$app_password_uuid;
	}

	/**
	 * Resolve identity.
	 *
	 * @return array{governed: bool, agent: array<string, mixed>|null, channel: string, user_id: int, via: string}
	 */
	public static function resolve(): array {
		$channel  = Channel::current();
		$user_id  = get_current_user_id();
		$compiled = PolicyCache::get();

		if ( null !== self::$override ) {
			$agent_id = self::$override['agent_id'];
			return array(
				'governed' => true,
				'agent'    => null !== $agent_id ? ( $compiled['agents'][ $agent_id ] ?? null ) : null,
				'channel'  => Channel::INTERNAL,
				'user_id'  => $user_id,
				'via'      => 'approval',
			);
		}

		$agent_id = null;
		$via      = '';

		if ( null !== self::$app_password_uuid && isset( $compiled['bindings']['app_password'][ self::$app_password_uuid ] ) ) {
			$agent_id = $compiled['bindings']['app_password'][ self::$app_password_uuid ];
			$via      = 'app_password';
		} elseif ( $user_id && isset( $compiled['bindings']['user'][ $user_id ] ) ) {
			$agent_id = $compiled['bindings']['user'][ $user_id ];
			$via      = 'user';
		} elseif ( Channel::INTERNAL === $channel && null !== $compiled['internal_agent'] && Channel::is_site_ai() ) {
			$agent_id = $compiled['internal_agent'];
			$via      = 'site_ai';
		}

		if ( null !== $agent_id && isset( $compiled['agents'][ $agent_id ] ) ) {
			return array(
				'governed' => true,
				'agent'    => $compiled['agents'][ $agent_id ],
				'channel'  => $channel,
				'user_id'  => $user_id,
				'via'      => $via,
			);
		}

		$unknown_agent = null !== self::$app_password_uuid
			|| Channel::MCP === $channel
			|| self::user_is_agent_role( $user_id )
			|| (bool) Settings::get( 'govern_all', false );

		/**
		 * Whether an unbound caller is treated as an (unknown) agent.
		 *
		 * @param bool   $unknown_agent Detected.
		 * @param string $channel       Channel.
		 * @param int    $user_id       User.
		 */
		$unknown_agent = (bool) apply_filters( 'raqvio_ag_is_unknown_agent', $unknown_agent, $channel, $user_id );

		return array(
			'governed' => $unknown_agent,
			'agent'    => null,
			'channel'  => $channel,
			'user_id'  => $user_id,
			'via'      => $unknown_agent ? 'unknown' : 'human',
		);
	}

	/**
	 * Run a callback as a given agent (approval re-execution).
	 *
	 * @param int|null $agent_id Agent id (null = unknown agent).
	 * @param callable $callback Callback.
	 * @return mixed
	 */
	public static function run_as( ?int $agent_id, callable $callback ) {
		$previous       = self::$override;
		self::$override = array( 'agent_id' => $agent_id );
		try {
			return $callback();
		} finally {
			self::$override = $previous;
		}
	}

	/**
	 * Whether the user has the dedicated agent role.
	 *
	 * @param int $user_id User id.
	 */
	private static function user_is_agent_role( int $user_id ): bool {
		if ( ! $user_id ) {
			return false;
		}
		$user = get_userdata( $user_id );
		return $user && in_array( Capabilities::AGENT_ROLE, (array) $user->roles, true );
	}

	/**
	 * Reset (tests).
	 */
	public static function reset(): void {
		self::$app_password_uuid = null;
		self::$override          = null;
	}
}
