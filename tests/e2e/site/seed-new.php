<?php
/**
 * Seeds new emails through wp_mail() on the candidate runtime (wp eval-file).
 * Synthetic example.test data only. No strict_types: eval-file runs it
 * after its own code.
 *
 * @package WPVibes\WPMailLog
 */

$uploads = wp_get_upload_dir();
$report  = $uploads['basedir'] . '/wml-e2e/report.pdf';
wp_mkdir_p( dirname( $report ) );
file_put_contents( $report, "%PDF-1.4\n% synthetic\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable site fixture.

$sent = array(
	wp_mail( array( 'alice@example.test', 'bob@example.test' ), 'Plain notice', "Hello,\nthis is a plain text notice." ),
	wp_mail(
		'reader@example.test',
		'HTML newsletter',
		'<h1>Newsletter</h1><p>Newsletter body</p><script>document.body.insertAdjacentText("beforeend", "SCRIPT RAN");</script><img src="https://example.test/pixel.png" alt="">',
		array( 'Content-Type: text/html; charset=UTF-8', 'Cc: carol@example.test' )
	),
	wp_mail( 'finance@example.test', 'Monthly report', 'The report is attached.', array(), array( $report ) ),
);

if ( array( true, true, true ) !== $sent ) {
	WP_CLI::error( 'Seeding failed.' );
}
WP_CLI::success( 'Seeded 3 new emails.' );
