<?php
/**
 * Audit writer.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Audit;

use Raqvio\AgentGuardrails\Core\Settings;
use Raqvio\AgentGuardrails\Policy\ExecutionContext;

defined( 'ABSPATH' ) || exit;

/**
 * One INSERT per execution.
 */
final class Logger {

	public const MAX_INPUT_BYTES = 16384;

	/**
	 * Namespace of Raqvio Agent Guardrails's own admin events (config changes, rollbacks) in the audit log.
	 * Distinct from `raqvio-ag/*`, which holds real, callable abilities.
	 */
	public const ADMIN_PREFIX = 'raqvio-ag-admin/';

	/**
	 * Whether an audit row is an admin event rather than an agent action.
	 *
	 * @param string $ability Ability column.
	 */
	public static function is_admin_event( string $ability ): bool {
		return 0 === strpos( $ability, self::ADMIN_PREFIX );
	}

	/**
	 * Table name.
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'raqvio_ag_audit';
	}

	/**
	 * Persist a finished context.
	 *
	 * @param ExecutionContext $ctx Context.
	 * @return int Audit id.
	 */
	public static function log( ExecutionContext $ctx ): int {
		global $wpdb;

		$row = array(
			'request_id'     => $ctx->request_id,
			'created_at'     => current_time( 'mysql', true ),
			'agent_id'       => $ctx->agent_id(),
			'user_id'        => $ctx->user_id,
			'channel'        => $ctx->channel,
			'ability'        => $ctx->ability,
			'risk'           => $ctx->risk,
			'decision'       => $ctx->decision ? $ctx->decision->decision : 'allow',
			'rule_id'        => $ctx->decision?->rule_id,
			'reason'         => mb_substr( $ctx->decision ? $ctx->decision->reason : '', 0, 250 ),
			'input_redacted' => self::encode_input( $ctx->input, $ctx->sensitive ),
			'result_summary' => mb_substr( $ctx->result_summary, 0, 1000 ),
			'status'         => $ctx->status,
			'enforced'       => $ctx->enforced ? 1 : 0,
			'duration_ms'    => $ctx->duration_ms(),
			'snapshot_id'    => $ctx->snapshot_ids ? (int) $ctx->snapshot_ids[0] : null,
			'approval_id'    => $ctx->approval_id,
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- audit log is a custom write-heavy table.
		$wpdb->insert( self::table(), $row );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Record a Raqvio Agent Guardrails-initiated action (rollback, fixer apply…).
	 *
	 * @param string               $ability  Pseudo-ability, e.g. `raqvio-ag/rollback`.
	 * @param array<string, mixed> $details  Details (redacted before storage).
	 * @param string               $summary  Result summary.
	 * @param string               $status   Status.
	 * @param string               $risk     Risk.
	 * @return int Audit id.
	 */
	public static function log_event( string $ability, array $details, string $summary, string $status = 'success', string $risk = 'write' ): int {
		$ctx                 = new ExecutionContext( wp_generate_uuid4(), $ability, $details, 'internal', get_current_user_id(), null );
		$ctx->risk           = $risk;
		$ctx->status         = $status;
		$ctx->result_summary = $summary;
		$ctx->decision       = \Raqvio\AgentGuardrails\Policy\Decision::allow( __( 'Action taken by a site administrator in Raqvio Agent Guardrails.', 'raqvio-agent-guardrails' ), 'admin' );
		return self::log( $ctx );
	}

	/**
	 * Redact and JSON-encode input, capped in size.
	 *
	 * @param mixed $input     Raw input.
	 * @param bool  $sensitive Whether the ability is sensitive.
	 */
	public static function encode_input( $input, bool $sensitive ): ?string {
		if ( $sensitive ) {
			return '"[sensitive ability: input not logged]"';
		}
		if ( null === $input ) {
			return null;
		}
		$redactor = new Redactor( (array) Settings::get( 'redaction_keys', array() ) );
		$json     = wp_json_encode( $redactor->redact( $input ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( false === $json ) {
			return '"[unencodable input]"';
		}
		if ( strlen( $json ) > self::MAX_INPUT_BYTES ) {
			return '"[input truncated: ' . strlen( $json ) . ' bytes]"';
		}
		return $json;
	}

	/**
	 * Short, non-sensitive summary of a result.
	 *
	 * @param mixed $result Result.
	 */
	public static function summarize( $result ): string {
		if ( is_wp_error( $result ) ) {
			return $result->get_error_code() . ': ' . wp_strip_all_tags( $result->get_error_message() );
		}
		if ( is_array( $result ) || is_object( $result ) ) {
			$array = (array) $result;
			$parts = array();
			if ( isset( $array['id'] ) && is_scalar( $array['id'] ) ) {
				$parts[] = 'id=' . $array['id'];
			}
			if ( array_is_list( $array ) ) {
				$parts[] = count( $array ) . ' items';
			} else {
				foreach ( $array as $key => $value ) {
					if ( is_array( $value ) && array_is_list( $value ) ) {
						$parts[] = $key . ': ' . count( $value ) . ' items';
					}
				}
				$parts[] = 'keys: ' . implode( ',', array_slice( array_map( 'strval', array_keys( $array ) ), 0, 8 ) );
			}
			return implode( '; ', $parts );
		}
		if ( is_bool( $result ) ) {
			return $result ? 'true' : 'false';
		}
		if ( null === $result ) {
			return 'null';
		}
		return gettype( $result );
	}
}
