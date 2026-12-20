<?php
/**
 * The rewards log, as a list.
 *
 * @package     SugarCommerce\Rewards
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.0.0
 * @author      David Sherlock
 */

declare( strict_types=1 );

namespace SugarCommerce\Rewards\Admin;

use SugarCommerce\ListTables\Outcome;
use SugarCommerce\Rewards\Grant;
use SugarCommerce\Rewards\Result;
use SugarCommerce\Rewards\RewardRule;
use SugarCommerce\Rewards\RewardRuleset;
use SugarCommerce\StatusBadge\StatusBadge;
use WP_Error;

/**
 * A sugarcommerce/list-tables configuration for the log: who earned what by
 * which rule, its status, the order it came with and the one its code was
 * spent on, with Give now, Try again and Take back on each row. The plugin
 * registers it under its own menu, with its shop's order links and money:
 *
 *     Tables::register( 'my_rewards_given', GrantsList::config( Rewards::class, [
 *         'menu_slug'   => 'my-rewards-given',
 *         'parent_slug' => 'woocommerce',
 *         'capability'  => 'manage_woocommerce',
 *         'rule_url'    => fn( int $id ): string => Editor::url( $id ),
 *         'order_url'   => fn( int $id ): string => wc_get_order( $id )?->get_edit_order_url() ?? '',
 *         'money'       => fn( float $amount ): string => wp_strip_all_tags( wc_price( $amount ) ),
 *     ] ) );
 *
 * @since 1.0.0
 */
final class GrantsList {

	/**
	 * The configuration.
	 *
	 * @param class-string<RewardRuleset> $ruleset The rules.
	 * @param array<string, mixed>        $args    {
	 *     The list's place, and the shop's links.
	 *
	 *     @type string   $menu_slug   The page.
	 *     @type string   $parent_slug The menu it sits under.
	 *     @type string   $capability  Who may see it and act on it.
	 *     @type array    $labels      Over the default labels.
	 *     @type callable $rule_url    `fn( int $rule_id ): string`, the rule's editor.
	 *     @type callable $order_url   `fn( int $order_id ): string`, an order's screen.
	 *     @type callable $order_label `fn( int $order_id ): string`, "#1234" by default.
	 *     @type callable $money       `fn( float $amount ): string`, plain text.
	 *     @type array    $config      Anything else for Tables::register(), over the rest.
	 * }
	 *
	 * @return array<string, mixed>
	 * @since 1.0.0
	 */
	public static function config( string $ruleset, array $args ): array {
		$words  = self::words();
		$engine = $ruleset::engine();

		$config = [
			'page_title'   => $words['title'],
			'menu_title'   => $words['title'],
			'menu_slug'    => (string) ( $args['menu_slug'] ?? '' ),
			'parent_slug'  => (string) ( $args['parent_slug'] ?? '' ),
			'capability'   => (string) ( $args['capability'] ?? 'manage_options' ),
			'labels'       => array_merge(
				[
					'singular'  => $words['singular'],
					'plural'    => $words['plural'],
					'title'     => $words['title'],
					'search'    => $words['search'],
					'not_found' => $words['not_found'],
				],
				(array) ( $args['labels'] ?? [] )
			),
			'callbacks'    => [
				'get_items'  => static fn( array $query ): array|int => self::items( $ruleset, $query ),
				'get_item'   => static fn( int $id ): ?Grant => $engine->grant( $id ),
				'get_counts' => static fn( array $query = [] ): array => $ruleset::grants()->statuses( self::query( $query ) ),
			],
			'views'        => self::statuses(),
			'filters'      => [
				'rule_id' => [
					'label'            => $words['all_rules'],
					'options_callback' => static fn(): array => self::rules( $ruleset ),
				],
			],
			'searchable'   => true,
			'per_page'     => 30,
			'empty_state'  => [
				'icon'        => 'heroicons-outline:gift',
				'heading'     => $words['empty_heading'],
				'description' => $words['empty_description'],
			],
			'columns'      => [
				'customer' => [
					'label'    => $words['customer'],
					'callback' => static fn( Grant $grant ): string => self::customer_cell( $grant ),
					'primary'  => true,
					'width'    => '20%',
				],
				'rewards'  => [
					'label'    => $words['rewards'],
					'callback' => static fn( Grant $grant ): string => self::rewards_cell( $ruleset, $grant ),
					'width'    => '24%',
				],
				'rule'     => [
					'label'      => $words['rule'],
					'callback'   => static fn( Grant $grant ): string => self::rule_cell( $ruleset, $grant, $args['rule_url'] ?? null ),
					'hide_below' => 1100,
				],
				'status'   => [
					'label'    => $words['status'],
					'callback' => static fn( Grant $grant ): string => self::status_cell( $grant ),
				],
				'order'    => [
					'label'      => $words['order'],
					'callback'   => static fn( Grant $grant ): string => self::order_cell( $grant, $args ),
					'hide_below' => 1280,
				],
				'used'     => [
					'label'      => $words['used'],
					'callback'   => static fn( Grant $grant ): string => self::used_cell( $grant, $args ),
					'hide_below' => 1280,
				],
				'date'     => [
					'label'    => $words['date'],
					'callback' => static fn( Grant $grant ): string => self::date_cell( $grant ),
				],
			],
			'row_actions'  => [
				'give_now'  => [
					'label'     => $words['give_now'],
					'condition' => static fn( Grant $grant ): bool => Grant::SCHEDULED === $grant->status,
					'confirm'   => static fn( Grant $grant ): string => sprintf( $words['give_now_confirm'], $grant->email ),
					'handler'   => static fn( int $id ): bool => self::done( $id, $engine->give( $id, true ) ),
					'messages'  => [ 'one' => $words['given'] ],
				],
				'try_again' => [
					'label'     => $words['try_again'],
					'condition' => static fn( Grant $grant ): bool => in_array( $grant->status, [ Grant::FAILED, Grant::GIVING ], true ),
					'handler'   => static fn( int $id ): bool => self::done( $id, $engine->give( $id, true ) ),
					'messages'  => [ 'one' => $words['tried'] ],
				],
				'withdraw'  => [
					'label'     => $words['withdraw'],
					'condition' => static fn( Grant $grant ): bool => in_array( $grant->status, [ Grant::GIVEN, Grant::FAILED ], true ),
					'confirm'   => static fn( Grant $grant ): string => sprintf( $words['withdraw_confirm'], $grant->email ),
					'danger'    => true,
					'handler'   => static fn( int $id ): bool => self::done( $id, $engine->withdraw( $id ) ),
					'messages'  => [ 'one' => $words['withdrawn'] ],
				],
				'cancel'    => [
					'label'     => $words['cancel'],
					'condition' => static fn( Grant $grant ): bool => Grant::SCHEDULED === $grant->status,
					'confirm'   => static fn( Grant $grant ): string => sprintf( $words['cancel_confirm'], $grant->email ),
					'danger'    => true,
					'handler'   => static fn( int $id ): bool => self::done( $id, $engine->withdraw( $id ) ),
					'messages'  => [ 'one' => $words['cancelled'] ],
				],
			],
			'item_name'    => static fn( $grant ): string => $grant instanceof Grant ? $grant->email : '',
			'orderby'      => 'id',
			'order'        => 'desc',
		];

		return array_replace( $config, (array) ( $args['config'] ?? [] ) );
	}

	/**
	 * The statuses, as the list's links name them.
	 *
	 * @return array<string, string>
	 * @since 1.0.0
	 */
	public static function statuses(): array {
		return [
			Grant::SCHEDULED => __( 'Waiting', 'sugarcommerce' ),
			Grant::GIVEN     => __( 'Given', 'sugarcommerce' ),
			Grant::FAILED    => __( 'Failed', 'sugarcommerce' ),
			Grant::WITHDRAWN => __( 'Taken Back', 'sugarcommerce' ),
			Grant::CANCELLED => __( 'Stopped', 'sugarcommerce' ),
		];
	}

	/**
	 * The rows, or their count when the list asks for it.
	 *
	 * @param class-string<RewardRuleset> $ruleset The rules.
	 * @param array<string, mixed>        $query   What the list asks for.
	 *
	 * @return Grant[]|int
	 * @since 1.0.0
	 */
	private static function items( string $ruleset, array $query ): array|int {
		$args = self::query( $query );

		if ( ! empty( $query['count'] ) ) {
			return $ruleset::grants()->count( $args );
		}

		return $ruleset::engine()->grants(
			$args + [
				'number' => max( 1, (int) ( $query['number'] ?? 30 ) ),
				'offset' => max( 0, (int) ( $query['offset'] ?? 0 ) ),
			]
		);
	}

	/**
	 * The list's query as the store takes it.
	 *
	 * @param array<string, mixed> $query What the list asks for.
	 *
	 * @return array<string, mixed>
	 * @since 1.0.0
	 */
	private static function query( array $query ): array {
		$args   = [];
		$status = (string) ( $query['status'] ?? '' );

		if ( isset( self::statuses()[ $status ] ) ) {
			// Waiting is the moment too: one stuck half-given is still waiting.
			$args['status'] = Grant::SCHEDULED === $status ? [ Grant::SCHEDULED, Grant::GIVING ] : [ $status ];
		}

		if ( ! empty( $query['rule_id'] ) ) {
			$args['rule_id'] = absint( $query['rule_id'] );
		}

		$search = trim( (string) ( $query['search'] ?? '' ) );

		if ( '' !== $search ) {
			$args['search'] = $search;
		}

		return $args;
	}

	/**
	 * The rules, for the filter.
	 *
	 * @param class-string<RewardRuleset> $ruleset The rules.
	 *
	 * @return array<int, string>
	 * @since 1.0.0
	 */
	private static function rules( string $ruleset ): array {
		$rules = [];

		foreach ( $ruleset::all() as $rule ) {
			$rules[ $rule->get_id() ] = $rule->get_name();
		}

		return $rules;
	}

	/**
	 * Whether a row action did what it was asked; why not, when it did not.
	 *
	 * @param int            $id     The grant.
	 * @param Grant|WP_Error $result What the engine said.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	private static function done( int $id, Grant|WP_Error $result ): bool {
		if ( $result instanceof WP_Error ) {
			Outcome::fail( $id, $result->get_error_message() );

			return false;
		}

		return true;
	}

	/**
	 * The customer: their name, when the event carried it, and email.
	 *
	 * @param Grant $grant The grant.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private static function customer_cell( Grant $grant ): string {
		$name  = trim( ( $grant->tags['first_name'] ?? '' ) . ' ' . ( $grant->tags['last_name'] ?? '' ) );
		$email = '' === $grant->email ? self::words()['erased'] : $grant->email;

		if ( '' === $name ) {
			return sprintf( '<strong>%s</strong>', esc_html( $email ) );
		}

		return sprintf( '<strong>%1$s</strong><br /><span class="description">%2$s</span>', esc_html( $name ), esc_html( $email ) );
	}

	/**
	 * What it gave: each reward and what it came to.
	 *
	 * @param class-string<RewardRuleset> $ruleset The rules.
	 * @param Grant                       $grant   The grant.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private static function rewards_cell( string $ruleset, Grant $grant ): string {
		if ( [] === $grant->results ) {
			$rule = $ruleset::get( $grant->rule_id );

			return $rule instanceof RewardRule
				? esc_html( $ruleset::describe_rewards( $rule ) )
				: '<span aria-hidden="true">&#8212;</span>';
		}

		$offered = $ruleset::rewards();
		$words   = self::words();
		$lines   = [];

		foreach ( $grant->results as $id => $result ) {
			$name   = isset( $offered[ $id ] ) ? $offered[ $id ]->label() : $id;
			$status = match ( $result->status ) {
				Result::SKIPPED   => $words['result_skipped'],
				Result::FAILED    => $words['result_failed'],
				Result::WITHDRAWN => $words['result_withdrawn'],
				default           => '',
			};

			$lines[] = sprintf(
				'<span title="%4$s">%1$s%2$s%3$s</span>',
				esc_html( $name ),
				self::result_label( $result ),
				'' === $status ? '' : ' <em>(' . esc_html( $status ) . ')</em>',
				esc_attr( $result->note )
			);
		}

		return implode( '<br />', $lines );
	}

	/**
	 * What a reward came to, after its name: a code it gave as code, other
	 * labels (a role, a product, an email's subject) as words.
	 *
	 * @param Result $result The reward's result.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private static function result_label( Result $result ): string {
		if ( '' === $result->label ) {
			return '';
		}

		return '' === $result->code ? ': ' . esc_html( $result->label ) : ': <code>' . esc_html( $result->label ) . '</code>';
	}

	/**
	 * The rule that gave it, linked to its editor.
	 *
	 * @param class-string<RewardRuleset> $ruleset The rules.
	 * @param Grant                       $grant   The grant.
	 * @param callable|null               $url     The editor's address for a rule.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private static function rule_cell( string $ruleset, Grant $grant, ?callable $url ): string {
		$rule = $ruleset::get( $grant->rule_id );

		if ( null === $rule ) {
			/* translators: %d: a rule's id. */
			return esc_html( sprintf( self::words()['rule_gone'], $grant->rule_id ) );
		}

		return null === $url
			? esc_html( $rule->get_name() )
			: sprintf( '<a href="%1$s">%2$s</a>', esc_url( (string) $url( $rule->get_id() ) ), esc_html( $rule->get_name() ) );
	}

	/**
	 * Its status, and why when there is something to say.
	 *
	 * @param Grant $grant The grant.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private static function status_cell( Grant $grant ): string {
		$labels = self::statuses() + [ Grant::GIVING => __( 'Giving', 'sugarcommerce' ) ];
		$types  = [
			Grant::SCHEDULED => StatusBadge::INFO,
			Grant::GIVING    => StatusBadge::INFO,
			Grant::GIVEN     => StatusBadge::SUCCESS,
			Grant::FAILED    => 'danger',
			Grant::WITHDRAWN => StatusBadge::DEFAULT,
			Grant::CANCELLED => StatusBadge::DEFAULT,
		];

		$badge = ( new StatusBadge() )->render( $grant->status, $types[ $grant->status ] ?? null, $labels[ $grant->status ] ?? $grant->status );

		return '' === $grant->note ? $badge : $badge . sprintf( '<p class="description">%s</p>', esc_html( $grant->note ) );
	}

	/**
	 * The order it came with.
	 *
	 * @param Grant                $grant The grant.
	 * @param array<string, mixed> $args  The list's arguments.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private static function order_cell( Grant $grant, array $args ): string {
		return self::order_link( $grant->order_id, $args );
	}

	/**
	 * The order its code was spent on, and that order's total.
	 *
	 * @param Grant                $grant The grant.
	 * @param array<string, mixed> $args  The list's arguments.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private static function used_cell( Grant $grant, array $args ): string {
		if ( ! $grant->used() ) {
			return '<span aria-hidden="true">&#8212;</span><span class="screen-reader-text">' . esc_html( self::words()['not_used'] ) . '</span>';
		}

		$money = $args['money'] ?? null;
		$total = is_callable( $money ) ? (string) $money( $grant->used_total ) : number_format_i18n( $grant->used_total, 2 );

		return self::order_link( $grant->used_order_id, $args ) . '<br /><span class="description">' . esc_html( $total ) . '</span>';
	}

	/**
	 * When: due, for a reward waiting, said so; otherwise when it was
	 * given, or earned. The status column says which.
	 *
	 * @param Grant $grant The grant.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private static function date_cell( Grant $grant ): string {
		[ $label, $moment ] = match ( true ) {
			Grant::SCHEDULED === $grant->status && null !== $grant->due => [ self::words()['due'], $grant->due ],
			null !== $grant->given_at                                     => [ '', $grant->given_at ],
			default                                                       => [ '', $grant->date_created ],
		};

		$time = '' === (string) $moment ? false : strtotime( $moment . ' UTC' );

		if ( false === $time ) {
			return '<span aria-hidden="true">&#8212;</span>';
		}

		return sprintf(
			'%1$s<time datetime="%2$s">%3$s</time>',
			'' === $label ? '' : esc_html( $label ) . '<br />',
			esc_attr( gmdate( 'c', $time ) ),
			esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ) )
		);
	}

	/**
	 * An order, linked to its screen.
	 *
	 * @param int                  $order_id The order.
	 * @param array<string, mixed> $args     The list's arguments.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private static function order_link( int $order_id, array $args ): string {
		if ( $order_id <= 0 ) {
			return '<span aria-hidden="true">&#8212;</span>';
		}

		$label = is_callable( $args['order_label'] ?? null ) ? (string) $args['order_label']( $order_id ) : '#' . $order_id;
		$url   = is_callable( $args['order_url'] ?? null ) ? (string) $args['order_url']( $order_id ) : '';

		return '' === $url ? esc_html( $label ) : sprintf( '<a href="%1$s">%2$s</a>', esc_url( $url ), esc_html( $label ) );
	}

	/**
	 * The list's words.
	 *
	 * @return array<string, string>
	 * @since 1.0.0
	 */
	private static function words(): array {
		return [
			'title'             => __( 'Rewards Given', 'sugarcommerce' ),
			'singular'          => __( 'reward', 'sugarcommerce' ),
			'plural'            => __( 'rewards', 'sugarcommerce' ),
			'search'            => __( 'Search by Email or Code', 'sugarcommerce' ),
			'not_found'         => __( 'No rewards match.', 'sugarcommerce' ),
			'all_rules'         => __( 'All rules', 'sugarcommerce' ),
			'empty_heading'     => __( 'No rewards given yet', 'sugarcommerce' ),
			'empty_description' => __( 'Each reward a rule gives is listed here: who earned it, what it was, and whether its code was spent.', 'sugarcommerce' ),
			'customer'          => __( 'Customer', 'sugarcommerce' ),
			'rewards'           => __( 'Reward', 'sugarcommerce' ),
			'rule'              => __( 'Rule', 'sugarcommerce' ),
			'status'            => __( 'Status', 'sugarcommerce' ),
			'order'             => __( 'Earned by', 'sugarcommerce' ),
			'used'              => __( 'Spent on', 'sugarcommerce' ),
			'date'              => __( 'Date', 'sugarcommerce' ),
			'give_now'          => __( 'Give Now', 'sugarcommerce' ),
			/* translators: %s: a customer's email. */
			'give_now_confirm'  => __( 'Give this reward to %s now, before it is due?', 'sugarcommerce' ),
			/* translators: %s: a customer's email. */
			'given'             => __( 'The reward was given to %s.', 'sugarcommerce' ),
			'try_again'         => __( 'Try Again', 'sugarcommerce' ),
			/* translators: %s: a customer's email. */
			'tried'             => __( 'The reward for %s was tried again.', 'sugarcommerce' ),
			'withdraw'          => __( 'Take Back', 'sugarcommerce' ),
			/* translators: %s: a customer's email. */
			'withdraw_confirm'  => __( 'Take back the reward given to %s? An unused coupon is removed and a role taken away; a coupon already spent stays spent.', 'sugarcommerce' ),
			/* translators: %s: a customer's email. */
			'withdrawn'         => __( 'The reward given to %s was taken back.', 'sugarcommerce' ),
			'cancel'            => __( 'Stop', 'sugarcommerce' ),
			/* translators: %s: a customer's email. */
			'cancel_confirm'    => __( 'Stop the reward waiting for %s? It will not be given.', 'sugarcommerce' ),
			/* translators: %s: a customer's email. */
			'cancelled'         => __( 'The reward waiting for %s was stopped.', 'sugarcommerce' ),
			'result_skipped'    => __( 'not given', 'sugarcommerce' ),
			'result_failed'     => __( 'failed', 'sugarcommerce' ),
			'result_withdrawn'  => __( 'taken back', 'sugarcommerce' ),
			/* translators: %d: a rule's id. */
			'rule_gone'         => __( 'Rule %d (removed)', 'sugarcommerce' ),
			'not_used'          => __( 'Not spent', 'sugarcommerce' ),
			'erased'            => __( '(erased)', 'sugarcommerce' ),
			'due'               => __( 'Due', 'sugarcommerce' ),
		];
	}
}
