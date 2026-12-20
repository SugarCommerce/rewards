<?php
/**
 * The rewards log behind the plugin's own functions.
 *
 * @package     SugarCommerce\Rewards
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.0.0
 * @author      David Sherlock
 */

declare( strict_types=1 );

namespace SugarCommerce\Rewards\Stores;

use LogicException;
use SugarCommerce\Rewards\GrantStore;

/**
 * A store over the public functions a plugin keeps for its log table, the
 * way sugarcommerce/rules' FunctionStore reads the rules: for the prefix
 * `my_plugin`, `my_plugin_get_grant()`, `_get_grants()`, `_count_grants()`,
 * `_count_grant_statuses()`, `_add_grant()`, `_update_grant()`,
 * `_claim_grant()`, `_grant_totals()` and, when there is one,
 * `_tables_installed()`.
 *
 * @since 1.0.0
 */
final class FunctionStore implements GrantStore {

	/**
	 * Build it.
	 *
	 * @param string $prefix The functions' prefix, such as `my_plugin`.
	 *
	 * @since 1.0.0
	 */
	public function __construct( private readonly string $prefix ) {}

	/**
	 * Whether the table is installed.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function installed(): bool {
		$installed = $this->prefix . '_tables_installed';

		return ! function_exists( $installed ) || (bool) $installed();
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
		$row = $this->call( 'get_grant', $id );

		return is_array( $row ) || is_object( $row ) ? (array) $row : null;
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
		return array_map( static fn( $row ): array => (array) $row, (array) $this->call( 'get_grants', $args ) );
	}

	/**
	 * How many there are.
	 *
	 * @param array<string, mixed> $args As GrantStore::find() takes them.
	 *
	 * @return int
	 * @since 1.0.0
	 */
	public function count( array $args = [] ): int {
		return (int) $this->call( 'count_grants', $args );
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

		foreach ( (array) $this->call( 'count_grants_per_rule', $args ) as $rule => $count ) {
			$counts[ (int) $rule ] = (int) $count;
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
		return array_map( 'intval', (array) $this->call( 'count_grant_statuses', $args ) );
	}

	/**
	 * Add a grant.
	 *
	 * @param array<string, mixed> $data Its columns.
	 *
	 * @return int
	 * @since 1.0.0
	 */
	public function add( array $data ): int {
		return (int) $this->call( 'add_grant', $data );
	}

	/**
	 * Change a grant.
	 *
	 * @param int                  $id   The grant.
	 * @param array<string, mixed> $data The columns to change.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function update( int $id, array $data ): bool {
		return (bool) $this->call( 'update_grant', $id, $data );
	}

	/**
	 * Move a grant between statuses, for one request only.
	 *
	 * @param int      $id   The grant.
	 * @param string[] $from The statuses it may be in.
	 * @param string   $to   The status to put it in.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function claim( int $id, array $from, string $to ): bool {
		return (bool) $this->call( 'claim_grant', $id, $from, $to );
	}

	/**
	 * Each rule's totals.
	 *
	 * @return array<int, array{given: int, used: int, revenue: float}>
	 * @since 1.0.0
	 */
	public function totals(): array {
		return (array) $this->call( 'grant_totals' );
	}

	/**
	 * Call one of the plugin's functions.
	 *
	 * @param string $name      Its name after the prefix.
	 * @param mixed  ...$params Its arguments.
	 *
	 * @return mixed
	 * @since 1.0.0
	 */
	private function call( string $name, mixed ...$params ): mixed {
		$function = $this->prefix . '_' . $name;

		if ( ! function_exists( $function ) ) {
			throw new LogicException( sprintf( 'The rewards log needs %s(), the plugin function over its table.', $function ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a developer's message, never printed as HTML.
		}

		return $function( ...$params );
	}
}
