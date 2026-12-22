<?php
/**
 * Where the rewards log is kept.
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
 * The plugin's own table, registered the shop's own way: a WooCommerce
 * plugin's table, an EDD component. Stores\FunctionStore reads it through
 * the plugin's public functions; Stores\MemoryStore keeps it in memory.
 *
 * Rows are arrays keyed by column; `results` and `tags` are JSON. The table
 * holds one row per rule and event: a second add() for the same pair adds
 * nothing.
 *
 * @since 1.0.0
 */
interface GrantStore {

	/**
	 * Seconds after which a request still giving a grant is taken to have
	 * died, so another may try it: longer than any giving takes.
	 *
	 * @since 1.0.0
	 */
	public const int STUCK = 10 * MINUTE_IN_SECONDS;

	/**
	 * Whether the table is there to be asked.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function installed(): bool;

	/**
	 * One grant.
	 *
	 * @param int $id The grant's id.
	 *
	 * @return array<string, mixed>|null
	 * @since 1.0.0
	 */
	public function get( int $id ): ?array;

	/**
	 * Grants, newest first.
	 *
	 * @param array<string, mixed> $args {
	 *     @type int|int[]       $rule_id   Only these rules'.
	 *     @type string          $event_key Only this event's.
	 *     @type int             $order_id  Only the ones this order earned.
	 *     @type string|string[] $status    Only these statuses.
	 *     @type string          $email     Only this customer's, by email…
	 *     @type int             $user_id   …or, with email, by account too.
	 *     @type string          $code      Only the one that gave this code.
	 *     @type string          $search    Only those whose email or code holds this.
	 *     @type int             $number    The most to read; 20 by default.
	 *     @type int             $offset    How many to skip.
	 * }
	 *
	 * @return array<int, array<string, mixed>>
	 * @since 1.0.0
	 */
	public function find( array $args = [] ): array;

	/**
	 * How many grants find() would read, without its number and offset.
	 *
	 * @param array<string, mixed> $args As find() takes them.
	 *
	 * @return int
	 * @since 1.0.0
	 */
	public function count( array $args = [] ): int;

	/**
	 * How many grants find() would read, for each rule: one query, so an
	 * event's limits cost the same however many rules wait for it.
	 *
	 * @param array<string, mixed> $args As find() takes them.
	 *
	 * @return array<int, int> Rule id => how many; rules with none left out.
	 * @since 1.0.0
	 */
	public function per_rule( array $args = [] ): array;

	/**
	 * How many grants are in each status, with `total`: one query, for a
	 * list's status links.
	 *
	 * @param array<string, mixed> $args As find() takes them, less the status.
	 *
	 * @return array<string, int>
	 * @since 1.0.0
	 */
	public function statuses( array $args = [] ): array;

	/**
	 * Add a grant.
	 *
	 * @param array<string, mixed> $data Its columns.
	 *
	 * @return int Its id; 0 when the rule has already given for this event, or
	 *             it could not be written.
	 * @since 1.0.0
	 */
	public function add( array $data ): int;

	/**
	 * Change a grant.
	 *
	 * @param int                  $id   The grant.
	 * @param array<string, mixed> $data The columns to change.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function update( int $id, array $data ): bool;

	/**
	 * Move a grant from one of these statuses to another, for one request
	 * only: of two asking at once, one gets true.
	 *
	 * One being given can be taken again, from Grant::GIVING to itself, but
	 * only once it has been given for longer than STUCK: until then the
	 * request giving it may still be at it.
	 *
	 * @param int      $id   The grant.
	 * @param string[] $from The statuses it may be in.
	 * @param string   $to   The status to put it in.
	 *
	 * @return bool Whether this request moved it.
	 * @since 1.0.0
	 */
	public function claim( int $id, array $from, string $to ): bool;

	/**
	 * For each rule: how many of its rewards were given and not taken back,
	 * how many of their codes were spent, and what those orders came to.
	 *
	 * @return array<int, array{given: int, used: int, revenue: float}>
	 * @since 1.0.0
	 */
	public function totals(): array;
}
