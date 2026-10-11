<?php
/**
 * Time helpers.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Core;

defined( 'ABSPATH' ) || exit;

/**
 * All Raqvio Agent Guardrails datetimes are stored in UTC.
 */
final class Time {

	/**
	 * UTC MySQL datetime → ISO 8601 with offset (browsers parse it unambiguously).
	 * Core's mysql_to_rfc3339() omits the zone, so JS would read it as local time.
	 *
	 * @param string|null $mysql_utc `Y-m-d H:i:s` in UTC.
	 */
	public static function iso( ?string $mysql_utc ): ?string {
		if ( null === $mysql_utc || '' === $mysql_utc || '0000-00-00 00:00:00' === $mysql_utc ) {
			return null;
		}
		$ts = strtotime( $mysql_utc . ' UTC' );
		return false === $ts ? null : gmdate( 'c', $ts );
	}
}
