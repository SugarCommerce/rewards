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

use Closure;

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
	 * @param Closure|null          $people      For an event about a customer (an account
	 *                                           made, points earned), the customers it could
	 *                                           already have happened to, for "Give to
	 *                                           existing customers" (Existing):
	 *                                           `fn( int $after, int $limit ): array<int, ?Event>`,
	 *                                           up to $limit people after the id $after, in
	 *                                           order, keyed by their id; null for one
	 *                                           passed over (such as staff). Fewer than
	 *                                           $limit means the end. Key each event one a
	 *                                           person, so a run started again gives nobody
	 *                                           twice. Null for an order's event.
	 * @param bool                  $repeats     Whether the event comes round again for the
	 *                                           same customer by its nature (a renewal,
	 *                                           points earned): a new rule then gives every
	 *                                           time unless the shop sets a limit, where a
	 *                                           one-off event (an order, a review) gives once
	 *                                           a customer.
	 *
	 * @since 1.0.0
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $label,
		public readonly string $description = '',
		public readonly array $tags = [],
		public readonly bool $orders = false,
		public readonly ?Closure $people = null,
		public readonly bool $repeats = false,
	) {}
}
