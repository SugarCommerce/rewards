<?php
/**
 * A reward rule, for the tests.
 *
 * @package SugarCommerce\Rewards
 */

declare( strict_types=1 );

namespace SugarCommerce\Rewards\Tests\Support;

use SugarCommerce\Rewards\RewardRule;
use SugarCommerce\Rewards\Traits\RewardFields;
use SugarCommerce\Rules\Traits\CoreFields;
use SugarCommerce\Rules\Values;

/**
 * The core fields and the reward ones, nothing of its own.
 */
final class Treat implements RewardRule {

	use CoreFields;
	use RewardFields;

	/**
	 * Build it.
	 *
	 * @param int         $id           Id.
	 * @param string      $name         Name.
	 * @param string      $description  Note.
	 * @param string      $status       Status.
	 * @param int         $priority     Place.
	 * @param string      $trigger      Trigger.
	 * @param array       $rewards      Rewards.
	 * @param int         $delay        Wait.
	 * @param int         $per_customer Times a customer.
	 * @param int         $cap          Times in all.
	 * @param bool        $withdraw     Taken back on refund.
	 * @param bool        $stop         Stops the rest.
	 * @param string|null $date_start   First day.
	 * @param string|null $date_end     Last day.
	 * @param array       $conditions   Conditions.
	 */
	public function __construct(
		public readonly int $id = 0,
		public readonly string $name = '',
		public readonly string $description = '',
		public readonly string $status = self::ACTIVE,
		public readonly int $priority = 0,
		public readonly string $trigger = '',
		public readonly array $rewards = [],
		public readonly int $delay = 0,
		public readonly int $per_customer = 0,
		public readonly int $cap = 0,
		public readonly bool $withdraw = true,
		public readonly bool $stop = false,
		public readonly ?string $date_start = null,
		public readonly ?string $date_end = null,
		public readonly array $conditions = [],
	) {}

	/**
	 * From a row.
	 *
	 * @param object|array $row The row.
	 *
	 * @return static
	 */
	public static function from_row( object|array $row ): static {
		$row     = (array) $row;
		$rewards = is_string( $row['rewards'] ?? null ) ? json_decode( $row['rewards'], true ) : ( $row['rewards'] ?? [] );

		return new self(
			id: (int) ( $row['id'] ?? 0 ),
			name: (string) ( $row['name'] ?? '' ),
			description: (string) ( $row['description'] ?? '' ),
			status: Values::status( $row['status'] ?? '' ),
			priority: (int) ( $row['priority'] ?? 0 ),
			trigger: (string) ( $row['trigger'] ?? '' ),
			rewards: is_array( $rewards ) ? $rewards : [],
			delay: (int) ( $row['delay'] ?? 0 ),
			per_customer: (int) ( $row['per_customer'] ?? 0 ),
			cap: (int) ( $row['cap'] ?? 0 ),
			withdraw: Values::flag( $row['withdraw'] ?? true ),
			stop: Values::flag( $row['stop'] ?? false ),
			date_start: Values::day( $row['date_start'] ?? null ),
			date_end: Values::day( $row['date_end'] ?? null ),
			conditions: Values::groups( $row['conditions'] ?? [] ),
		);
	}

	/**
	 * As fields.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return get_object_vars( $this );
	}
}
