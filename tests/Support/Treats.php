<?php
/**
 * A reward ruleset, for the tests.
 *
 * @package SugarCommerce\Rewards
 */

declare( strict_types=1 );

namespace SugarCommerce\Rewards\Tests\Support;

use SugarCommerce\Conditions\Conditions;
use SugarCommerce\Conditions\Registry;
use SugarCommerce\Jobs\Scheduler;
use SugarCommerce\Rewards\Event;
use SugarCommerce\Rewards\GrantStore;
use SugarCommerce\Rewards\Rewards\Role;
use SugarCommerce\Rewards\RewardRuleset;
use SugarCommerce\Rewards\Stores\MemoryStore as Log;
use SugarCommerce\Rewards\Trigger;
use SugarCommerce\Rules\Store;
use SugarCommerce\Rules\Stores\MemoryStore;

/**
 * Rules and log in memory; a stamp, a role and a note to give.
 */
final class Treats extends RewardRuleset {

	public const string SET = 'rewards_test_treats';

	/**
	 * The rules.
	 */
	public static ?MemoryStore $store = null;

	/**
	 * The log.
	 */
	public static ?Log $log = null;

	/**
	 * The queue; none unless a test sets one.
	 */
	public static ?Scheduler $queue = null;

	/**
	 * The rewards, by id.
	 *
	 * @var array<string, \SugarCommerce\Rewards\Reward>
	 */
	public static array $offered = [];

	/**
	 * The people a "joined" event could have happened to: id => email.
	 *
	 * @var array<int, string>
	 */
	public static array $people = [];

	/**
	 * Start again: empty rules and log, fresh rewards, no queue.
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$store   = new MemoryStore();
		self::$log     = new Log();
		self::$queue   = null;
		self::$people  = [];
		self::$offered = [
			'stamp' => new Stamp(),
			'role'  => new Role( self::class ),
			'note'  => new Stamp( 'note', '' ),
		];

		self::flush();
	}

	/**
	 * The stamp.
	 *
	 * @param string $id Which one.
	 *
	 * @return Stamp
	 */
	public static function stamp( string $id = 'stamp' ): Stamp {
		return self::$offered[ $id ];
	}

	/**
	 * Rules in memory.
	 *
	 * @return Store
	 */
	protected static function store(): Store {
		return self::$store ??= new MemoryStore();
	}

	/**
	 * The rule class.
	 *
	 * @return string
	 */
	protected static function rule_class(): string {
		return Treat::class;
	}

	/**
	 * The prefix.
	 *
	 * @return string
	 */
	protected static function prefix(): string {
		return 'treats';
	}

	/**
	 * The triggers.
	 *
	 * @return array<string, Trigger>
	 */
	public static function triggers(): array {
		return [
			'paid'   => new Trigger( 'paid', 'An Order Is Paid', '', [ 'order_number' => 'The order' ], true ),
			'review' => new Trigger( 'review', 'A Review Is Approved' ),
			'joined' => new Trigger( 'joined', 'An Account Is Made', '', [], false, self::joined( ... ) ),
			'renewed' => new Trigger( 'renewed', 'A Renewal Is Paid', '', [], true, null, true ),
		];
	}

	/**
	 * The people who joined, after one, as "joined" events: their id as
	 * their total, so a condition can pick some; an id of 13 is skipped.
	 *
	 * @param int $after After this id.
	 * @param int $limit At most this many.
	 *
	 * @return array<int, Event|null>
	 */
	public static function joined( int $after, int $limit ): array {
		$events = [];

		foreach ( self::$people as $id => $email ) {
			if ( $id > $after && count( $events ) < $limit ) {
				$events[ $id ] = 13 === $id ? null : new Event( 'joined', 'joined:' . $id, $email, $id, 0, [ 'total' => (float) $id ], [] );
			}
		}

		return $events;
	}

	/**
	 * The rewards.
	 *
	 * @return array
	 */
	public static function rewards(): array {
		return self::$offered;
	}

	/**
	 * The log.
	 *
	 * @return GrantStore
	 */
	public static function grants(): GrantStore {
		return self::$log ??= new Log();
	}

	/**
	 * The queue.
	 *
	 * @return Scheduler|null
	 */
	public static function queue(): ?Scheduler {
		return self::$queue;
	}

	/**
	 * The set.
	 *
	 * @return string
	 */
	public static function condition_set(): string {
		return self::SET;
	}

	/**
	 * A total to ask about.
	 *
	 * @return void
	 */
	public static function register_conditions(): void {
		if ( null !== Registry::get_set( self::SET ) ) {
			return;
		}

		Conditions::register(
			self::SET,
			[
				'post_type'  => false,
				'conditions' => [
					'total' => [
						'label'         => 'Total',
						'type'          => 'number',
						'compare_value' => static fn( array $args ) => $args['total'] ?? null,
						'required_args' => [ 'total' ],
					],
				],
			]
		);
	}
}
