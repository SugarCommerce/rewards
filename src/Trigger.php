<?php
/**
 * An event a reward rule can wait for.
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
 * One of the plugin's triggers -- "An order is paid", "A review is
 * approved" -- with the words its events carry for an email.
 *
 * @since 1.0.0
 */
final class Trigger {

	/**
	 * Build it.
	 *
	 * @param string                $id          Its id, such as `order_paid`.
	 * @param string                $label       Its name, such as "An Order Is Paid".
	 * @param string                $description What it means, for the editor.
	 * @param array<string, string> $tags        The words its events carry, each with
	 *                                           what it is: `order_number` => "The order's number".
	 * @param bool                  $orders      Whether its events come with an order, so a
	 *                                           refund can take back what they earned.
	 *
	 * @since 1.0.0
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $label,
		public readonly string $description = '',
		public readonly array $tags = [],
		public readonly bool $orders = false,
	) {}
}
