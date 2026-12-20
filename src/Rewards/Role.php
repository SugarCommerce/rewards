<?php
/**
 * A role on the customer's account.
 *
 * @package     SugarCommerce\Rewards
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.0.0
 * @author      David Sherlock
 */

declare( strict_types=1 );

namespace SugarCommerce\Rewards\Rewards;

use SugarCommerce\Rewards\Grant;
use SugarCommerce\Rewards\Result;
use SugarCommerce\Rewards\Reward;
use SugarCommerce\Rewards\RewardRuleset;
use WP_Error;
use WP_User;

/**
 * Adds a role to the customer's account, and can take another away: a
 * wholesale price list, a members' area. Taken back, it takes away only
 * what it added -- not a role the customer already had, nor one another
 * reward still gives them -- and gives back what it took.
 *
 * A role that can run the site is never given or taken: one with any of
 * SAFEGUARDED's capabilities. Whoever saves the rule can choose only the
 * roles they could give a user themselves.
 *
 * @since 1.0.0
 */
final class Role implements Reward {

	/**
	 * Capabilities a role given or taken by a reward cannot have.
	 *
	 * @since 1.0.0
	 */
	public const array SAFEGUARDED = [
		'manage_options',
		'promote_users',
		'edit_users',
		'create_users',
		'delete_users',
		'activate_plugins',
		'install_plugins',
		'edit_plugins',
		'edit_themes',
		'update_core',
		'unfiltered_html',
		'unfiltered_upload',
		'edit_others_posts',
		'manage_woocommerce',
		'manage_shop_settings',
	];

	/**
	 * Build it.
	 *
	 * @param class-string<RewardRuleset> $ruleset The rules, to see what else gives a role.
	 *
	 * @since 1.0.0
	 */
	public function __construct( private readonly string $ruleset ) {}

	/**
	 * Its id.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function id(): string {
		return 'role';
	}

	/**
	 * Its name.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function label(): string {
		return __( 'User Role', 'sugarcommerce' );
	}

	/**
	 * The roles a reward can give, by slug: the ones the current user can
	 * give, less those that can run the site.
	 *
	 * @return array<string, string>
	 * @since 1.0.0
	 */
	public static function choices(): array {
		if ( ! function_exists( 'get_editable_roles' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
		}

		$roles = [];

		foreach ( get_editable_roles() as $slug => $role ) {
			if ( self::safe( (string) $slug ) ) {
				$roles[ (string) $slug ] = translate_user_role( (string) $role['name'] );
			}
		}

		return $roles;
	}

	/**
	 * Its settings: `add`, a role; `remove`, a role or ''.
	 *
	 * @param array<string, mixed> $settings What was given.
	 * @param WP_Error             $errors   Where a refusal goes.
	 *
	 * @return array<string, string>
	 * @since 1.0.0
	 */
	public function clean( array $settings, WP_Error $errors ): array {
		$add     = sanitize_key( (string) ( $settings['add'] ?? '' ) );
		$remove  = sanitize_key( (string) ( $settings['remove'] ?? '' ) );
		$choices = self::choices();

		if ( ! isset( $choices[ $add ] ) ) {
			$errors->add( 'role_add', __( 'Choose the role to give. A role that can run the site cannot be given.', 'sugarcommerce' ) );
		}

		if ( '' !== $remove && ( ! isset( $choices[ $remove ] ) || $remove === $add ) ) {
			$errors->add( 'role_remove', __( 'The role to take away has to be another role, one that cannot run the site; or none.', 'sugarcommerce' ) );
		}

		return [
			'add'    => $add,
			'remove' => $remove,
		];
	}

	/**
	 * In words: "The role Wholesale, in place of Customer".
	 *
	 * @param array<string, mixed> $settings Its settings.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function describe( array $settings ): string {
		$add    = self::name( (string) ( $settings['add'] ?? '' ) );
		$remove = (string) ( $settings['remove'] ?? '' );

		return '' === $remove
			/* translators: %s: a role's name. */
			? sprintf( __( 'The role %s', 'sugarcommerce' ), $add )
			/* translators: 1: a role's name, 2: another role's name. */
			: sprintf( __( 'The role %1$s, in place of %2$s', 'sugarcommerce' ), $add, self::name( $remove ) );
	}

	/**
	 * Give it: only to a customer with an account.
	 *
	 * @param array<string, mixed>  $settings Its settings.
	 * @param Grant                 $grant    Who earned it.
	 * @param array<string, string> $tags     The words so far.
	 *
	 * @return Result
	 * @since 1.0.0
	 */
	public function give( array $settings, Grant $grant, array $tags ): Result {
		unset( $tags );

		$add    = (string) ( $settings['add'] ?? '' );
		$remove = (string) ( $settings['remove'] ?? '' );
		$user   = $grant->user_id > 0 ? get_userdata( $grant->user_id ) : false;

		if ( ! $user instanceof WP_User ) {
			return Result::skipped( __( 'No role given: the customer has no account.', 'sugarcommerce' ) );
		}

		if ( ! self::safe( $add ) || ( '' !== $remove && ! self::safe( $remove ) ) ) {
			return Result::failed( __( 'The role is no longer one a reward can give: it can run the site, or is gone.', 'sugarcommerce' ) );
		}

		$added   = ! in_array( $add, $user->roles, true );
		$removed = '' !== $remove && in_array( $remove, $user->roles, true );

		if ( $added ) {
			$user->add_role( $add );
		}

		if ( $removed ) {
			$user->remove_role( $remove );
		}

		$reference = (string) wp_json_encode(
			[
				'role'    => $add,
				'added'   => $added,
				'removed' => $removed ? $remove : '',
			]
		);

		return Result::given( $reference, self::name( $add ), [ 'role_name' => self::name( $add ) ] );
	}

	/**
	 * Take away the role it added, unless another reward still gives it,
	 * and give back the one it took.
	 *
	 * @param Grant  $grant The grant.
	 * @param Result $given What it gave.
	 *
	 * @return Result
	 * @since 1.0.0
	 */
	public function withdraw( Grant $grant, Result $given ): Result {
		$done = json_decode( $given->reference, true );
		$user = $grant->user_id > 0 ? get_userdata( $grant->user_id ) : false;

		if ( ! is_array( $done ) || ! $user instanceof WP_User ) {
			return $given->withdrawn();
		}

		$role = (string) ( $done['role'] ?? '' );

		if ( ! empty( $done['added'] ) && self::safe( $role ) && ! $this->held( $grant, $role ) ) {
			$user->remove_role( $role );
		}

		$removed = (string) ( $done['removed'] ?? '' );

		if ( '' !== $removed && self::safe( $removed ) && ! in_array( $removed, $user->roles, true ) ) {
			$user->add_role( $removed );
		}

		return $given->withdrawn();
	}

	/**
	 * The words it adds.
	 *
	 * @return array<string, string>
	 * @since 1.0.0
	 */
	public function tags(): array {
		return [ 'role_name' => __( 'The role given', 'sugarcommerce' ) ];
	}

	/**
	 * Whether a role exists and cannot run the site.
	 *
	 * @param string $slug The role.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public static function safe( string $slug ): bool {
		$role = '' === $slug ? null : get_role( $slug );

		if ( null === $role ) {
			return false;
		}

		foreach ( self::SAFEGUARDED as $capability ) {
			if ( ! empty( $role->capabilities[ $capability ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * A role's name, or its slug when it is gone.
	 *
	 * @param string $slug The role.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private static function name( string $slug ): string {
		$names = wp_roles()->get_names();

		return isset( $names[ $slug ] ) ? translate_user_role( (string) $names[ $slug ] ) : $slug;
	}

	/**
	 * Whether another reward still given to this customer gives the role.
	 *
	 * @param Grant  $grant The grant being taken back.
	 * @param string $role  The role.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	private function held( Grant $grant, string $role ): bool {
		$grants = $this->ruleset::engine()->grants(
			[
				'user_id' => $grant->user_id,
				'status'  => [ Grant::GIVEN ],
				'number'  => 100,
			]
		);

		foreach ( $grants as $other ) {
			$result = $other->result( $this->id() );
			$done   = null === $result ? null : json_decode( $result->reference, true );

			if ( $other->id !== $grant->id && Result::GIVEN === $result?->status && is_array( $done ) && ( $done['role'] ?? '' ) === $role ) {
				return true;
			}
		}

		return false;
	}
}
