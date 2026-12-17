<?php
/**
 * Keeping the member role when an administrator changes somebody's role.
 *
 * @package DGL
 */

declare( strict_types=1 );

namespace DGL\Admin;

use DGL\Roles;

defined( 'ABSPATH' ) || exit;

/**
 * A "Member area" tick box on wp-admin's Edit User and Add New User screens.
 *
 * WordPress lets a user hold more than one role, but its Role dropdown only
 * knows one. Saving the Edit User screen calls `WP_User::set_role()` with the
 * dropdown's value, and that removes every other role. So a member of the DGL
 * team who was also made an Editor lost `dgl_member` the moment anybody saved
 * their profile, even without touching the dropdown, and with it the member
 * area (Policy::is_member() needs the role; only administrators are exempt).
 * Found 17 Dec 2026, when VAL's administrators were told they could change
 * roles themselves.
 *
 * The box shows whether the person has the member role and is applied after
 * WordPress has set the dropdown's role, so the two sit side by side: the
 * dropdown decides the WordPress role, the box decides the member area. Left
 * as it was found, the box changes nothing.
 *
 * Not covered: Users > "Change role to…" in the list's bulk actions, which
 * still replaces every role. Use the Edit User screen for a person who needs
 * both.
 */
final class MemberAccess {

	/** Set when the box was on the form, so a save without it never removes the role. */
	public const FIELD_SHOWN = 'dgl_member_access_shown';

	/** The box itself. */
	public const FIELD = 'dgl_member_access';

	public static function init(): void {
		add_action( 'edit_user_profile', [ self::class, 'render_edit' ] );
		add_action( 'user_new_form', [ self::class, 'render_new' ] );

		// After wp_insert_user() has applied the Role dropdown.
		add_action( 'profile_update', [ self::class, 'save_edit' ] );
		add_action( 'user_register', [ self::class, 'save_new' ] );
	}

	/**
	 * What the box asks for, given the roles the person holds once the
	 * dropdown has been applied.
	 *
	 * Never takes the member role away when it is the only role left: that
	 * would leave somebody with no role at all because of a tick box, when
	 * the dropdown said "DGLP member".
	 *
	 * @param bool     $wanted Whether the box was ticked.
	 * @param string[] $roles  Role slugs the user holds now.
	 * @return string `add`, `remove` or `keep`.
	 */
	public static function decide( bool $wanted, array $roles ): string {
		$has = in_array( Roles::MEMBER, $roles, true );

		if ( $wanted ) {
			return $has ? 'keep' : 'add';
		}

		if ( ! $has ) {
			return 'keep';
		}

		$others = array_diff( $roles, [ Roles::MEMBER ] );

		return [] === $others ? 'keep' : 'remove';
	}

	/**
	 * @param \WP_User $user The person being edited.
	 */
	public static function render_edit( $user ): void {
		if ( ! $user instanceof \WP_User || ! current_user_can( 'promote_user', $user->ID ) ) {
			return;
		}

		self::render( in_array( Roles::MEMBER, (array) $user->roles, true ) );
	}

	/**
	 * @param string $context `add-new-user` or `add-existing-user` (multisite).
	 */
	public static function render_new( $context ): void {
		if ( 'add-new-user' !== $context || ! current_user_can( 'promote_users' ) ) {
			return;
		}

		self::render( false );
	}

	private static function render( bool $checked ): void {
		?>
		<h2><?php esc_html_e( 'DGL member area', 'dgl-platform' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Member area', 'dgl-platform' ); ?></th>
				<td>
					<input type="hidden" name="<?php echo esc_attr( self::FIELD_SHOWN ); ?>" value="1" />
					<label for="<?php echo esc_attr( self::FIELD ); ?>">
						<input type="checkbox" name="<?php echo esc_attr( self::FIELD ); ?>" id="<?php echo esc_attr( self::FIELD ); ?>" value="1" <?php checked( $checked ); ?> />
						<?php esc_html_e( 'Can use the member dashboard (DGLP member role)', 'dgl-platform' ); ?>
					</label>
					<p class="description"><?php esc_html_e( 'Kept alongside the Role above, so a person can be an Editor or Administrator and still post from the member dashboard. Changing the Role here does not remove it. Untick to remove it.', 'dgl-platform' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Edit User was saved. WordPress has checked its own nonce by now; this
	 * checks it again rather than trust the order of hooks.
	 *
	 * @param int $user_id The person saved.
	 */
	public static function save_edit( $user_id ): void {
		$user_id = (int) $user_id;
		$nonce   = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, 'update-user_' . $user_id ) ) {
			return;
		}

		self::apply( $user_id );
	}

	/**
	 * Add New User was saved.
	 *
	 * @param int $user_id The person created.
	 */
	public static function save_new( $user_id ): void {
		$nonce = isset( $_POST['_wpnonce_create-user'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce_create-user'] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, 'create-user' ) ) {
			return;
		}

		self::apply( (int) $user_id );
	}

	private static function apply( int $user_id ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by the caller.
		if ( empty( $_POST[ self::FIELD_SHOWN ] ) || ! current_user_can( 'promote_user', $user_id ) ) {
			return;
		}

		$wanted = ! empty( $_POST[ self::FIELD ] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$user = get_userdata( $user_id );

		if ( ! $user instanceof \WP_User ) {
			return;
		}

		switch ( self::decide( $wanted, (array) $user->roles ) ) {
			case 'add':
				$user->add_role( Roles::MEMBER );
				break;
			case 'remove':
				$user->remove_role( Roles::MEMBER );
				break;
		}
	}
}
