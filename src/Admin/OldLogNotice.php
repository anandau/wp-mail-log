<?php
/**
 * The notice that links to the old-log screen (D36).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Admin;

use WPVibes\WPMailLog\Application\Migration\OldLogOverview;
use WPVibes\WPMailLog\Infrastructure\WordPress\LegacyTableRemover;

/**
 * Shown to `manage_options` users while the old table has rows that were not
 * copied (the cached D36 numbers), on the dashboard, the plugins screen and
 * the email log. Those screens only, because the numbers are recounted at
 * most once an hour and the first count can take a moment on a large log.
 * Each user can dismiss it for the current site (a per-site user option: on
 * a network each site has its own old log); the screen stays reachable from
 * the WP Mail Log menu.
 *
 * When a confirmed delete of the old log did not finish its clean-up, a
 * warning that cannot be dismissed asks to finish it instead (until then a
 * downgrade to v1.1.6 would not log).
 */
final class OldLogNotice {

	public const DISMISS_ACTION = 'wml_dismiss_old_log_notice';
	public const DISMISSED_META = 'wml_old_log_notice_dismissed';

	/**
	 * Screens that show the notice.
	 */
	private const SCREENS = array( 'dashboard', 'plugins', AdminPage::SCREEN );

	/**
	 * Creates the notice.
	 *
	 * @param OldLogOverview     $overview Old-log numbers.
	 * @param LegacyTableRemover $remover  Old-log delete, for an unfinished clean-up.
	 */
	public function __construct(
		private readonly OldLogOverview $overview,
		private readonly LegacyTableRemover $remover,
	) {}

	/**
	 * Hooks the notice and its dismiss handler.
	 */
	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'admin_post_' . self::DISMISS_ACTION, array( $this, 'dismiss' ) );
	}

	/**
	 * The notice, when it applies.
	 */
	public function render(): void {
		$screen = get_current_screen();
		if ( null === $screen || ! in_array( $screen->id, self::SCREENS, true ) || ! current_user_can( AdminPage::CAPABILITY ) ) {
			return;
		}
		$numbers = $this->overview->get( time() );
		if ( null === $numbers && $this->remover->cleanup_pending() ) {
			printf(
				'<div class="notice notice-warning wml-old-log-notice"><p>%1$s</p><p><a class="button button-primary" href="%2$s">%3$s</a></p></div>',
				esc_html__( 'WP Mail Log could not finish deleting the old table. Until this is finished, going back to version 1.1.6 would not log emails.', 'wpv-wml' ),
				esc_url( AdminPage::old_log_url() ),
				esc_html__( 'Finish deleting', 'wpv-wml' )
			);

			return;
		}
		if ( (bool) get_user_option( self::DISMISSED_META ) ) {
			return;
		}
		if ( null === $numbers || $numbers['not_copied'] < 1 ) {
			return;
		}
		printf(
			'<div class="notice notice-info wml-old-log-notice"><p>%1$s</p><p><a class="button button-primary" href="%2$s">%3$s</a> <a href="%4$s">%5$s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: %s: number of emails. */
					_n(
						'WP Mail Log 2.0 stores emails in a new database table. The old table from version 1.1.6 has %s email that is not in the new table yet. You can migrate it, download it, or delete the old table.',
						'WP Mail Log 2.0 stores emails in a new database table. The old table from version 1.1.6 has %s emails that are not in the new table yet. You can migrate them, download them, or delete the old table.',
						$numbers['not_copied'],
						'wpv-wml'
					),
					number_format_i18n( $numbers['not_copied'] )
				)
			),
			esc_url( AdminPage::old_log_url() ),
			esc_html__( 'Migrate the old table', 'wpv-wml' ),
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS_ACTION ), self::DISMISS_ACTION ) ),
			esc_html__( 'Dismiss', 'wpv-wml' )
		);
	}

	/**
	 * Hides the notice for the current user on the current site only: a user
	 * option is stored under this site's table prefix.
	 */
	public function remember_dismissal(): void {
		update_user_option( get_current_user_id(), self::DISMISSED_META, '1' );
	}

	/**
	 * Admin-post handler: remembers the dismissal for this user, then goes back.
	 */
	public function dismiss(): void {
		if ( ! current_user_can( AdminPage::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'wpv-wml' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::DISMISS_ACTION );
		$this->remember_dismissal();
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}
}
