<?php
/**
 * The rewards log as abilities.
 *
 * @package     SugarCommerce\Rewards
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.0.0
 * @author      David Sherlock
 */

declare( strict_types=1 );

namespace SugarCommerce\Rewards;

use WP_Error;

/**
 * Definitions for sugarcommerce/rest's Abilities::register(), beside
 * sugarcommerce/rules' rule abilities: list the rewards given, give one
 * now or again, and take one back -- so an assistant, the REST API and
 * WP-CLI do what the log's row actions do, through the same engine.
 *
 *     Abilities::register( 'my-plugin', RulesAbilities::rules( Rewards::class, … )
 *         + RulesAbilities::conditions( Rewards::class )
 *         + RewardAbilities::grants( Rewards::class ) );
 *
 * @since 1.0.0
 */
final class Abilities {

	/**
	 * The log's abilities.
	 *
	 * @param class-string<RewardRuleset> $ruleset The rules.
	 *
	 * @return array<string, array<string, mixed>>
	 * @since 1.0.0
	 */
	public static function grants( string $ruleset ): array {
		$id = [
			'id' => [
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => __( 'The reward’s id in the log, from list-rewards-given.', 'sugarcommerce' ),
			],
		];

		$after = static fn( Grant|WP_Error $grant ): array|WP_Error => $grant instanceof WP_Error ? $grant : self::summary( $ruleset, $grant );

		return [
			'list-rewards-given' => [
				'label'       => __( 'List rewards given', 'sugarcommerce' ),
				'description' => __( 'The rewards log, newest first: who earned what by which rule, its status (scheduled, given, failed, withdrawn, cancelled), what each reward came to, and whether its code was spent.', 'sugarcommerce' ),
				'kind'        => 'read',
				'input'       => [
					'rule_id'  => [
						'type'        => 'integer',
						'description' => __( 'Only this rule’s.', 'sugarcommerce' ),
					],
					'status'   => [
						'type' => 'string',
						'enum' => Grant::STATUSES,
					],
					'email'    => [
						'type'        => 'string',
						'description' => __( 'Only this customer’s.', 'sugarcommerce' ),
					],
					'order_id' => [
						'type'        => 'integer',
						'description' => __( 'Only what this order earned.', 'sugarcommerce' ),
					],
					'page'     => [
						'type'    => 'integer',
						'minimum' => 1,
					],
					'per_page' => [
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100,
					],
				],
				'execute'     => static function ( $input = null ) use ( $ruleset ): array {
					$input = (array) $input;
					$args  = array_filter(
						[
							'rule_id'  => absint( $input['rule_id'] ?? 0 ),
							'status'   => in_array( $input['status'] ?? '', Grant::STATUSES, true ) ? (string) $input['status'] : '',
							'email'    => strtolower( sanitize_email( (string) ( $input['email'] ?? '' ) ) ),
							'order_id' => absint( $input['order_id'] ?? 0 ),
						]
					);

					$per_page = min( 100, max( 1, (int) ( $input['per_page'] ?? 20 ) ) );
					$page     = max( 1, (int) ( $input['page'] ?? 1 ) );
					$grants   = $ruleset::engine()->grants(
						$args + [
							'number' => $per_page,
							'offset' => $per_page * ( $page - 1 ),
						]
					);

					return [
						'total'   => $ruleset::grants()->count( $args ),
						'page'    => $page,
						'rewards' => array_map( static fn( Grant $grant ): array => self::summary( $ruleset, $grant ), $grants ),
					];
				},
			],
			'give-reward'        => [
				'label'       => __( 'Give a reward now', 'sugarcommerce' ),
				'description' => __( 'Gives a reward that is waiting for its time now, or tries again one that failed: what was already given is not given twice.', 'sugarcommerce' ),
				'kind'        => 'write',
				'input'       => $id,
				'required'    => [ 'id' ],
				'execute'     => static fn( $input = null ): array|WP_Error => $after( $ruleset::engine()->give( absint( ( (array) $input )['id'] ?? 0 ), true ) ),
			],
			'withdraw-reward'    => [
				'label'       => __( 'Take back a reward', 'sugarcommerce' ),
				'description' => __( 'Takes back a reward that was given -- an unused coupon is removed, a role taken away; a coupon already spent stays spent -- or stops one still waiting. Confirm with a person first.', 'sugarcommerce' ),
				'kind'        => 'write',
				'input'       => $id,
				'required'    => [ 'id' ],
				'execute'     => static fn( $input = null ): array|WP_Error => $after( $ruleset::engine()->withdraw( absint( ( (array) $input )['id'] ?? 0 ) ) ),
			],
		];
	}

	/**
	 * Giving a rule's rewards to existing customers: start, follow, stop.
	 *
	 * @param class-string<RewardRuleset> $ruleset The rules.
	 *
	 * @return array<string, array<string, mixed>>
	 * @since 1.0.0
	 */
	public static function existing( string $ruleset ): array {
		$id = [
			'id' => [
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => __( 'The rule’s id.', 'sugarcommerce' ),
			],
		];

		$rule = static fn( $input ): int => absint( ( (array) $input )['id'] ?? 0 );

		return [
			'give-to-existing'        => [
				'label'       => __( 'Give a rule’s rewards to existing customers', 'sugarcommerce' ),
				'description' => __( 'Goes through the existing customers in the background, a batch at a time, and gives the rule’s rewards to each one who matches it now, as if its event had just happened to them -- its emails included. The rule must be on and wait for something a customer does, such as a new account or points earned, not an order. Its conditions and limits apply, and a customer is given to once this way however often it is run. Returns how far it has got; existing-progress follows it. Confirm with a person first.', 'sugarcommerce' ),
				'kind'        => 'write',
				'input'       => $id,
				'required'    => [ 'id' ],
				'execute'     => static fn( $input = null ): array|WP_Error => self::progress( $ruleset::existing()->start( $rule( $input ) ) ),
			],
			'existing-progress'       => [
				'label'       => __( 'See how far giving to existing customers has got', 'sugarcommerce' ),
				'description' => __( 'How far a rule’s run through existing customers got: running, done or stopped (never when it has not run), how many customers were checked and how many rewarded, when it started and finished, and why it stopped.', 'sugarcommerce' ),
				'kind'        => 'read',
				'input'       => $id,
				'required'    => [ 'id' ],
				'execute'     => static fn( $input = null ): array|WP_Error => null === $ruleset::get( $rule( $input ) ) ? $ruleset::missing( $rule( $input ) ) : self::progress( $ruleset::existing()->state( $rule( $input ) ) ),
			],
			'stop-giving-to-existing' => [
				'label'       => __( 'Stop giving to existing customers', 'sugarcommerce' ),
				'description' => __( 'Stops a rule’s run through existing customers after the batch it is on. What was given stays given.', 'sugarcommerce' ),
				'kind'        => 'write',
				'input'       => $id,
				'required'    => [ 'id' ],
				'execute'     => static function ( $input = null ) use ( $ruleset, $rule ): array|WP_Error {
					if ( null === $ruleset::get( $rule( $input ) ) ) {
						return $ruleset::missing( $rule( $input ) );
					}

					$ruleset::existing()->stop( $rule( $input ) );

					return self::progress( $ruleset::existing()->state( $rule( $input ) ) );
				},
			],
		];
	}

	/**
	 * A run through existing customers as plain values.
	 *
	 * @param array<string, mixed>|WP_Error|null $state Existing::state() or start().
	 *
	 * @return array<string, mixed>|WP_Error
	 * @since 1.0.0
	 */
	public static function progress( array|WP_Error|null $state ): array|WP_Error {
		if ( $state instanceof WP_Error ) {
			return $state;
		}

		$date = static fn( int $time ): string => $time > 0 ? gmdate( 'Y-m-d H:i:s', $time ) : '';

		return [
			'status'   => null === $state ? 'never' : (string) $state['status'],
			'checked'  => (int) ( $state['checked'] ?? 0 ),
			'rewarded' => (int) ( $state['given'] ?? 0 ),
			'started'  => $date( (int) ( $state['started'] ?? 0 ) ),
			'finished' => $date( (int) ( $state['finished'] ?? 0 ) ),
			'note'     => (string) ( $state['note'] ?? '' ),
		];
	}

	/**
	 * A grant as plain values.
	 *
	 * @param class-string<RewardRuleset> $ruleset The rules.
	 * @param Grant                       $grant   The grant.
	 *
	 * @return array<string, mixed>
	 * @since 1.0.0
	 */
	public static function summary( string $ruleset, Grant $grant ): array {
		$rule = $ruleset::get( $grant->rule_id );

		return [
			'id'         => $grant->id,
			'rule_id'    => $grant->rule_id,
			'rule'       => null === $rule ? '' : $rule->get_name(),
			'trigger'    => $grant->trigger,
			'email'      => $grant->email,
			'user_id'    => $grant->user_id,
			'order_id'   => $grant->order_id,
			'status'     => $grant->status,
			'rewards'    => array_map(
				static fn( string $reward, Result $result ): array => [
					'reward' => $reward,
					'status' => $result->status,
					'label'  => $result->label,
					'note'   => $result->note,
				],
				array_keys( $grant->results ),
				$grant->results
			),
			'code'       => $grant->code,
			'due'        => $grant->due,
			'given_at'   => $grant->given_at,
			'used_order' => $grant->used_order_id,
			'used_total' => $grant->used_total,
			'used_at'    => $grant->used_at,
			'note'       => $grant->note,
			'created'    => $grant->date_created,
		];
	}
}
