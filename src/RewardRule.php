<?php
/**
 * A reward rule: when something happens and its conditions match, give.
 *
 * @package     SugarCommerce\Rewards
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.0.0
 * @author      David Sherlock
 */

declare( strict_types=1 );

namespace SugarCommerce\Rewards;

use SugarCommerce\Rules\Rule;

/**
 * A sugarcommerce/rules rule with what a reward needs on top: the event it
 * waits for, the rewards it gives, how long after, how often, and whether a
 * refund takes them back. Traits\RewardFields answers all of it from the
 * rule's own properties.
 *
 * @since 1.0.0
 */
interface RewardRule extends Rule {

	/**
	 * The event it waits for: a Trigger's id, such as `order_paid`.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function get_trigger(): string;

	/**
	 * The rewards it gives, by reward id, each with its own settings: a
	 * reward missing from the list is not given.
	 *
	 * @return array<string, array<string, mixed>>
	 * @since 1.0.0
	 */
	public function get_rewards(): array;

	/**
	 * How long after the event to give them, in seconds; 0 at once.
	 *
	 * @return int
	 * @since 1.0.0
	 */
	public function get_delay(): int;

	/**
	 * How many times one customer can have it; 0 for no limit.
	 *
	 * @return int
	 * @since 1.0.0
	 */
	public function get_per_customer(): int;

	/**
	 * How many times it can be given in all; 0 for no limit.
	 *
	 * @return int
	 * @since 1.0.0
	 */
	public function get_cap(): int;

	/**
	 * Whether a refund or a cancelled order takes back what it earned.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function get_withdraw(): bool;

	/**
	 * Whether the rules below it are skipped for an event it gives on: tiers,
	 * "over 500, 20% off" above "over 100, 10% off".
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function get_stop(): bool;
}
