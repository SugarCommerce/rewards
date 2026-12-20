<?php
/**
 * The reward fields, read from a rule's own properties.
 *
 * @package     SugarCommerce\Rewards
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.0.0
 * @author      David Sherlock
 */

declare( strict_types=1 );

namespace SugarCommerce\Rewards\Traits;

/**
 * For a class implementing RewardRule with public properties named
 * `trigger`, `rewards`, `delay`, `per_customer`, `cap`, `withdraw` and
 * `stop`, beside sugarcommerce/rules' CoreFields.
 *
 * @since 1.0.0
 */
trait RewardFields {

	/**
	 * The event it waits for.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function get_trigger(): string {
		return $this->trigger;
	}

	/**
	 * The rewards it gives, by reward id.
	 *
	 * @return array<string, array<string, mixed>>
	 * @since 1.0.0
	 */
	public function get_rewards(): array {
		return $this->rewards;
	}

	/**
	 * Seconds to wait.
	 *
	 * @return int
	 * @since 1.0.0
	 */
	public function get_delay(): int {
		return $this->delay;
	}

	/**
	 * Times one customer can have it; 0 for no limit.
	 *
	 * @return int
	 * @since 1.0.0
	 */
	public function get_per_customer(): int {
		return $this->per_customer;
	}

	/**
	 * Times it can be given in all; 0 for no limit.
	 *
	 * @return int
	 * @since 1.0.0
	 */
	public function get_cap(): int {
		return $this->cap;
	}

	/**
	 * Whether a refund takes it back.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function get_withdraw(): bool {
		return $this->withdraw;
	}

	/**
	 * Whether the rules below it are skipped when it gives.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function get_stop(): bool {
		return $this->stop;
	}
}
