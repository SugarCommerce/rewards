<?php
/**
 * The role reward.
 *
 * @package SugarCommerce\Rewards
 */

declare( strict_types=1 );

namespace SugarCommerce\Rewards\Tests\Integration;

use SugarCommerce\Rewards\Event;
use SugarCommerce\Rewards\Grant;
use SugarCommerce\Rewards\Result;
use SugarCommerce\Rewards\Rewards\Role;
use SugarCommerce\Rewards\Tests\Support\Treats;
use WP_Error;
use WP_UnitTestCase;

/**
 * Giving a role, taking one away, and giving both back.
 */
final class RoleTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();

		Treats::reset();
		add_role( 'vip', 'VIP', [ 'read' => true ] );
		add_role( 'gold', 'Gold', [ 'read' => true ] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	public function tear_down(): void {
		remove_role( 'vip' );
		remove_role( 'gold' );

		parent::tear_down();
	}

	private function rule( array $role, string $name = 'VIP' ): int {
		$id = Treats::save(
			[
				'name'         => $name,
				'trigger'      => 'paid',
				'rewards'      => [ 'role' => $role ],
				// No limit, so a test fires the same customer as often as it needs.
				'per_customer' => 0,
			]
		);

		$this->assertIsInt( $id, is_wp_error( $id ) ? $id->get_error_message() : '' );

		return $id;
	}

	private function fire( int $user, int $order = 1 ): Grant {
		$email = (string) get_userdata( $user )?->user_email;

		return Treats::engine()->fire( new Event( 'paid', 'order:' . $order, $email, $user, $order ) )[0];
	}

	public function test_a_role_is_added_and_another_taken_in_its_place(): void {
		$this->rule( [ 'add' => 'vip', 'remove' => 'subscriber' ] );
		$user  = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$grant = $this->fire( $user );

		$this->assertSame( [ 'vip' ], array_values( get_userdata( $user )->roles ) );
		$this->assertSame( 'VIP', $grant->result( 'role' )?->label );
		$this->assertSame( 'VIP', $grant->result( 'role' )?->tags['role_name'] ?? null );

		Treats::engine()->withdraw( $grant->id );

		$this->assertSame( [ 'subscriber' ], array_values( get_userdata( $user )->roles ), 'Taken back, the old role comes back.' );
	}

	public function test_a_role_the_customer_already_had_is_not_taken_back(): void {
		$this->rule( [ 'add' => 'vip' ] );
		$user = self::factory()->user->create( [ 'role' => 'vip' ] );

		Treats::engine()->withdraw( $this->fire( $user )->id );

		$this->assertContains( 'vip', get_userdata( $user )->roles );
	}

	public function test_a_role_another_reward_still_gives_stays(): void {
		$this->rule( [ 'add' => 'vip' ] );
		$user  = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$first = $this->fire( $user, 10 );

		// Lost in between, so the second order's reward adds it again.
		get_userdata( $user )->remove_role( 'vip' );
		$second = $this->fire( $user, 11 );

		Treats::engine()->withdraw( $first->id );
		$this->assertContains( 'vip', get_userdata( $user )->roles, 'Still given by the second reward.' );

		Treats::engine()->withdraw( $second->id );
		$this->assertNotContains( 'vip', get_userdata( $user )->roles );
	}

	public function test_a_guest_has_no_role_to_get(): void {
		$this->rule( [ 'add' => 'vip' ] );

		$grant = Treats::engine()->fire( new Event( 'paid', 'order:5', 'guest@example.com', 0, 5 ) )[0];

		$this->assertSame( Grant::GIVEN, $grant->status, 'Nothing failed: there was nothing to give.' );
		$this->assertSame( Result::SKIPPED, $grant->result( 'role' )?->status );
	}

	public function test_a_role_that_can_run_the_site_is_refused(): void {
		foreach ( [ 'administrator', 'editor', 'shop_manager_like' ] as $role ) {
			if ( 'shop_manager_like' === $role ) {
				add_role( $role, 'Manager', [ 'manage_woocommerce' => true ] );
			}

			$saved = Treats::save(
				[
					'name'    => 'Bad',
					'trigger' => 'paid',
					'rewards' => [ 'role' => [ 'add' => $role ] ],
				]
			);

			$this->assertInstanceOf( WP_Error::class, $saved, $role );
			$this->assertSame( 'role_add', $saved->get_error_data()['field'] );
			$this->assertFalse( Role::safe( $role ) );
		}

		remove_role( 'shop_manager_like' );

		$taken = Treats::save(
			[
				'name'    => 'Bad',
				'trigger' => 'paid',
				'rewards' => [ 'role' => [ 'add' => 'vip', 'remove' => 'administrator' ] ],
			]
		);

		$this->assertSame( 'role_remove', $taken instanceof WP_Error ? $taken->get_error_data()['field'] : '' );
		$this->assertTrue( Role::safe( 'vip' ) );
		$this->assertFalse( Role::safe( 'missing' ) );
	}

	public function test_a_role_made_dangerous_after_the_rule_was_saved_is_not_given(): void {
		$this->rule( [ 'add' => 'vip' ] );
		get_role( 'vip' )->add_cap( 'manage_options' );

		$user  = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		$grant = $this->fire( $user );

		$this->assertSame( Result::FAILED, $grant->result( 'role' )?->status );
		$this->assertNotContains( 'vip', get_userdata( $user )->roles );
	}

	public function test_it_is_described_in_words(): void {
		$role = new Role( Treats::class );

		$this->assertSame( 'The role VIP', $role->describe( [ 'add' => 'vip' ] ) );
		$this->assertSame( 'The role VIP, in place of Subscriber', $role->describe( [ 'add' => 'vip', 'remove' => 'subscriber' ] ) );
		$this->assertArrayHasKey( 'vip', Role::choices() );
		$this->assertArrayNotHasKey( 'administrator', Role::choices() );
	}
}
