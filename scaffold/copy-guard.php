<?php
/**
 * This file holds scheduled jobs and email on a copy of a site until Safety Net has scrubbed the copy.
 *
 * The CLI writes it to the source site right before cloning, so that it is part of the copy, and deletes it from
 * the source once the copy exists. It does nothing on the source site, whose site ID it carries.
 *
 * @since       1.0.0
 * @version     1.0.0
 * @author      WordPress.com Special Projects
 * @license     GPL-3.0-or-later
 * @package     WPCOMSpecialProjects\CLI
 *
 * @noinspection    ALL
 *
 * @wordpress-plugin
 * Plugin Name: Copy Guard
 * Description: Holds scheduled jobs and email on a copy of this site. Does nothing on the site it was written to. Safe to delete there.
 * Version:     1.0.0
 */

( static function ( string $source_id, int $expires ): void {
	$site_id = defined( 'ATOMIC_SITE_ID' ) ? (string) constant( 'ATOMIC_SITE_ID' ) : (string) getenv( 'ATOMIC_SITE_ID' );
	if ( '' === $site_id || $source_id === $site_id || time() > $expires ) {
		return;
	}

	// A plugin that replaces wp_mail() usually checks for it first, and its version would skip the filter below.
	if ( ! function_exists( 'wp_mail' ) ) {
		function wp_mail( ...$args ) { // phpcs:ignore
			return false;
		}
	}
	add_filter( 'pre_wp_mail', '__return_false', PHP_INT_MAX );

	// Jobs are kept from starting rather than unhooked: a job that runs without its callback counts as done.
	add_filter( 'pre_get_ready_cron_jobs', '__return_empty_array', PHP_INT_MAX );
	add_filter( 'action_scheduler_queue_runner_concurrent_batches', '__return_zero', PHP_INT_MAX );

	$stop = static function (): void {
		$message = 'Copy guard: scheduled jobs are held on this copy. The job was not started and is still scheduled.';
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::error( $message );
		}
		wp_die( esc_html( $message ), '', array( 'response' => 503 ) );
	};

	add_action( 'action_scheduler_before_execute', $stop, PHP_INT_MIN );
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		foreach ( array( 'cron event run', 'action-scheduler run', 'action-scheduler action run' ) as $command ) {
			WP_CLI::add_hook( "before_invoke:$command", $stop );
		}
	}
} )( '{{SOURCE_SITE_ID}}', (int) '{{EXPIRES}}' );
