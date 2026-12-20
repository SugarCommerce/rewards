<?php
/**
 * Giving a rule's rewards to customers who already match it.
 *
 * @package SugarCommerce\Rewards
 */

declare( strict_types=1 );

namespace SugarCommerce\Rewards\Tests\Integration;

use SugarCommerce\Dates\Clock;
use SugarCommerce\Jobs\Scheduler;
use SugarCommerce\Rewards\Abilities;
use SugarCommerce\Rewards\Admin\ExistingBox;
use SugarCommerce\Rewards\Existing;
use SugarCommerce\Rewards\Grant;
use SugarCommerce\Rewards\Tests\Support\Treats;
use WP_Error;
use WP_UnitTestCase;

/**
 * Existing tests.
 */
final class ExistingTest extends WP_UnitTestCase {

	/**
	 * A fresh ruleset, people and clock.
	 */
	public function set_up(): void {
		parent::set_up();

		Treats::reset();
		Clock::freeze( '2027-03-01 12:00:00' );

		for ( $id = 1; $id <= 120; $id++ ) {
			Treats::$people[ $id ] = 'person' . $id . '@example.com';
		}
	}

	/**
	 * Unfreeze.
	 */
	public function tear_down(): void {
		Clock::reset();

		parent::tear_down();
	}

	/**
	 * A rule for a new account.
	 *
	 * @param array<string, mixed> $fields Its fields.
	 *
	 * @return int
	 */
	private function rule( array $fields = [] ): int {
		$id = Treats::save(
			array_merge(
				[
					'name'    => 'Welcome',
					'trigger' => 'joined',
					'rewards' => [ 'stamp' => [ 'size' => 1 ] ],
				],
				$fields
			)
		);

		$this->assertIsInt( $id, is_wp_error( $id ) ? $id->get_error_message() : '' );

		return $id;
	}

	/**
	 * People whose id is at least so much.
	 *
	 * @param int $from The least id.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function from( int $from ): array {
		return [
			[
				'rules' => [
					[
						'condition' => 'total',
						'operator'  => '>=',
						'value'     => $from,
					],
				],
			],
		];
	}

	/**
	 * Who the stamp went to.
	 *
	 * @return array<int, string>
	 */
	private function given_to(): array {
		return array_map( static fn( Grant $grant ): string => $grant->email, Treats::engine()->grants( [ 'number' => 500 ] ) );
	}

	/**
	 * Without a queue, every batch runs at once: everybody who matches is
	 * given to, once, and the person the trigger skips is counted but not
	 * judged.
	 */
	public function test_everybody_who_matches_is_given_to_once(): void {
		$rule  = $this->rule( [ 'conditions' => $this->from( 101 ) ] );
		$state = Treats::existing()->start( $rule );

		$this->assertIsArray( $state );
		$this->assertSame( Existing::DONE, $state['status'] );
		$this->assertSame( 120, $state['checked'] );
		$this->assertSame( 20, $state['given'] );
		$this->assertCount( 20, Treats::stamp()->given );
		$this->assertContains( 'person101@example.com', $this->given_to() );
		$this->assertNotContains( 'person100@example.com', $this->given_to() );

		$again = Treats::existing()->start( $rule );

		$this->assertSame( 0, $again['given'], 'Run again, nobody is given to twice.' );
		$this->assertCount( 20, Treats::stamp()->given );
	}

	/**
	 * The person a trigger passes over moves the run on without a judge.
	 */
	public function test_a_person_passed_over_is_counted_not_judged(): void {
		$rule = $this->rule();

		Treats::existing()->start( $rule );

		$this->assertNotContains( 'person13@example.com', $this->given_to() );
		$this->assertCount( 119, Treats::stamp()->given );
	}

	/**
	 * With a queue, a batch runs in the background and books the next,
	 * until a short batch ends it.
	 */
	public function test_batches_run_in_the_background_one_after_another(): void {
		Treats::$queue = Scheduler::group( 'treats_tests' );
		Treats::engine()->hooks();

		$rule  = $this->rule();
		$hook  = Treats::existing()->hook();
		$state = Treats::existing()->start( $rule );

		$this->assertSame( Existing::RUNNING, $state['status'] );
		$this->assertSame( 0, $state['checked'], 'Nothing in the request that asked.' );
		$this->assertNotFalse( wp_next_scheduled( $hook, [ $rule, 1 ] ) );

		wp_clear_scheduled_hook( $hook, [ $rule, 1 ] );
		do_action( $hook, $rule, 1 );

		$state = Treats::existing()->state( $rule );

		$this->assertSame( Existing::RUNNING, $state['status'] );
		$this->assertSame( Existing::BATCH, $state['checked'] );
		$this->assertNotFalse( wp_next_scheduled( $hook, [ $rule, 1 ] ), 'The next batch is booked.' );

		wp_clear_scheduled_hook( $hook, [ $rule, 1 ] );
		do_action( $hook, $rule, 1 );
		wp_clear_scheduled_hook( $hook, [ $rule, 1 ] );
		do_action( $hook, $rule, 1 );

		$state = Treats::existing()->state( $rule );

		$this->assertSame( Existing::DONE, $state['status'] );
		$this->assertSame( 120, $state['checked'] );
		$this->assertSame( Clock::time(), $state['finished'] );
		$this->assertFalse( wp_next_scheduled( $hook, [ $rule, 1 ] ), 'Nothing booked after the last.' );
	}

	/**
	 * The rule's limits apply as they do to its events.
	 */
	public function test_the_rules_limits_apply(): void {
		$rule  = $this->rule( [ 'cap' => 5 ] );
		$state = Treats::existing()->start( $rule );

		$this->assertSame( 5, $state['given'] );
		$this->assertSame( 120, $state['checked'] );
	}

	/**
	 * Only the rule asked about gives, not the others waiting for the same
	 * event.
	 */
	public function test_only_the_rule_asked_about_gives(): void {
		$rule = $this->rule( [ 'conditions' => $this->from( 120 ) ] );
		$this->rule( [ 'name' => 'Other' ] );

		Treats::existing()->start( $rule );

		$this->assertCount( 1, Treats::stamp()->given );
	}

	/**
	 * A rule switched off, one about an order, and one that is not there
	 * are refused, each saying why.
	 */
	public function test_what_cannot_be_given_to_existing_customers_is_refused(): void {
		$off   = $this->rule( [ 'status' => 'inactive' ] );
		$order = $this->rule( [ 'trigger' => 'paid' ] );

		$this->assertSame( 'treats_rule_inactive', $this->error( Treats::existing()->start( $off ) ) );
		$this->assertSame( 'treats_not_for_existing', $this->error( Treats::existing()->start( $order ) ) );
		$this->assertSame( 'treats_not_found', $this->error( Treats::existing()->start( 999 ) ) );
		$this->assertNull( Treats::existing()->state( $off ) );
		$this->assertFalse( Treats::existing()->offered( Treats::get( $order ) ) );
		$this->assertTrue( Treats::existing()->offered( Treats::get( $off ) ) );
	}

	/**
	 * A refusal's code.
	 *
	 * @param mixed $result What start() said.
	 *
	 * @return string
	 */
	private function error( mixed $result ): string {
		$this->assertInstanceOf( WP_Error::class, $result );

		return (string) $result->get_error_code();
	}

	/**
	 * Stopped, the booked batch does nothing.
	 */
	public function test_a_stopped_run_does_nothing_more(): void {
		Treats::$queue = Scheduler::group( 'treats_tests' );
		Treats::engine()->hooks();

		$rule = $this->rule();
		$hook = Treats::existing()->hook();

		Treats::existing()->start( $rule );

		$this->assertTrue( Treats::existing()->stop( $rule ) );
		$this->assertFalse( Treats::existing()->stop( $rule ), 'Nothing left to stop.' );
		$this->assertFalse( wp_next_scheduled( $hook, [ $rule, 1 ] ) );

		do_action( $hook, $rule, 1 );

		$state = Treats::existing()->state( $rule );

		$this->assertSame( Existing::STOPPED, $state['status'] );
		$this->assertSame( 0, $state['checked'] );
		$this->assertSame( [], Treats::stamp()->given );
	}

	/**
	 * A rule switched off or changed to another event while it runs stops
	 * at the next batch, saying why.
	 */
	public function test_a_rule_changed_while_it_runs_stops_it(): void {
		Treats::$queue = Scheduler::group( 'treats_tests' );
		Treats::engine()->hooks();

		$rule = $this->rule();
		$hook = Treats::existing()->hook();

		Treats::existing()->start( $rule );
		Treats::save( [ 'status' => 'inactive' ], $rule );
		wp_clear_scheduled_hook( $hook, [ $rule, 1 ] );
		do_action( $hook, $rule, 1 );

		$state = Treats::existing()->state( $rule );

		$this->assertSame( Existing::STOPPED, $state['status'] );
		$this->assertStringContainsString( 'switched off', $state['note'] );
		$this->assertFalse( wp_next_scheduled( $hook, [ $rule, 1 ] ) );

		Treats::save( [ 'status' => 'active' ], $rule );
		Treats::existing()->start( $rule );
		Treats::save( [ 'trigger' => 'review' ], $rule );
		wp_clear_scheduled_hook( $hook, [ $rule, 1 ] );
		do_action( $hook, $rule, 1 );

		$this->assertStringContainsString( 'waits for something else', Treats::existing()->state( $rule )['note'] );
	}

	/**
	 * A deleted rule's progress goes with it.
	 */
	public function test_a_deleted_rule_forgets_its_run(): void {
		$rule = $this->rule();

		Treats::existing()->start( $rule );
		$this->assertNotNull( Treats::existing()->state( $rule ) );

		$this->assertTrue( Treats::delete( $rule ) );
		$this->assertNull( Treats::existing()->state( $rule ) );
		$this->assertFalse( get_option( 'treats_existing_' . $rule ) );
	}
	/**
	 * The abilities start, follow and stop a run, as plain values.
	 */
	public function test_the_abilities_start_follow_and_stop_it(): void {
		$abilities = Abilities::existing( Treats::class );
		$rule      = $this->rule( [ 'conditions' => $this->from( 111 ) ] );

		$this->assertSame( [ 'give-to-existing', 'existing-progress', 'stop-giving-to-existing' ], array_keys( $abilities ) );

		$never = $abilities['existing-progress']['execute']( [ 'id' => $rule ] );

		$this->assertSame( 'never', $never['status'] );

		$done = $abilities['give-to-existing']['execute']( [ 'id' => $rule ] );

		$this->assertSame( 'done', $done['status'] );
		$this->assertSame( 120, $done['checked'] );
		$this->assertSame( 10, $done['rewarded'] );
		$this->assertSame( '2027-03-01 12:00:00', $done['finished'] );
		$this->assertSame( $done, $abilities['existing-progress']['execute']( [ 'id' => $rule ] ) );
		$this->assertSame( 'done', $abilities['stop-giving-to-existing']['execute']( [ 'id' => $rule ] )['status'], 'Nothing to stop.' );

		$this->assertInstanceOf( WP_Error::class, $abilities['existing-progress']['execute']( [ 'id' => 999 ] ) );
		$this->assertInstanceOf( WP_Error::class, $abilities['give-to-existing']['execute']( [ 'id' => 999 ] ) );
	}

	/**
	 * The editor's box: a button that asks first, how far the last run got,
	 * Stop while it runs, and a button that cannot be pressed while the
	 * rule is off.
	 */
	public function test_the_box_says_how_far_it_got(): void {
		$rule = $this->rule();
		$box  = fn(): string => $this->box( $rule );

		$this->assertStringContainsString( 'data-rules-confirm=', $box() );
		$this->assertStringContainsString( 'href="https://example.org/start"', $box() );
		$this->assertStringNotContainsString( 'class="description"', $box(), 'Nothing to report before a run.' );

		Treats::existing()->start( $rule );

		$this->assertStringContainsString( '120 customers checked, 119 rewarded.', $box() );

		Treats::$queue = Scheduler::group( 'treats_tests' );
		Treats::existing()->start( $rule );

		$this->assertStringContainsString( 'href="https://example.org/stop"', $box() );
		$this->assertStringContainsString( 'Going through customers in the background: 0 checked, 0 rewarded so far.', $box() );

		Treats::existing()->stop( $rule );
		Treats::save( [ 'status' => 'inactive' ], $rule );

		$this->assertStringContainsString( 'Stopped ', $box() );
		$this->assertStringContainsString( ' disabled>', $box() );
		$this->assertStringContainsString( 'Switch the rule on and update it first.', $box() );
		$this->assertStringNotContainsString( 'example.org/start', $box() );

		wp_clear_scheduled_hook( Treats::existing()->hook(), [ $rule, 1 ] );
	}

	/**
	 * The box, drawn.
	 *
	 * @param int $rule The rule.
	 *
	 * @return string
	 */
	private function box( int $rule ): string {
		ob_start();
		ExistingBox::render( Treats::class, Treats::get( $rule ), 'https://example.org/start', 'https://example.org/stop' );

		return (string) ob_get_clean();
	}
}
