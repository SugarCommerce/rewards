<?php
/**
 * PHPUnit bootstrap: WordPress and a real database.
 *
 * The unit suite (tests/Unit) is the engine -- values, schedules, stacking,
 * verdicts -- and touches nothing of WordPress's. The integration suite
 * (tests/Integration) is the service, the screens and the abilities, which
 * are about what WordPress, sugarcommerce/conditions, sugarcommerce/fields
 * and sugarcommerce/list-tables actually do, so both run with WordPress loaded
 * rather than against stubs of it.
 *
 * @package SugarCommerce\Rewards
 */

declare( strict_types=1 );

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

$rewards_tests_dir = getenv( 'WP_TESTS_DIR' ) ?: dirname( __DIR__ ) . '/vendor/wp-phpunit/wp-phpunit';

if ( ! is_readable( $rewards_tests_dir . '/includes/functions.php' ) ) {
	fwrite( STDERR, "Could not find the WordPress test library at {$rewards_tests_dir}. Run 'composer install', or set WP_TESTS_DIR.\n" );
	exit( 1 );
}

require_once $rewards_tests_dir . '/includes/functions.php';
require_once $rewards_tests_dir . '/includes/bootstrap.php';
