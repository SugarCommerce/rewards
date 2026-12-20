<?php
/**
 * Something that happened, for the reward rules to judge.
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
 * An order paid, a review approved, an account opened: which trigger, who,
 * what the conditions read, and the words an email can use. The plugin
 * makes one from its shop's own event and hands it to Engine::fire().
 *
 * @since 1.0.0
 */
final class Event {

	/**
	 * Build it.
	 *
	 * @param string                $trigger  The trigger's id, such as `order_paid`.
	 * @param string                $key      What makes this event this one, such as
	 *                                        `order:123`: a rule gives once a key, however
	 *                                        often the shop says it happened.
	 * @param string                $email    The customer's email.
	 * @param int                   $user_id  Their account; 0 for a guest.
	 * @param int                   $order_id The order it came with; 0 for none. A refund
	 *                                        of this order takes back what it earned.
	 * @param array<string, mixed>  $args     What the conditions read: the order, the
	 *                                        cart's snapshot, the product reviewed.
	 * @param array<string, string> $tags     Words for what is given: `first_name`,
	 *                                        `order_number`. Kept with a delayed reward.
	 *
	 * @since 1.0.0
	 */
	public function __construct(
		public readonly string $trigger,
		public readonly string $key,
		public readonly string $email,
		public readonly int $user_id = 0,
		public readonly int $order_id = 0,
		public readonly array $args = [],
		public readonly array $tags = [],
	) {}

	/**
	 * The customer, as limits count them: the email, lower case.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function customer(): string {
		return strtolower( trim( $this->email ) );
	}
}
