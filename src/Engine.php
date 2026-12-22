<?php
/**
 * Judging events, and giving, delaying and taking back rewards.
 *
 * @package     SugarCommerce\Rewards
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.0.0
 * @author      David Sherlock
 */

declare( strict_types=1 );

namespace SugarCommerce\Rewards;

use SugarCommerce\Dates\Calendar;
use SugarCommerce\Dates\Clock;
use SugarCommerce\Rules\Evaluator;
use SugarCommerce\Rules\Rule;
use SugarCommerce\Rules\Verdict;
use Throwable;
use WP_Error;

/**
 * One for each RewardRuleset (its engine()): the plugin hands it an Event
 * when its shop says something happened, and it does the rest. Each rule
 * for that trigger is judged in list order; one that matches, within its
 * limits, is written to the log as a grant and given now, or when its delay
 * is up through sugarcommerce/jobs. A refund hands it the order, and what
 * the order earned is taken back where its rule says so.
 *
 * Nothing here knows the shop: what a coupon or a free product is, and
 * when an order counts as paid, are the plugin's.
 *
 * @since 1.0.0
 */
final class Engine {

	/**
	 * A rule's verdict when it has already given for this event.
	 *
	 * @since 1.0.0
	 */
	public const string ALREADY = 'already';

	/**
	 * A rule's verdict when the customer has had it as often as it allows.
	 *
	 * @since 1.0.0
	 */
	public const string PER_CUSTOMER = 'per_customer';

	/**
	 * A rule's verdict when it has been given as often as it allows.
	 *
	 * @since 1.0.0
	 */
	public const string CAP = 'cap';

	/**
	 * A rule's verdict when a rule above it gave and stops the rest.
	 *
	 * @since 1.0.0
	 */
	public const string STOPPED = 'stopped';

	/**
	 * Build it.
	 *
	 * @param class-string<RewardRuleset> $ruleset The rules.
	 *
	 * @since 1.0.0
	 */
	public function __construct( private readonly string $ruleset ) {}

	/**
	 * Declare the job that gives a reward when it is due, and the one that
	 * tries a failed one again, and the one that gives to existing
	 * customers (Existing). Call on every request, where the plugin loads.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function hooks(): void {
		$this->ruleset::queue()?->job(
			$this->hook(),
			[ $this, 'run' ],
			[
				// Booked on WP-Cron when Action Scheduler is missing, never given
				// inside the request that earned it: a delay is a delay.
				'cron'    => true,
				'retry'   => [ 5 * MINUTE_IN_SECONDS, HOUR_IN_SECONDS, 6 * HOUR_IN_SECONDS ],
				'gave_up' => null,
			]
		);

		$this->ruleset::existing()->hooks();
	}

	/**
	 * The job's hook.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function hook(): string {
		return $this->ruleset::hook_prefix() . '_give_reward';
	}

	/**
	 * Something happened: give what the rules say, now or when it is due.
	 *
	 * @param Event             $event The event.
	 * @param RewardRule[]|null $rules Only these rules (Existing gives one
	 *                                 rule's rewards); every one switched
	 *                                 on, by default.
	 *
	 * @return Grant[] What the rules gave or put off, in list order.
	 * @since 1.0.0
	 */
	public function fire( Event $event, ?array $rules = null ): array {
		$ruleset = $this->ruleset;

		if ( ! isset( $ruleset::triggers()[ $event->trigger ] ) || '' === $event->customer() || '' === $event->key || ! $ruleset::grants()->installed() ) {
			return [];
		}

		$grants = [];

		foreach ( $this->verdicts( $event, $rules ?? $ruleset::active() ) as $verdict ) {
			$rule = $verdict->rule;

			if ( ! $verdict->applied() || ! $rule instanceof RewardRule ) {
				continue;
			}

			$grant = $this->add( $rule, $event );

			if ( null === $grant ) {
				continue;
			}

			$queue = $ruleset::queue();

			if ( $rule->get_delay() > 0 && null !== $queue ) {
				$queue->defer( $this->hook(), $grant->id, 1, $rule->get_delay() );
			} else {
				$grant = $this->attempt( $grant, 1 );
			}

			$grants[] = $grant;
		}

		return $grants;
	}

	/**
	 * Each rule for an event's trigger, judged: whether it would give, and
	 * why not. What "Test an order" shows; fire() gives on the applied ones.
	 *
	 * @param Event                $event The event.
	 * @param RewardRule[]|null    $rules The rules; every one, by default, switched-off
	 *                                    ones reported as such.
	 *
	 * @return Verdict[] The rules for this trigger, in list order. An applied one's
	 *                   effects are its rewards in words.
	 * @since 1.0.0
	 */
	public function verdicts( Event $event, ?array $rules = null ): array {
		$ruleset = $this->ruleset;
		$rules   = array_values(
			array_filter(
				$rules ?? $ruleset::all(),
				static fn( $rule ): bool => $rule instanceof RewardRule && $rule->get_trigger() === $event->trigger
			)
		);

		$today    = Calendar::today();
		$verdicts = [];
		$stopped  = false;
		$tally    = null;

		foreach ( $rules as $rule ) {
			if ( $stopped ) {
				$verdicts[] = new Verdict( $rule, self::STOPPED );

				continue;
			}

			$verdict = Evaluator::verdict(
				$rule,
				$today,
				static fn( Rule $rule ): array => $ruleset::judge( $rule, $event->args ),
				function ( Rule $rule ) use ( $event, $rules, &$tally ): array|string {
					if ( ! $rule instanceof RewardRule ) {
						return Verdict::NOTHING;
					}

					$tally ??= $this->tally( $event, $rules );

					return $this->limits( $rule, $tally );
				}
			);

			$verdicts[] = $verdict;
			$stopped    = $verdict->applied() && $rule->get_stop();
		}

		return $verdicts;
	}

	/**
	 * Give a grant's rewards: when it falls due, or again after one failed.
	 * A reward already given is not given twice.
	 *
	 * @param int  $id    The grant.
	 * @param bool $again Whether a failed one, or one stuck half-given, may be tried
	 *                    again; or a scheduled one given before its time.
	 *
	 * @return Grant|WP_Error The grant as it is now.
	 * @since 1.0.0
	 */
	public function give( int $id, bool $again = false ): Grant|WP_Error {
		$ruleset = $this->ruleset;
		$store   = $ruleset::grants();
		$grant   = $this->grant( $id );
		$words   = $ruleset::words();

		if ( null === $grant ) {
			return $ruleset::error( 'grant_not_found', $words['grant_not_found'], [ 'status' => 404 ] );
		}

		return $this->give_grant( $grant, $again );
	}

	/**
	 * Give a grant already read.
	 *
	 * @param Grant $grant The grant.
	 * @param bool  $again As give() takes it.
	 *
	 * @return Grant|WP_Error The grant as it is now.
	 * @since 1.0.0
	 */
	private function give_grant( Grant $grant, bool $again ): Grant|WP_Error {
		$ruleset = $this->ruleset;
		$store   = $ruleset::grants();
		$words   = $ruleset::words();
		$id      = $grant->id;
		$from    = $again ? [ Grant::SCHEDULED, Grant::FAILED, Grant::GIVING ] : [ Grant::SCHEDULED ];

		if ( ! $store->claim( $id, $from, Grant::GIVING ) ) {
			return $ruleset::error( 'not_due', $words['not_due'], [ 'status' => 409 ] );
		}

		$rule = $ruleset::get( $grant->rule_id );

		if ( ! $rule instanceof RewardRule || ! $rule->is_active() ) {
			$changes = [
				'status' => Grant::CANCELLED,
				'note'   => $words['cancelled_rule'],
			];

			$store->update( $id, $changes );

			return $grant->with( $changes );
		}

		$results = $grant->results;
		$tags    = $grant->tags;

		foreach ( $this->settings( $rule ) as $reward_id => $settings ) {
			$done = $results[ $reward_id ] ?? null;

			if ( null !== $done && $done->done() ) {
				$tags = array_merge( $tags, $done->tags );

				continue;
			}

			try {
				$result = $ruleset::rewards()[ $reward_id ]->give( $settings, $grant, $tags );
			} catch ( Throwable $error ) {
				$result = Result::failed( $error->getMessage() );
			}

			$results[ $reward_id ] = $result;
			$tags                  = array_merge( $tags, $result->tags );
		}

		$failed  = array_filter( $results, static fn( Result $result ): bool => Result::FAILED === $result->status );
		$changes = [
			'status'   => [] === $failed && [] !== $results ? Grant::GIVEN : Grant::FAILED,
			'code'     => self::code( $results ),
			'given_at' => gmdate( 'Y-m-d H:i:s', Clock::time() ),
			// No results: nothing the rule gives is offered now, such as a
			// gift card with its plugin off. It can be tried again.
			'note'     => [] === $results ? $words['not_offered'] : implode( ' ', array_map( static fn( Result $result ): string => $result->note, $failed ) ),
		];

		$store->update( $id, [ 'results' => Grant::encode_results( $results ) ] + $changes );

		$grant = $grant->with( [ 'results' => $results ] + $changes );

		/**
		 * Fires when a grant's rewards are given ({prefix}_reward_given), or
		 * when one of them failed and will be tried again
		 * ({prefix}_reward_failed).
		 *
		 * @param int   $id    The grant's id.
		 * @param Grant $grant The grant.
		 *
		 * @since 1.0.0
		 */
		do_action( $ruleset::hook_prefix() . ( Grant::GIVEN === $grant->status ? '_reward_given' : '_reward_failed' ), $grant->id, $grant );

		return $grant;
	}

	/**
	 * The job: give a grant that has fallen due, and book another try when
	 * a reward in it failed.
	 *
	 * @param int|string $id      The grant.
	 * @param int        $attempt Which try this is.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function run( int|string $id, int $attempt = 1 ): void {
		$grant = $this->grant( (int) $id );

		if ( null !== $grant ) {
			$this->attempt( $grant, $attempt );
		}
	}

	/**
	 * Give a grant, and book another try when a reward in it failed.
	 *
	 * @param Grant $grant   The grant.
	 * @param int   $attempt Which try this is.
	 *
	 * @return Grant The grant as it is now.
	 * @since 1.0.0
	 */
	private function attempt( Grant $grant, int $attempt ): Grant {
		$given = $this->give_grant( $grant, $attempt > 1 );

		if ( ! $given instanceof Grant ) {
			return $grant;
		}

		if ( Grant::FAILED === $given->status ) {
			$this->ruleset::queue()?->failed(
				$this->hook(),
				$given->id,
				$attempt,
				new WP_Error( 'reward_failed', $given->note ),
				[ 'grant' => $given->id ]
			);
		}

		return $given;
	}

	/**
	 * Take back what a grant gave, or stop it before it is due.
	 *
	 * @param int    $id   The grant.
	 * @param string $note Why, for the log.
	 *
	 * @return Grant|WP_Error The grant as it is now.
	 * @since 1.0.0
	 */
	public function withdraw( int $id, string $note = '' ): Grant|WP_Error {
		$ruleset = $this->ruleset;
		$store   = $ruleset::grants();
		$grant   = $this->grant( $id );
		$words   = $ruleset::words();

		if ( null === $grant ) {
			return $ruleset::error( 'grant_not_found', $words['grant_not_found'], [ 'status' => 404 ] );
		}

		if ( $store->claim( $id, [ Grant::SCHEDULED ], Grant::CANCELLED ) ) {
			$store->update( $id, [ 'note' => '' === $note ? $words['cancelled'] : $note ] );

			return $this->withdrawn( $id, $grant );
		}

		if ( ! $store->claim( $id, [ Grant::GIVEN, Grant::FAILED ], Grant::WITHDRAWN ) ) {
			return $ruleset::error( 'not_given', $words['not_given'], [ 'status' => 409 ] );
		}

		$results = [];
		$notes   = '' === $note ? [] : [ $note ];

		foreach ( $grant->results as $reward_id => $result ) {
			$reward = $ruleset::rewards()[ $reward_id ] ?? null;

			if ( Result::GIVEN !== $result->status || null === $reward ) {
				$results[ $reward_id ] = $result;

				if ( Result::GIVEN === $result->status ) {
					$notes[] = sprintf( $words['not_taken_back'], $result->label );
				}

				continue;
			}

			try {
				$back = $reward->withdraw( $grant, $result );
			} catch ( Throwable $error ) {
				$back = new Result( $result->status, $result->reference, $result->label, $result->tags, $result->code, $error->getMessage() );
			}

			$results[ $reward_id ] = $back;

			if ( '' !== $back->note ) {
				$notes[] = $back->note;
			}
		}

		$store->update(
			$id,
			[
				'results' => Grant::encode_results( $results ),
				'note'    => implode( ' ', $notes ),
			]
		);

		return $this->withdrawn( $id, $grant );
	}

	/**
	 * An order was refunded or cancelled: take back what it earned, where
	 * the rule that gave it says so.
	 *
	 * @param int $order_id The order.
	 *
	 * @return int How many grants were taken back or stopped.
	 * @since 1.0.0
	 */
	public function withdraw_order( int $order_id ): int {
		$ruleset = $this->ruleset;

		return $order_id > 0 ? $this->withdraw_found( [ 'order_id' => $order_id ], $ruleset::words()['refunded'] ) : 0;
	}

	/**
	 * An event was undone, such as a review taken down: take back what it
	 * earned, where the rule that gave it says so.
	 *
	 * @param string $key  The event's key, as fire() was given it.
	 * @param string $note Why, for the log.
	 *
	 * @return int How many grants were taken back or stopped.
	 * @since 1.0.0
	 */
	public function withdraw_event( string $key, string $note = '' ): int {
		return '' !== $key ? $this->withdraw_found( [ 'event_key' => $key ], $note ) : 0;
	}

	/**
	 * Take back the grants found, not yet taken back, where the rule that
	 * gave each says so.
	 *
	 * @param array<string, mixed> $args What to find them by.
	 * @param string               $note Why, for the log.
	 *
	 * @return int How many were taken back or stopped.
	 * @since 1.0.0
	 */
	private function withdraw_found( array $args, string $note ): int {
		$ruleset = $this->ruleset;

		if ( ! $ruleset::grants()->installed() ) {
			return 0;
		}

		$taken = 0;
		$rows  = $ruleset::grants()->find(
			$args + [
				'status' => [ Grant::SCHEDULED, Grant::GIVEN, Grant::FAILED ],
				'number' => 100,
			]
		);

		foreach ( $rows as $row ) {
			$grant = Grant::from_row( $row );
			$rule  = $ruleset::get( $grant->rule_id );

			if ( $rule instanceof RewardRule && $rule->get_withdraw() && $this->withdraw( $grant->id, $note ) instanceof Grant ) {
				++$taken;
			}
		}

		return $taken;
	}

	/**
	 * A code a grant gave was spent: note the order, for the log and the
	 * rule's revenue.
	 *
	 * @param string $code     The code, as the order has it.
	 * @param int    $order_id The order it was spent on.
	 * @param float  $total    The order's total.
	 *
	 * @return bool Whether it was a code a grant gave, spent for the first time.
	 * @since 1.0.0
	 */
	public function used( string $code, int $order_id, float $total ): bool {
		$ruleset = $this->ruleset;
		$code    = self::normal_code( $code );

		if ( '' === $code || $order_id <= 0 || ! $ruleset::grants()->installed() ) {
			return false;
		}

		$rows = $ruleset::grants()->find(
			[
				'code'   => $code,
				'status' => [ Grant::GIVEN, Grant::WITHDRAWN ],
				'number' => 1,
			]
		);

		$grant = [] === $rows ? null : Grant::from_row( $rows[0] );

		if ( null === $grant || $grant->used() || $grant->order_id === $order_id ) {
			return false;
		}

		$ruleset::grants()->update(
			$grant->id,
			[
				'used_order_id' => $order_id,
				'used_total'    => $total,
				'used_at'       => gmdate( 'Y-m-d H:i:s', Clock::time() ),
			]
		);

		/**
		 * Fires when a code a reward gave is spent.
		 *
		 * @param int $id       The grant's id.
		 * @param int $order_id The order it was spent on.
		 *
		 * @since 1.0.0
		 */
		do_action( $ruleset::hook_prefix() . '_reward_used', $grant->id, $order_id );

		return true;
	}

	/**
	 * One grant.
	 *
	 * @param int $id The grant.
	 *
	 * @return Grant|null
	 * @since 1.0.0
	 */
	public function grant( int $id ): ?Grant {
		$row = $id > 0 ? $this->ruleset::grants()->get( $id ) : null;

		return null === $row ? null : Grant::from_row( $row );
	}

	/**
	 * Grants, newest first.
	 *
	 * @param array<string, mixed> $args As GrantStore::find() takes them.
	 *
	 * @return Grant[]
	 * @since 1.0.0
	 */
	public function grants( array $args = [] ): array {
		return array_map( [ Grant::class, 'from_row' ], $this->ruleset::grants()->find( $args ) );
	}

	/**
	 * A customer's grants, for WordPress's personal data export.
	 *
	 * @param string $email The customer's email.
	 * @param int    $page  Which hundred, from 1.
	 *
	 * @return Grant[]
	 * @since 1.0.0
	 */
	public function customer_grants( string $email, int $page = 1 ): array {
		$email = strtolower( trim( $email ) );

		return '' === $email ? [] : $this->grants(
			[
				'email'  => $email,
				'number' => 100,
				'offset' => 100 * ( max( 1, $page ) - 1 ),
			]
		);
	}

	/**
	 * Forget who a customer's grants were for, keeping the counts: for
	 * WordPress's personal data erasure.
	 *
	 * @param string $email The customer's email.
	 *
	 * @return int How many were changed; at most a hundred a call.
	 * @since 1.0.0
	 */
	public function erase( string $email ): int {
		$erased = 0;

		foreach ( $this->customer_grants( $email ) as $grant ) {
			$done = $this->ruleset::grants()->update(
				$grant->id,
				[
					'email'   => '',
					'user_id' => 0,
					'tags'    => '{}',
				]
			);

			$erased += $done ? 1 : 0;
		}

		return $erased;
	}

	/**
	 * A rule's rewards, in giving order, with their settings: only the ones
	 * the plugin offers.
	 *
	 * @param RewardRule $rule The rule.
	 *
	 * @return array<string, array<string, mixed>>
	 * @since 1.0.0
	 */
	public function settings( RewardRule $rule ): array {
		$given    = $rule->get_rewards();
		$settings = [];

		foreach ( array_keys( $this->ruleset::rewards() ) as $reward_id ) {
			if ( isset( $given[ $reward_id ] ) && is_array( $given[ $reward_id ] ) ) {
				$settings[ $reward_id ] = $given[ $reward_id ];
			}
		}

		return $settings;
	}

	/**
	 * A code as the log keeps it: trimmed, lower case, as shops compare
	 * them.
	 *
	 * @param string $code The code.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public static function normal_code( string $code ): string {
		return mb_strtolower( trim( $code ) );
	}

	/**
	 * Write the grant for a rule that gives on an event.
	 *
	 * @param RewardRule $rule  The rule.
	 * @param Event      $event The event.
	 *
	 * @return Grant|null The grant as written; null when the rule already gave for it.
	 * @since 1.0.0
	 */
	private function add( RewardRule $rule, Event $event ): ?Grant {
		$now  = Clock::time();
		$data = [
			'rule_id'      => $rule->get_id(),
			'event_key'    => $event->key,
			'trigger'      => $event->trigger,
			'email'        => $event->customer(),
			'user_id'      => $event->user_id,
			'order_id'     => $event->order_id,
			'status'       => Grant::SCHEDULED,
			'results'      => '{}',
			'tags'         => (string) wp_json_encode( array_map( 'strval', array_filter( $event->tags, 'is_scalar' ) ) ),
			'due'          => gmdate( 'Y-m-d H:i:s', $now + max( 0, $rule->get_delay() ) ),
			'date_created' => gmdate( 'Y-m-d H:i:s', $now ),
		];

		$id = $this->ruleset::grants()->add( $data );

		return $id > 0 ? Grant::from_row( [ 'id' => $id ] + $data ) : null;
	}

	/**
	 * Whether a rule that matched may give: it has rewards, has not given
	 * for this event, and is within its limits. Its rewards in words when
	 * it may, why not when it may not.
	 *
	 * @param RewardRule                                                          $rule  The rule.
	 * @param array{rewarded: array<int, int>, customer: array<int, int>, cap: array<int, int>} $tally What tally() counted.
	 *
	 * @return string[]|string
	 * @since 1.0.0
	 */
	private function limits( RewardRule $rule, array $tally ): array|string {
		$settings = $this->settings( $rule );
		$id       = $rule->get_id();

		if ( [] === $settings ) {
			return Verdict::NOTHING;
		}

		if ( isset( $tally['rewarded'][ $id ] ) ) {
			return self::ALREADY;
		}

		if ( $rule->get_per_customer() > 0 && ( $tally['customer'][ $id ] ?? 0 ) >= $rule->get_per_customer() ) {
			return self::PER_CUSTOMER;
		}

		if ( $rule->get_cap() > 0 && ( $tally['cap'][ $id ] ?? 0 ) >= $rule->get_cap() ) {
			return self::CAP;
		}

		$rewards = $this->ruleset::rewards();

		return array_values( array_map( static fn( string $reward, array $values ): string => $rewards[ $reward ]->describe( $values ), array_keys( $settings ), $settings ) );
	}

	/**
	 * What the rules waiting for an event have given, counted for their
	 * limits: the ones that gave for this event, what each gave this
	 * customer, and what each gave in all where it has a cap. At most
	 * three queries however many rules there are, read when the first rule
	 * matches.
	 *
	 * @param Event        $event The event.
	 * @param RewardRule[] $rules The rules waiting for it.
	 *
	 * @return array{rewarded: array<int, int>, customer: array<int, int>, cap: array<int, int>}
	 * @since 1.0.0
	 */
	private function tally( Event $event, array $rules ): array {
		$store = $this->ruleset::grants();
		$tally = [
			'rewarded' => [],
			'customer' => [],
			'cap'      => [],
		];

		if ( ! $store->installed() ) {
			return $tally;
		}

		$ids    = array_map( static fn( RewardRule $rule ): int => $rule->get_id(), $rules );
		$limits = array_filter( $rules, static fn( RewardRule $rule ): bool => $rule->get_per_customer() > 0 );
		$capped = array_filter( $rules, static fn( RewardRule $rule ): bool => $rule->get_cap() > 0 );

		if ( '' !== $event->key ) {
			$tally['rewarded'] = $store->per_rule(
				[
					'rule_id'   => $ids,
					'event_key' => $event->key,
				]
			);
		}

		if ( [] !== $limits && '' !== $event->customer() ) {
			$tally['customer'] = $store->per_rule(
				[
					'rule_id' => array_values( array_map( static fn( RewardRule $rule ): int => $rule->get_id(), $limits ) ),
					'status'  => Grant::COUNTED,
					'email'   => $event->customer(),
					'user_id' => $event->user_id,
				]
			);
		}

		if ( [] !== $capped ) {
			$tally['cap'] = $store->per_rule(
				[
					'rule_id' => array_values( array_map( static fn( RewardRule $rule ): int => $rule->get_id(), $capped ) ),
					'status'  => Grant::COUNTED,
				]
			);
		}

		return $tally;
	}

	/**
	 * Say a grant was taken back or stopped.
	 *
	 * @param int   $id     The grant.
	 * @param Grant $before It as it was.
	 *
	 * @return Grant It as it is now.
	 * @since 1.0.0
	 */
	private function withdrawn( int $id, Grant $before ): Grant {
		$grant = $this->grant( $id ) ?? $before;

		/**
		 * Fires when a grant is taken back, or stopped before it was due.
		 *
		 * @param int   $id    The grant's id.
		 * @param Grant $grant The grant.
		 *
		 * @since 1.0.0
		 */
		do_action( $this->ruleset::hook_prefix() . '_reward_withdrawn', $grant->id, $grant );

		return $grant;
	}

	/**
	 * The code a grant's rewards gave to spend: the first one's.
	 *
	 * @param array<string, Result> $results The results.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private static function code( array $results ): string {
		foreach ( $results as $result ) {
			if ( '' !== $result->code ) {
				return self::normal_code( $result->code );
			}
		}

		return '';
	}
}
