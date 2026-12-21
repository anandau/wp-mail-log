<?php
/**
 * Composition of the primary email store (checkpoint 1C).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Bootstrap;

use wpdb;
use WPVibes\WPMailLog\Application\Capture\CaptureTag;
use WPVibes\WPMailLog\Application\Capture\EmailCaptureService;
use WPVibes\WPMailLog\Application\Capture\EmailRecordBuilder;
use WPVibes\WPMailLog\Application\Capture\MailEventObserver;
use WPVibes\WPMailLog\Application\Capture\OmissionRecorder;
use WPVibes\WPMailLog\Application\Capture\RequestContext;
use WPVibes\WPMailLog\Infrastructure\WordPress\EmailRepository;
use WPVibes\WPMailLog\Infrastructure\WordPress\FailureStore;
use WPVibes\WPMailLog\Infrastructure\WordPress\OptionOmissionRecorder;
use WPVibes\WPMailLog\Infrastructure\WordPress\ReplayStore;
use WPVibes\WPMailLog\Infrastructure\WordPress\SettingsStore;
use WPVibes\WPMailLog\Infrastructure\WordPress\SourceResolver;
use WPVibes\WPMailLog\Infrastructure\WordPress\StoreMaintenance;
use WPVibes\WPMailLog\Infrastructure\WordPress\StoreProvisioner;

/**
 * Builds and registers capture, failure observation and store maintenance.
 *
 * Built by Plugin, which wp-mail-log.php loads (1F cutover).
 */
final class StoreRuntime {

	/**
	 * Table provisioning and readiness.
	 *
	 * @var StoreProvisioner
	 */
	public readonly StoreProvisioner $provisioner;

	/**
	 * Request ID and call numbers.
	 *
	 * @var RequestContext
	 */
	public readonly RequestContext $request;

	/**
	 * Email table.
	 *
	 * @var EmailRepository
	 */
	public readonly EmailRepository $emails;

	/**
	 * Failure table.
	 *
	 * @var FailureStore
	 */
	public readonly FailureStore $failures;

	/**
	 * Counts of emails not logged.
	 *
	 * @var OmissionRecorder
	 */
	public readonly OmissionRecorder $omissions;

	/**
	 * Capture of wp_mail() calls.
	 *
	 * @var EmailCaptureService
	 */
	public readonly EmailCaptureService $capture;

	/**
	 * One-shot origin for the next captured email (test email, D57).
	 *
	 * @var CaptureTag
	 */
	public readonly CaptureTag $tag;

	/**
	 * Outcome and failure listener.
	 *
	 * @var MailEventObserver
	 */
	public readonly MailEventObserver $observer;

	/**
	 * Provisioning triggers and the hourly run.
	 *
	 * @var StoreMaintenance
	 */
	public readonly StoreMaintenance $maintenance;

	/**
	 * Builds the runtime.
	 *
	 * @param wpdb                  $db         Connection.
	 * @param string                $plugin_dir This plugin's directory, excluded from source attribution.
	 * @param RequestContext|null   $request    Request context (tests).
	 * @param OmissionRecorder|null $omissions  Omission counter (tests).
	 */
	public function __construct( wpdb $db, string $plugin_dir, ?RequestContext $request = null, ?OmissionRecorder $omissions = null ) {
		$this->provisioner = new StoreProvisioner( $db );
		$this->request     = $request ?? new RequestContext();
		$this->emails      = new EmailRepository( $db );
		$this->failures    = new FailureStore( $db );
		$this->omissions   = $omissions ?? new OptionOmissionRecorder();
		$this->tag         = new CaptureTag();
		$this->capture     = new EmailCaptureService(
			new EmailRecordBuilder(),
			$this->emails,
			$this->provisioner,
			$this->request,
			SourceResolver::for_wordpress( $plugin_dir ),
			$this->omissions,
			$this->tag,
			new SettingsStore( $db )
		);
		$this->observer    = new MailEventObserver( $this->request, $this->failures, $this->provisioner );
		$this->maintenance = new StoreMaintenance( $this->provisioner, $this->failures, new ReplayStore( $db ) );
	}

	/**
	 * Registers every hook.
	 */
	public function register(): void {
		add_filter( 'wp_mail', array( $this->capture, 'on_wp_mail' ), EmailCaptureService::PRIORITY );
		$this->observer->register();
		$this->maintenance->register();
	}

	/**
	 * Removes every hook (tests).
	 */
	public function unregister(): void {
		remove_filter( 'wp_mail', array( $this->capture, 'on_wp_mail' ), EmailCaptureService::PRIORITY );
		remove_filter( 'pre_wp_mail', array( $this->observer, 'on_pre_wp_mail' ), PHP_INT_MAX );
		remove_action( 'wp_mail_succeeded', array( $this->observer, 'on_succeeded' ), PHP_INT_MIN );
		remove_action( 'wp_mail_failed', array( $this->observer, 'on_failed' ), PHP_INT_MIN );
		remove_action( 'init', array( $this->maintenance, 'provision_if_needed' ), 1 );
		remove_action( 'admin_init', array( $this->maintenance, 'provision_if_needed' ) );
		remove_action( StoreMaintenance::CRON_HOOK, array( $this->maintenance, 'run' ) );
	}
}
