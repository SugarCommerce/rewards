<?php
/**
 * What one reward came to.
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
 * Given, skipped, failed or taken back, with what was made: the coupon's
 * id and code, the role added. Kept with the grant, so the log can say what
 * the customer has and a refund knows what to take back.
 *
 * @since 1.0.0
 */
final class Result {

	/**
	 * Given.
	 *
	 * @since 1.0.0
	 */
	public const string GIVEN = 'given';

	/**
	 * Nothing to give this customer: a role to a guest.
	 *
	 * @since 1.0.0
	 */
	public const string SKIPPED = 'skipped';

	/**
	 * It went wrong; trying again gives it.
	 *
	 * @since 1.0.0
	 */
	public const string FAILED = 'failed';

	/**
	 * Given, then taken back.
	 *
	 * @since 1.0.0
	 */
	public const string WITHDRAWN = 'withdrawn';

	/**
	 * Build it.
	 *
	 * @param string                $status    One of the constants.
	 * @param string                $reference What was made, for taking it back: a
	 *                                         coupon's id, a role, an order's id.
	 * @param string                $label     What was made, for people: a code, a
	 *                                         product's name, a role's name.
	 * @param array<string, string> $tags      Words for what is given after it, such as
	 *                                         `coupon_code`.
	 * @param string                $code      A code the customer can spend, watched for
	 *                                         its use.
	 * @param string                $note      Why it was skipped or failed, or what is
	 *                                         left after a withdrawal.
	 *
	 * @since 1.0.0
	 */
	public function __construct(
		public readonly string $status,
		public readonly string $reference = '',
		public readonly string $label = '',
		public readonly array $tags = [],
		public readonly string $code = '',
		public readonly string $note = '',
	) {}

	/**
	 * Given.
	 *
	 * @param string                $reference What was made, for taking it back.
	 * @param string                $label     What was made, for people.
	 * @param array<string, string> $tags      Words for what comes after.
	 * @param string                $code      A code to watch for its use.
	 *
	 * @return self
	 * @since 1.0.0
	 */
	public static function given( string $reference, string $label = '', array $tags = [], string $code = '' ): self {
		return new self( self::GIVEN, $reference, $label, $tags, $code );
	}

	/**
	 * Nothing to give.
	 *
	 * @param string $why Why not.
	 *
	 * @return self
	 * @since 1.0.0
	 */
	public static function skipped( string $why ): self {
		return new self( self::SKIPPED, note: $why );
	}

	/**
	 * It went wrong.
	 *
	 * @param string $error What went wrong.
	 *
	 * @return self
	 * @since 1.0.0
	 */
	public static function failed( string $error ): self {
		return new self( self::FAILED, note: $error );
	}

	/**
	 * Whether there is nothing more to do for it: given or skipped.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function done(): bool {
		return in_array( $this->status, [ self::GIVEN, self::SKIPPED ], true );
	}

	/**
	 * The same, taken back; with what is left when not all of it could be.
	 *
	 * @param string $note What could not be taken back.
	 *
	 * @return self
	 * @since 1.0.0
	 */
	public function withdrawn( string $note = '' ): self {
		return new self( self::WITHDRAWN, $this->reference, $this->label, $this->tags, $this->code, $note );
	}

	/**
	 * From what to_array() stored.
	 *
	 * @param mixed $value The stored array.
	 *
	 * @return self|null Null for anything else.
	 * @since 1.0.0
	 */
	public static function from_array( mixed $value ): ?self {
		if ( ! is_array( $value ) || ! in_array( $value['status'] ?? '', [ self::GIVEN, self::SKIPPED, self::FAILED, self::WITHDRAWN ], true ) ) {
			return null;
		}

		$tags = is_array( $value['tags'] ?? null ) ? $value['tags'] : [];

		return new self(
			(string) $value['status'],
			(string) ( $value['reference'] ?? '' ),
			(string) ( $value['label'] ?? '' ),
			array_map( 'strval', array_filter( $tags, 'is_scalar' ) ),
			(string) ( $value['code'] ?? '' ),
			(string) ( $value['note'] ?? '' )
		);
	}

	/**
	 * For storing.
	 *
	 * @return array<string, mixed>
	 * @since 1.0.0
	 */
	public function to_array(): array {
		return array_filter( get_object_vars( $this ), static fn( mixed $value ): bool => '' !== $value && [] !== $value );
	}
}
