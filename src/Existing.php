<?php
/**
 * A rule's rewards for customers who already match it.
 *
 * @package     SugarCommerce\Rewards
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.0.0
 * @author      David Sherlock
 */

declare( strict_types=1 );

namespace SugarCommerce\Rewards;

use SugarCommerce\Dates\Clock;
use Throwable;
use WP_Error;

/**
 * "Give to existing customers": a rule's rewards for the people who already
 * match it.
 *
 * A rule acts when its event happens. Made today, a rule for 500 points
 * reaches a customer who passed 500 last year only when they next earn
 * some. This goes through the people its trigger lists (Trigger::$people),
 * a batch at a time in the background, and fires the rule alone for each,
 * as if the event had just happened to them. The rule's conditions,
 * schedule and limits apply as they always do, and the log gives a rule
 * once for an event key, so a trigger that keys these events one a person
 * gives to each person once, however often the run is started again.
 *
 * A batch reads the rule afresh: switched off, deleted or waiting for
 * another event, the run stops there and says why. Its progress is one
 * option a rule, `{prefix}_existing_{id}`, not autoloaded, and goes with
 * the rule (RewardRuleset::delete()).
 *
 *     $state = MyRewards::existing()->start( $rule_id );
 *     // [ 'status' => 'running', 'checked' => 0, 'given' => 0, ... ]
 *
 * @since 1.0.0
 */
final class Existing {

	/**
	 * People a batch.
	 *
	 * @since 1.0.0
	 */
	public const int BATCH = 50;

	/**
	 * Still going.
	 *
	 * @since 1.0.0
	 */
	public const string RUNNING = 'running';

	/**
	 * Everybody checked.
	 *
	 * @since 1.0.0
	 */
	public const string DONE = 'done';

	/**
	 * Stopped before the end: by hand, or because the rule changed.
	 *
	 * @since 1.0.0
	 */
	public const string STOPPED = 'stopped';

	/**
	 * For one ruleset.
	 *
	 * @param class-string<RewardRuleset> $ruleset The rules.
	 *
	 * @since 1.0.0
	 */
	public function __construct( private readonly string $ruleset ) {}

	/**
	 * Declare the job that runs a batch. Called by Engine::hooks().
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function hooks(): void {
		// Never inside the request that started it: on WP-Cron when Action
		// Scheduler is missing. A batch that fails stops the run and says
		// why (batch()); it is never reported as failed, so never retried.
		$this->ruleset::queue()?->job( $this->hook(), [ $this, 'run' ], [ 'cron' => true ] );
	}

	/**
	 * The job's hook.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function hook(): string {
		return $this->ruleset::hook_prefix() . '_give_existing';
	}

	/**
	 * Whether a rule's event is one existing customers can be given: its
	 * trigger lists people.
	 *
	 * @param RewardRule|null $rule The rule.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function offered( ?RewardRule $rule ): bool {
		return null !== $rule && null !== ( $this->ruleset::triggers()[ $rule->get_trigger() ] ?? null )?->people;
	}

	/**
	 * Start going through the rule's existing customers. Already going, it
	 * carries on; finished or stopped, it starts again from the first.
	 *
	 * Without a queue every batch runs now.
	 *
	 * @param int $id The rule.
	 *
	 * @return array{status: string, trigger: string, cursor: int, checked: int, given: int, started: int, finished: int, note: string}|WP_Error
	 * @since 1.0.0
	 */
	public function start( int $id ): array|WP_Error {
		$ruleset = $this->ruleset;
		$rule    = $ruleset::get( $id );

		if ( ! $rule instanceof RewardRule ) {
			return $ruleset::missing( $id );
		}

		if ( ! $this->offered( $rule ) ) {
			return $ruleset::error( 'not_for_existing', __( 'Only a rule that waits for something a customer does, not for an order, can be given to existing customers.', 'sugarcommerce' ), [ 'status' => 400 ] );
		}

		if ( ! $rule->is_active() ) {
			return $ruleset::error( 'rule_inactive', __( 'Switch the rule on first.', 'sugarcommerce' ), [ 'status' => 400 ] );
		}

		$state = $this->state( $id );

		if ( null !== $state && self::RUNNING === $state['status'] ) {
			return $state;
		}

		$this->save(
			$id,
			[
				'status'   => self::RUNNING,
				'trigger'  => $rule->get_trigger(),
				'cursor'   => 0,
				'checked'  => 0,
				'given'    => 0,
				'started'  => Clock::time(),
				'finished' => 0,
				'note'     => '',
			]
		);

		$queue = $ruleset::queue();

		if ( null === $queue ) {
			while ( $this->batch( $id ) ) {
				continue;
			}
		} else {
			$queue->defer( $this->hook(), $id );
		}

		return $this->state( $id ) ?? $ruleset::missing( $id );
	}

	/**
	 * The job: one batch, then the next booked if there is more.
	 *
	 * @param int|string $id      The rule.
	 * @param int        $attempt Unused: a batch is not tried again.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function run( int|string $id, int $attempt = 1 ): void {
		unset( $attempt );

		if ( $this->batch( (int) $id ) ) {
			$this->ruleset::queue()?->defer( $this->hook(), (int) $id );
		}
	}

	/**
	 * Stop a run that is going.
	 *
	 * @param int $id The rule.
	 *
	 * @return bool Whether one was going.
	 * @since 1.0.0
	 */
	public function stop( int $id ): bool {
		$state = $this->state( $id );

		if ( null === $state || self::RUNNING !== $state['status'] ) {
			return false;
		}

		$this->finish( $id, $state, self::STOPPED );
		$this->ruleset::queue()?->unschedule( $this->hook(), [ $id, 1 ] );

		return true;
	}

	/**
	 * Where a rule's run has got to; null when it has never run.
	 *
	 * @param int $id The rule.
	 *
	 * @return array{status: string, trigger: string, cursor: int, checked: int, given: int, started: int, finished: int, note: string}|null
	 * @since 1.0.0
	 */
	public function state( int $id ): ?array {
		$stored = $id > 0 ? get_option( $this->option( $id ), null ) : null;

		if ( ! is_array( $stored ) ) {
			return null;
		}

		return [
			'status'   => in_array( $stored['status'] ?? '', [ self::RUNNING, self::DONE, self::STOPPED ], true ) ? (string) $stored['status'] : self::STOPPED,
			'trigger'  => (string) ( $stored['trigger'] ?? '' ),
			'cursor'   => (int) ( $stored['cursor'] ?? 0 ),
			'checked'  => (int) ( $stored['checked'] ?? 0 ),
			'given'    => (int) ( $stored['given'] ?? 0 ),
			'started'  => (int) ( $stored['started'] ?? 0 ),
			'finished' => (int) ( $stored['finished'] ?? 0 ),
			'note'     => (string) ( $stored['note'] ?? '' ),
		];
	}

	/**
	 * Forget a rule's run, and stop it: the rule is going.
	 *
	 * @param int $id The rule.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function forget( int $id ): void {
		$this->ruleset::queue()?->unschedule( $this->hook(), [ $id, 1 ] );
		delete_option( $this->option( $id ) );
	}

	/**
	 * Fire the rule for the next batch of people.
	 *
	 * @param int $id The rule.
	 *
	 * @return bool Whether there is more to do.
	 * @since 1.0.0
	 */
	private function batch( int $id ): bool {
		$ruleset = $this->ruleset;
		$state   = $this->state( $id );

		if ( null === $state || self::RUNNING !== $state['status'] ) {
			return false;
		}

		// Changed by another request since the last batch, perhaps.
		$ruleset::flush();

		$rule = $ruleset::get( $id );
		$why  = match ( true ) {
			! $rule instanceof RewardRule => __( 'The rule was deleted.', 'sugarcommerce' ),
			! $rule->is_active()          => __( 'The rule was switched off.', 'sugarcommerce' ),
			$rule->get_trigger() !== $state['trigger'] || ! $this->offered( $rule ) => __( 'The rule now waits for something else.', 'sugarcommerce' ),
			default                       => '',
		};

		if ( '' !== $why || ! $rule instanceof RewardRule ) {
			$this->finish( $id, $state, self::STOPPED, $why );

			return false;
		}

		try {
			$people = (array) ( $ruleset::triggers()[ $state['trigger'] ]->people )( $state['cursor'], self::BATCH );

			foreach ( $people as $cursor => $event ) {
				if ( $event instanceof Event ) {
					$state['given'] += count( $ruleset::engine()->fire( $event, [ $rule ] ) );
				}

				++$state['checked'];
				$state['cursor'] = max( $state['cursor'], (int) $cursor );
			}
		} catch ( Throwable $error ) {
			$this->finish( $id, $state, self::STOPPED, $error->getMessage() );

			return false;
		}

		// Stopped or deleted while this batch ran: what it did is counted,
		// and it stays stopped.
		$now = $this->state( $id );

		if ( null === $now ) {
			return false;
		}

		if ( self::RUNNING !== $now['status'] ) {
			$this->save( $id, array_merge( $state, array_intersect_key( $now, array_flip( [ 'status', 'finished', 'note' ] ) ) ) );

			return false;
		}

		if ( count( $people ) < self::BATCH ) {
			$this->finish( $id, $state, self::DONE );

			return false;
		}

		$this->save( $id, $state );

		return true;
	}

	/**
	 * End a run.
	 *
	 * @param int                  $id     The rule.
	 * @param array<string, mixed> $state  Where it got to.
	 * @param string               $status Done or stopped.
	 * @param string               $note   Why it stopped, as a sentence; empty
	 *                                     when it was stopped by hand.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	private function finish( int $id, array $state, string $status, string $note = '' ): void {
		$this->save(
			$id,
			array_merge(
				$state,
				[
					'status'   => $status,
					'finished' => Clock::time(),
					'note'     => $note,
				]
			)
		);
	}

	/**
	 * Keep a run's progress.
	 *
	 * @param int                  $id    The rule.
	 * @param array<string, mixed> $state Where it got to.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	private function save( int $id, array $state ): void {
		update_option( $this->option( $id ), $state, false );
	}

	/**
	 * The option a rule's run is kept in.
	 *
	 * @param int $id The rule.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private function option( int $id ): string {
		return $this->ruleset::hook_prefix() . '_existing_' . $id;
	}
}
