<?php
/**
 * Input redaction for the audit log.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Audit;

defined( 'ABSPATH' ) || exit;

/**
 * Pure (no WordPress dependency) so it can be unit tested in isolation.
 *
 * - Secrets (password, token, secret, key, card, cvv, iban) are replaced entirely.
 * - PII (email, phone, address) is partially masked.
 * - Email addresses inside free-text values are masked too.
 */
final class Redactor {

	public const REDACTED = '[redacted]';

	/**
	 * Key fragments whose values are fully removed.
	 */
	public const SECRET_KEYS = array( 'password', 'passwd', 'token', 'secret', 'key', 'card', 'cvv', 'cvc', 'iban', 'authorization', 'cookie' );

	/**
	 * Key fragments whose values are partially masked.
	 */
	public const PII_KEYS = array( 'email', 'phone', 'address', 'postcode', 'zip' );

	private const MAX_DEPTH = 8;

	/**
	 * Extra admin-configured key fragments (fully redacted).
	 *
	 * @var string[]
	 */
	private array $extra;

	/**
	 * Constructor.
	 *
	 * @param string[] $extra_keys Extra key fragments.
	 */
	public function __construct( array $extra_keys = array() ) {
		$this->extra = array_values( array_filter( array_map( 'strtolower', $extra_keys ) ) );
	}

	/**
	 * Redact any value.
	 *
	 * @param mixed $value Value.
	 * @param int   $depth Current depth.
	 * @return mixed
	 */
	public function redact( $value, int $depth = 0 ) {
		if ( $depth > self::MAX_DEPTH ) {
			return '[…]';
		}
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $key => $item ) {
				$out[ $key ] = is_string( $key ) ? $this->redact_keyed( $key, $item, $depth + 1 ) : $this->redact( $item, $depth + 1 );
			}
			return $out;
		}
		if ( is_string( $value ) ) {
			return $this->mask_inline_emails( $value );
		}
		return $value;
	}

	/**
	 * Redact a value based on its key.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 * @param int    $depth Depth.
	 * @return mixed
	 */
	private function redact_keyed( string $key, $value, int $depth ) {
		$k = strtolower( $key );

		foreach ( array_merge( self::SECRET_KEYS, $this->extra ) as $fragment ) {
			if ( str_contains( $k, $fragment ) ) {
				return self::REDACTED;
			}
		}

		foreach ( self::PII_KEYS as $fragment ) {
			if ( str_contains( $k, $fragment ) ) {
				if ( is_array( $value ) || is_object( $value ) ) {
					return self::REDACTED;
				}
				if ( null === $value || '' === $value || is_bool( $value ) ) {
					return $value;
				}
				return match ( $fragment ) {
					'email' => self::mask_email( (string) $value ),
					'phone' => self::mask_phone( (string) $value ),
					default => self::mask_text( (string) $value ),
				};
			}
		}

		return $this->redact( $value, $depth );
	}

	/**
	 * `jane.doe@example.com` → `j***@example.com`.
	 *
	 * @param string $email Email.
	 */
	public static function mask_email( string $email ): string {
		$at = strrpos( $email, '@' );
		if ( false === $at || 0 === $at ) {
			return self::mask_text( $email );
		}
		return substr( $email, 0, 1 ) . '***' . substr( $email, $at );
	}

	/**
	 * Keep only the last two digits.
	 *
	 * @param string $phone Phone.
	 */
	public static function mask_phone( string $phone ): string {
		$digits = preg_replace( '/\D/', '', $phone );
		if ( null === $digits || strlen( $digits ) < 3 ) {
			return '***';
		}
		return '***' . substr( $digits, -2 );
	}

	/**
	 * Keep the first three characters.
	 *
	 * @param string $text Text.
	 */
	public static function mask_text( string $text ): string {
		return mb_substr( $text, 0, 3 ) . '***';
	}

	/**
	 * Mask email addresses found inside free text.
	 *
	 * @param string $text Text.
	 */
	private function mask_inline_emails( string $text ): string {
		if ( ! str_contains( $text, '@' ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i',
			static fn( array $m ): string => self::mask_email( $m[0] ),
			$text
		);
	}
}
