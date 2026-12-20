<?php
/**
 * The rewards log in memory.
 *
 * @package     SugarCommerce\Rewards
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.0.0
 * @author      David Sherlock
 */

declare( strict_types=1 );

namespace SugarCommerce\Rewards\Stores;

use SugarCommerce\Rewards\Grant;
use SugarCommerce\Rewards\GrantStore;

/**
 * A log that lasts the request, answering as a table would: for tests, and
 * for a plugin trying rules out without writing anything.
 *
 * @since 1.0.0
 */
final class MemoryStore implements GrantStore {

	/**
	 * The rows, by id.
	 *
	 * @var array<int, array<string, mixed>>
	 * @since 1.0.0
	 */
	private array $rows = [];

	/**
	 * The next id.
	 *
	 * @since 1.0.0
	 */
	private int $next = 1;

	/**
	 * Always there.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function installed(): bool {
		return true;
	}

	/**
	 * One grant.
	 *
	 * @param int $id The grant.
	 *
	 * @return array<string, mixed>|null
	 * @since 1.0.0
	 */
	public function get( int $id ): ?array {
		return $this->rows[ $id ] ?? null;
	}

	/**
	 * Grants, newest first.
	 *
	 * @param array<string, mixed> $args As GrantStore::find() takes them.
	 *
	 * @return array<int, array<string, mixed>>
	 * @since 1.0.0
	 */
	public function find( array $args = [] ): array {
		$rows = array_reverse( array_values( array_filter( $this->rows, fn( array $row ): bool => $this->matches( $row, $args ) ) ) );

		return array_slice( $rows, max( 0, (int) ( $args['offset'] ?? 0 ) ), max( 1, (int) ( $args['number'] ?? 20 ) ) );
	}

	/**
	 * How many match.
	 *
	 * @param array<string, mixed> $args As GrantStore::find() takes them.
	 *
	 * @return int
	 * @since 1.0.0
	 */
	public function count( array $args = [] ): int {
		return count( array_filter( $this->rows, fn( array $row ): bool => $this->matches( $row, $args ) ) );
	}

	/**
	 * How many for each rule.
	 *
	 * @param array<string, mixed> $args As GrantStore::find() takes them.
	 *
	 * @return array<int, int>
	 * @since 1.0.0
	 */
	public function per_rule( array $args = [] ): array {
		$counts = [];

		foreach ( $this->rows as $row ) {
			if ( $this->matches( $row, $args ) ) {
				$counts[ (int) $row['rule_id'] ] = ( $counts[ (int) $row['rule_id'] ] ?? 0 ) + 1;
			}
		}

		return $counts;
	}

	/**
	 * How many are in each status.
	 *
	 * @param array<string, mixed> $args As GrantStore::find() takes them.
	 *
	 * @return array<string, int>
	 * @since 1.0.0
	 */
	public function statuses( array $args = [] ): array {
		unset( $args['status'] );

		$counts = [ 'total' => 0 ];

		foreach ( $this->rows as $row ) {
			if ( $this->matches( $row, $args ) ) {
				$counts[ $row['status'] ] = ( $counts[ $row['status'] ] ?? 0 ) + 1;
				++$counts['total'];
			}
		}

		return $counts;
	}

	/**
	 * Add one; nothing when the rule has given for this event.
	 *
	 * @param array<string, mixed> $data Its columns.
	 *
	 * @return int
	 * @since 1.0.0
	 */
	public function add( array $data ): int {
		foreach ( $this->rows as $row ) {
			if ( (int) $row['rule_id'] === (int) ( $data['rule_id'] ?? 0 ) && $row['event_key'] === (string) ( $data['event_key'] ?? '' ) ) {
				return 0;
			}
		}

		$id = $this->next++;

		$this->rows[ $id ] = array_merge(
			[
				'rule_id'       => 0,
				'event_key'     => '',
				'trigger'       => '',
				'email'         => '',
				'user_id'       => 0,
				'order_id'      => 0,
				'status'        => Grant::SCHEDULED,
				'results'       => '{}',
				'tags'          => '{}',
				'code'          => '',
				'due'           => null,
				'given_at'      => null,
				'used_order_id' => 0,
				'used_total'    => 0,
				'used_at'       => null,
				'note'          => '',
				'date_created'  => gmdate( 'Y-m-d H:i:s' ),
			],
			$data,
			[ 'id' => $id ]
		);

		return $id;
	}

	/**
	 * Change one.
	 *
	 * @param int                  $id   The grant.
	 * @param array<string, mixed> $data The columns to change.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function update( int $id, array $data ): bool {
		if ( ! isset( $this->rows[ $id ] ) ) {
			return false;
		}

		$this->rows[ $id ] = array_merge( $this->rows[ $id ], $data, [ 'id' => $id ] );

		return true;
	}

	/**
	 * Move one between statuses.
	 *
	 * @param int      $id   The grant.
	 * @param string[] $from The statuses it may be in.
	 * @param string   $to   The status to put it in.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function claim( int $id, array $from, string $to ): bool {
		if ( ! in_array( $this->rows[ $id ]['status'] ?? null, $from, true ) ) {
			return false;
		}

		$this->rows[ $id ]['status'] = $to;

		return true;
	}

	/**
	 * Each rule's totals.
	 *
	 * @return array<int, array{given: int, used: int, revenue: float}>
	 * @since 1.0.0
	 */
	public function totals(): array {
		$totals = [];

		foreach ( $this->rows as $row ) {
			if ( Grant::GIVEN !== $row['status'] ) {
				continue;
			}

			$rule             = (int) $row['rule_id'];
			$totals[ $rule ] ??= [
				'given'   => 0,
				'used'    => 0,
				'revenue' => 0.0,
			];

			++$totals[ $rule ]['given'];

			if ( (int) $row['used_order_id'] > 0 ) {
				++$totals[ $rule ]['used'];
				$totals[ $rule ]['revenue'] += (float) $row['used_total'];
			}
		}

		return $totals;
	}

	/**
	 * Whether a row matches find()'s arguments.
	 *
	 * @param array<string, mixed> $row  The row.
	 * @param array<string, mixed> $args The arguments.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	private function matches( array $row, array $args ): bool {
		if ( isset( $args['rule_id'] ) && ! in_array( (int) $row['rule_id'], array_map( 'intval', (array) $args['rule_id'] ), true ) ) {
			return false;
		}

		if ( isset( $args['status'] ) && ! in_array( $row['status'], (array) $args['status'], true ) ) {
			return false;
		}

		foreach ( [ 'event_key', 'code' ] as $column ) {
			if ( isset( $args[ $column ] ) && (string) $row[ $column ] !== (string) $args[ $column ] ) {
				return false;
			}
		}

		if ( isset( $args['order_id'] ) && (int) $row['order_id'] !== (int) $args['order_id'] ) {
			return false;
		}

		$search = strtolower( trim( (string) ( $args['search'] ?? '' ) ) );

		if ( '' !== $search && ! str_contains( strtolower( $row['email'] . ' ' . $row['code'] ), $search ) ) {
			return false;
		}

		if ( isset( $args['email'] ) ) {
			$user = (int) ( $args['user_id'] ?? 0 );

			return strtolower( (string) $row['email'] ) === strtolower( (string) $args['email'] )
				|| ( $user > 0 && (int) $row['user_id'] === $user );
		}

		return ! isset( $args['user_id'] ) || (int) $row['user_id'] === (int) $args['user_id'];
	}
}
