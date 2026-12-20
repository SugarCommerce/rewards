<?php
/**
 * Tags, waits, results and grants.
 *
 * @package SugarCommerce\Rewards
 */

declare( strict_types=1 );

namespace SugarCommerce\Rewards\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SugarCommerce\Rewards\Delay;
use SugarCommerce\Rewards\Grant;
use SugarCommerce\Rewards\Result;
use SugarCommerce\Rewards\Tags;

/**
 * The value shapes, on their own.
 */
final class ShapesTest extends TestCase {

	public function test_tags_are_filled_and_unknown_ones_left_out(): void {
		$this->assertSame( 'Hi Ana, use SAVE10.', Tags::fill( 'Hi {first_name}, use {coupon_code}.', [ 'first_name' => 'Ana', 'coupon_code' => 'SAVE10' ] ) );
		$this->assertSame( 'Hi , use .', Tags::fill( 'Hi {first_name}, use {coupon_code}.', [] ) );
		$this->assertSame( '&lt;b&gt;', Tags::fill( '{name}', [ 'name' => '<b>' ], 'esc_html' ) );
		$this->assertSame( '{Not_a_tag} { spaced }', Tags::fill( '{Not_a_tag} { spaced }', [] ) );
		$this->assertSame( [ 'a', 'b_2' ], Tags::named( '{a} {b_2} {a}' ) );
	}

	public function test_a_wait_is_seconds_and_back(): void {
		$this->assertSame( 3 * DAY_IN_SECONDS, Delay::seconds( '3', 'days' ) );
		$this->assertSame( 0, Delay::seconds( '', 'days' ) );
		$this->assertNull( Delay::seconds( '-1', 'days' ) );
		$this->assertNull( Delay::seconds( '1.5', 'days' ) );
		$this->assertNull( Delay::seconds( '3', 'fortnights' ) );
		$this->assertNull( Delay::seconds( '53', 'weeks' ) );

		$this->assertSame( [ 2, 'weeks' ], Delay::split( 2 * WEEK_IN_SECONDS ) );
		$this->assertSame( [ 3, 'days' ], Delay::split( 3 * DAY_IN_SECONDS ) );
		$this->assertSame( [ 90, 'minutes' ], Delay::split( 90 * MINUTE_IN_SECONDS ) );
		$this->assertSame( [ 0, 'days' ], Delay::split( 0 ) );

		$this->assertSame( 'At once', Delay::words( 0 ) );
		$this->assertSame( '3 days after', Delay::words( 3 * DAY_IN_SECONDS ) );
		$this->assertSame( '1 hour after', Delay::words( HOUR_IN_SECONDS ) );
	}

	public function test_a_result_keeps_only_what_it_has(): void {
		$given = Result::given( '12', 'SAVE10', [ 'coupon_code' => 'SAVE10' ], 'SAVE10' );

		$this->assertTrue( $given->done() );
		$this->assertSame( [ 'status' => 'given', 'reference' => '12', 'label' => 'SAVE10', 'tags' => [ 'coupon_code' => 'SAVE10' ], 'code' => 'SAVE10' ], $given->to_array() );
		$this->assertEquals( $given, Result::from_array( $given->to_array() ) );
		$this->assertTrue( Result::skipped( 'A guest' )->done() );
		$this->assertFalse( Result::failed( 'Broke' )->done() );
		$this->assertSame( 'withdrawn', $given->withdrawn( 'Spent' )->status );
		$this->assertSame( 'SAVE10', $given->withdrawn( 'Spent' )->code );
		$this->assertNull( Result::from_array( [ 'status' => 'lost' ] ) );
		$this->assertNull( Result::from_array( 'given' ) );
	}

	public function test_a_grant_reads_its_row(): void {
		$grant = Grant::from_row(
			[
				'grant_id' => '7',
				'rule_id'  => '3',
				'status'   => 'given',
				'results'  => '{"stamp":{"status":"given","reference":"9","label":"S-1","code":"s-1"},"junk":{"status":"lost"}}',
				'tags'     => '{"first_name":"Ana","bad":["x"]}',
				'due'      => '0000-00-00 00:00:00',
				'used_order_id' => '0',
			]
		);

		$this->assertSame( 7, $grant->id );
		$this->assertSame( 3, $grant->rule_id );
		$this->assertSame( [ 'stamp' ], array_keys( $grant->results ) );
		$this->assertSame( 'S-1', $grant->result( 'stamp' )?->label );
		$this->assertSame( [ 'first_name' => 'Ana' ], $grant->tags );
		$this->assertNull( $grant->due );
		$this->assertFalse( $grant->used() );
		$this->assertTrue( $grant->counts() );
		$this->assertSame( 'failed', Grant::from_row( [ 'status' => 'odd' ] )->status );
	}
}
