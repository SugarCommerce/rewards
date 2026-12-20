<?php
/**
 * The rule editor's "Existing Customers" box.
 *
 * @package     SugarCommerce\Rewards
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.0.0
 * @author      David Sherlock
 */

declare( strict_types=1 );

namespace SugarCommerce\Rewards\Admin;

use SugarCommerce\Rewards\Existing;
use SugarCommerce\Rewards\RewardRule;
use SugarCommerce\Rewards\RewardRuleset;

/**
 * Give a rule's rewards to the customers who already match it: the button,
 * and how far the last run got. For a saved rule whose event Existing
 * offers; the plugin's handler answers the two links, nonce and all, and
 * calls Existing::start() and stop(). The editor's script asks before the
 * button goes (`data-rules-confirm`).
 *
 *     ExistingBox::render( MyRewards::class, $rule, $start_url, $stop_url );
 *
 * @since 1.0.0
 */
final class ExistingBox {

	/**
	 * Draw the box.
	 *
	 * @param class-string<RewardRuleset> $ruleset The rules.
	 * @param RewardRule                  $rule    The rule, as saved.
	 * @param string                      $start   The link that starts a run.
	 * @param string                      $stop    The link that stops one.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public static function render( string $ruleset, RewardRule $rule, string $start, string $stop ): void {
		$state   = $ruleset::existing()->state( $rule->get_id() );
		$running = null !== $state && Existing::RUNNING === $state['status'];
		?>
		<p><?php esc_html_e( 'Give this rule’s rewards now to every customer who already matches it. Each customer is given to once this way, and the rule’s limits apply.', 'sugarcommerce' ); ?></p>
		<?php if ( null !== $state ) : ?>
			<p class="description"><?php echo esc_html( self::progress( $state ) ); ?></p>
		<?php endif; ?>
		<p>
			<?php if ( $running ) : ?>
				<a class="button" href="<?php echo esc_url( $stop ); ?>"><?php esc_html_e( 'Stop', 'sugarcommerce' ); ?></a>
			<?php elseif ( ! $rule->is_active() ) : ?>
				<button type="button" class="button" disabled><?php esc_html_e( 'Give to Existing Customers', 'sugarcommerce' ); ?></button>
			<?php else : ?>
				<a class="button" href="<?php echo esc_url( $start ); ?>" data-rules-confirm="<?php esc_attr_e( 'Give this rule’s rewards now to every existing customer who matches it? Emails in it are sent. Each reward can be taken back from the rewards log.', 'sugarcommerce' ); ?>"><?php esc_html_e( 'Give to Existing Customers', 'sugarcommerce' ); ?></a>
			<?php endif; ?>
		</p>
		<?php if ( ! $running && ! $rule->is_active() ) : ?>
			<p class="description"><?php esc_html_e( 'Switch the rule on and update it first.', 'sugarcommerce' ); ?></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * How far a run got, in a sentence or two.
	 *
	 * @param array{status: string, checked: int, given: int, finished: int, note: string} $state Existing::state().
	 *
	 * @return string Not escaped.
	 * @since 1.0.0
	 */
	public static function progress( array $state ): string {
		$checked = number_format_i18n( $state['checked'] );
		$given   = number_format_i18n( $state['given'] );
		$when    = $state['finished'] > 0 ? (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $state['finished'] ) : '';

		return match ( $state['status'] ) {
			/* translators: 1: customers checked, 2: customers given to. */
			Existing::RUNNING => sprintf( __( 'Going through customers in the background: %1$s checked, %2$s rewarded so far. Reload to see more.', 'sugarcommerce' ), $checked, $given ),
			/* translators: 1: when, 2: customers checked, 3: customers given to. */
			Existing::DONE    => sprintf( __( 'Last run finished %1$s: %2$s customers checked, %3$s rewarded.', 'sugarcommerce' ), $when, $checked, $given ),
			/* translators: 1: when, 2: customers checked, 3: customers given to. */
			default           => trim( sprintf( __( 'Stopped %1$s, after %2$s customers checked and %3$s rewarded.', 'sugarcommerce' ), $when, $checked, $given ) . ' ' . $state['note'] ),
		};
	}
}
