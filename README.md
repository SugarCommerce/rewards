# Rewards

"When this happens, give that" for WordPress shops: coupons, roles and more,
given now or later, within limits, and taken back on a refund.

## What it does

A rewards plugin needs the same engine whatever the shop: rules the owner
builds on sugarcommerce/rules -- when an order is paid, a review approved,
an account opened -- with conditions, and the rewards each gives. Each rule
for an event is judged in list order; one that matches and is within its
limits is written to a log and given at once, or when its wait is up
through sugarcommerce/jobs. A rule gives once an event, however often the
shop says it happened. A refund takes back what the order earned, where the
rule says so, and a code it gave is watched for the order it is spent on.

The plugin brings what is its shop's: when an order counts as paid, what a
coupon or a free product is, its email, and where the log is kept (a
WooCommerce plugin's table, an EDD component). Rewards\Role is WordPress's
alone and comes with it.

## Features

* Judge an event against every rule for its trigger, in list order: conditions, dates, switched off
* Give once an event per rule, however often the shop says it happened -- two requests at once included
* Limit a rule to once a customer (by email or account), a number of times, or a number in all; left empty, a one-off event gives once a customer and one that repeats (`new Trigger( ..., repeats: true )`, a renewal) every time
* Stop the rules below one that gives: tiers, the biggest reward first
* Wait minutes, hours, days or weeks before giving; a rule switched off in between gives nothing
* Give a rule's rewards in order, each one's words (`{coupon_code}`) passed to the next, so an email last can name them
* Try a failed reward again on a schedule, giving only what failed
* Take back what a refunded or cancelled order earned, or one reward from the log; stop one still waiting
* Give a rule's rewards to the customers who already match it, in batches in the background, each once
* Note the order a reward's code was spent on, and each rule's uses and revenue
* Give a role and take another in its place, never one that can run the site, and give back both when taken back
* A log list with Give Now, Try Again, Take Back and Stop on each row
* Abilities to list the log, give a reward now and take one back, and to give to existing customers
* Export and erase a customer's rewards for WordPress's privacy tools

## Installation

```bash
composer require sugarcommerce/rewards
```

## Quick start

The rule class has the reward fields beside the core ones; the service
says the triggers, the rewards in giving order, the log and the queue:

```php
use SugarCommerce\Rewards\{Event, GrantStore, RewardRule, RewardRuleset, Trigger};
use SugarCommerce\Jobs\Scheduler;
use SugarCommerce\Rewards\Traits\RewardFields;
use SugarCommerce\Rewards\Stores\FunctionStore;
use SugarCommerce\Rewards\Rewards\Role;
use SugarCommerce\Rules\Traits\CoreFields;

final class Rule implements RewardRule {
	use CoreFields, RewardFields; // trigger, rewards, delay, per_customer, cap, withdraw, stop
	// …constructor, from_row(), to_array() as sugarcommerce/rules shows.
}

final class Rewards extends RewardRuleset {
	public static function triggers(): array {
		return [ 'order_paid' => new Trigger( 'order_paid', __( 'An Order Is Paid', 'my-plugin' ), orders: true ) ];
	}

	public static function rewards(): array {
		return [
			'coupon' => new MyCoupon(),          // implements SugarCommerce\Rewards\Reward
			'role'   => new Role( self::class ),
			'email'  => new MyEmail(),           // last: it can say {coupon_code}
		];
	}

	public static function grants(): GrantStore {
		return new FunctionStore( 'my_plugin' ); // my_plugin_get_grant(), _add_grant()…
	}

	public static function queue(): ?Scheduler {
		return Scheduler::group( 'my_plugin' );
	}

	// store(), rule_class(), prefix(), condition_set()… as any Ruleset.
}

// Where the plugin loads: the job that gives a reward when it is due.
Rewards::engine()->hooks();

// The shop says an order was paid.
Rewards::engine()->fire( new Event(
	trigger: 'order_paid',
	key: 'order:' . $order->get_id(),   // a rule gives once a key
	email: $order->get_billing_email(),
	user_id: $order->get_customer_id(),
	order_id: $order->get_id(),
	args: [ 'order' => $order ],         // what the conditions read
	tags: [ 'first_name' => $order->get_billing_first_name() ],
) );

// Refunded: take back what it earned, where its rule says so.
Rewards::engine()->withdraw_order( $order->get_id() );

// An event undone, such as a review taken down: the same, by its key.
Rewards::engine()->withdraw_event( 'review:' . $comment_id, 'The review was taken down.' );

// A code a reward gave was spent.
Rewards::engine()->used( $code, $order->get_id(), (float) $order->get_total() );
```

A rule made today reaches a customer who already matches it only when its
event next happens to them. For an event about a customer -- an account
made, points earned -- the trigger can list the customers it could already
have happened to, and `Existing` gives the rule's rewards to each one who
matches, a batch of 50 at a time on the queue:

```php
new Trigger( 'points_earned', __( 'Points Are Earned', 'my-plugin' ), people: static function ( int $after, int $limit ): array {
	// Up to $limit customers after the id $after, in order, keyed by id;
	// null for one passed over. One key a person: started again, nobody
	// is given to twice.
	$events = [];

	foreach ( my_plugin_account_ids( $after, $limit ) as $id ) {
		$events[ $id ] = user_can( $id, 'manage_options' ) ? null : MyPoints::event( $id, 'points:' . $id . ':existing' );
	}

	return $events;
} );

Rewards::existing()->start( $rule_id ); // [ 'status' => 'running', 'checked' => 0, 'given' => 0, … ]
Rewards::existing()->stop( $rule_id );
```

A batch reads the rule afresh and stops when it was switched off or moved
to another event. `Admin\ExistingBox::render()` is the editor's box for it,
and `Abilities::existing()` its abilities; a deleted rule's run goes with it.

A reward implements `Reward`: `clean()` its settings (a refusal under
`{id}_{setting}`), `describe()` them, `give()` a `Result` -- given with what
it made and a code to watch, skipped, or failed -- and `withdraw()` it.

The log list is `Tables::register( 'my_rewards_given',
GrantsList::config( Rewards::class, [ 'menu_slug', 'parent_slug',
'capability', 'rule_url', 'order_url', 'money' ] ) )`; its abilities are
`Abilities::grants( Rewards::class )`, beside sugarcommerce/rules' own.
`Engine::verdicts( $event )` is each rule's answer for a test page, and
`Tags::fill()` fills an email's `{tags}`. An event costs the log at most
three counts for every rule's limits together (`GrantStore::per_rule()`),
then a write, a claim and a save for each rule that gives. The engine says what it did with
`{prefix}_reward_given`, `_reward_failed`, `_reward_withdrawn` and
`_reward_used`, each with the grant's id first.

## Requirements

* PHP 8.3 or later
* WordPress 7.2 or later
* Action Scheduler, for a reward that waits (WooCommerce bundles it; without it, WP-Cron)

## License

GPL-2.0-or-later
