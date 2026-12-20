<?php
/**
 * The log's list and abilities.
 *
 * @package SugarCommerce\Rewards
 */

declare( strict_types=1 );

namespace SugarCommerce\Rewards\Tests\Integration;

use SugarCommerce\Dates\Clock;
use SugarCommerce\Jobs\Scheduler;
use SugarCommerce\Rewards\Abilities;
use SugarCommerce\Rewards\Admin\GrantsList;
use SugarCommerce\Rewards\Event;
use SugarCommerce\Rewards\Grant;
use SugarCommerce\Rewards\Result;
use SugarCommerce\Rewards\Tests\Support\Treats;
use WP_Error;
use WP_UnitTestCase;

/**
 * GrantsList's configuration and the log abilities, through the engine.
 */
final class LogTest extends WP_UnitTestCase {

	private array $config = [];

	public function set_up(): void {
		parent::set_up();

		Treats::reset();
		Treats::$queue = Scheduler::group( 'treats_tests' );
		Clock::freeze( '2027-03-01 12:00:00' );

		$this->config = GrantsList::config(
			Treats::class,
			[
				'menu_slug'   => 'treats-given',
				'parent_slug' => 'tools.php',
				'rule_url'    => static fn( int $id ): string => 'https://example.org/rule/' . $id,
				'order_url'   => static fn( int $id ): string => 'https://example.org/order/' . $id,
				'money'       => static fn( float $amount ): string => '£' . number_format( $amount, 2 ),
			]
		);

		$now   = Treats::save( [ 'name' => 'Now', 'trigger' => 'paid', 'rewards' => [ 'stamp' => [ 'size' => 1 ] ] ] );
		$later = Treats::save( [ 'name' => 'Later', 'trigger' => 'paid', 'rewards' => [ 'note' => [ 'size' => 1 ] ], 'delay' => DAY_IN_SECONDS ] );

		$this->assertIsInt( $now );
		$this->assertIsInt( $later );

		Treats::engine()->fire( new Event( 'paid', 'order:7', 'ana@example.com', 0, 7, [], [ 'first_name' => 'Ana', 'last_name' => 'Ruiz' ] ) );
	}

	public function tear_down(): void {
		Clock::reset();
		wp_clear_scheduled_hook( Treats::engine()->hook(), [ 2, 1 ] );

		parent::tear_down();
	}

	private function items( array $query ): array|int {
		return ( $this->config['callbacks']['get_items'] )( $query );
	}

	public function test_the_list_reads_the_log_by_status_rule_and_search(): void {
		$this->assertCount( 2, $this->items( [] ) );
		$this->assertSame( 2, $this->items( [ 'count' => true ] ) );

		$waiting = $this->items( [ 'status' => 'scheduled' ] );
		$this->assertCount( 1, $waiting );
		$this->assertSame( Grant::SCHEDULED, $waiting[0]->status );

		$this->assertCount( 1, $this->items( [ 'rule_id' => 1 ] ) );
		$this->assertCount( 2, $this->items( [ 'search' => 'ANA@' ] ) );
		$this->assertCount( 1, $this->items( [ 'search' => 'stamp-1' ] ) );
		$this->assertSame( [], $this->items( [ 'search' => 'nobody' ] ) );
		$this->assertCount( 2, $this->items( [ 'status' => 'nonsense' ] ), 'A status it does not know is no filter.' );

		$counts = ( $this->config['callbacks']['get_counts'] )( [] );
		$this->assertSame( 2, $counts['total'] );
		$this->assertSame( 1, $counts['given'] );
		$this->assertSame( 1, $counts['scheduled'] );
	}

	public function test_the_cells_say_who_what_and_when(): void {
		[ $later, $now ] = $this->items( [] );
		$columns         = $this->config['columns'];

		$this->assertStringContainsString( 'Ana Ruiz', ( $columns['customer']['callback'] )( $now ) );
		$this->assertStringContainsString( 'ana@example.com', ( $columns['customer']['callback'] )( $now ) );
		$this->assertStringContainsString( 'Stamp: <code>STAMP-1</code>', ( $columns['rewards']['callback'] )( $now ) );
		$this->assertSame( 'A size 1 note', ( $columns['rewards']['callback'] )( $later ), 'Before it is given, what it will give.' );
		$this->assertStringContainsString( 'https://example.org/rule/1', ( $columns['rule']['callback'] )( $now ) );
		$this->assertStringContainsString( 'https://example.org/order/7', ( $columns['order']['callback'] )( $now ) );
		$this->assertStringContainsString( 'Waiting', ( $columns['status']['callback'] )( $later ) );
		$this->assertStringContainsString( 'Due', ( $columns['date']['callback'] )( $later ) );
		$this->assertStringStartsWith( '<time', ( $columns['date']['callback'] )( $now ), 'Given: the date alone; the status says what happened.' );

		$worded = $now->with( [ 'results' => [ 'stamp' => Result::given( '3', 'A thank-you' ) ] ] );

		$this->assertStringContainsString( 'Stamp: A thank-you', ( $columns['rewards']['callback'] )( $worded ), 'Only a code is set as code.' );
		$this->assertStringContainsString( 'screen-reader-text', ( $columns['used']['callback'] )( $now ) );

		Treats::engine()->used( 'stamp-1', 9, 30.0 );
		$spent = Treats::engine()->grant( $now->id );

		$this->assertStringContainsString( '£30.00', ( $columns['used']['callback'] )( $spent ) );
		$this->assertStringContainsString( 'https://example.org/order/9', ( $columns['used']['callback'] )( $spent ) );

		Treats::delete( 1 );
		$this->assertSame( 'Rule 1 (removed)', ( $columns['rule']['callback'] )( $now ) );
	}

	public function test_row_actions_are_offered_by_status_and_act_through_the_engine(): void {
		[ $later, $now ] = $this->items( [] );
		$actions         = $this->config['row_actions'];

		$this->assertTrue( ( $actions['give_now']['condition'] )( $later ) );
		$this->assertFalse( ( $actions['give_now']['condition'] )( $now ) );
		$this->assertTrue( ( $actions['withdraw']['condition'] )( $now ) );
		$this->assertTrue( ( $actions['cancel']['condition'] )( $later ) );
		$this->assertFalse( ( $actions['try_again']['condition'] )( $now ) );

		$this->assertTrue( ( $actions['give_now']['handler'] )( $later->id ) );
		$this->assertSame( Grant::GIVEN, Treats::engine()->grant( $later->id )?->status );

		$this->assertTrue( ( $actions['withdraw']['handler'] )( $now->id ) );
		$this->assertFalse( ( $actions['withdraw']['handler'] )( $now->id ), 'Twice is refused.' );
		$this->assertSame( $later->id, ( $this->config['callbacks']['get_item'] )( $later->id )?->id );
	}

	public function test_the_abilities_list_give_and_take_back(): void {
		$abilities = Abilities::grants( Treats::class );
		$list      = ( $abilities['list-rewards-given']['execute'] )( [ 'status' => 'scheduled' ] );

		$this->assertSame( 1, $list['total'] );
		$this->assertSame( 'Later', $list['rewards'][0]['rule'] );
		$this->assertSame( 'scheduled', $list['rewards'][0]['status'] );

		$given = ( $abilities['give-reward']['execute'] )( [ 'id' => $list['rewards'][0]['id'] ] );
		$this->assertSame( 'given', $given['status'] );
		$this->assertSame( [ [ 'reward' => 'note', 'status' => 'given', 'label' => '', 'note' => '' ] ], $given['rewards'] );

		$back = ( $abilities['withdraw-reward']['execute'] )( [ 'id' => $given['id'] ] );
		$this->assertSame( 'withdrawn', $back['status'] );

		$this->assertInstanceOf( WP_Error::class, ( $abilities['withdraw-reward']['execute'] )( [ 'id' => 999 ] ) );
		$this->assertSame( 2, ( $abilities['list-rewards-given']['execute'] )( [ 'email' => 'ANA@example.com' ] )['total'] );
	}
}
