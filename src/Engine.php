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
	 * tries a failed one again. Call on every request, where the plugin
	 * loads.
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
	 * @param Event $event The event.
	 *
	 * @return Grant[] What the rules gave or put off, in list order.
	 * @since 1.0.0
	 */
	public function fire( Event $event ): array {
		$ruleset = $this->ruleset;

		if ( ! isset( $ruleset::triggers()[ $event->trigger ] ) || '' === $event->customer() || '' === $event->key || ! $ruleset::grants()->installed() ) {
			return [];
		}

		$grants = [];

		foreach ( $this->verdicts( $event, $ruleset::active() ) as $verdict ) {
			$rule = $verdict->rule;

			if ( ! $verdict->applied() || ! $rule instanceof RewardRule ) {
				continue;
			}

			$id = $this->add( $rule, $event );

			if ( $id <= 0 ) {
				continue;
			}

			$queue = $ruleset::queue();

			if ( $rule->get_delay() > 0 && null !== $queue ) {
				$queue->defer( $this->hook(), $id, 1, $rule->get_delay() );
			} else {
				$this->run( $id );
			}

			$grant = $this->grant( $id );

			if ( null !== $grant ) {
				$grants[] = $grant;
			}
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
		$ruleset  = $this->ruleset;
		$rewarded = $this->rewarded( $event );
		$today    = Calendar::today();
		$verdicts = [];
		$stopped  = false;

		foreach ( $rules ?? $ruleset::all() as $rule ) {
			if ( ! $rule instanceof RewardRule || $rule->get_trigger() !== $event->trigger ) {
				continue;
			}

			if ( $stopped ) {
				$verdicts[] = new Verdict( $rule, self::STOPPED );

				continue;
			}

			$verdict = Evaluator::verdict(
				$rule,
				$today,
				static fn( Rule $rule ): array => $ruleset::judge( $rule, $event->args ),
				fn( Rule $rule ): array|string => $rule instanceof RewardRule ? $this->limits( $rule, $event, $rewarded ) : Verdict::NOTHING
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

		$from = $again ? [ Grant::SCHEDULED, Grant::FAILED, Grant::GIVING ] : [ Grant::SCHEDULED ];

		if ( ! $store->claim( $id, $from, Grant::GIVING ) ) {
			return $ruleset::error( 'not_due', $words['not_due'], [ 'status' => 409 ] );
		}

		$rule = $ruleset::get( $grant->rule_id );

		if ( ! $rule instanceof RewardRule || ! $rule->is_active() ) {
			$store->update(
				$id,
				[
					'status' => Grant::CANCELLED,
					'note'   => $words['cancelled_rule'],
				]
			);

			return $this->grant( $id ) ?? $grant;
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

		$failed = array_filter( $results, static fn( Result $result ): bool => Result::FAILED === $result->status );

		$store->update(
			$id,
			[
				'status'   => [] === $failed ? Grant::GIVEN : Grant::FAILED,
				'results'  => Grant::encode_results( $results ),
				'code'     => self::code( $results ),
				'given_at' => gmdate( 'Y-m-d H:i:s', Clock::time() ),
				'note'     => implode( ' ', array_map( static fn( Result $result ): string => $result->note, $failed ) ),
			]
		);

		$grant = $this->grant( $id ) ?? $grant;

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
		do_action( $ruleset::hook_prefix() . ( [] === $failed ? '_reward_given' : '_reward_failed' ), $grant->id, $grant );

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
		$grant = $this->give( (int) $id, $attempt > 1 );

		if ( $grant instanceof Grant && Grant::FAILED === $grant->status ) {
			$this->ruleset::queue()?->failed(
				$this->hook(),
				$grant->id,
				$attempt,
				new WP_Error( 'reward_failed', $grant->note ),
				[ 'grant' => $grant->id ]
			);
		}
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

		if ( $order_id <= 0 || ! $ruleset::grants()->installed() ) {
			return 0;
		}

		$taken = 0;
		$rows  = $ruleset::grants()->find(
			[
				'order_id' => $order_id,
				'status'   => [ Grant::SCHEDULED, Grant::GIVEN, Grant::FAILED ],
				'number'   => 100,
			]
		);

		foreach ( $rows as $row ) {
			$grant = Grant::from_row( $row );
			$rule  = $ruleset::get( $grant->rule_id );

			if ( $rule instanceof RewardRule && $rule->get_withdraw() && $this->withdraw( $grant->id, $ruleset::words()['refunded'] ) instanceof Grant ) {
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
	 * @return int The grant's id; 0 when the rule already gave for it.
	 * @since 1.0.0
	 */
	private function add( RewardRule $rule, Event $event ): int {
		$now = Clock::time();

		return $this->ruleset::grants()->add(
			[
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
			]
		);
	}

	/**
	 * Whether a rule that matched may give: it has rewards, has not given
	 * for this event, and is within its limits. Its rewards in words when
	 * it may, why not when it may not.
	 *
	 * @param RewardRule        $rule     The rule.
	 * @param Event             $event    The event.
	 * @param array<int, bool>  $rewarded The rules that have already given for it.
	 *
	 * @return string[]|string
	 * @since 1.0.0
	 */
	private function limits( RewardRule $rule, Event $event, array $rewarded ): array|string {
		$settings = $this->settings( $rule );

		if ( [] === $settings ) {
			return Verdict::NOTHING;
		}

		if ( isset( $rewarded[ $rule->get_id() ] ) ) {
			return self::ALREADY;
		}

		$store = $this->ruleset::grants();

		if ( $rule->get_per_customer() > 0 && '' !== $event->customer() ) {
			$had = $store->count(
				[
					'rule_id' => $rule->get_id(),
					'status'  => Grant::COUNTED,
					'email'   => $event->customer(),
					'user_id' => $event->user_id,
				]
			);

			if ( $had >= $rule->get_per_customer() ) {
				return self::PER_CUSTOMER;
			}
		}

		if ( $rule->get_cap() > 0 && $store->count( [ 'rule_id' => $rule->get_id(), 'status' => Grant::COUNTED ] ) >= $rule->get_cap() ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- a short query.
			return self::CAP;
		}

		$rewards = $this->ruleset::rewards();

		return array_values( array_map( static fn( string $id, array $values ): string => $rewards[ $id ]->describe( $values ), array_keys( $settings ), $settings ) );
	}

	/**
	 * The rules that have already given for an event: one query.
	 *
	 * @param Event $event The event.
	 *
	 * @return array<int, bool>
	 * @since 1.0.0
	 */
	private function rewarded( Event $event ): array {
		$store = $this->ruleset::grants();

		if ( '' === $event->key || ! $store->installed() ) {
			return [];
		}

		$rewarded = [];

		foreach ( $store->find( [ 'event_key' => $event->key, 'number' => 100 ] ) as $row ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- a short query.
			$rewarded[ (int) $row['rule_id'] ] = true;
		}

		return $rewarded;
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
