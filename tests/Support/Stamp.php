<?php
/**
 * A reward that records what it was asked, for the tests.
 *
 * @package SugarCommerce\Rewards
 */

declare( strict_types=1 );

namespace SugarCommerce\Rewards\Tests\Support;

use RuntimeException;
use SugarCommerce\Rewards\Grant;
use SugarCommerce\Rewards\Result;
use SugarCommerce\Rewards\Reward;
use WP_Error;

/**
 * Gives a stamp with a code; fails while told to; says what it was handed.
 */
final class Stamp implements Reward {

	/**
	 * What give() was handed, in order.
	 *
	 * @var array<int, array{settings: array, grant: Grant, tags: array}>
	 */
	public array $given = [];

	/**
	 * What withdraw() was handed.
	 *
	 * @var Result[]
	 */
	public array $withdrawn = [];

	/**
	 * Fail with this until cleared: a message, or 'throw' to throw.
	 */
	public string $fail = '';

	/**
	 * Build it.
	 *
	 * @param string $id   Its id.
	 * @param string $code The code it gives; '' for none.
	 */
	public function __construct( private readonly string $id = 'stamp', private readonly string $code = 'STAMP-1' ) {}

	/**
	 * Its id.
	 *
	 * @return string
	 */
	public function id(): string {
		return $this->id;
	}

	/**
	 * Its name.
	 *
	 * @return string
	 */
	public function label(): string {
		return ucfirst( $this->id );
	}

	/**
	 * Its settings: a size from 1 to 9.
	 *
	 * @param array    $settings What was given.
	 * @param WP_Error $errors   Refusals.
	 *
	 * @return array
	 */
	public function clean( array $settings, WP_Error $errors ): array {
		$size = (int) ( $settings['size'] ?? 1 );

		if ( $size < 1 || $size > 9 ) {
			$errors->add( $this->id . '_size', 'A size from 1 to 9.' );
		}

		return [ 'size' => $size ];
	}

	/**
	 * In words.
	 *
	 * @param array $settings Its settings.
	 *
	 * @return string
	 */
	public function describe( array $settings ): string {
		return sprintf( 'A size %d %s', (int) ( $settings['size'] ?? 1 ), $this->id );
	}

	/**
	 * Give it.
	 *
	 * @param array $settings Its settings.
	 * @param Grant $grant    The grant.
	 * @param array $tags     The words so far.
	 *
	 * @return Result
	 */
	public function give( array $settings, Grant $grant, array $tags ): Result {
		$this->given[] = compact( 'settings', 'grant', 'tags' );

		if ( 'throw' === $this->fail ) {
			throw new RuntimeException( 'The stamp machine broke.' );
		}

		if ( '' !== $this->fail ) {
			return Result::failed( $this->fail );
		}

		return Result::given( 'stamp-' . $grant->id, $this->code, [ $this->id . '_code' => $this->code ], $this->code );
	}

	/**
	 * Take it back.
	 *
	 * @param Grant  $grant The grant.
	 * @param Result $given What was given.
	 *
	 * @return Result
	 */
	public function withdraw( Grant $grant, Result $given ): Result {
		$this->withdrawn[] = $given;

		return $given->withdrawn();
	}

	/**
	 * Its words.
	 *
	 * @return array
	 */
	public function tags(): array {
		return [ $this->id . '_code' => 'The stamp’s code' ];
	}
}
