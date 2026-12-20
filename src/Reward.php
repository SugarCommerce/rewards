<?php
/**
 * A kind of reward: a coupon, a role, a free product, an email.
 *
 * @package     SugarCommerce\Rewards
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.0.0
 * @author      David Sherlock
 */

declare( strict_types=1 );

namespace SugarCommerce\Rewards;

use WP_Error;

/**
 * What a rule can give, made with the shop's own tools: the plugin brings
 * its shop's coupon, free product, points and email; Rewards\Role is
 * WordPress's alone. The engine gives a rule's rewards in the order they
 * were handed to it, each one's tags passed to the next, so an email given
 * last can say the coupon's code.
 *
 * @since 1.0.0
 */
interface Reward {

	/**
	 * Its id, the key a rule keeps its settings under: `coupon`.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function id(): string;

	/**
	 * Its name: "Coupon".
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function label(): string;

	/**
	 * Its settings, checked and cleaned. A refusal goes in $errors with the
	 * field's name, `{id}_{setting}`, as its code.
	 *
	 * @param array<string, mixed> $settings What was given.
	 * @param WP_Error             $errors   Where a refusal goes.
	 *
	 * @return array<string, mixed>
	 * @since 1.0.0
	 */
	public function clean( array $settings, WP_Error $errors ): array;

	/**
	 * What it gives, in words: "A 10% coupon, good for 30 days".
	 *
	 * @param array<string, mixed> $settings Its settings.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function describe( array $settings ): string;

	/**
	 * Give it.
	 *
	 * @param array<string, mixed>  $settings Its settings.
	 * @param Grant                 $grant    Who earned it, and how.
	 * @param array<string, string> $tags     The event's words, and those of the rewards
	 *                                        given before it.
	 *
	 * @return Result
	 * @since 1.0.0
	 */
	public function give( array $settings, Grant $grant, array $tags ): Result;

	/**
	 * Take back what it gave, as far as it can be: a spent coupon stays
	 * spent.
	 *
	 * @param Grant  $grant The grant.
	 * @param Result $given What it gave.
	 *
	 * @return Result The result taken back (Result::withdrawn()), with a note on
	 *                what is left; or $given as it was when nothing could be.
	 * @since 1.0.0
	 */
	public function withdraw( Grant $grant, Result $given ): Result;

	/**
	 * The words it adds for what comes after it, each with what it is:
	 * `coupon_code` => "The coupon's code".
	 *
	 * @return array<string, string>
	 * @since 1.0.0
	 */
	public function tags(): array;
}
