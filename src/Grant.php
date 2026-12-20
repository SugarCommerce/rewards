<?php
/**
 * One rule applied to one event.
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
 * A row of the rewards log: who earned what by which rule, when it is due
 * or was given, what each reward came to, and whether the code it gave has
 * been spent.
 *
 * @since 1.0.0
 */
final class Grant {

	/**
	 * Waiting for its time.
	 *
	 * @since 1.0.0
	 */
	public const string SCHEDULED = 'scheduled';

	/**
	 * Being given now: held by one request so no other gives it twice.
	 *
	 * @since 1.0.0
	 */
	public const string GIVING = 'giving';

	/**
	 * Given.
	 *
	 * @since 1.0.0
	 */
	public const string GIVEN = 'given';

	/**
	 * A reward in it went wrong; trying again gives what is missing.
	 *
	 * @since 1.0.0
	 */
	public const string FAILED = 'failed';

	/**
	 * Given, then taken back.
	 *
	 * @since 1.0.0
	 */
	public const string WITHDRAWN = 'withdrawn';

	/**
	 * Stopped before it was due.
	 *
	 * @since 1.0.0
	 */
	public const string CANCELLED = 'cancelled';

	/**
	 * Every status.
	 *
	 * @since 1.0.0
	 */
	public const array STATUSES = [ self::SCHEDULED, self::GIVING, self::GIVEN, self::FAILED, self::WITHDRAWN, self::CANCELLED ];

	/**
	 * The ones a rule's limits count: everything not taken back or stopped.
	 *
	 * @since 1.0.0
	 */
	public const array COUNTED = [ self::SCHEDULED, self::GIVING, self::GIVEN, self::FAILED ];

	/**
	 * Build it.
	 *
	 * @param int                   $id            The grant's id.
	 * @param int                   $rule_id       The rule that gave it.
	 * @param string                $event_key     The event it was for.
	 * @param string                $trigger       The event's trigger.
	 * @param string                $email         The customer's email.
	 * @param int                   $user_id       Their account; 0 for a guest.
	 * @param int                   $order_id      The order it came with; 0 for none.
	 * @param string                $status        One of STATUSES.
	 * @param array<string, Result> $results       What each reward came to, by reward id.
	 * @param array<string, string> $tags          The event's words, for a delayed reward.
	 * @param string                $code          The code it gave to spend, if any.
	 * @param string|null           $due           When it is due, UTC `Y-m-d H:i:s`.
	 * @param string|null           $given_at      When it was given, UTC.
	 * @param int                   $used_order_id The order its code was spent on; 0 for none yet.
	 * @param float                 $used_total    That order's total.
	 * @param string|null           $used_at       When, UTC.
	 * @param string                $note          What went wrong, or why it was stopped.
	 * @param string                $date_created  When it was earned, UTC.
	 *
	 * @since 1.0.0
	 */
	public function __construct(
		public readonly int $id = 0,
		public readonly int $rule_id = 0,
		public readonly string $event_key = '',
		public readonly string $trigger = '',
		public readonly string $email = '',
		public readonly int $user_id = 0,
		public readonly int $order_id = 0,
		public readonly string $status = self::SCHEDULED,
		public readonly array $results = [],
		public readonly array $tags = [],
		public readonly string $code = '',
		public readonly ?string $due = null,
		public readonly ?string $given_at = null,
		public readonly int $used_order_id = 0,
		public readonly float $used_total = 0.0,
		public readonly ?string $used_at = null,
		public readonly string $note = '',
		public readonly string $date_created = '',
	) {}

	/**
	 * From a stored row: its id as `id` or `grant_id`, the lists as JSON
	 * or arrays.
	 *
	 * @param object|array $row The row.
	 *
	 * @return self
	 * @since 1.0.0
	 */
	public static function from_row( object|array $row ): self {
		$row     = (array) $row;
		$results = [];

		foreach ( self::decoded( $row['results'] ?? [] ) as $reward => $value ) {
			$result = Result::from_array( $value );

			if ( null !== $result ) {
				$results[ (string) $reward ] = $result;
			}
		}

		$tags   = array_filter( self::decoded( $row['tags'] ?? [] ), 'is_scalar' );
		$status = (string) ( $row['status'] ?? '' );

		return new self(
			id: (int) ( $row['id'] ?? $row['grant_id'] ?? 0 ),
			rule_id: (int) ( $row['rule_id'] ?? 0 ),
			event_key: (string) ( $row['event_key'] ?? '' ),
			trigger: (string) ( $row['trigger'] ?? $row['trigger_id'] ?? '' ),
			email: (string) ( $row['email'] ?? '' ),
			user_id: (int) ( $row['user_id'] ?? 0 ),
			order_id: (int) ( $row['order_id'] ?? 0 ),
			status: in_array( $status, self::STATUSES, true ) ? $status : self::FAILED,
			results: $results,
			tags: array_map( 'strval', $tags ),
			code: (string) ( $row['code'] ?? '' ),
			due: self::moment( $row['due'] ?? null ),
			given_at: self::moment( $row['given_at'] ?? null ),
			used_order_id: (int) ( $row['used_order_id'] ?? 0 ),
			used_total: (float) ( $row['used_total'] ?? 0 ),
			used_at: self::moment( $row['used_at'] ?? null ),
			note: (string) ( $row['note'] ?? '' ),
			date_created: (string) ( $row['date_created'] ?? '' ),
		);
	}

	/**
	 * A copy with some fields changed: the grant as a write left it,
	 * without reading it back.
	 *
	 * @param array<string, mixed> $changes Field => value, as the constructor takes them.
	 *
	 * @return self
	 * @since 1.0.0
	 */
	public function with( array $changes ): self {
		return new self( ...array_merge( get_object_vars( $this ), $changes ) );
	}

	/**
	 * What one reward came to.
	 *
	 * @param string $reward The reward's id.
	 *
	 * @return Result|null Null when it has not been tried.
	 * @since 1.0.0
	 */
	public function result( string $reward ): ?Result {
		return $this->results[ $reward ] ?? null;
	}

	/**
	 * Whether a rule's limits count it.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function counts(): bool {
		return in_array( $this->status, self::COUNTED, true );
	}

	/**
	 * Whether its code has been spent.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function used(): bool {
		return $this->used_order_id > 0;
	}

	/**
	 * The results, for storing.
	 *
	 * @param array<string, Result> $results The results.
	 *
	 * @return string JSON.
	 * @since 1.0.0
	 */
	public static function encode_results( array $results ): string {
		return (string) wp_json_encode( array_map( static fn( Result $result ): array => $result->to_array(), $results ) );
	}

	/**
	 * A list kept as JSON or as an array.
	 *
	 * @param mixed $value The stored value.
	 *
	 * @return array<mixed>
	 * @since 1.0.0
	 */
	private static function decoded( mixed $value ): array {
		if ( is_string( $value ) ) {
			$value = json_decode( $value, true );
		}

		return is_array( $value ) ? $value : [];
	}

	/**
	 * A stored time, or null for none.
	 *
	 * @param mixed $value The stored value.
	 *
	 * @return string|null
	 * @since 1.0.0
	 */
	private static function moment( mixed $value ): ?string {
		return is_string( $value ) && '' !== $value && ! str_starts_with( $value, '0000' ) ? $value : null;
	}
}
