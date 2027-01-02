<?php
/**
 * Support User management
 */

namespace Automattic\VIP\Support_User;

use Automattic\VIP\Utils\Context;
use Throwable;
use WP_Error;
use WP_Session_Tokens;
use WP_User;

/**
 * Manages VIP Support users.
 *
 * @package WPCOM_VIP_Support_User
 **/
class User {

	/**
	 * GET parameter for a message: We blocked this user from the
	 * support role because they're not an A12n.
	 */
	const MSG_BLOCK_UPGRADE_NON_A11N = 'vip_support_msg_1';

	/**
	 * GET parameter for a message: We blocked this user from the
	 * support role because they have not verified their
	 * email address.
	 */
	const MSG_BLOCK_UPGRADE_VERIFY_EMAIL = 'vip_support_msg_2';

	/**
	 * GET parameter for a message: We blocked this NEW user from
	 * the support role because they're not an A12n.
	 */
	const MSG_BLOCK_NEW_NON_VIP_USER = 'vip_support_msg_3';

	/**
	 * GET parameter for a message: We blocked this user from
	 * LEAVING the support role because they have not verified
	 * their email address.
	 */
	const MSG_BLOCK_DOWNGRADE = 'vip_support_msg_4';

	/**
	 * GET parameter for a message: This user was added to the
	 * VIP Support role.
	 */
	const MSG_MADE_VIP = 'vip_support_msg_5';

	/**
	 * GET parameter for a message: We downgraded this user from
	 * the support role because their email address is no longer
	 * verified.
	 */
	const MSG_DOWNGRADE_VIP_USER = 'vip_support_msg_6';

	/**
	 * Meta key for the email verification data.
	 */
	const META_VERIFICATION_DATA = '_vip_email_verification_data';

	/**
	 * Meta key flag that this user needs verification
	 */
	const META_EMAIL_NEEDS_VERIFICATION = '_vip_email_needs_verification';

	/**
	 * Meta key for the email which HAS been verified.
	 */
	const META_EMAIL_VERIFIED = '_vip_verified_email';

	/**
	 * GET parameter for the code in the verification link.
	 */
	const GET_EMAIL_VERIFY = 'vip_verify_code';

	/**
	 * GET parameter for the user ID for the user being verified.
	 */
	const GET_EMAIL_USER_LOGIN = 'vip_user_login';

	/**
	 * GET parameter to indicate to trigger a resend if true.
	 */
	const GET_TRIGGER_RESEND_VERIFICATION = 'vip_trigger_resend';

	/**
	 * Cron action to purge support user.
	 */
	const CRON_ACTION = 'wpcom_vip_support_remove_user_via_cron';

	/**
	 * Meta key to identify support users
	 */
	const VIP_SUPPORT_USER_META_KEY = '_vip_support_user';

	/**
	 * Base email address for VIP Support user aliases.
	 */
	const VIP_SUPPORT_EMAIL_ADDRESS = 'vip-support@automattic.com';

	/**
	 * The Gravatar URL for `VIP_SUPPORT_EMAIL_ADDRESS`.
	 */
	const VIP_SUPPORT_EMAIL_ADDRESS_GRAVATAR = 'https://secure.gravatar.com/avatar/c84e75679a6342a8a28793784098c0ee57669854bc0d006b6a7a49a275177696';

	/**
	 * A flag to indicate reversion and then to prevent recursion.
	 *
	 * @var bool True if the role is being reverted
	 */
	protected $reverting_role;

	/**
	 * Set to a string to indicate a message to replace, but
	 * defaults to false.
	 *
	 * @var bool|string
	 */
	protected $message_replace;

	/**
	 * A flag to indicate the user being registered is an
	 * A12n (i.e. VIP).
	 *
	 * @var bool
	 */
	protected $registering_a11n;

	/** @var array<int, true> Rejected role assignments awaiting a possible user_register action. */
	private array $pending_support_registrations = [];

	/**
	 * Stored administrator rows per network, as last read from the primary in this request.
	 *
	 * Checks reuse them instead of querying again. Every write clears them, and mutation
	 * and revocation confirmation reads bypass them.
	 *
	 * @var array<int, array>
	 */
	private static array $validated_super_admin_rows = [];

	/** @var array<int, true> Networks whose administrator lists could not be read in this request. */
	private static array $failed_super_admin_reads = [];

	/** @var array<int, string[]> Logins seen in stored administrator lists in this request. */
	private static array $seen_super_admin_logins = [];

	/**
	 * Logins WordPress was asked to grant in this request, until the grant is stored.
	 *
	 * A requested grant also exempts the login from the stale-copy check, until it is stored.
	 *
	 * @var array<int, string[]>
	 */
	private static array $requested_super_admin_grants = [];

	/** @var array<int, string[]> Logins WordPress was asked to revoke in this request, until the revocation is stored. */
	private static array $requested_super_admin_revocations = [];

	/**
	 * Networks whose revocation lock this request holds across a whole-list write, keyed by network ID.
	 *
	 * @var array<int, string> Network ID to the lock name this request must release.
	 */
	private static array $held_super_admin_write_locks = [];

	/** Seconds a whole-list write waits for a Support revocation that holds the lock in another request. */
	private const SUPER_ADMIN_WRITE_LOCK_TIMEOUT = 1;

	/** User meta set while a Support removal is deleting the account whose network grant it confirmed revoked. */
	private const SUPER_ADMIN_REMOVAL_META_KEY = '_vip_support_removal_pending';

	/** User meta holding the super-admin change WordPress reported without storing, for the next admin notice. */
	private const SUPER_ADMIN_WRITE_FAILED_META_KEY = '_vip_support_super_admin_write_failed';

	/**
	 * Initiate an instance of this class if one doesn't
	 * exist already. Return the User instance.
	 *
	 * @access @static
	 *
	 * @return User object The instance of User
	 */
	public static function init() {
		static $instance = false;

		if ( ! $instance ) {
			$instance = new User();
		}

		return $instance;
	}

	/**
	 * Class constructor. Handles hooking actions and filters,
	 * and sets some properties.
	 */
	public function __construct() {
		if ( is_multisite() ) {
			add_filter( 'pre_site_option_site_admins', [ $this, 'filter_primary_super_admins' ], 10, 4 );
			add_filter( 'site_option_site_admins', [ $this, 'filter_super_admins_without_default' ], PHP_INT_MIN, 3 );
			add_filter( 'pre_update_site_option_site_admins', [ $this, 'guard_super_admin_update' ], PHP_INT_MAX, 4 );
			add_action( 'grant_super_admin', [ $this, 'action_grant_super_admin' ] );
			add_action( 'granted_super_admin', [ $this, 'action_granted_super_admin' ] );
			add_action( 'revoke_super_admin', [ $this, 'action_revoke_super_admin' ] );
			add_action( 'revoked_super_admin', [ $this, 'action_revoked_super_admin' ] );
			add_action( 'revoked_super_admin', [ $this, 'action_revoked_super_admin_confirmed' ] );
			add_action( 'add_site_option_site_admins', [ $this, 'action_site_admins_added' ], 10, 3 );
			add_action( 'update_site_option_site_admins', [ $this, 'action_site_admins_updated' ], 10, 4 );
			add_action( 'delete_site_option_site_admins', [ $this, 'action_site_admins_deleted' ], 10, 2 );
			add_action( 'shutdown', [ static::class, 'release_super_admin_write_locks' ] );
		}

		add_action( 'admin_notices', array( $this, 'action_admin_notices' ) );
		add_action( 'set_user_role', array( $this, 'action_set_user_role' ), 10, 3 );
		add_action( 'user_register', array( $this, 'action_user_register' ) );
		add_action( 'parse_request', array( $this, 'action_parse_request' ) );
		add_action( 'personal_options', array( $this, 'action_personal_options' ) );
		add_action( 'load-user-edit.php', array( $this, 'action_load_user_edit' ) );
		add_action( 'load-profile.php', array( $this, 'action_load_profile' ) );
		add_action( 'profile_update', array( $this, 'action_profile_update' ) );
		add_action( 'admin_head', array( $this, 'action_admin_head' ) );
		add_action( 'wp_login', array( $this, 'action_wp_login' ), 10, 2 );

		// May be added by Cron Control, if used together.
		// Ensure cleanup runs regardless.
		if ( ! has_action( self::CRON_ACTION ) ) {
			add_action( self::CRON_ACTION, array( __CLASS__, 'do_cron_cleanup' ) );

			if ( ! wp_next_scheduled( self::CRON_ACTION ) ) {
				wp_schedule_event( time(), 'hourly', self::CRON_ACTION );
			}
		}

		add_filter( 'wp_redirect', array( $this, 'filter_wp_redirect' ) );
		add_filter( 'removable_query_args', array( $this, 'filter_removable_query_args' ) );
		add_filter( 'user_email', array( $this, 'filter_vip_support_email_aliases' ), 10, 2 );
		add_filter( 'get_avatar_url', array( $this, 'filter_vip_support_email_gravatars' ), 10, 3 );
		add_filter( 'login_redirect', array( $this, 'disable_admin_email_check' ), 10, 3 );

		$this->reverting_role   = false;
		$this->message_replace  = false;
		$this->registering_a11n = false;
	}

	// HOOKS
	// =====

	/**
	 * Hooks the admin_head action to add some CSS into the
	 * user edit and profile screens.
	 */
	public function action_admin_head() {
		$current_screen = get_current_screen();
		if ( ! $current_screen ) {
			return;
		}

		if ( in_array( $current_screen->base, array( 'user-edit', 'profile' ) ) ) {
			?>
			<style type="text/css">
				.vip-support-email-status {
					padding-left: 1em;
				}
				.vip-support-email-status .dashicons {
					line-height: 1.6;
				}
				.email-not-verified {
					color: #dd3d36;
				}
				.email-verified {
					color: #7ad03a;
				}
			</style>
			<?php
		}
	}

	/**
	 * Hooks the load action on the user edit screen to
	 * send verification email if required.
	 */
	public function action_load_user_edit() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET[ self::GET_TRIGGER_RESEND_VERIFICATION ] ) && isset( $_GET['user_id'] ) ) {
			check_admin_referer( self::GET_TRIGGER_RESEND_VERIFICATION );

			// This runs before the screen checks that the current user can edit this user.
			$user_id = absint( $_GET['user_id'] );
			if ( current_user_can( 'edit_user', $user_id ) ) {
				$this->send_verification_email( $user_id );
			}
		}
	}

	/**
	 * Hooks the load action on the profile screen to
	 * send verification email if required.
	 */
	public function action_load_profile() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET[ self::GET_TRIGGER_RESEND_VERIFICATION ] ) ) {
			check_admin_referer( self::GET_TRIGGER_RESEND_VERIFICATION );
			$this->send_verification_email( get_current_user_id() );
		}
	}

	/**
	 * Hooks the personal_options action on the user edit
	 * and profile screens to add verification status for
	 * the user's email.
	 *
	 * @param object $user The WP_User object representing the user being edited
	 */
	public function action_personal_options( $user ) {
		if ( ! self::is_a8c_email( $user->user_email ) ) {
			return;
		}

		if ( $this->user_has_verified_email( $user->ID ) ) {
			?>
			<em id="vip-support-email-status" class="vip-support-email-status email-verified"><span class="dashicons dashicons-yes"></span>
				<?php esc_html_e( 'email is verified', 'vip-support' ); ?>
			</em>
			<?php
		} else {
			?>
			<em id="vip-support-email-status" class="vip-support-email-status email-not-verified"><span class="dashicons dashicons-no"></span>
				<?php esc_html_e( 'email is not verified', 'vip-support' ); ?>
			</em>
			<?php
		}
		?>
		<script type="text/javascript">
			jQuery( 'document').ready( function( $ ) {
				$( '#email' ).after( $( '#vip-support-email-status' ) );
			} );
		</script>
		<?php
	}

	/**
	 * Hooks the admin_notices action to add some admin notices,
	 * also resends verification emails when required.
	 */
	public function action_admin_notices() {
		$error_html   = false;
		$message_html = false;
		$screen       = get_current_screen();

		// A super admin change WordPress reported, but which is not stored
		$write_failure = $this->pop_super_admin_write_failure();
		if ( '' !== $write_failure ) {
			$error_html = $write_failure . $error_html;
		}

		// Messages on the users list screen
		if ( in_array( $screen->base, array( 'users', 'user-edit', 'profile' ) ) ) {

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$update = sanitize_text_field( $_GET['update'] ?? false );

			switch ( $update ) {
				case self::MSG_BLOCK_UPGRADE_NON_A11N:
					$error_html = __( 'Only users with a recognised Automattic email address can be assigned the VIP Support role.', 'vip-support' );
					break;
				case self::MSG_BLOCK_UPGRADE_VERIFY_EMAIL:
				case self::MSG_MADE_VIP:
					$error_html = __( 'This user’s Automattic email address must be verified before they can be assigned the VIP Support role.', 'vip-support' );
					break;
				case self::MSG_BLOCK_NEW_NON_VIP_USER:
					$error_html = __( 'Only Automattic staff can be assigned the VIP Support role, the new user has been made a "subscriber".', 'vip-support' );
					break;
				case self::MSG_BLOCK_DOWNGRADE:
					$error_html = __( 'VIP Support users can only be assigned the VIP Support role, or deleted.', 'vip-support' );
					break;
				case self::MSG_DOWNGRADE_VIP_USER:
					$error_html = __( 'This user’s email address has changed, and as a result they are no longer in the VIP Support role. Once the user has verified their new email address they will have the VIP Support role restored.', 'vip-support' );
					break;
				default:
					break;
			}
		}

		// Messages on the user's own profile edit screen
		if ( 'profile' == $screen->base ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( ! empty( $_GET[ self::GET_TRIGGER_RESEND_VERIFICATION ] ) ) {
				$message_html = __( 'The verification email has been sent, please check your inbox. Delivery may take a few minutes.', 'vip-support' );
			} else {
				$user_id     = get_current_user_id();
				$user        = get_user_by( 'id', $user_id );
				$resend_link = $this->get_trigger_resend_verification_url();
				if ( self::is_a8c_email( $user->user_email ) && ! $this->user_has_verified_email( $user->ID ) ) {
					// translators: 1 - link to resemd the email
					$error_html = sprintf( __( 'Your Automattic email address is not verified, <a href="%s">re-send verification email</a>.', 'vip-support' ), esc_url( $resend_link ) );
				}
			}
		}

		// Messages on the user edit screen for another user
		if ( 'user-edit' == $screen->base ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( ! empty( $_GET[ self::GET_TRIGGER_RESEND_VERIFICATION ] ) ) {
				$message_html = __( 'The verification email has been sent, please ask the user to check their inbox. Delivery may take a few minutes.', 'vip-support' );
			} else {
				// Read the ID like user-edit.php does: after a failed save the form is shown again with the ID only in the POST body.
				// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
				$user_id     = absint( $_POST['user_id'] ?? $_GET['user_id'] ?? 0 );
				$user        = get_user_by( 'id', $user_id );
				$resend_link = add_query_arg( 'user_id', $user_id, $this->get_trigger_resend_verification_url() );
				if ( $user && self::is_a8c_email( $user->user_email ) && ! $this->user_has_verified_email( $user->ID ) && self::user_has_vip_support_role( $user->ID ) ) {
					// translators: 1 - link to resend the email
					$error_html = sprintf( __( 'This user’s Automattic email address is not verified, <a href="%s">re-send verification email</a>.', 'vip-support' ), esc_url( $resend_link ) );
				}
			}
		}

		// For is-dismissible see https://make.wordpress.org/core/2015/04/23/spinners-and-dismissible-admin-notices-in-4-2/
		if ( $error_html ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- we construct the message from the trusted data
			echo '<div id="message" class="notice is-dismissible error"><p>' . $error_html . '</p></div>';
		}

		if ( $message_html ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- we construct the message from the trusted data
			echo '<div id="message" class="notice is-dismissible updated"><p>' . $message_html . '</p></div>';
		}
	}

	/**
	 * The unconfirmed super admin change recorded for the current administrator, if there is one.
	 *
	 * WordPress has already reported the change to whoever asked for it, so the failure is shown
	 * once, on the next admin screen that administrator opens, and then forgotten.
	 */
	private function pop_super_admin_write_failure(): string {
		$admin_id = get_current_user_id();
		$failure  = $admin_id ? get_user_meta( $admin_id, self::SUPER_ADMIN_WRITE_FAILED_META_KEY, true ) : '';

		if ( ! is_array( $failure ) || ! isset( $failure['login'], $failure['granted'] ) ) {
			return '';
		}

		delete_user_meta( $admin_id, self::SUPER_ADMIN_WRITE_FAILED_META_KEY );

		if ( $failure['granted'] ) {
			// translators: 1 - user login
			return sprintf( __( '<strong>Error:</strong> WordPress reported that %s was made a super admin, but the change could not be saved. Check the list and try again.', 'vip-support' ), '<strong>' . esc_html( $failure['login'] ) . '</strong>' );
		}

		// translators: 1 - user login
		return sprintf( __( '<strong>Error:</strong> WordPress reported that the super admin role was removed from %s, but the change could not be saved. Check the list and try again.', 'vip-support' ), '<strong>' . esc_html( $failure['login'] ) . '</strong>' );
	}

	/**
	 * Hooks the set_user_role action to check if we're setting the user to the
	 * VIP Support role. If we are setting to the VIP Support role, various checks
	 * are run, and the transition may be reverted.
	 *
	 * @param int $user_id The ID of the user having their role changed
	 * @param string $role The name of the new role
	 * @param array $old_roles Any roles the user was assigned to previously
	 */
	public function action_set_user_role( $user_id, $role, $old_roles ) {
		// Avoid recursing, while we're reverting
		if ( $this->reverting_role ) {
			return;
		}
		$user = new WP_User( $user_id );

		// Try to make the conditional checks clearer
		$becoming_support         = ( Role::VIP_SUPPORT_ROLE == $role );
		$valid_and_verified_email = ( self::is_a8c_email( $user->user_email ) && $this->user_has_verified_email( $user_id ) );

		if ( $becoming_support && ! $valid_and_verified_email ) {
			$this->reverting_role = true;
			// @FIXME This could be expressed more simply, probably :|
			if ( ! is_array( $old_roles ) || ! isset( $old_roles[0] ) ) {
				if ( self::is_a8c_email( $user->user_email ) ) {
					// Core sets the role before user_register. Only that hook can confirm this is a new account.
					$this->pending_support_registrations[ $user_id ] = true;
					$revert_role_to                                  = '';
				} else {
					$revert_role_to = 'subscriber';
				}
			} else {
				$revert_role_to = $old_roles[0];
			}
			if ( in_array( Role::VIP_SUPPORT_ROLE, (array) $old_roles, true ) || in_array( Role::VIP_SUPPORT_INACTIVE_ROLE, (array) $old_roles, true ) ) {
				$revoked = $this->demote_user_from_vip_support_to( $user->ID, $revert_role_to );
				if ( is_wp_error( $revoked ) ) {
					$this->reverting_role = false;
					return;
				}
			} else {
				$user->set_role( $revert_role_to );
			}
			if ( self::is_a8c_email( $user->user_email ) && ! $this->user_has_verified_email( $user_id ) ) {
				$this->message_replace = self::MSG_BLOCK_UPGRADE_VERIFY_EMAIL;
				// The role hook cannot tell whether user_register will follow for a new account,
				// so send here and let action_user_register() skip the second copy for those.
				$this->send_verification_email( $user_id );
			} else {
				$this->message_replace = self::MSG_BLOCK_UPGRADE_NON_A11N;
			}
			$this->reverting_role = false;
		}
	}

	/**
	 * Filters wp_redirect so we can replace the query string arguments
	 * and manipulate the admin notice shown to the user to reflect what
	 * has happened (e.g. role setting has been rejected as the user is
	 * not an A12n).
	 *
	 * @param $location
	 *
	 * @return string
	 */
	public function filter_wp_redirect( $location ) {
		if ( ! $this->message_replace && ! $this->registering_a11n ) {
			return $location;
		}
		if ( $this->message_replace ) {
			$location = add_query_arg( array( 'update' => rawurlencode( $this->message_replace ) ), $location );
			$location = esc_url_raw( $location );
		}
		if ( $this->registering_a11n ) {
			$location = add_query_arg( array( 'update' => rawurlencode( self::MSG_MADE_VIP ) ), $location );
			$location = esc_url_raw( $location );
		}
		return $location;
	}

	/**
	 * Filters a users email address, removing the username if the email
	 * is a VIP Support email alias.
	 *
	 * This helps simplify support email aliases in the users list so
	 * they're not as lengthy and easier to understand at a glance.
	 *
	 * @param string $email The email address of a user.
	 *
	 * @return string
	 */
	public function filter_vip_support_email_aliases( $email, $id ) {
		if ( is_admin() && self::is_a8c_email( $email ) && $this->has_vip_support_meta( $id ) ) {
			return self::VIP_SUPPORT_EMAIL_ADDRESS;
		}

		return $email;
	}

	/**
	 * Filters a users Gravatar URL, altering it if the email is a VIP
	 * Support email alias.
	 *
	 * Since the email aliases are fake, they don't have a Gravatar.
	 * Instead of showing the mystery man, get the Gravatar for the
	 * real `VIP_SUPPORT_EMAIL_ADDRESS` email address.
	 *
	 * @param string $url The Gravatar url.
	 * @param mixed $id_or_email The users ID, email, or a WP_User object.
	 * @param array $args Arguments passed to get_avatar_url(), after processing.
	 *
	 * @return string
	 */
	public function filter_vip_support_email_gravatars( $url, $id_or_email, $args ) {

		if ( ! is_admin() ) {
			return $url;
		}

		if ( is_numeric( $id_or_email ) ) {
			// Get the user's email address.
			$user = get_user_by( 'id', $id_or_email );
			if ( false !== $user ) {
				$user_email = $user->user_email;
			}
		} elseif ( is_string( $id_or_email ) ) {
			// Since we already have user email, get WP_User object.
			$user_email = $id_or_email;
			$user       = get_user_by( 'email', $id_or_email );
		} elseif ( $id_or_email instanceof WP_User ) {
			$user_email = $id_or_email->user_email;
			$user       = $id_or_email;
		}

		if ( isset( $user_email ) && self::is_a8c_email( $user_email ) && ( isset( $user->ID ) && $this->has_vip_support_meta( $user->ID ) ) ) {
			return self::VIP_SUPPORT_EMAIL_ADDRESS_GRAVATAR . '?d=mm&r=g&s=' . $args['size'];
		}

		return $url;
	}

	/**
	 * Don't show the admin email confirmation screen to vip support users.
	 *
	 * @param string           $redirect_to The redirect destination URL.
	 * @param string           $requested   The requested redirect destination URL passed as a parameter.
	 * @param WP_User|WP_Error $user        WP_User object if login was successful, WP_Error object otherwise.
	 *
	 * @return $redirect_to
	 */
	public function disable_admin_email_check( $redirect_to, $requested, $user ) {
		if ( ! is_wp_error( $user ) && $this->has_vip_support_meta( $user->ID ) ) {
			add_filter( 'admin_email_check_interval', '__return_zero' );
		}

		return $redirect_to;
	}

	/**
	 * Hooks the user_register action to determine if we're registering an
	 * A12n, and so need an email verification. Also checks if the registered
	 * user cannot be set to VIP Support role (as not an A12n).
	 *
	 * When a user is registered we reset VIP Support role to inactive, then
	 * wait until they recover their password to mark their role as active.
	 *
	 * If they do not go through password recovery then we send the verification
	 * email when they first log in.
	 *
	 * @param int $user_id The ID of the user which has been registered.
	 */
	public function action_user_register( $user_id ) {
		$user                 = new WP_User( $user_id );
		$pending_registration = isset( $this->pending_support_registrations[ $user_id ] );
		unset( $this->pending_support_registrations[ $user_id ] );

		// phpcs:ignore Squiz.Classes.SelfMemberReference.NotUsed -- Keep registration checks bound to this class, not subclass overrides.
		if ( User::is_a8c_email( $user->user_email ) && ( $pending_registration || User::user_has_vip_support_role( $user->ID ) ) ) {
			$revoked = $this->demote_user_from_vip_support_to( $user->ID, Role::VIP_SUPPORT_INACTIVE_ROLE );
			// @TODO Abstract this into an UNVERIFY method
			$this->mark_user_email_unverified( $user_id );
			if ( is_wp_error( $revoked ) ) {
				return;
			}
			$this->registering_a11n = true;
			if ( ! $pending_registration ) {
				// Rejected assignments already sent their verification email from action_set_user_role().
				$this->send_verification_email( $user_id );
			}
		} elseif ( self::MSG_BLOCK_UPGRADE_NON_A11N == $this->message_replace ) {
				$this->message_replace = self::MSG_BLOCK_NEW_NON_VIP_USER;
		}
	}

	/**
	 * Hooks the profile_update action to delete the email verification meta
	 * when the user's email address changes.
	 *
	 * @param int $user_id The ID of the user whose profile was just updated
	 */
	public function action_profile_update( $user_id ) {
		$user           = new WP_User( $user_id );
		$verified_email = get_user_meta( $user_id, self::META_EMAIL_VERIFIED, true );
		if ( $user->user_email !== $verified_email && self::user_has_vip_support_role( $user_id ) ) {
			$revoked = $this->demote_user_from_vip_support_to( $user->ID, Role::VIP_SUPPORT_INACTIVE_ROLE );
			delete_user_meta( $user_id, self::META_EMAIL_VERIFIED );
			delete_user_meta( $user_id, self::META_VERIFICATION_DATA );
			if ( is_wp_error( $revoked ) ) {
				return;
			}
			$this->message_replace = self::MSG_DOWNGRADE_VIP_USER;
			if ( self::user_has_vip_support_role( $user_id ) || self::user_has_vip_support_role( $user_id, false ) ) {
				$this->send_verification_email( $user_id );
			}
		}
	}

	/**
	 * Hooks the parse_request action to do any email verification.
	 *
	 * @TODO Abstract all the verification stuff into a utility method for clarity
	 *
	 */
	public function action_parse_request() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET[ self::GET_EMAIL_VERIFY ] ) || ! isset( $_GET[ self::GET_EMAIL_USER_LOGIN ] ) ) {
			return;
		}

		$rebuffal_title   = __( 'Verification failed', 'vip-support' );
		$rebuffal_message = __( 'This email verification link is not for your account, was not recognised, has been invalidated, or has already been used.', 'vip-support' );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$user_login = sanitize_text_field( $_GET[ self::GET_EMAIL_USER_LOGIN ] );
		$user       = get_user_by( 'login', $user_login );
		if ( ! $user ) {
			// 403 Forbidden – The server understood the request, but is refusing to fulfill it.
			// Authorization will not help and the request SHOULD NOT be repeated.
			wp_die( esc_html( $rebuffal_message ), esc_html( $rebuffal_title ), array( 'response' => 403 ) );
		}

		// We only want the user who was sent the email to be able to verify their email
		// (i.e. not another logged in or anonymous user clicking the link).
		// @FIXME: Should we expire the link at this point, so an attacker cannot iterate the IDs?
		if ( get_current_user_id() != $user->ID ) {
			wp_die( esc_html( $rebuffal_message ), esc_html( $rebuffal_title ), array( 'response' => 403 ) );
		}

		if ( ! self::is_a8c_email( $user->user_email ) ) {
			wp_die( esc_html( $rebuffal_message ), esc_html( $rebuffal_title ), array( 'response' => 403 ) );
		}

		// phpcs:ignore WordPressVIPMinimum.Constants.RestrictedConstants.UsingRestrictedConstant
		if ( ! A8C_PROXIED_REQUEST ) {
			$proxy_rebuffal_title   = __( 'Please proxy', 'vip-support' );
			$proxy_rebuffal_message = __( 'Your IP is not special enough, please proxy.', 'vip-support' );
			wp_die( esc_html( $proxy_rebuffal_message ), esc_html( $proxy_rebuffal_title ), array( 'response' => 403 ) );
		}

		$stored_verification_code = $this->get_user_email_verification_code( $user->ID );
		$hash_sent                = (string) sanitize_text_field( $_GET[ self::GET_EMAIL_VERIFY ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$check_hash = $this->create_check_hash( get_current_user_id(), $stored_verification_code, $user->user_email );

		if ( ! hash_equals( $check_hash, $hash_sent ) ) {
			wp_die( esc_html( $rebuffal_message ), esc_html( $rebuffal_title ), array( 'response' => 403 ) );
		}

		// It's all looking good. Verify the email.
		$this->mark_user_email_verified( $user->ID, $user->user_email );

		// If the user is an A12n, add them to the support role
		// Only promotes the user if from the inactive user role
		if ( self::is_a8c_email( $user->user_email ) ) {
			$this->promote_user_to_vip_support( $user->ID );
		}

		// translators: 1 - email address
		$message = sprintf( __( 'Your email has been verified as %s', 'vip-support' ), $user->user_email );
		$title   = __( 'Verification succeeded', 'vip-support' );
		wp_die( esc_html( $message ), esc_html( $title ), array( 'response' => 200 ) );
	}

	/**
	 * Hooks the removable_query_args filter to add our arguments to those
	 * tidied up by Javascript so the user sees nicer URLs.
	 *
	 * @param array $args An array of URL parameter names which are tidied away
	 *
	 * @return array An array of URL parameter names which are tidied away
	 */
	public function filter_removable_query_args( $args ) {
		$args[] = self::GET_TRIGGER_RESEND_VERIFICATION;
		return $args;
	}

	/**
	 * Hooks the wp_login action to make any verified VIP Support user
	 * a Super Admin!
	 *
	 * @param $_user_login The login for the logging in user
	 * @param WP_User $user The WP_User object for the logging in user
	 *
	 * @return void
	 */
	public function action_wp_login( $_user_login, $user ) {
		if ( ! ( $user instanceof WP_User ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- gettype() is safe
			trigger_error( sprintf( '$user must be an instance of WP_User, %s given', gettype( $user ) ), E_USER_WARNING );
			return;
		}

		if ( ! is_multisite() ) {
			return;
		}

		// phpcs:disable Squiz.Classes.SelfMemberReference.NotUsed -- Use explicit class references for SonarCloud without switching to late static dispatch.
		// Retry network revocation for inactive Support users even if lockout masks their privileges.
		if ( User::user_has_vip_support_role( $user->ID, false ) ) {
			$revoked = self::revoke_support_super_admin_and_log_failure( $user );
			if ( ! is_wp_error( $revoked )
				&& User::is_a8c_email( $user->user_email )
				&& $this->is_allowed_email( $user->user_email )
				&& ! $this->user_has_verified_email( $user->ID )
				&& ! get_user_meta( $user->ID, self::META_VERIFICATION_DATA, true )
			) {
				$this->send_verification_email( $user->ID );
			}
			return;
		}
		if ( ! $this->is_allowed_email( $user->user_email ) ) {
			// This site limits which support users it allows, and this one is not listed. Roles are
			// per site, so look for support users across the network: they may log in through a
			// subsite where they do not have the role.
			if ( User::has_vip_support_meta( $user->ID ) || User::has_vip_support_role_on_any_site( $user->ID ) ) {
				self::revoke_support_super_admin_and_log_failure( $user );
			}
			return;
		}
		// phpcs:enable Squiz.Classes.SelfMemberReference.NotUsed
		if ( self::user_has_vip_support_role( $user->ID ) && $this->user_has_verified_email( $user->ID ) && ! is_super_admin( $user->ID ) ) {
			// This user is VIP Support, verified, let's give them
			// great power and responsibility
			grant_super_admin( $user->ID );
		}
	}

	// UTILITIES
	// =========

	/**
	 * Send a user an email with a verification link for their current email address.
	 *
	 * See the action_parse_request for information about the hash
	 * @see VipSupportUser::action_parse_request
	 *
	 * @param int $user_id The ID of the user to send the email to
	 */
	protected function send_verification_email( $user_id ) {
		// @FIXME: Should the verification code expire?

		$previous_data     = get_user_meta( $user_id, self::META_VERIFICATION_DATA, true );
		$verification_code = $this->get_user_email_verification_code( $user_id );
		$pending_data      = get_user_meta( $user_id, self::META_VERIFICATION_DATA, true );

		$user = new WP_User( $user_id );
		$hash = $this->create_check_hash( $user_id, $verification_code, $user->user_email );

		$hash              = urlencode( $hash );
		$user_id           = absint( $user_id );
		$verification_link = add_query_arg( array(
			self::GET_EMAIL_VERIFY     => urlencode( $hash ),
			self::GET_EMAIL_USER_LOGIN => urlencode( $user->user_login ),
		), site_url() );

		$user = new WP_User( $user_id );

		$message  = __( 'Dear Automattician,', 'vip-support' );
		$message .= PHP_EOL . PHP_EOL;
		// translators: 1: blog name, 2: blog URL
		$message .= sprintf( __( 'You need to verify your Automattic email address for your user on %1$s (%2$s). If you are expecting this, please click the link below to verify your email address:', 'vip-support' ), get_bloginfo( 'name' ), site_url() );
		$message .= PHP_EOL;
		$message .= esc_url_raw( $verification_link );
		$message .= PHP_EOL . PHP_EOL;
		$message .= __( 'If you have any questions, please contact the WordPress.com VIP Support Team.' );

		// translators: 1 - site name
		$subject = sprintf( __( 'Email verification for %s', 'vip-support' ), get_bloginfo( 'name' ) );

		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_mail_wp_mail
		$sent = wp_mail( $user->user_email, $subject, $message );
		if ( ! $sent && $pending_data && $pending_data !== $previous_data ) {
			// Allow another attempt without invalidating a previously issued link on a failed resend.
			delete_user_meta( $user_id, self::META_VERIFICATION_DATA, $pending_data );
		}
	}

	/**
	 * Check if a user has verified their email address.
	 *
	 * @param int $user_id The ID of the user to check
	 *
	 * @return bool True if the user has a verified email address, otherwise false
	 */
	protected function user_has_verified_email( $user_id ) {
		$user           = new WP_User( $user_id );
		$verified_email = get_user_meta( $user_id, self::META_EMAIL_VERIFIED, true );
		return ( $user->user_email == $verified_email );
	}

	/**
	 * Create and return a URL with a parameter which will trigger the
	 * resending of a verification email.
	 *
	 * @return string A URL with a parameter to trigger a verification email
	 */
	protected function get_trigger_resend_verification_url() {
		return wp_nonce_url( add_query_arg( array( self::GET_TRIGGER_RESEND_VERIFICATION => '1' ) ), self::GET_TRIGGER_RESEND_VERIFICATION );
	}

	/**
	 * Is a provided string an email address using an A8c domain.
	 *
	 * @param string $email An email address to check
	 *
	 * @return bool True if the string is an email with an A8c domain
	 */
	public static function is_a8c_email( $email ) {
		if ( ! is_email( $email ) ) {
			return false;
		}
		list( , $domain ) = explode( '@', $email, 2 );
		$a8c_domains      = array(
			'a8c.com',
			'automattic.com',
			'matticspace.com',
			'wpvip.com',
		);
		return in_array( $domain, $a8c_domains );
	}

	/**
	 * Is a provided email address allowed to be a support user on this site?
	 *
	 * On certain sites with tight access restrictions, only certain support users are allowed
	 *
	 * @param string $email An email address to check
	 *
	 * @return bool True if the string is an allowed support user
	 */
	public function is_allowed_email( $email ) {
		// If no override is defined, allow
		if ( ! defined( 'VIP_SUPPORT_USER_ALLOWED_EMAILS' ) ) {
			return true;
		}

		$allowed_emails = constant( 'VIP_SUPPORT_USER_ALLOWED_EMAILS' );

		// Incorrectly formatted constant, fail fast + closed
		if ( ! is_array( $allowed_emails ) ) {
			return false;
		}

		// If the override _is_ present, then the user is only allowed if their email is in the array
		return in_array( $email, $allowed_emails, true );
	}

	/**
	 * Determine if a given user has been validated as an Automattician
	 *
	 * Checks their email address as well as their email address verification status. Additionally
	 * checks to ensure the user is allowed, in case the site has restricted which accounts can be used
	 *
	 * @TODO Check the A11n is also proxxied
	 *
	 * @param int The WP User id to check
	 * @return bool Boolean indicating if the account is a valid Automattician
	 */
	public static function is_verified_automattician( $user_id ) {
		$user = new WP_User( $user_id );

		if ( ! $user || ! $user->ID ) {
			return false;
		}

		$instance = self::init();

		$is_a8c_email     = self::is_a8c_email( $user->user_email );
		$is_allowed_email = $instance->is_allowed_email( $user->user_email );
		$email_verified   = $instance->user_has_verified_email( $user->ID );

		return ( $is_a8c_email && $is_allowed_email && $email_verified );
	}

	public static function has_vip_support_meta( $user_id ) {
		$user_meta = get_user_meta( $user_id, self::VIP_SUPPORT_USER_META_KEY, true );

		if ( empty( $user_meta ) ) {
			return false;
		}

		return true;
	}

	public static function user_has_vip_support_role( $user_id, $active_role = true ) {
		$user = new WP_User( $user_id );

		if ( ! $user || ! $user->ID ) {
			return false;
		}

		$wp_roles = wp_roles();

		// Filter out caps that are not role names and assign to $user_roles
		if ( is_array( $user->caps ) ) {
			$user_roles = array_filter( array_keys( $user->caps ), array( $wp_roles, 'is_role' ) );
		}

		if ( false === $active_role ) {
			return in_array( Role::VIP_SUPPORT_INACTIVE_ROLE, $user_roles, true );
		}

		return in_array( Role::VIP_SUPPORT_ROLE, $user_roles, true );
	}

	/**
	 * Does the user have the active or inactive VIP Support role on any site of the network?
	 *
	 * @param int $user_id The ID of the user to check
	 *
	 * @return bool
	 */
	protected static function has_vip_support_role_on_any_site( $user_id ) {
		global $wpdb;

		$candidates  = [];
		$key_pattern = '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '(?:[0-9]+_)?capabilities$/D';
		foreach ( get_user_meta( $user_id ) as $key => $values ) {
			if ( ! preg_match( $key_pattern, $key ) ) {
				continue;
			}

			$caps = maybe_unserialize( $values[0] ?? '' );
			if ( is_array( $caps ) && ( ! empty( $caps[ Role::VIP_SUPPORT_ROLE ] ) || ! empty( $caps[ Role::VIP_SUPPORT_INACTIVE_ROLE ] ) ) ) {
				$candidates[ $key ] = true;
			}
		}

		if ( ! $candidates ) {
			return false;
		}

		foreach ( array_keys( get_blogs_of_user( $user_id, true ) ) as $site_id ) {
			if ( isset( $candidates[ $wpdb->get_blog_prefix( $site_id ) . 'capabilities' ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Provide a randomly generated verification code to share via
	 * the email verification link.
	 *
	 * Stored in the same serialised user meta value:
	 * * The verification code
	 * * The email the verification code was generated against
	 * * The last time this method was touched, so we can calculate expiry
	 *   in the future if we want to
	 *
	 * @param int $user_id The ID of the user to get the verification code for
	 *
	 * @return string A random hex string
	 */
	protected function get_user_email_verification_code( $user_id ) {
		$user = get_user_by( 'id', $user_id );

		$verification_data = get_user_meta( $user_id, self::META_VERIFICATION_DATA, true );
		if ( ! is_array( $verification_data ) ) {
			$verification_data = array();
		}

		// Generate a code the first time, and again when the email has changed.
		if ( empty( $verification_data['code'] ) || ( $verification_data['email'] ?? '' ) !== $user->user_email ) {
			$verification_data['code']  = bin2hex( openssl_random_pseudo_bytes( 16 ) );
			$verification_data['touch'] = time();
		}

		// Refresh the email, in case it changed since we created the meta
		// (this can happen if a user changes their email 1+ times)
		$verification_data['email'] = $user->user_email;

		update_user_meta( $user_id, self::META_VERIFICATION_DATA, $verification_data );

		return $verification_data['code'];
	}

	/**
	 * The hash sent in the email verification link is composed of the user ID, a verification code
	 * generated and stored when the email was sent (a random string), and the user email. The idea
	 * being that each verification link is tied to a user AND a particular email address, so a link
	 * does not work if the user has subsequently changed their email and does not work for another
	 * logged in or anonymous user.
	 *
	 * @param int $user_id The ID of the user to generate the hash for
	 * @param string $verification_code A string of random characters
	 * @param string $user_email The email of the user to generate the hash for
	 *
	 * @return string The check hash for the values passed
	 */
	protected function create_check_hash( $user_id, $verification_code, $user_email ) {
		return wp_hash( $user_id . $verification_code . $user_email );
	}

	/**
	 * @TODO Write a method description
	 *
	 * @param int $user_id The ID of the user to mark as having a verified email
	 * @param string $user_email The email which has been verified
	 */
	public function mark_user_email_verified( $user_id, $user_email ) {
		update_user_meta( $user_id, self::META_EMAIL_VERIFIED, $user_email );
		delete_user_meta( $user_id, self::META_VERIFICATION_DATA );
		delete_user_meta( $user_id, self::META_EMAIL_NEEDS_VERIFICATION );
	}

	/**
	 * @param int $user_id The ID of the user to mark as NOT (any longer) having a verified email
	 */
	protected function mark_user_email_unverified( $user_id ) {
		update_user_meta( $user_id, self::META_EMAIL_VERIFIED, false );
		update_user_meta( $user_id, self::META_EMAIL_NEEDS_VERIFICATION, false );
	}

	/**
	 * Promote an inactive support user
	 *
	 * @param $user_id
	 * @return bool
	 */
	protected function promote_user_to_vip_support( $user_id ) {
		$user = new WP_User( $user_id );

		// Don't promote a user unless that person is an inactive support user
		if ( ! self::user_has_vip_support_role( $user->ID, false ) ) {
			return false;
		}

		$user->set_role( Role::VIP_SUPPORT_ROLE );
		self::grant_super_admin_if_allowed( $user );
		update_user_meta( $user->ID, $GLOBALS['wpdb']->get_blog_prefix() . 'user_level', 10 );

		return true;
	}

	/**
	 * Make a support user a super admin on multisite, unless the site limits support
	 * users to VIP_SUPPORT_USER_ALLOWED_EMAILS and the user's email is not listed.
	 *
	 * @param WP_User $user The support user
	 */
	public static function grant_super_admin_if_allowed( WP_User $user ) {
		if ( self::init()->is_allowed_email( $user->user_email ) ) {
			grant_super_admin( $user->ID );
		}
	}

	/**
	 * Demote a VIP Support user, including their network privileges.
	 *
	 * @param int    $user_id        User ID.
	 * @param string $revert_role_to Site role to restore.
	 * @return true|WP_Error Whether network revocation was confirmed.
	 */
	protected function demote_user_from_vip_support_to( $user_id, $revert_role_to ) {
		$user    = new WP_User( $user_id );
		$revoked = self::revoke_support_super_admin_and_log_failure( $user );

		// Deactivate the site role even if network revocation needs another attempt.
		$user->set_role( $revert_role_to );

		return $revoked;
	}

	/**
	 * Surface revocation failures from WordPress callbacks that cannot return an error.
	 *
	 * @param WP_User $user VIP Support user.
	 * @return true|WP_Error Whether network revocation was confirmed.
	 */
	private static function revoke_support_super_admin_and_log_failure( WP_User $user ) {
		$revoked = self::revoke_support_super_admin( $user );
		if ( is_wp_error( $revoked ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Surface failed network revocation from WordPress action callbacks.
			error_log( sprintf( 'VIP Support user %d: %s', $user->ID, $revoked->get_error_message() ) );
		}

		return $revoked;
	}

	/**
	 * Remove only this user's login from the stored network super-admin list.
	 *
	 * Lockout masks reads and rejects ordinary whole-list writes. Keep those
	 * protections in place and condition the removal on the exact stored value.
	 *
	 * @param WP_User $user VIP Support user or target of a rejected Support role change.
	 * @return true|WP_Error Whether network revocation was confirmed.
	 */
	private static function revoke_support_super_admin( WP_User $user ) {
		if ( ! is_multisite() ) {
			return true;
		}

		global $super_admins;

		if ( ! $user->exists() ) {
			$reason = 'The user does not exist.';
		} elseif ( isset( $super_admins ) && in_array( $user->user_login, (array) $super_admins, true ) ) {
			$reason = 'The network grant is configured through the super-admin override.';
		} else {
			return self::revoke_stored_super_admin( $user, get_current_network_id() );
		}

		return self::revocation_error( $reason );
	}

	private static function revocation_error( string $reason ): WP_Error {
		return new WP_Error( 'support-super-admin-revoke-failed', 'Could not confirm VIP Support super-admin revocation: ' . $reason );
	}

	/**
	 * Remove the login from all stored network admin lists.
	 *
	 * @param WP_User $user VIP Support user.
	 * @param int     $network_id Current network ID.
	 * @return true|WP_Error Whether revocation was confirmed.
	 */
	private static function revoke_stored_super_admin( WP_User $user, int $network_id ) {
		global $wpdb;

		$lock_name = self::super_admin_lock_name( $network_id );
		// The zero-row aggregate routes through the sitemeta writer even when the option is absent.
		// Reject re-entry: MySQL otherwise allows the session to acquire the same lock again.
		$locked = self::read_revocation_lock( $wpdb->prepare(
			"SELECT IF(IS_USED_LOCK(%s) = CONNECTION_ID(), 0, GET_LOCK(%s, 0)), COUNT(*) FROM $wpdb->sitemeta WHERE 1 = 0",
			$lock_name,
			$lock_name
		) );
		if ( '1' !== (string) $locked ) {
			return self::revocation_error( 'Could not acquire the network administrator revocation lock.' );
		}

		try {
			$result = self::revoke_locked_super_admin( $user, $network_id, $lock_name );
		} finally {
			self::read_revocation_lock( $wpdb->prepare(
				"SELECT RELEASE_LOCK(%s), COUNT(*) FROM $wpdb->sitemeta WHERE 1 = 0",
				$lock_name
			) );
			// The writes above bypass the option actions, and may have been partial.
			self::clear_validated_super_admin_rows( $network_id );
		}

		if ( true === $result ) {
			do_action( 'revoked_super_admin', $user->ID );
		} elseif ( false === $result ) {
			// Confirmed absent without a change, so no action fired: an earlier grant still must not
			// authorize a stale copy to restore the login whose account is about to be deleted.
			self::forget_super_admin_grants( [ $user->user_login ], $network_id );
		}

		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Revoke and verify the stored privilege while holding the network lock.
	 *
	 * @return bool|WP_Error Whether this attempt changed the lists, or a revocation error.
	 */
	private static function revoke_locked_super_admin( WP_User $user, int $network_id, string $lock_name ) {
		$rows = self::read_stored_super_admin_rows( $network_id );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}

		// WordPress defaults to the login 'admin' when the option does not exist.
		if ( ! $rows && 'admin' === $user->user_login ) {
			return self::revocation_error( 'The network administrator grant is protected by WordPress.' );
		}

		$changed = false;
		foreach ( $rows as $row ) {
			$remaining = array_filter( $row->admins, static function ( $login ) use ( $user ) {
				return $login !== $user->user_login;
			} );
			if ( $remaining === $row->admins ) {
				continue;
			}

			if ( ! $changed ) {
				// WordPress protected this grant until 6.9, comparing the addresses case-insensitively.
				if ( 0 === strcasecmp( (string) $user->user_email, (string) get_site_option( 'admin_email' ) ) ) {
					return self::revocation_error( 'The network administrator grant is protected by WordPress.' );
				}
				do_action( 'revoke_super_admin', $user->ID );
			}

			$result = self::write_super_admin_revocation( $row, $remaining, $lock_name );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$changed = true;
		}

		$confirmed_rows = self::read_stored_super_admin_rows( $network_id );
		if ( is_wp_error( $confirmed_rows ) ) {
			return $confirmed_rows;
		}

		foreach ( $confirmed_rows as $row ) {
			if ( in_array( $user->user_login, $row->admins, true ) ) {
				return self::revocation_error( 'A stored network administrator list still contains the login.' );
			}
		}
		if ( ! $confirmed_rows && 'admin' === $user->user_login ) {
			return self::revocation_error( 'The network administrator grant is protected by WordPress.' );
		}

		if ( ! self::owns_super_admin_revocation_lock( $lock_name ) ) {
			return self::revocation_error( 'Lost the network administrator revocation lock before confirming the stored lists.' );
		}

		// A retry cannot distinguish an earlier unconfirmed write from a grant already absent.
		return $changed;
	}

	/** Name of the writer-session lock that serializes every change to a network's administrator list. */
	private static function super_admin_lock_name( int $network_id ): string {
		global $wpdb;

		return hash( 'sha256', DB_NAME . ':' . $wpdb->sitemeta . ':' . $network_id . ':site_admins' );
	}

	private static function owns_super_admin_revocation_lock( string $lock_name ): bool {
		global $wpdb;

		$owned = self::read_revocation_lock( $wpdb->prepare(
			"SELECT IS_USED_LOCK(%s) = CONNECTION_ID(), COUNT(*) FROM $wpdb->sitemeta WHERE 1 = 0",
			$lock_name
		) );
		return '1' === (string) $owned;
	}

	private static function read_revocation_lock( string $query ) {
		global $wpdb;

		return self::with_primary_reads( static function () use ( $wpdb, $query ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Callers prepare the writer-session query.
			return $wpdb->get_var( $query );
		} );
	}

	/** Scope HyperDB writer routing to the query, not the surrounding request or hooks. */
	private static function with_primary_reads( callable $read ) {
		global $wpdb;

		$can_scope_primary_reads = method_exists( $wpdb, 'send_reads_to_masters' ) && property_exists( $wpdb, 'srtm' );
		if ( $can_scope_primary_reads ) {
			$previous_routing = $wpdb->srtm;
			$wpdb->send_reads_to_masters();
		}

		try {
			return $read();
		} finally {
			if ( $can_scope_primary_reads ) {
				$wpdb->srtm = $previous_routing;
			}
		}
	}

	/**
	 * Use the primary for privilege checks, even if a replica or object cache is stale.
	 * The later lockout filter can still replace the result.
	 */
	public function filter_primary_super_admins( $pre, $option, $network_id, $default ) {
		if ( false !== $pre ) {
			return $pre;
		}

		$rows = self::get_validated_super_admin_rows( (int) $network_id );
		if ( is_wp_error( $rows ) ) {
			return [];
		}

		if ( $rows ) {
			return apply_filters( 'site_option_site_admins', $rows[0]->admins, $option, $network_id );
		}

		return apply_filters( 'default_site_option_site_admins', $default, $option, $network_id );
	}

	/**
	 * WordPress treats a false pre-filter result as a request to continue lookup.
	 * Core may populate its option cache on that path, but a stale positive value
	 * must not become the returned administrator list.
	 */
	public function filter_super_admins_without_default( $value, $option, $network_id ) {
		if ( doing_filter( 'pre_site_option_site_admins' ) ) {
			return $value;
		}

		$rows = self::get_validated_super_admin_rows( (int) $network_id );
		if ( is_wp_error( $rows ) ) {
			return [];
		}

		return $rows[0]->admins ?? false;
	}

	/**
	 * Returns the administrator rows validated for this request, reading the primary only once per network.
	 *
	 * Any write to the lists clears them, so the next check reads again. Mutation and
	 * revocation confirmation reads call read_stored_super_admin_rows() directly instead.
	 *
	 * @param int $network_id Network ID.
	 * @return array|WP_Error Stored rows, or a read error.
	 */
	private static function get_validated_super_admin_rows( int $network_id ) {
		if ( ! array_key_exists( $network_id, self::$validated_super_admin_rows ) ) {
			$rows = self::read_stored_super_admin_rows( $network_id );
			if ( is_wp_error( $rows ) ) {
				self::$failed_super_admin_reads[ $network_id ] = true;
				return $rows;
			}

			self::$validated_super_admin_rows[ $network_id ] = $rows;
		}

		return self::$validated_super_admin_rows[ $network_id ];
	}

	private static function clear_validated_super_admin_rows( int $network_id ): void {
		unset( self::$validated_super_admin_rows[ $network_id ] );
	}

	/**
	 * Validate a whole-list write against the primary while holding the network revocation lock,
	 * until WordPress has persisted the list or decided not to.
	 *
	 * A Support removal confirms its revocation under the same lock, so none can complete in
	 * between this validation and the write that would restore the removed login: a removal in
	 * this request is refused, and one in another request fails closed and keeps the account for a
	 * later attempt. A removal holding the lock in another request makes this write wait briefly,
	 * then drop its change rather than race it.
	 *
	 * A grant or revocation WordPress was asked to make in this request changes only the logins
	 * it names, applied here to the stored list; the copy WordPress built is dropped.
	 */
	public function guard_super_admin_update( $value, $old_value, $option, $network_id ) {
		$network_id = (int) $network_id;
		if ( isset( self::$failed_super_admin_reads[ $network_id ] ) ) {
			return $old_value;
		}

		if ( ! self::hold_super_admin_write_lock( $network_id ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Surface an administrator change that was not written.
			error_log( 'VIP Support: dropped a network administrator list change because a Support revocation is in progress.' );
			return $old_value;
		}

		// Mutations compare against the primary, never against the request's validated list.
		$rows = self::read_stored_super_admin_rows( $network_id );
		if ( is_wp_error( $rows ) ) {
			self::$failed_super_admin_reads[ $network_id ] = true;
			self::release_super_admin_write_lock( $network_id );
			return $old_value;
		}

		self::$validated_super_admin_rows[ $network_id ] = $rows;

		$guarded = $value;
		if ( is_array( $value ) ) {
			$guarded = self::without_restored_logins( $value, $network_id, $rows );
			$guarded = self::with_requested_changes( $guarded, $network_id, $rows );
		}

		// WordPress fires no post-write action for a write that changes nothing, so end the hold here.
		// Returning the old value makes WordPress skip the write as well: its own comparison would
		// otherwise issue an unlocked update from this request's stale copy of the list.
		if ( self::whole_list_write_changes_nothing( $guarded, $old_value, $rows ) ) {
			self::release_super_admin_write_lock( $network_id );
			return $old_value;
		}

		return $guarded;
	}

	/**
	 * Whether WordPress's write would change no stored row, which it reports as a failure that
	 * fires no post-write action: the value is unchanged, the update matches no row, or it would
	 * rewrite the row byte-identically.
	 */
	private static function whole_list_write_changes_nothing( $value, $old_value, array $rows ): bool {
		if ( $value === $old_value || maybe_serialize( $value ) === maybe_serialize( $old_value ) ) {
			return true;
		}

		if ( ! $rows ) {
			// WordPress inserts a row when the old value is false; otherwise its update matches nothing.
			return false !== $old_value;
		}

		$serialized = maybe_serialize( sanitize_option( 'site_admins', $value ) );
		foreach ( $rows as $row ) {
			if ( $row->meta_value !== $serialized ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Hold the network revocation lock across the whole-list write that follows.
	 *
	 * A lock this session already owns, from the revocation running it or from an earlier write
	 * whose end WordPress did not report, is reused without acquiring it again.
	 *
	 * @return bool Whether this session holds the lock for the write.
	 */
	private static function hold_super_admin_write_lock( int $network_id ): bool {
		global $wpdb;

		if ( isset( self::$held_super_admin_write_locks[ $network_id ] ) ) {
			return true;
		}

		$lock_name = self::super_admin_lock_name( $network_id );
		$state     = self::read_revocation_lock( $wpdb->prepare(
			"SELECT IF( IS_USED_LOCK(%s) = CONNECTION_ID(), 2, GET_LOCK(%s, %d) ), COUNT(*) FROM $wpdb->sitemeta WHERE 1 = 0",
			$lock_name,
			$lock_name,
			self::SUPER_ADMIN_WRITE_LOCK_TIMEOUT
		) );

		if ( '2' === (string) $state ) {
			return true;
		}

		if ( '1' !== (string) $state ) {
			return false;
		}

		self::$held_super_admin_write_locks[ $network_id ] = $lock_name;
		return true;
	}

	/** End the hold this request took for a whole-list write. Nothing happens for a lock its revocation owns. */
	private static function release_super_admin_write_lock( int $network_id ): void {
		global $wpdb;

		if ( ! isset( self::$held_super_admin_write_locks[ $network_id ] ) ) {
			return;
		}

		$lock_name = self::$held_super_admin_write_locks[ $network_id ];
		unset( self::$held_super_admin_write_locks[ $network_id ] );

		$released = self::read_revocation_lock( $wpdb->prepare(
			"SELECT IF( IS_USED_LOCK(%s) = CONNECTION_ID(), RELEASE_LOCK(%s), 0 ), COUNT(*) FROM $wpdb->sitemeta WHERE 1 = 0",
			$lock_name,
			$lock_name
		) );

		if ( '1' !== (string) $released ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Surface a write that ended without the lock it was validated under.
			error_log( 'VIP Support: lost the network administrator revocation lock during a whole-list write.' );
		}
	}

	/**
	 * Release every whole-list write lock this request still holds.
	 *
	 * Runs on shutdown, in case WordPress never persisted or skipped the write and so fired no
	 * post-write action.
	 */
	public static function release_super_admin_write_locks(): void {
		foreach ( array_keys( self::$held_super_admin_write_locks ) as $network_id ) {
			self::release_super_admin_write_lock( (int) $network_id );
		}
	}

	/**
	 * Drop logins that only a stale copy of the list could write back.
	 *
	 * WordPress writes the whole list from a copy it read earlier in the request. If a Support
	 * removal was confirmed in between, that copy would restore the removed login, which can
	 * outlive the deleted account. A login this request saw stored, that is no longer stored,
	 * is therefore removed unless WordPress was asked to grant it again after the removal.
	 * Every other change in the copy is kept.
	 *
	 * @param array $value      List to be written.
	 * @param int   $network_id Network ID.
	 * @param array $rows       Rows freshly read from the primary.
	 * @return array The list without restored logins.
	 */
	private static function without_restored_logins( array $value, int $network_id, array $rows ) {
		$restored = array_diff(
			$value,
			self::stored_super_admin_logins( $rows ),
			self::$requested_super_admin_grants[ $network_id ] ?? []
		);
		$restored = array_intersect( $restored, self::$seen_super_admin_logins[ $network_id ] ?? [] );

		if ( ! $restored ) {
			return $value;
		}

		return array_diff( $value, $restored );
	}

	/**
	 * Apply the grant and revocation requests pending for this network to the stored list.
	 *
	 * WordPress builds its list from a copy read before this write. Writing that copy would
	 * undo a change another request made since. A requested grant or revocation changes only
	 * the logins it names, so the list is the stored one plus and minus those, and the copy
	 * is dropped. A grant for a login whose Support removal is in progress is refused, so that
	 * the newer removal wins and the grant cannot outlive the account.
	 *
	 * @param array $value      List WordPress meant to write.
	 * @param int   $network_id Network ID.
	 * @param array $rows       Rows freshly read from the primary.
	 * @return array The list to write.
	 */
	private static function with_requested_changes( array $value, int $network_id, array $rows ): array {
		$grants      = self::$requested_super_admin_grants[ $network_id ] ?? [];
		$revocations = self::$requested_super_admin_revocations[ $network_id ] ?? [];
		if ( ! $grants && ! $revocations ) {
			return $value;
		}

		// WordPress grants from the first stored row, and the login 'admin' when none is stored.
		$list = $rows ? $rows[0]->admins : [ 'admin' ];
		foreach ( $grants as $login ) {
			if ( ! self::support_removal_is_pending( $login ) ) {
				$list[] = $login;
			}
		}

		return array_values( array_unique( array_diff( $list, $revocations ) ) );
	}

	/** Whether a Support removal has confirmed its revocation of this login and is still deleting the account. */
	private static function support_removal_is_pending( string $login ): bool {
		$user = get_user_by( 'login', $login );

		return $user && (bool) get_user_meta( $user->ID, self::SUPER_ADMIN_REMOVAL_META_KEY, true );
	}

	/**
	 * Every login the stored lists hold, as WordPress treats them.
	 *
	 * WordPress grants the login 'admin' when no list is stored.
	 */
	private static function stored_super_admin_logins( array $rows ): array {
		$stored = [];
		foreach ( $rows as $row ) {
			$stored = array_merge( $stored, $row->admins );
		}

		return $rows ? $stored : [ 'admin' ];
	}

	/**
	 * Record the grant WordPress was asked to make.
	 *
	 * WordPress decides from its next read of the list whether to write, so that read must
	 * not come from a copy validated before this request. The write itself is made only by
	 * the whole-list guard, from the stored list and the changes requested of it.
	 */
	public function action_grant_super_admin( $user_id ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}

		$network_id = get_current_network_id();
		self::forget_requested_revocations( [ $user->user_login ], $network_id );
		self::$requested_super_admin_grants[ $network_id ][] = $user->user_login;
		self::clear_validated_super_admin_rows( $network_id );
	}

	/**
	 * Record the revocation WordPress was asked to make, and end the login's stale-copy grant
	 * exemption: only a grant asked for after this can write the login back.
	 */
	public function action_revoke_super_admin( $user_id ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}

		$network_id = get_current_network_id();
		self::forget_super_admin_grants( [ $user->user_login ], $network_id );
		self::$requested_super_admin_revocations[ $network_id ][] = $user->user_login;
		self::clear_validated_super_admin_rows( $network_id );
	}

	/**
	 * The exemption ends with the removal, so a stale copy cannot lean on an earlier grant.
	 *
	 * WordPress fires this without checking whether the list changed. The list is therefore
	 * confirmed from `revoked_super_admin`.
	 */
	public function action_revoked_super_admin( $user_id ) {
		$user = get_userdata( $user_id );
		if ( $user ) {
			self::forget_super_admin_grants( [ $user->user_login ], get_current_network_id() );
		}
	}

	/**
	 * Confirm a grant that WordPress reported, unless its write already made it.
	 */
	public function action_granted_super_admin( $user_id ) {
		$user = get_userdata( $user_id );
		if ( $user ) {
			self::confirm_reported_change( $user->user_login, true, get_current_network_id() );
		}
	}

	/**
	 * Confirm a revocation that WordPress reported, unless its write already made it.
	 */
	public function action_revoked_super_admin_confirmed( $user_id ) {
		$user = get_userdata( $user_id );
		if ( $user ) {
			self::confirm_reported_change( $user->user_login, false, get_current_network_id() );
		}
	}

	/**
	 * Check a change WordPress reported against the primary, unless its write already made it.
	 *
	 * WordPress reports a grant or revocation without checking that it wrote the list. A write
	 * that was dropped, refused, or never issued is not replayed from here: a replay could
	 * store a grant that a Support removal has revoked since, and the list is left for whoever
	 * asked for the change to try again. The primary decides whether the change is stored, and
	 * anything else is reported. A Support removal's own revocation is left to the removal, which
	 * checks every stored row and reports its result itself.
	 */
	private static function confirm_reported_change( string $login, bool $granted, int $network_id ): void {
		// The request is forgotten either way: it is reported once, here.
		$pending = $granted
			? self::forget_super_admin_grants( [ $login ], $network_id )
			: self::forget_requested_revocations( [ $login ], $network_id );
		if ( ! $pending ) {
			return;
		}

		if ( ! $granted && self::support_removal_is_pending( $login ) ) {
			return;
		}

		$rows = self::read_stored_super_admin_rows( $network_id );
		if ( is_wp_error( $rows ) ) {
			$error = $rows;
		} elseif ( self::stored_super_admin_list_agrees( $rows, $login, $granted ) ) {
			return;
		} elseif ( $granted && self::support_removal_is_pending( $login ) ) {
			$error = new WP_Error( 'support-super-admin-write-unconfirmed', 'A Support removal of this login is in progress.' );
		} else {
			$error = new WP_Error( 'support-super-admin-write-unconfirmed', 'WordPress did not store the requested change.' );
		}

		self::report_super_admin_write_failure( $network_id, $error, $login, $granted );
	}

	/**
	 * Whether the stored rows reflect the reported grant or revocation.
	 *
	 * WordPress grants from the first stored row only, so a grant counts only there. A
	 * revocation must hold in every row: a login left in any of them can be written back by
	 * a later whole-list write that reads it.
	 */
	private static function stored_super_admin_list_agrees( array $rows, string $login, bool $granted ): bool {
		if ( $granted ) {
			// WordPress grants the login 'admin' when no row is stored.
			return in_array( $login, $rows ? $rows[0]->admins : [ 'admin' ], true );
		}

		return ! in_array( $login, self::stored_super_admin_logins( $rows ), true );
	}

	/**
	 * Surface a grant or revocation that WordPress reported but that is not stored.
	 *
	 * WordPress reports the change to its caller regardless, so the failure is logged and
	 * passed to `vip_support_super_admin_write_failed` for anyone who can act on it.
	 */
	private static function report_super_admin_write_failure( int $network_id, WP_Error $error, string $login, bool $granted ): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Surface a reported change that is not stored.
		error_log( sprintf( 'VIP Support: WordPress reported %s of "%s" for network %d, but it is not stored: %s', $granted ? 'the grant' : 'the revocation', $login, $network_id, $error->get_error_message() ) );

		// WordPress has already told its caller the change was made. The administrator who asked
		// for it gets a notice on the next screen they see, instead of one that shows success.
		$admin_id = get_current_user_id();
		if ( $admin_id ) {
			update_user_meta( $admin_id, self::SUPER_ADMIN_WRITE_FAILED_META_KEY, [
				'login'   => $login,
				'granted' => $granted,
			] );
		}

		do_action( 'vip_support_super_admin_write_failed', $network_id, $login, $granted, $error );
	}

	/**
	 * Forget the grant requests for these logins.
	 *
	 * @return bool Whether a grant of one of them was still pending.
	 */
	private static function forget_super_admin_grants( array $logins, int $network_id ): bool {
		$pending = self::$requested_super_admin_grants[ $network_id ] ?? [];
		if ( ! array_intersect( $logins, $pending ) ) {
			return false;
		}

		self::$requested_super_admin_grants[ $network_id ] = array_values( array_diff( $pending, $logins ) );
		return true;
	}

	/**
	 * Forget the revocation requests for these logins.
	 *
	 * @return bool Whether a revocation of one of them was still pending.
	 */
	private static function forget_requested_revocations( array $logins, int $network_id ): bool {
		$pending = self::$requested_super_admin_revocations[ $network_id ] ?? [];
		if ( ! array_intersect( $logins, $pending ) ) {
			return false;
		}

		self::$requested_super_admin_revocations[ $network_id ] = array_values( array_diff( $pending, $logins ) );
		return true;
	}

	/** The grant is stored from now on, so its exemption from the stale-copy check ends with the write. */
	public function action_site_admins_added( $option, $value, $network_id ) {
		self::finish_super_admin_write( $value, (int) $network_id );
	}

	public function action_site_admins_updated( $option, $value, $old_value, $network_id ) {
		self::finish_super_admin_write( $value, (int) $network_id );
	}

	public function action_site_admins_deleted( $option, $network_id ) {
		$network_id = (int) $network_id;
		self::clear_validated_super_admin_rows( $network_id );
		self::release_super_admin_write_lock( $network_id );
	}

	private static function finish_super_admin_write( $value, int $network_id ): void {
		if ( is_array( $value ) ) {
			// WordPress fires this only after storing the value, so the grants it holds are made.
			// Its stale-copy exemptions end with the write as well.
			self::forget_super_admin_grants( $value, $network_id );

			// A revocation it still lacks was refused, and stays pending for the completion report.
			self::$requested_super_admin_revocations[ $network_id ] = array_values( array_intersect(
				self::$requested_super_admin_revocations[ $network_id ] ?? [],
				$value
			) );
		}

		self::clear_validated_super_admin_rows( $network_id );
		self::release_super_admin_write_lock( $network_id );
	}

	/**
	 * Read all matching rows directly from the primary, bypassing lockout filters and cache.
	 *
	 * Remembers every login seen so that a later write can recognize a stale copy.
	 *
	 * @param int $network_id Current network ID.
	 * @return array|WP_Error Stored rows and their decoded lists, or a read error.
	 */
	private static function read_stored_super_admin_rows( int $network_id ) {
		global $wpdb;

		$rows = self::with_primary_reads( static function () use ( $wpdb, $network_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Do not authorize from a cached or replicated list.
			return $wpdb->get_results( $wpdb->prepare(
				"SELECT meta_id, meta_value FROM $wpdb->sitemeta WHERE site_id = %d AND meta_key = 'site_admins' ORDER BY meta_id",
				$network_id
			) );
		} );

		if ( $wpdb->last_error || ! is_array( $rows ) ) {
			return self::revocation_error( 'Could not read the stored network administrator lists.' );
		}

		foreach ( $rows as $row ) {
			$row->admins = maybe_unserialize( $row->meta_value );
			if ( ! is_array( $row->admins ) ) {
				return self::revocation_error( 'The stored network administrator list is invalid.' );
			}

			self::$seen_super_admin_logins[ $network_id ] = array_values( array_unique( array_merge(
				self::$seen_super_admin_logins[ $network_id ] ?? [],
				$row->admins
			) ) );
		}

		return $rows;
	}

	/**
	 * Persist the revocation only if the stored admin list has not changed.
	 *
	 * @param object $row Stored option row.
	 * @param array  $remaining Logins to keep.
	 * @param string $lock_name Writer-session lock required for the update.
	 * @return true|WP_Error Whether the update affected the expected row.
	 */
	private static function write_super_admin_revocation( object $row, array $remaining, string $lock_name ) {
		global $wpdb;

		// update_network_option() is blocked by lockout and cannot condition writes on the stored value.
		// Compare the original serialized bytes atomically so we don't overwrite concurrent admin changes.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A conditional write is required to preserve concurrent changes.
		$updated = $wpdb->query( $wpdb->prepare(
			"UPDATE $wpdb->sitemeta SET meta_value = %s WHERE meta_id = %d AND BINARY meta_value = %s AND IS_USED_LOCK(%s) = CONNECTION_ID()",
			maybe_serialize( $remaining ),
			$row->meta_id,
			$row->meta_value,
			$lock_name
		) );

		return 1 === $updated ? true : self::revocation_error( 'The stored list changed concurrently, the lock was lost, or the update failed.' );
	}

	/**
	 * Add a new support user for the given request
	 *
	 * Will delete an existing user with the same user_login as is to be created
	 *
	 * @param array $user_data Array of data to create user.
	 * @return int|WP_Error
	 */
	public static function add( $user_data ) {
		// A user with this email address may already exist, in which case
		// we should update that user record
		$user = get_user_by( 'email', $user_data['user_email'] );

		/** Include admin user functions to get access to wp_delete_user() */
		require_once ABSPATH . 'wp-admin/includes/user.php';

		// If the user already exists with a different login, change their email.
		// This is to avoid conflicts between the old user and new one we're creating.
		// We used to delete the users but that could lead to lost data.
		if ( false !== $user && $user_data['user_login'] !== $user->user_login ) {
			add_filter( 'send_password_change_email', '__return_false' );
			$updated_email_for_old_user = str_replace( '@', '+old@', $user->user_email );
			wp_update_user( [
				'ID'         => $user->ID,
				'user_email' => $updated_email_for_old_user,
			] );
			remove_filter( 'send_password_change_email', '__return_false' );

			// Force create new user if no existing user by login
			$user = false;
		}

		if ( false === $user ) {
			// Re-try to see if there is an existing user by login.
			$user = get_user_by( 'login', $user_data['user_login'] );
		}

		if ( false === $user ) {
			$user_id = wp_insert_user( $user_data );
		} else {
			$user_data['ID'] = $user->ID;
			add_filter( 'send_password_change_email', '__return_false' );
			$user_id = wp_update_user( $user_data );
			remove_filter( 'send_password_change_email', '__return_false' );
		}

		// It's possible the user update/insert will fail, we need to log this
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		remove_action( 'set_user_role', array( self::init(), 'action_set_user_role' ), 10 );
		$user = new WP_User( $user_id );
		add_action( 'set_user_role', array( self::init(), 'action_set_user_role' ), 10, 3 );

		self::init()->mark_user_email_verified( $user->ID, $user->user_email );
		$user->set_role( Role::VIP_SUPPORT_ROLE );

		update_user_meta( $user_id, self::VIP_SUPPORT_USER_META_KEY, time() );

		// The account may be one an earlier removal could not finish.
		delete_user_meta( $user_id, self::SUPER_ADMIN_REMOVAL_META_KEY );

		self::grant_super_admin_if_allowed( $user );

		return $user_id;
	}

	/**
	 * Remove a VIP Support user
	 *
	 * @param mixed $user_id User ID, login, or email. See `get_user_by()`.
	 * @param string $by What to search for user by. See `get_user_by()`.
	 * @return bool|WP_Error
	 */
	public static function remove( $user_id, $by = 'email' ) {
		// Let's find the user
		$user = get_user_by( $by, $user_id );

		if ( false === $user ) {
			return new WP_Error( 'invalid-user', 'User does not exist' );
		}

		// Never remove the machine user.
		if (
			( defined( 'WPCOM_VIP_MACHINE_USER_LOGIN' ) && \WPCOM_VIP_MACHINE_USER_LOGIN === $user->user_login ) ||
			( defined( 'WPCOM_VIP_MACHINE_USER_EMAIL' ) && \WPCOM_VIP_MACHINE_USER_EMAIL === $user->user_email )
		) {
			return new WP_Error( 'not-removing-machine-user', 'WPCOM VIP machine user cannot be removed!' );
		}

		// Check user is a VIP Support user,
		// and bail out if not
		$is_vip_support_user = self::has_vip_support_meta( $user->ID );
		if ( ! $is_vip_support_user ) {
			return new WP_Error( 'not-support-user', 'Specified user is not a support user' );
		}

		// From here until the account is gone, a grant of this login is refused: it would outlive
		// the account, since revocation has already been confirmed by then.
		update_user_meta( $user->ID, self::SUPER_ADMIN_REMOVAL_META_KEY, time() );

		// Do not release the login for reuse until network revocation is confirmed.
		$revoked = self::revoke_support_super_admin( $user );
		if ( is_wp_error( $revoked ) ) {
			// The account stays, so a later grant of its login is legitimate again.
			delete_user_meta( $user->ID, self::SUPER_ADMIN_REMOVAL_META_KEY );
			return $revoked;
		}

		foreach ( array_keys( get_blogs_of_user( $user->ID, true ) ) as $site_id ) {
			// Empty the capabilities instead of deleting them: they are the site membership
			// that deletion uses to find the user's posts.
			$user->for_site( $site_id );
			update_user_meta( $user->ID, $user->cap_key, array() );
		}

		WP_Session_Tokens::get_instance( $user->ID )->destroy_all();

		/** Include admin user functions to get access to wp_delete_user() */
		require_once ABSPATH . 'wp-admin/includes/user.php';

		if ( is_multisite() ) {
			$deleted = wpmu_delete_user( $user->ID );
		} else {
			$deleted = wp_delete_user( $user->ID, null );
		}

		// Deletion removes the marker with the account. A failed deletion leaves one to clear.
		if ( ! $deleted ) {
			delete_user_meta( $user->ID, self::SUPER_ADMIN_REMOVAL_META_KEY );
		}

		return $deleted;
	}

	/**
	 * Remove support users created more than a day ago
	 *
	 * @return array
	 */
	public static function remove_stale_support_users() {
		$support_users = get_users( array(
			// Search the whole network: on multisite, a support user may have no role on this site.
			'blog_id'    => 0,
			// Skip empty values: those users aren't support users.
			'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Same meta_key lookup as before, plus a value check.
				array(
					'key'     => self::VIP_SUPPORT_USER_META_KEY,
					'value'   => '',
					'compare' => '!=',
				),
			),
			'fields'     => [ 'ID', 'user_registered', 'user_email', 'user_login' ],
		) );

		$processed_ids = [];

		// Report the users removed.
		$removed = array();

		// Remove support user after 8 hours (about 1 shift).
		$threshold = strtotime( '-8 hours' );

		foreach ( $support_users as $user ) {
			if ( in_array( $user->ID, $processed_ids, true ) ) {
				continue;
			}

			$processed_ids[] = $user->ID;

			// Only remove expired users.
			$created = strtotime( $user->user_registered );
			if ( $created > $threshold ) {
				continue;
			}

			// A failure, e.g. from a plugin hook fired while deleting the user's posts,
			// must not stop the other users from being removed.
			$switched_depth = count( $GLOBALS['_wp_switched_stack'] ?? array() );
			try {
				$rm = self::remove( $user->ID, 'id' );
			} catch ( Throwable $e ) {
				$rm = new WP_Error( 'remove-failed', sprintf( '%s in %s:%d', $e->getMessage(), $e->getFile(), $e->getLine() ) );

				// On multisite, the failure can leave deletion switched to another site.
				for ( $depth = count( $GLOBALS['_wp_switched_stack'] ?? array() ); $depth > $switched_depth; $depth-- ) {
					restore_current_blog();
				}
			}

			$removed[] = array(
				'ID'      => $user->ID,
				'email'   => $user->user_email,
				'login'   => $user->user_login,
				'removed' => $rm,
			);
		}

		return $removed;
	}

	/**
	 * Remove stale users via cron
	 */
	public static function do_cron_cleanup() {
		// Every site schedules this event, but the cleanup covers the whole network, so run it once.
		if ( ! is_main_site() ) {
			return;
		}

		$stale = self::remove_stale_support_users();

		if ( ! empty( $stale ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, WordPress.PHP.DevelopmentFunctions.error_log_var_export
			error_log( "VIP Support user removals attempted: \n" . var_export( compact( 'stale' ), true ) );
		}
	}
}

// Skip the User initialization if WP_INSTALLING is defined.
// This prevents the User from being initialized during the installation process, which could lead to issues if
// the user is not yet fully set up or if the database is not ready for it.
if ( ! Context::is_installing() ) {
	User::init();
}
