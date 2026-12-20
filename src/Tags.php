<?php
/**
 * Words in braces, filled in.
 *
 * @package     SugarCommerce\Rewards
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.0.0
 * @author      David Sherlock
 */

declare( strict_types=1 );

namespace SugarCommerce\Rewards;

/**
 * `{first_name}`, `{coupon_code}`: an email's subject and body name what
 * the event and the rewards before it carry. A tag nothing carries is
 * left out rather than shown in braces: a rule whose coupon failed still
 * sends a readable email.
 *
 * @since 1.0.0
 */
final class Tags {

	/**
	 * Fill a text's tags.
	 *
	 * @param string                $text   The text.
	 * @param array<string, string> $tags   Each tag's words.
	 * @param callable|null         $escape Run over each tag's words first, such as
	 *                                      `esc_html` for an HTML body.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public static function fill( string $text, array $tags, ?callable $escape = null ): string {
		return (string) preg_replace_callback(
			'/\{([a-z][a-z0-9_]{0,63})\}/',
			static function ( array $match ) use ( $tags, $escape ): string {
				$words = (string) ( $tags[ $match[1] ] ?? '' );

				return null === $escape ? $words : (string) $escape( $words );
			},
			$text
		);
	}

	/**
	 * The tags a text names.
	 *
	 * @param string $text The text.
	 *
	 * @return string[]
	 * @since 1.0.0
	 */
	public static function named( string $text ): array {
		preg_match_all( '/\{([a-z][a-z0-9_]{0,63})\}/', $text, $matches );

		return array_values( array_unique( $matches[1] ) );
	}
}
