<?php
/**
 * Firing, giving, waiting, limits and taking back.
 *
 * @package SugarCommerce\Rewards
 */

declare( strict_types=1 );

namespace SugarCommerce\Rewards\Tests\Integration;

use SugarCommerce\Dates\Clock;
use SugarCommerce\Jobs\Scheduler;
use SugarCommerce\Rewards\Engine;
use SugarCommerce\Rewards\Event;
use SugarCommerce\Rewards\Grant;
use SugarCommerce\Rewards\Result;
use SugarCommerce\Rewards\Tests\Support\Treats;
use SugarCommerce\Rules\Rule;
use SugarCommerce\Rules\Verdict;
use WP_Error;
use WP_UnitTestCase;

/**
 * The engine, on rules and a log in memory.
 */
final class EngineTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();

		Treats::reset();
		Clock::freeze( '2027-03-01 12:00:00' );
	}

	public function tear_down(): void {
		Clock::reset();

		parent::tear_down();
	}

	private function rule( array $fields = [] ): int {
		$id = Treats::save(
			array_merge(
				[
					'name'         => 'Thanks',
					'trigger'      => 'paid',
					'rewards'      => [ 'stamp' => [ 'size' => 2 ] ],
					// No limit, so a test fires the same buyer as often as it needs.
					'per_customer' => 0,
				],
				$fields
			)
		);

		$this->assertIsInt( $id, is_wp_error( $id ) ? $id->get_error_message() : '' );

		return $id;
	}

	private function paid( int $order = 100, string $email = 'Ana@Example.com', float $total = 50.0, int $user = 0 ): Event {
		return new Event( 'paid', 'order:' . $order, $email, $user, $order, [ 'total' => $total ], [ 'first_name' => 'Ana', 'order_number' => (string) $order ] );
	}

	private function over( float $total ): array {
		return [
			[
				'rules' => [
					[
						'condition' => 'total',
						'operator'  => '>=',
						'value'     => $total,
					],
				],
			],
		];
	}

	public function test_a_matching_rule_gives_at_once_with_the_events_words(): void {
		$rule   = $this->rule();
		$grants = Treats::engine()->fire( $this->paid() );

		$this->assertCount( 1, $grants );
		$this->assertSame( Grant::GIVEN, $grants[0]->status );
		$this->assertSame( $rule, $grants[0]->rule_id );
		$this->assertSame( 'ana@example.com', $grants[0]->email, 'Kept as limits count it.' );
		$this->assertSame( 100, $grants[0]->order_id );
		$this->assertSame( 'stamp-1', $grants[0]->result( 'stamp' )?->reference );
		$this->assertSame( 'stamp-1', $grants[0]->code, 'The code it gave, lower case, to watch for.' );
		$this->assertSame( '2027-03-01 12:00:00', $grants[0]->given_at );

		$given = Treats::stamp()->given[0];
		$this->assertSame( [ 'size' => 2 ], $given['settings'] );
		$this->assertSame( 'Ana', $given['tags']['first_name'] );
	}

	public function test_rewards_are_given_in_order_each_passing_on_its_words(): void {
		$this->rule( [ 'rewards' => [ 'note' => [ 'size' => 1 ], 'stamp' => [ 'size' => 3 ] ] ] );

		Treats::engine()->fire( $this->paid() );

		$this->assertSame( 'STAMP-1', Treats::stamp( 'note' )->given[0]['tags']['stamp_code'] ?? null, 'The stamp, offered first, is given first.' );
	}

	public function test_a_rule_whose_conditions_do_not_match_gives_nothing(): void {
		$this->rule( [ 'conditions' => $this->over( 100 ) ] );

		$this->assertSame( [], Treats::engine()->fire( $this->paid( total: 50 ) ) );
		$this->assertCount( 1, Treats::engine()->fire( $this->paid( 101, total: 150 ) ) );
	}

	public function test_a_rule_gives_once_for_an_event_however_often_it_is_told(): void {
		$this->rule();

		Treats::engine()->fire( $this->paid() );
		Treats::engine()->fire( $this->paid() );

		$this->assertCount( 1, Treats::stamp()->given );

		$verdicts = Treats::engine()->verdicts( $this->paid() );
		$this->assertSame( Engine::ALREADY, $verdicts[0]->result );
		$this->assertSame( 'Not given again: it has already given for this.', Treats::reason( $verdicts[0] ) );
	}

	public function test_only_the_events_own_trigger_is_judged(): void {
		$this->rule( [ 'trigger' => 'review' ] );

		$this->assertSame( [], Treats::engine()->fire( $this->paid() ) );
		$this->assertSame( [], Treats::engine()->verdicts( $this->paid() ) );
		$this->assertSame( [], Treats::engine()->fire( new Event( 'unknown', 'x:1', 'a@example.com' ) ) );
	}

	public function test_an_event_without_a_customer_or_key_gives_nothing(): void {
		$this->rule();

		$this->assertSame( [], Treats::engine()->fire( new Event( 'paid', 'order:1', '  ' ) ) );
		$this->assertSame( [], Treats::engine()->fire( new Event( 'paid', '', 'a@example.com' ) ) );
	}

	public function test_once_a_customer_counts_by_email_or_account(): void {
		$this->rule( [ 'per_customer' => 1 ] );

		$this->assertCount( 1, Treats::engine()->fire( $this->paid( 100, 'ana@example.com', user: 5 ) ) );
		$this->assertSame( [], Treats::engine()->fire( $this->paid( 101, 'ANA@example.com' ) ), 'The same email, another case.' );
		$this->assertSame( [], Treats::engine()->fire( $this->paid( 102, 'new@example.com', user: 5 ) ), 'The same account, a new email.' );
		$this->assertCount( 1, Treats::engine()->fire( $this->paid( 103, 'ben@example.com' ) ) );

		$this->assertSame( Engine::PER_CUSTOMER, Treats::engine()->verdicts( $this->paid( 104 ) )[0]->result );
	}

	public function test_a_cap_counts_every_customer(): void {
		$this->rule( [ 'cap' => 2 ] );

		Treats::engine()->fire( $this->paid( 1, 'a@example.com' ) );
		Treats::engine()->fire( $this->paid( 2, 'b@example.com' ) );

		$this->assertSame( [], Treats::engine()->fire( $this->paid( 3, 'c@example.com' ) ) );
		$this->assertSame( 'Not given: it has been given as many times as it allows.', Treats::reason( Treats::engine()->verdicts( $this->paid( 3, 'c@example.com' ) )[0] ) );
	}

	public function test_each_rule_s_limits_count_its_own_grants(): void {
		$once   = $this->rule( [ 'name' => 'Once', 'per_customer' => 1 ] );
		$twice  = $this->rule( [ 'name' => 'Twice', 'per_customer' => 2 ] );
		$capped = $this->rule( [ 'name' => 'Three in all', 'per_customer' => 0, 'cap' => 3 ] );

		$given = [];

		foreach ( [ [ 1, 'ana@example.com' ], [ 2, 'ana@example.com' ], [ 3, 'ana@example.com' ], [ 4, 'ben@example.com' ] ] as [ $order, $email ] ) {
			foreach ( Treats::engine()->fire( $this->paid( $order, $email ) ) as $grant ) {
				$given[ $grant->rule_id ][] = $order;
			}
		}

		$this->assertSame( [ 1, 4 ], $given[ $once ] );
		$this->assertSame( [ 1, 2, 4 ], $given[ $twice ] );
		$this->assertSame( [ 1, 2, 3 ], $given[ $capped ] );
	}

	public function test_a_grant_handed_back_is_the_grant_as_saved(): void {
		$this->rule();

		$fired = Treats::engine()->fire( $this->paid( 1 ) )[0];

		$this->assertEquals( Treats::engine()->grant( $fired->id ), $fired );
	}

	public function test_a_reward_taken_back_no_longer_counts_against_the_limit(): void {
		$this->rule( [ 'per_customer' => 1 ] );

		$grant = Treats::engine()->fire( $this->paid( 1 ) )[0];
		Treats::engine()->withdraw( $grant->id );

		$this->assertCount( 1, Treats::engine()->fire( $this->paid( 2 ) ) );
	}

	public function test_a_rule_that_stops_the_rest_is_a_tier(): void {
		$top    = $this->rule( [ 'name' => 'Over 100', 'conditions' => $this->over( 100 ), 'stop' => true ] );
		$bottom = $this->rule( [ 'name' => 'Everyone', 'rewards' => [ 'note' => [ 'size' => 1 ] ] ] );

		$big = Treats::engine()->fire( $this->paid( 1, total: 150 ) );
		$this->assertSame( [ $top ], array_map( static fn( Grant $grant ): int => $grant->rule_id, $big ) );

		$small = Treats::engine()->fire( $this->paid( 2, total: 20 ) );
		$this->assertSame( [ $bottom ], array_map( static fn( Grant $grant ): int => $grant->rule_id, $small ) );

		$verdicts = Treats::engine()->verdicts( $this->paid( 3, total: 150 ) );
		$this->assertSame( [ Verdict::APPLIED, Engine::STOPPED ], array_map( static fn( Verdict $verdict ): string => $verdict->result, $verdicts ) );
		$this->assertSame( 'Not checked: a rule above it gives, and stops the rest.', Treats::reason( $verdicts[1] ) );
	}

	public function test_switched_off_and_out_of_date_rules_give_nothing_but_are_reported(): void {
		$this->rule( [ 'status' => Rule::INACTIVE ] );
		$this->rule( [ 'date_start' => '2027-04-01' ] );
		$this->rule( [ 'date_end' => '2027-02-01' ] );

		$this->assertSame( [], Treats::engine()->fire( $this->paid() ) );
		$this->assertSame(
			[ Verdict::INACTIVE, Verdict::SCHEDULED, Verdict::ENDED ],
			array_map( static fn( Verdict $verdict ): string => $verdict->result, Treats::engine()->verdicts( $this->paid() ) )
		);
	}

	public function test_an_applied_verdict_says_its_rewards(): void {
		$this->rule( [ 'rewards' => [ 'stamp' => [ 'size' => 4 ], 'note' => [ 'size' => 1 ] ] ] );

		$this->assertSame( [ 'A size 4 stamp', 'A size 1 note' ], Treats::engine()->verdicts( $this->paid() )[0]->effects );
	}

	public function test_a_wait_without_a_queue_gives_at_once(): void {
		$this->rule( [ 'delay' => DAY_IN_SECONDS ] );

		$this->assertSame( Grant::GIVEN, Treats::engine()->fire( $this->paid() )[0]->status );
	}

	public function test_a_wait_is_booked_and_given_when_due(): void {
		Treats::$queue = Scheduler::group( 'treats_tests' );
		Treats::engine()->hooks();

		$this->rule( [ 'delay' => 3 * DAY_IN_SECONDS ] );

		$grant = Treats::engine()->fire( $this->paid() )[0];

		$this->assertSame( Grant::SCHEDULED, $grant->status );
		$this->assertSame( '2027-03-04 12:00:00', $grant->due );
		$this->assertSame( [], Treats::stamp()->given );

		// No Action Scheduler here: booked on WP-Cron, as the job asks.
		$this->assertSame( Clock::time() + 3 * DAY_IN_SECONDS, wp_next_scheduled( Treats::engine()->hook(), [ $grant->id, 1 ] ) );

		do_action( Treats::engine()->hook(), $grant->id, 1 );

		$this->assertSame( Grant::GIVEN, Treats::engine()->grant( $grant->id )?->status );
		$this->assertSame( 'Ana', Treats::stamp()->given[0]['tags']['first_name'], 'The event’s words were kept for it.' );

		wp_clear_scheduled_hook( Treats::engine()->hook(), [ $grant->id, 1 ] );
	}

	public function test_a_rule_switched_off_before_its_reward_is_due_gives_nothing(): void {
		Treats::$queue = Scheduler::group( 'treats_tests' );

		$rule  = $this->rule( [ 'delay' => DAY_IN_SECONDS ] );
		$grant = Treats::engine()->fire( $this->paid() )[0];

		Treats::set_status( $rule, Rule::INACTIVE );
		Treats::engine()->run( $grant->id );

		$after = Treats::engine()->grant( $grant->id );
		$this->assertSame( Grant::CANCELLED, $after?->status );
		$this->assertSame( 'Not given: its rule was switched off or removed before it was due.', $after?->note );
		$this->assertSame( [], Treats::stamp()->given );

		wp_clear_scheduled_hook( Treats::engine()->hook(), [ $grant->id, 1 ] );
	}

	public function test_a_grant_is_given_once_however_often_the_job_runs(): void {
		$this->rule();

		$grant = Treats::engine()->fire( $this->paid() )[0];
		$again = Treats::engine()->give( $grant->id );

		$this->assertInstanceOf( WP_Error::class, $again );
		$this->assertSame( 'treats_not_due', $again->get_error_code() );
		$this->assertCount( 1, Treats::stamp()->given );
	}

	public function test_a_failed_reward_is_tried_again_alone(): void {
		$this->rule( [ 'rewards' => [ 'stamp' => [ 'size' => 1 ], 'note' => [ 'size' => 1 ] ] ] );

		Treats::stamp( 'note' )->fail = 'The printer is out of ink.';

		$grant = Treats::engine()->fire( $this->paid() )[0];

		$this->assertSame( Grant::FAILED, $grant->status );
		$this->assertSame( 'The printer is out of ink.', $grant->note );
		$this->assertSame( Result::GIVEN, $grant->result( 'stamp' )?->status );
		$this->assertSame( Result::FAILED, $grant->result( 'note' )?->status );

		Treats::stamp( 'note' )->fail = '';

		$again = Treats::engine()->give( $grant->id, true );

		$this->assertInstanceOf( Grant::class, $again );
		$this->assertSame( Grant::GIVEN, $again->status );
		$this->assertSame( '', $again->note );
		$this->assertCount( 1, Treats::stamp()->given, 'The stamp was given once.' );
		$this->assertCount( 2, Treats::stamp( 'note' )->given );
		$this->assertSame( 'STAMP-1', Treats::stamp( 'note' )->given[1]['tags']['stamp_code'] ?? null, 'Its words still reach what comes after.' );
	}

	public function test_a_reward_that_throws_is_a_failure_not_a_crash(): void {
		$this->rule();

		Treats::stamp()->fail = 'throw';

		$grant = Treats::engine()->fire( $this->paid() )[0];

		$this->assertSame( Grant::FAILED, $grant->status );
		$this->assertSame( 'The stamp machine broke.', $grant->note );
	}

	public function test_a_failure_is_booked_to_try_again(): void {
		Treats::$queue = Scheduler::group( 'treats_tests' );
		Treats::engine()->hooks();

		$this->rule();
		Treats::stamp()->fail = 'Down for a moment.';

		$grant = Treats::engine()->fire( $this->paid() )[0];

		$this->assertIsInt( wp_next_scheduled( Treats::engine()->hook(), [ $grant->id, 2 ] ), 'The second try is booked.' );

		Treats::stamp()->fail = '';
		do_action( Treats::engine()->hook(), $grant->id, 2 );

		$this->assertSame( Grant::GIVEN, Treats::engine()->grant( $grant->id )?->status );

		wp_clear_scheduled_hook( Treats::engine()->hook(), [ $grant->id, 2 ] );
	}

	public function test_taking_back_asks_each_reward_and_says_why(): void {
		$this->rule();

		$grant = Treats::engine()->fire( $this->paid() )[0];
		$after = Treats::engine()->withdraw( $grant->id, 'Asked to.' );

		$this->assertInstanceOf( Grant::class, $after );
		$this->assertSame( Grant::WITHDRAWN, $after->status );
		$this->assertSame( 'Asked to.', $after->note );
		$this->assertSame( Result::WITHDRAWN, $after->result( 'stamp' )?->status );
		$this->assertCount( 1, Treats::stamp()->withdrawn );

		$twice = Treats::engine()->withdraw( $grant->id );
		$this->assertInstanceOf( WP_Error::class, $twice );
		$this->assertCount( 1, Treats::stamp()->withdrawn );
	}

	public function test_a_waiting_reward_whose_plugin_is_off_when_due_is_not_logged_as_given(): void {
		Treats::$queue = Scheduler::group( 'treats_tests' );

		$this->rule( [ 'delay' => DAY_IN_SECONDS ] );

		$grant = Treats::engine()->fire( $this->paid() )[0];
		$stamp = Treats::$offered['stamp'];

		unset( Treats::$offered['stamp'] );
		$off = Treats::engine()->give( $grant->id );

		$this->assertSame( Grant::FAILED, $off instanceof Grant ? $off->status : '' );
		$this->assertStringContainsString( 'switched off', $off->note );

		Treats::$offered = [ 'stamp' => $stamp ] + Treats::$offered;
		$back            = Treats::engine()->give( $grant->id, true );

		$this->assertSame( Grant::GIVEN, $back instanceof Grant ? $back->status : '' );
		$this->assertSame( '', $back->note );
		$this->assertCount( 1, $stamp->given );

		wp_clear_scheduled_hook( Treats::engine()->hook(), [ $grant->id, 1 ] );
	}

	public function test_a_reward_whose_plugin_is_off_when_taken_back_says_it_was_kept(): void {
		$this->rule();

		$grant = Treats::engine()->fire( $this->paid() )[0];
		unset( Treats::$offered['stamp'] );

		$after = Treats::engine()->withdraw( $grant->id );

		$this->assertSame( Result::GIVEN, $after->result( 'stamp' )?->status );
		$this->assertStringContainsString( 'not taken back', $after->note );
		$this->assertStringContainsString( $grant->result( 'stamp' )->label, $after->note );
	}

	public function test_taking_back_a_waiting_reward_stops_it(): void {
		Treats::$queue = Scheduler::group( 'treats_tests' );

		$this->rule( [ 'delay' => DAY_IN_SECONDS ] );

		$grant = Treats::engine()->fire( $this->paid() )[0];
		$after = Treats::engine()->withdraw( $grant->id );

		$this->assertSame( Grant::CANCELLED, $after instanceof Grant ? $after->status : '' );

		Treats::engine()->run( $grant->id );

		$this->assertSame( [], Treats::stamp()->given, 'The booked job finds it stopped.' );

		wp_clear_scheduled_hook( Treats::engine()->hook(), [ $grant->id, 1 ] );
	}

	public function test_a_refund_takes_back_only_what_the_rule_says(): void {
		$this->rule( [ 'name' => 'Takes back' ] );
		$this->rule( [ 'name' => 'Keeps', 'withdraw' => false, 'rewards' => [ 'note' => [ 'size' => 1 ] ] ] );

		Treats::engine()->fire( $this->paid( 100 ) );
		Treats::engine()->fire( $this->paid( 200 ) );

		$this->assertSame( 1, Treats::engine()->withdraw_order( 100 ) );

		$statuses = array_map( static fn( Grant $grant ): string => $grant->order_id . ':' . $grant->status, Treats::engine()->grants( [ 'number' => 10 ] ) );
		sort( $statuses );

		$this->assertSame( [ '100:given', '100:withdrawn', '200:given', '200:given' ], $statuses );
		$this->assertSame( 'Taken back: the order was refunded or cancelled.', Treats::engine()->grants( [ 'status' => Grant::WITHDRAWN ] )[0]->note );
		$this->assertSame( 0, Treats::engine()->withdraw_order( 100 ), 'A second refund finds nothing more.' );
	}

	public function test_an_undone_event_takes_back_only_its_own(): void {
		$this->rule( [ 'trigger' => 'review' ] );

		$review = static fn( int $id ): Event => new Event( 'review', 'review:' . $id, 'ana@example.com' );

		Treats::engine()->fire( $review( 7 ) );
		Treats::engine()->fire( $review( 8 ) );

		$this->assertSame( 0, Treats::engine()->withdraw_event( '' ) );
		$this->assertSame( 1, Treats::engine()->withdraw_event( 'review:7', 'The review was taken down.' ) );

		$taken = Treats::engine()->grants( [ 'status' => Grant::WITHDRAWN ] );

		$this->assertCount( 1, $taken );
		$this->assertSame( 'review:7', $taken[0]->event_key );
		$this->assertSame( 'The review was taken down.', $taken[0]->note );
		$this->assertSame( 0, Treats::engine()->withdraw_event( 'review:7', 'Again.' ), 'Nothing is taken back twice.' );
	}

	public function test_a_spent_code_is_noted_once(): void {
		$this->rule();

		$grant = Treats::engine()->fire( $this->paid( 100 ) )[0];

		$this->assertFalse( Treats::engine()->used( 'STAMP-1', 100, 10.0 ), 'Not on the order that earned it.' );
		$this->assertTrue( Treats::engine()->used( ' Stamp-1 ', 300, 42.5 ) );
		$this->assertFalse( Treats::engine()->used( 'stamp-1', 301, 10.0 ) );
		$this->assertFalse( Treats::engine()->used( 'other', 302, 10.0 ) );

		$after = Treats::engine()->grant( $grant->id );
		$this->assertSame( 300, $after?->used_order_id );
		$this->assertSame( 42.5, $after?->used_total );
		$this->assertSame( [ 1 => [ 'given' => 1, 'used' => 1, 'revenue' => 42.5 ] ], Treats::grants()->totals() );
	}

	public function test_actions_say_what_happened(): void {
		$this->rule();

		$given     = new \MockAction();
		$withdrawn = new \MockAction();

		add_action( 'treats_reward_given', [ $given, 'action' ], 10, 2 );
		add_action( 'treats_reward_withdrawn', [ $withdrawn, 'action' ], 10, 2 );

		$grant = Treats::engine()->fire( $this->paid() )[0];
		Treats::engine()->withdraw( $grant->id );

		$this->assertSame( 1, $given->get_call_count() );
		$this->assertSame( $grant->id, $given->get_args()[0][0] );
		$this->assertSame( 1, $withdrawn->get_call_count() );
	}

	public function test_a_customers_grants_can_be_exported_and_erased(): void {
		$this->rule();

		Treats::engine()->fire( $this->paid( 1, 'ana@example.com', user: 4 ) );
		Treats::engine()->fire( $this->paid( 2, 'ben@example.com' ) );

		$this->assertCount( 1, Treats::engine()->customer_grants( 'ANA@example.com' ) );
		$this->assertSame( 1, Treats::engine()->erase( 'ana@example.com' ) );
		$this->assertSame( [], Treats::engine()->customer_grants( 'ana@example.com' ) );

		$erased = Treats::engine()->grants( [ 'order_id' => 1 ] )[0];
		$this->assertSame( '', $erased->email );
		$this->assertSame( 0, $erased->user_id );
		$this->assertSame( [], $erased->tags );
		$this->assertSame( Grant::GIVEN, $erased->status, 'The counts stay.' );
	}
}
