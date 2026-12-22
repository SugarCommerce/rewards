<?php
/**
 * The service for reward rules.
 *
 * @package     SugarCommerce\Rewards
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.0.0
 * @author      David Sherlock
 */

declare( strict_types=1 );

namespace SugarCommerce\Rewards;

use SugarCommerce\Jobs\Scheduler;
use SugarCommerce\Rules\Ruleset;
use SugarCommerce\Rules\Values;
use WP_Error;

/**
 * sugarcommerce/rules' Ruleset with the reward fields checked -- the
 * trigger one of the plugin's, each reward's settings by that reward, the
 * wait, the limits -- and the words for why a reward was or was not given.
 *
 * A plugin's service extends this and says, besides what any Ruleset
 * says, its triggers, its rewards in the order they are given, where the
 * log is kept and the queue that gives a reward later. Its engine() does
 * the giving.
 *
 * @since 1.0.0
 */
abstract class RewardRuleset extends Ruleset {

	/**
	 * Each service's runs through existing customers.
	 *
	 * @var array<class-string, Existing>
	 * @since 1.0.0
	 */
	private static array $existing = [];

	/**
	 * Each service's engine.
	 *
	 * @var array<class-string, Engine>
	 * @since 1.0.0
	 */
	private static array $engines = [];

	/**
	 * The events a rule can wait for, by id.
	 *
	 * @return array<string, Trigger>
	 * @since 1.0.0
	 */
	abstract public static function triggers(): array;

	/**
	 * What a rule can give, by id, in the order they are given: an email
	 * last, so it can name what came before it.
	 *
	 * @return array<string, Reward>
	 * @since 1.0.0
	 */
	abstract public static function rewards(): array;

	/**
	 * Where the rewards log is kept.
	 *
	 * @return GrantStore
	 * @since 1.0.0
	 */
	abstract public static function grants(): GrantStore;

	/**
	 * The queue a reward waits in: sugarcommerce/jobs' group for the
	 * plugin. Without one, a rule's wait is ignored and it gives at once.
	 *
	 * @return Scheduler|null
	 * @since 1.0.0
	 */
	public static function queue(): ?Scheduler {
		return null;
	}

	/**
	 * The engine that gives these rules' rewards.
	 *
	 * @return Engine
	 * @since 1.0.0
	 */
	public static function engine(): Engine {
		return self::$engines[ static::class ] ??= new Engine( static::class );
	}

	/**
	 * Giving a rule's rewards to existing customers.
	 *
	 * @return Existing
	 * @since 1.0.0
	 */
	public static function existing(): Existing {
		return self::$existing[ static::class ] ??= new Existing( static::class );
	}

	/**
	 * Remove a rule, and its run through existing customers.
	 *
	 * @param int $id The rule.
	 *
	 * @return true|WP_Error
	 * @since 1.0.0
	 */
	public static function delete( int $id ): bool|WP_Error {
		$deleted = parent::delete( $id );

		if ( true === $deleted ) {
			static::existing()->forget( $id );
		}

		return $deleted;
	}

	/**
	 * What the engine's hooks and actions start with: the prefix.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public static function hook_prefix(): string {
		return static::prefix();
	}

	/**
	 * A rule's rewards in words: "A 10% coupon, good for 30 days; the role
	 * VIP".
	 *
	 * @param RewardRule $rule The rule.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public static function describe_rewards( RewardRule $rule ): string {
		$rewards = static::rewards();
		$words   = [];

		foreach ( static::engine()->settings( $rule ) as $id => $settings ) {
			$words[] = $rewards[ $id ]->describe( $settings );
		}

		return [] === $words ? static::words()['no_rewards'] : implode( static::words()['and'], array_filter( $words ) );
	}

	/**
	 * When a rule gives, in words: "An Order Is Paid, 3 days after".
	 *
	 * @param RewardRule $rule The rule.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public static function describe_trigger( RewardRule $rule ): string {
		$trigger = static::triggers()[ $rule->get_trigger() ] ?? null;
		$label   = null === $trigger ? static::words()['unknown_trigger'] : $trigger->label;

		return $rule->get_delay() > 0 ? sprintf( static::words()['trigger_later'], $label, Delay::words( $rule->get_delay() ) ) : $label;
	}

	/**
	 * A rule's limits in words: "Once a customer, up to 100 in all"; ''
	 * for none.
	 *
	 * @param RewardRule $rule The rule.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public static function describe_limits( RewardRule $rule ): string {
		$words  = static::words();
		$limits = [];

		if ( 1 === $rule->get_per_customer() ) {
			$limits[] = $words['once_each'];
		} elseif ( $rule->get_per_customer() > 1 ) {
			$limits[] = sprintf( $words['times_each'], number_format_i18n( $rule->get_per_customer() ) );
		}

		if ( $rule->get_cap() > 0 ) {
			$limits[] = sprintf( $words['cap_words'], number_format_i18n( $rule->get_cap() ) );
		}

		return implode( $words['and'], $limits );
	}

	/**
	 * The reward fields, checked and cleaned, and the plugin's own after
	 * them (reward_fields()).
	 *
	 * @param array<string, mixed> $merged The rule's fields.
	 * @param WP_Error             $errors Where a refusal goes.
	 *
	 * @return array<string, mixed>
	 * @since 1.0.0
	 */
	protected static function fields( array $merged, WP_Error $errors ): array {
		$words   = static::words();
		$trigger = (string) ( $merged['trigger'] ?? '' );

		if ( ! isset( static::triggers()[ $trigger ] ) ) {
			$errors->add( 'trigger', $words['trigger_required'] );
		}

		$rewards = static::clean_rewards( $merged['rewards'] ?? [], $errors );
		$delay   = self::whole( $merged['delay'] ?? 0, Delay::MOST );
		$each    = self::left_empty( $merged['per_customer'] ?? null ) ? static::default_per_customer( $trigger ) : self::whole( $merged['per_customer'] );
		$cap     = self::whole( $merged['cap'] ?? 0 );

		if ( null === $delay ) {
			$errors->add( 'delay', $words['delay_invalid'] );
		}

		if ( null === $each ) {
			$errors->add( 'per_customer', $words['per_customer_invalid'] );
		}

		if ( null === $cap ) {
			$errors->add( 'cap', $words['cap_invalid'] );
		}

		return array_merge(
			[
				'trigger'      => $trigger,
				'rewards'      => $rewards,
				'delay'        => $delay ?? 0,
				'per_customer' => $each ?? 0,
				'cap'          => $cap ?? 0,
				'withdraw'     => Values::flag( $merged['withdraw'] ?? false ),
				'stop'         => Values::flag( $merged['stop'] ?? false ),
			],
			static::reward_fields( $merged, $errors )
		);
	}

	/**
	 * The plugin's own fields beyond the reward ones, checked and cleaned.
	 *
	 * @param array<string, mixed> $merged The rule's fields.
	 * @param WP_Error             $errors Where a refusal goes.
	 *
	 * @return array<string, mixed>
	 * @since 1.0.0
	 */
	protected static function reward_fields( array $merged, WP_Error $errors ): array {
		unset( $merged, $errors );

		return [];
	}

	/**
	 * The words, with the reward ones between sugarcommerce/rules' and the
	 * plugin's own (own_words()).
	 *
	 * @return array<string, string>
	 * @since 1.0.0
	 */
	public static function words(): array {
		return array_merge( parent::words(), self::reward_words(), static::own_words() );
	}

	/**
	 * Each reward's settings, checked by the reward: only the ones the
	 * plugin offers are checked, and at least one is needed. A reward the
	 * plugin no longer offers -- points, with that plugin switched off --
	 * keeps its settings, for when it is back.
	 *
	 * @param mixed    $value  The rewards, by id: an array or JSON.
	 * @param WP_Error $errors Where a refusal goes.
	 *
	 * @return array<string, array<string, mixed>>
	 * @since 1.0.0
	 */
	private static function clean_rewards( mixed $value, WP_Error $errors ): array {
		if ( is_string( $value ) ) {
			$value = json_decode( $value, true );
		}

		$value   = is_array( $value ) ? $value : [];
		$offered = static::rewards();
		$clean   = [];
		$kept    = [];

		foreach ( $value as $id => $settings ) {
			if ( ! is_string( $id ) || ! is_array( $settings ) || 1 !== preg_match( '/^[a-z][a-z0-9_]{0,39}$/', $id ) ) {
				continue;
			}

			if ( isset( $offered[ $id ] ) ) {
				$clean[ $id ] = $offered[ $id ]->clean( $settings, $errors );
			} else {
				$kept[ $id ] = $settings;
			}
		}

		if ( [] === $clean ) {
			$errors->add( 'rewards', static::words()['rewards_required'] );
		}

		// In giving order, then what is kept.
		$ordered = [];

		foreach ( array_keys( $offered ) as $id ) {
			if ( isset( $clean[ $id ] ) ) {
				$ordered[ $id ] = $clean[ $id ];
			}
		}

		return $ordered + $kept;
	}

	/**
	 * Add a rule, or change one, as the rules library does; a new rule
	 * given no "times one customer can have it" takes its trigger's usual
	 * (see default_per_customer()).
	 *
	 * @param array<string, mixed> $input A rule's fields.
	 * @param int                  $id    The rule to change; 0 to add one.
	 *
	 * @return int|WP_Error The rule's id.
	 * @since 1.0.0
	 */
	public static function save( array $input, int $id = 0 ): int|WP_Error {
		if ( $id <= 0 && self::left_empty( $input['per_customer'] ?? null ) ) {
			$input['per_customer'] = static::default_per_customer( (string) ( $input['trigger'] ?? '' ) );
		}

		return parent::save( $input, $id );
	}

	/**
	 * How many times one customer can have a rule's rewards when the shop
	 * leaves it empty: every time for an event that repeats (a renewal),
	 * once for a one-off one (an order, a review).
	 *
	 * @param string $trigger The rule's trigger.
	 *
	 * @return int 0 for no limit.
	 * @since 1.0.0
	 */
	public static function default_per_customer( string $trigger ): int {
		$found = static::triggers()[ $trigger ] ?? null;

		return null !== $found && $found->repeats ? 0 : 1;
	}

	/**
	 * Whether a field was left empty: not given, or cleared.
	 *
	 * @param mixed $value What was given.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	private static function left_empty( mixed $value ): bool {
		return null === $value || '' === $value;
	}

	/**
	 * A whole number of 0 or more, up to a most.
	 *
	 * @param mixed $value What was given.
	 * @param int   $most  The most it can be.
	 *
	 * @return int|null Null for anything else.
	 * @since 1.0.0
	 */
	private static function whole( mixed $value, int $most = PHP_INT_MAX ): ?int {
		if ( null === $value || '' === $value ) {
			return 0;
		}

		$number = filter_var(
			$value,
			FILTER_VALIDATE_INT,
			[
				'options' => [
					'min_range' => 0,
					'max_range' => $most,
				],
			]
		);

		return false === $number ? null : $number;
	}

	/**
	 * The reward words.
	 *
	 * @return array<string, string>
	 * @since 1.0.0
	 */
	private static function reward_words(): array {
		return [
			'trigger_required'     => __( 'Choose when the rule gives.', 'sugarcommerce' ),
			'rewards_required'     => __( 'Choose at least one reward to give.', 'sugarcommerce' ),
			'delay_invalid'        => __( 'The wait is a whole number, up to a year.', 'sugarcommerce' ),
			'per_customer_invalid' => __( 'How often one customer can have it is a whole number: 0 for no limit, or empty for the usual (once, or every time for an event that repeats).', 'sugarcommerce' ),
			'cap_invalid'          => __( 'How many can be given in all is a whole number; 0 or empty for no limit.', 'sugarcommerce' ),
			'reason_applied'       => __( 'Gives: its conditions match.', 'sugarcommerce' ),
			'reason_always'        => __( 'Gives: it has no conditions, so it gives every time.', 'sugarcommerce' ),
			'reason_nothing'       => __( 'Not given: it has no rewards to give.', 'sugarcommerce' ),
			'reason_not_matched'   => __( 'Not given: its conditions do not match.', 'sugarcommerce' ),
			'reason_inactive'      => __( 'Not given: it is switched off.', 'sugarcommerce' ),
			'reason_scheduled'     => __( 'Not given: its start date has not come yet.', 'sugarcommerce' ),
			'reason_ended'         => __( 'Not given: its end date has passed.', 'sugarcommerce' ),
			'reason_already'       => __( 'Not given again: it has already given for this.', 'sugarcommerce' ),
			'reason_per_customer'  => __( 'Not given: this customer has had it as many times as it allows.', 'sugarcommerce' ),
			'reason_cap'           => __( 'Not given: it has been given as many times as it allows.', 'sugarcommerce' ),
			'reason_stopped'       => __( 'Not checked: a rule above it gives, and stops the rest.', 'sugarcommerce' ),
			'grant_not_found'      => __( 'There is no such reward in the log.', 'sugarcommerce' ),
			'not_due'              => __( 'This reward has already been given, or was taken back.', 'sugarcommerce' ),
			'not_given'            => __( 'Only a reward that was given, or is waiting, can be taken back.', 'sugarcommerce' ),
			'cancelled'            => __( 'Stopped before it was due.', 'sugarcommerce' ),
			'cancelled_rule'       => __( 'Not given: its rule was switched off or removed before it was due.', 'sugarcommerce' ),
			'not_offered'          => __( 'Not given: the plugin that gives it is switched off.', 'sugarcommerce' ),
			/* translators: %s: a reward, such as "£5.00 gift card". */
			'not_taken_back'       => __( '%s was not taken back: the plugin that gave it is switched off.', 'sugarcommerce' ),
			'refunded'             => __( 'Taken back: the order was refunded or cancelled.', 'sugarcommerce' ),
			'no_rewards'           => __( 'Nothing yet', 'sugarcommerce' ),
			'unknown_trigger'      => __( 'An event no longer offered', 'sugarcommerce' ),
			/* translators: 1: when a rule gives, such as "An Order Is Paid", 2: a wait, such as "3 days after". */
			'trigger_later'        => __( '%1$s, %2$s', 'sugarcommerce' ),
			'once_each'            => __( 'Once a customer', 'sugarcommerce' ),
			/* translators: %s: how many times. */
			'times_each'           => __( 'Up to %s times a customer', 'sugarcommerce' ),
			/* translators: %s: how many. */
			'cap_words'            => __( 'up to %s in all', 'sugarcommerce' ),
			/* translators: joins two things in a list. */
			'and'                  => __( '; ', 'sugarcommerce' ),
			'always'               => __( 'Every time', 'sugarcommerce' ),
		];
	}
}
