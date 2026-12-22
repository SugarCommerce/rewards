<?php
/**
 * Saving reward rules, and saying what they do.
 *
 * @package SugarCommerce\Rewards
 */

declare( strict_types=1 );

namespace SugarCommerce\Rewards\Tests\Integration;

use SugarCommerce\Rewards\Tests\Support\Treat;
use SugarCommerce\Rewards\Tests\Support\Treats;
use WP_Error;
use WP_UnitTestCase;

/**
 * RewardRuleset's fields and words.
 */
final class RulesetTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();

		Treats::reset();
	}

	private function refusal( array $fields ): WP_Error {
		$saved = Treats::save(
			array_merge(
				[
					'name'    => 'Thanks',
					'trigger' => 'paid',
					'rewards' => [ 'stamp' => [ 'size' => 2 ] ],
				],
				$fields
			)
		);

		$this->assertInstanceOf( WP_Error::class, $saved );

		return $saved;
	}

	public function test_a_rule_is_saved_with_its_rewards_in_giving_order(): void {
		$id = Treats::save(
			[
				'name'         => 'Thanks',
				'trigger'      => 'paid',
				'rewards'      => '{"note":{"size":"3"},"stamp":{"size":2}}',
				'delay'        => '86400',
				'per_customer' => '1',
				'cap'          => '',
				'withdraw'     => '1',
				'stop'         => 'yes',
			]
		);

		$rule = Treats::get( (int) $id );

		$this->assertInstanceOf( Treat::class, $rule );
		$this->assertSame( [ 'stamp' => [ 'size' => 2 ], 'note' => [ 'size' => 3 ] ], $rule->get_rewards() );
		$this->assertSame( DAY_IN_SECONDS, $rule->get_delay() );
		$this->assertSame( 1, $rule->get_per_customer() );
		$this->assertSame( 0, $rule->get_cap() );
		$this->assertTrue( $rule->get_withdraw() );
		$this->assertTrue( $rule->get_stop() );
	}

	public function test_the_trigger_has_to_be_one_offered(): void {
		$this->assertSame( 'trigger', $this->refusal( [ 'trigger' => 'birthday' ] )->get_error_data()['field'] );
	}

	public function test_at_least_one_reward_is_needed(): void {
		$refused = $this->refusal( [ 'rewards' => [] ] );

		$this->assertSame( 'rewards', $refused->get_error_data()['field'] );
		$this->assertSame( 'Choose at least one reward to give.', $refused->get_error_message() );
	}

	public function test_each_reward_checks_its_own_settings(): void {
		$this->assertSame( 'stamp_size', $this->refusal( [ 'rewards' => [ 'stamp' => [ 'size' => 12 ] ] ] )->get_error_data()['field'] );
	}

	public function test_waits_and_limits_are_whole_numbers(): void {
		$this->assertSame( 'delay', $this->refusal( [ 'delay' => '-5' ] )->get_error_data()['field'] );
		$this->assertSame( 'delay', $this->refusal( [ 'delay' => (string) ( YEAR_IN_SECONDS + 1 ) ] )->get_error_data()['field'] );
		$this->assertSame( 'per_customer', $this->refusal( [ 'per_customer' => '1.5' ] )->get_error_data()['field'] );
		$this->assertSame( 'cap', $this->refusal( [ 'cap' => 'lots' ] )->get_error_data()['field'] );
	}

	public function test_how_often_one_customer_can_have_it_follows_the_trigger_when_left_empty(): void {
		$rule = static fn( array $fields ): ?int => Treats::get( (int) Treats::save( $fields + [ 'name' => 'Thanks', 'rewards' => [ 'stamp' => [ 'size' => 2 ] ] ] ) )?->get_per_customer();

		$this->assertSame( 1, $rule( [ 'trigger' => 'paid' ] ), 'A one-off event: once a customer.' );
		$this->assertSame( 1, $rule( [ 'trigger' => 'paid', 'per_customer' => '' ] ), 'Left empty in the editor, the same.' );
		$this->assertSame( 0, $rule( [ 'trigger' => 'renewed' ] ), 'An event that repeats: every time.' );
		$this->assertSame( 0, $rule( [ 'trigger' => 'paid', 'per_customer' => '0' ] ), 'A 0 typed in is no limit, whatever the trigger.' );
		$this->assertSame( 3, $rule( [ 'trigger' => 'renewed', 'per_customer' => 3 ] ) );
		$this->assertSame( 1, Treats::default_per_customer( 'paid' ) );
		$this->assertSame( 0, Treats::default_per_customer( 'renewed' ) );
		$this->assertSame( 1, Treats::default_per_customer( 'gone' ), 'An unknown trigger is treated as one-off.' );
	}

	public function test_a_reward_no_longer_offered_keeps_its_settings(): void {
		$id = Treats::save(
			[
				'name'    => 'Thanks',
				'trigger' => 'paid',
				'rewards' => [
					'stamp'  => [ 'size' => 2 ],
					'points' => [ 'points' => 50 ],
					'<bad>'  => [ 'x' => 1 ],
					'flat'   => 'not settings',
				],
			]
		);

		$this->assertSame( [ 'stamp' => [ 'size' => 2 ], 'points' => [ 'points' => 50 ] ], Treats::get( (int) $id )?->get_rewards() );
	}

	public function test_a_rule_of_rewards_no_longer_offered_alone_is_refused(): void {
		$this->assertSame( 'rewards', $this->refusal( [ 'rewards' => [ 'points' => [ 'points' => 50 ] ] ] )->get_error_data()['field'] );
	}

	public function test_a_change_to_one_field_keeps_the_rest(): void {
		$id = Treats::save(
			[
				'name'    => 'Thanks',
				'trigger' => 'paid',
				'rewards' => [ 'stamp' => [ 'size' => 2 ] ],
				'delay'   => 3600,
			]
		);

		Treats::save( [ 'name' => 'Thank you' ], (int) $id );

		$rule = Treats::get( (int) $id );
		$this->assertSame( 'Thank you', $rule?->get_name() );
		$this->assertSame( [ 'stamp' => [ 'size' => 2 ] ], $rule?->get_rewards() );
		$this->assertSame( 3600, $rule?->get_delay() );
	}

	public function test_a_rule_is_described_in_words(): void {
		$id   = Treats::save(
			[
				'name'         => 'Thanks',
				'trigger'      => 'paid',
				'rewards'      => [ 'stamp' => [ 'size' => 2 ], 'note' => [ 'size' => 1 ] ],
				'delay'        => 3 * DAY_IN_SECONDS,
				'per_customer' => 1,
				'cap'          => 500,
			]
		);
		$rule = Treats::get( (int) $id );

		$this->assertInstanceOf( Treat::class, $rule );
		$this->assertSame( 'A size 2 stamp; A size 1 note', Treats::describe_rewards( $rule ) );
		$this->assertSame( 'An Order Is Paid, 3 days after', Treats::describe_trigger( $rule ) );
		$this->assertSame( 'Once a customer; up to 500 in all', Treats::describe_limits( $rule ) );

		$plain = new Treat( trigger: 'gone', per_customer: 3 );
		$this->assertSame( 'An event no longer offered', Treats::describe_trigger( $plain ) );
		$this->assertSame( 'Nothing yet', Treats::describe_rewards( $plain ) );
		$this->assertSame( 'Up to 3 times a customer', Treats::describe_limits( $plain ) );
	}

	public function test_the_plugins_own_words_win(): void {
		$words = Treats::words();

		$this->assertSame( 'Gives: its conditions match.', $words['reason_applied'] );
		$this->assertSame( 'Give the rule a name.', $words['name_required'], 'sugarcommerce/rules’ own still there.' );
	}
}
