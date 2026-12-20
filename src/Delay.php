<?php
/**
 * How long a reward waits, as people say it.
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
 * A rule keeps its wait in seconds; the editor shows a number and a unit,
 * "3 days", and the list says "3 days after".
 *
 * @since 1.0.0
 */
final class Delay {

	/**
	 * Each unit's seconds, largest first.
	 *
	 * @since 1.0.0
	 */
	public const array UNITS = [
		'weeks'   => WEEK_IN_SECONDS,
		'days'    => DAY_IN_SECONDS,
		'hours'   => HOUR_IN_SECONDS,
		'minutes' => MINUTE_IN_SECONDS,
	];

	/**
	 * The longest wait: a year.
	 *
	 * @since 1.0.0
	 */
	public const int MOST = YEAR_IN_SECONDS;

	/**
	 * A number of units in seconds.
	 *
	 * @param mixed  $number How many.
	 * @param string $unit   One of UNITS' keys.
	 *
	 * @return int|null Null when it is not a whole number of 0 or more, the unit is
	 *                  not one, or it is longer than a year.
	 * @since 1.0.0
	 */
	public static function seconds( mixed $number, string $unit ): ?int {
		if ( null === $number || '' === $number ) {
			return 0;
		}

		if ( ! isset( self::UNITS[ $unit ] ) || false === filter_var( $number, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 0 ] ] ) ) {
			return null;
		}

		$seconds = (int) $number * self::UNITS[ $unit ];

		return $seconds > self::MOST ? null : $seconds;
	}

	/**
	 * Seconds as the largest unit that divides them: 259200 is 3 days.
	 *
	 * @param int $seconds The wait.
	 *
	 * @return array{0: int, 1: string} The number and the unit; 0 days for none.
	 * @since 1.0.0
	 */
	public static function split( int $seconds ): array {
		if ( $seconds <= 0 ) {
			return [ 0, 'days' ];
		}

		foreach ( self::UNITS as $unit => $size ) {
			if ( 0 === $seconds % $size ) {
				return [ intdiv( $seconds, $size ), $unit ];
			}
		}

		return [ (int) ceil( $seconds / MINUTE_IN_SECONDS ), 'minutes' ];
	}

	/**
	 * The units' names, for a select.
	 *
	 * @return array<string, string>
	 * @since 1.0.0
	 */
	public static function units(): array {
		return [
			'minutes' => __( 'minutes', 'sugarcommerce' ),
			'hours'   => __( 'hours', 'sugarcommerce' ),
			'days'    => __( 'days', 'sugarcommerce' ),
			'weeks'   => __( 'weeks', 'sugarcommerce' ),
		];
	}

	/**
	 * The wait in words: "At once", "3 days after".
	 *
	 * @param int $seconds The wait.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public static function words( int $seconds ): string {
		if ( $seconds <= 0 ) {
			return __( 'At once', 'sugarcommerce' );
		}

		[ $number, $unit ] = self::split( $seconds );

		$amount = match ( $unit ) {
			/* translators: %s: a number of weeks. */
			'weeks' => _n( '%s week', '%s weeks', $number, 'sugarcommerce' ),
			/* translators: %s: a number of days. */
			'days'  => _n( '%s day', '%s days', $number, 'sugarcommerce' ),
			/* translators: %s: a number of hours. */
			'hours' => _n( '%s hour', '%s hours', $number, 'sugarcommerce' ),
			/* translators: %s: a number of minutes. */
			default => _n( '%s minute', '%s minutes', $number, 'sugarcommerce' ),
		};

		/* translators: %s: a wait, such as "3 days". */
		return sprintf( __( '%s after', 'sugarcommerce' ), sprintf( $amount, number_format_i18n( $number ) ) );
	}
}
