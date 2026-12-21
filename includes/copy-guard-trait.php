<?php

namespace WPCOMSpecialProjects\CLI\Helper;

use phpseclib3\Net\SSH2;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

/**
 * Holds scheduled jobs and email on a clone from its first request until Safety Net has scrubbed it.
 *
 * A command using it implements `SignalableCommandInterface` and clones inside `run_with_copy_guard()`.
 */
trait CopyGuardTrait {
	// region FIELDS AND CONSTANTS

	/**
	 * The host of the source site and the clone, either `pressable` or `wpcom`.
	 *
	 * @var string
	 */
	private string $copy_guard_platform = 'pressable';

	/**
	 * The `id` and `url` of the site to clone.
	 *
	 * @var \stdClass|null
	 */
	private ?\stdClass $copy_guard_source = null;

	/**
	 * The guard that holds scheduled jobs and email on the clone, or null when the clone runs without one.
	 *
	 * @var \stdClass|null
	 */
	private ?\stdClass $copy_guard = null;

	/**
	 * Whether the guard may still be on the source site.
	 *
	 * @var bool
	 */
	private bool $copy_guard_on_source = false;

	/**
	 * Whether the guard was seen on the clone and not removed since.
	 *
	 * @var bool
	 */
	private bool $copy_guard_on_clone = false;

	/**
	 * Whether the run is over and only cleans up, which a signal must not cut short.
	 *
	 * @var bool
	 */
	private bool $cleaning_up = false;

	// endregion

	// region METHODS

	/**
	 * {@inheritDoc}
	 */
	public function getSubscribedSignals(): array { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		return \function_exists( 'pcntl_signal' ) ? array( \SIGINT, \SIGTERM, \SIGHUP ) : array();
	}

	/**
	 * {@inheritDoc}
	 */
	public function handleSignal( int $signal, int|false $previous_exit_code = 0 ): int|false { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		console_writeln( "\n<comment>Interrupted. Cleaning up, please wait...</comment>" );
		if ( $this->cleaning_up ) {
			return false;
		}

		return 128 + $signal;
	}

	// endregion

	// region HELPERS

	/**
	 * Runs a clone, and cleans up after it however it ends.
	 *
	 * @param   OutputInterface $output    The output object.
	 * @param   string          $platform  The host of the source site, either `pressable` or `wpcom`.
	 * @param   string          $site_id   The ID of the source site.
	 * @param   string          $site_url  The URL of the source site.
	 * @param   callable        $run_clone Receives, by reference, a variable to set to the clone's `id`, `url` and
	 *                                     `safety_net_confirmed` as soon as the clone exists. Returns the exit code.
	 *
	 * @return  integer
	 */
	private function run_with_copy_guard( OutputInterface $output, string $platform, string $site_id, string $site_url, callable $run_clone ): int {
		$created_site = null;
		$status       = Command::FAILURE;

		$this->copy_guard_platform  = $platform;
		$this->copy_guard_source    = (object) array(
			'id'  => $site_id,
			'url' => $site_url,
		);
		$this->copy_guard           = null;
		$this->copy_guard_on_source = false;
		$this->copy_guard_on_clone  = false;
		$this->cleaning_up          = false;

		$finished = false;
		$finish   = function () use ( $output, &$created_site, &$status, &$finished ): void {
			if ( $finished ) {
				return;
			}

			$this->cleaning_up = true;
			$this->remove_source_copy_guard( $output );
			$finished = true;
			if ( Command::SUCCESS !== $status && ! \is_null( $created_site ) ) {
				print_failed_clone_cleanup( $output, $this->copy_guard_platform, (string) $created_site->id, $created_site->url, $created_site->safety_net_confirmed );
				if ( $this->copy_guard_on_clone ) {
					$output->writeln( '<comment>Scheduled jobs and email are held on the clone for 24 hours after it was created. If you keep it, release them once Safety Net is active:</comment>' );
					$this->print_copy_guard_removal( $output, (string) $created_site->id, COPY_GUARD_PREFIX . '*.php' );
				} elseif ( ! $created_site->safety_net_confirmed ) {
					$output->writeln( '<error>⚠  Could not confirm that scheduled jobs and email are held on the clone. They can run with real customer data until Safety Net is active, so clean it up now.</error>' );
				}
			}
		};

		// A signal and a nested command that exits both skip the `finally` below.
		\register_shutdown_function( $finish );

		try {
			$status = $run_clone( $created_site );
		} finally {
			$finish();
		}

		return $status;
	}

	/**
	 * Writes the guard to the source site, so that the clone has it from its first request, or asks to go on without it.
	 *
	 * @param   InputInterface  $input  The input object.
	 * @param   OutputInterface $output The output object.
	 *
	 * @return  boolean  Whether to go on with the clone.
	 */
	private function add_copy_guard_or_confirm( InputInterface $input, OutputInterface $output ): bool {
		if ( $this->add_source_copy_guard( $output ) ) {
			return true;
		}

		$question = new ConfirmationQuestion( '<question>Do you want to clone without it? Scheduled jobs and email can then run on the clone with real customer data until Safety Net is installed. [y/N]</question> ', false );
		if ( true === $this->getHelper( 'question' )->ask( $input, $output, $question ) ) {
			return true;
		}

		$output->writeln( '<error>Nothing was created. Aborting!</error>' );
		return false;
	}

	/**
	 * Writes the guard to the source site.
	 *
	 * @param   OutputInterface $output The output object.
	 *
	 * @return  boolean  Whether the guard is in place.
	 */
	private function add_source_copy_guard( OutputInterface $output ): bool {
		$output->writeln( "<comment>Adding the copy guard to {$this->copy_guard_source->url}. It does nothing there and is removed once the clone exists.</comment>" );
		if ( 'wpcom' === $this->copy_guard_platform ) {
			$output->writeln( '<comment>This turns SSH access on there if it is off, and creates the SSH/SFTP user or resets its password. SSH access stays on afterwards.</comment>' );
		}

		$written = run_on_site_ssh(
			$this->copy_guard_platform,
			$this->copy_guard_source->id,
			function ( SSH2 $ssh_connection ): ?bool {
				$this->copy_guard ??= build_copy_guard( $ssh_connection );
				if ( \is_null( $this->copy_guard ) ) {
					return null;
				}

				$this->copy_guard_on_source = true;
				return write_copy_guard( $ssh_connection, $this->copy_guard, true );
			}
		);
		if ( true === $written ) {
			return true;
		}

		$output->writeln( "<error>Could not add the copy guard to {$this->copy_guard_source->url}.</error>" );
		if ( 'pressable' === $this->copy_guard_platform ) {
			$output->writeln( '<comment>If the site has no SFTP user for concierge@wordpress.com, add it as a collaborator in MyPressable and run the command again.</comment>' );
		}
		$this->remove_source_copy_guard( $output );
		$this->copy_guard = null;

		return false;
	}

	/**
	 * Removes the guard from the source site, or says how to when that fails. Does nothing once it is removed.
	 *
	 * @param   OutputInterface $output The output object.
	 *
	 * @return  void
	 */
	private function remove_source_copy_guard( OutputInterface $output ): void {
		if ( ! $this->copy_guard_on_source ) {
			return;
		}

		$output->writeln( "<comment>Removing the copy guard from {$this->copy_guard_source->url}...</comment>" );
		$removed                    = run_on_site_ssh( $this->copy_guard_platform, $this->copy_guard_source->id, fn( SSH2 $ssh_connection ) => delete_copy_guard( $ssh_connection, $this->copy_guard ) );
		$this->copy_guard_on_source = false;
		if ( true === $removed ) {
			return;
		}

		$output->writeln( "<error>⚠  Could not confirm that the copy guard is gone from {$this->copy_guard_source->url}. It does nothing there, but remove it:</error>" );
		$this->print_copy_guard_removal( $output, $this->copy_guard_source->id, $this->copy_guard->name );
	}

	/**
	 * Checks that the clone came with the guard, and writes it there if it did not.
	 *
	 * @param   string          $clone_id The ID of the clone.
	 * @param   OutputInterface $output   The output object.
	 *
	 * @return  void
	 */
	private function ensure_clone_copy_guard( string $clone_id, OutputInterface $output ): void {
		if ( \is_null( $this->copy_guard ) ) {
			return;
		}

		$copied = run_on_site_ssh( $this->copy_guard_platform, $clone_id, fn( SSH2 $ssh_connection ) => has_copy_guard( $ssh_connection, $this->copy_guard ) );
		if ( true === $copied ) {
			$this->copy_guard_on_clone = true;
			$output->writeln( '<fg=green;options=bold>The copy guard holds scheduled jobs and email on the clone.</>' );
			return;
		}

		$written = run_on_site_ssh( $this->copy_guard_platform, $clone_id, fn( SSH2 $ssh_connection ) => write_copy_guard( $ssh_connection, $this->copy_guard, false ) );

		$this->copy_guard_on_clone = true === $written;
		$output->writeln(
			true === $written
				? '<error>⚠  The clone came without the copy guard. It is in place now, but scheduled jobs and email may have run before that.</error>'
				: '<error>⚠  The clone came without the copy guard and it could not be added. Scheduled jobs and email may run until Safety Net is installed.</error>'
		);
	}

	/**
	 * Removes every guard from the clone, so that its scheduled jobs start.
	 *
	 * @param   string          $clone_id The ID of the clone.
	 * @param   OutputInterface $output   The output object.
	 *
	 * @return  void
	 */
	private function remove_clone_copy_guards( string $clone_id, OutputInterface $output ): void {
		$removed                   = run_on_site_ssh( $this->copy_guard_platform, $clone_id, static fn( SSH2 $ssh_connection ) => delete_copy_guard( $ssh_connection ) );
		$this->copy_guard_on_clone = false;
		if ( true === $removed ) {
			return;
		}

		$output->writeln( '<error>⚠  Could not confirm that the copy guard is gone from the clone. It holds scheduled jobs and email there for up to 24 hours. To release them now:</error>' );
		$this->print_copy_guard_removal( $output, $clone_id, COPY_GUARD_PREFIX . '*.php' );
	}

	/**
	 * Prints the commands that remove a guard by hand.
	 *
	 * @param   OutputInterface $output  The output object.
	 * @param   string          $site_id The site to remove it from.
	 * @param   string          $name    The file name or pattern.
	 *
	 * @return  void
	 */
	private function print_copy_guard_removal( OutputInterface $output, string $site_id, string $name ): void {
		if ( 'wpcom' === $this->copy_guard_platform ) {
			$output->writeln( "    team51 wpcom:run-site-wp-cli-command $site_id \"eval 'echo count( array_filter( array_map( \\\"unlink\\\", glob( WPMU_PLUGIN_DIR . \\\"/$name\\\" ) ) ) );'\"" );
			return;
		}

		$output->writeln( "    team51 pressable:open-site-shell $site_id" );
		$output->writeln( "    rm -vf {,/}htdocs/wp-content/mu-plugins/$name" );
	}

	/**
	 * Returns the clone's database table prefix.
	 *
	 * @param   string $clone_id The ID of the clone.
	 *
	 * @return  string|null Null when WP-CLI does not report one.
	 */
	private function get_table_prefix( string $clone_id ): ?string {
		return run_on_site_ssh(
			$this->copy_guard_platform,
			$clone_id,
			static function ( SSH2 $ssh_connection ): ?string {
				$root_path = get_ssh_site_root_path( $ssh_connection );
				$reply     = $ssh_connection->exec( "cd '$root_path' && echo \"PREFIX:$(wp db prefix 2>/dev/null | tail -n 1):\"" );
				return \is_string( $reply ) && 1 === \preg_match( '/PREFIX:(\w+):/', $reply, $matches ) ? $matches[1] : null;
			}
		);
	}

	/**
	 * Clears the record of an earlier scrub that the clone copied from its source site.
	 *
	 * @param   string          $clone_id     The ID of the clone.
	 * @param   string|null     $table_prefix The clone's database table prefix, if known.
	 * @param   OutputInterface $output       The output object.
	 *
	 * @return  boolean  Whether the clone is known to carry no such record.
	 */
	private function clear_copied_safety_net_state( string $clone_id, ?string $table_prefix, OutputInterface $output ): bool {
		$cleared = 0;
		$done    = \is_null( $table_prefix ) ? null : run_on_site_ssh(
			$this->copy_guard_platform,
			$clone_id,
			static function ( SSH2 $ssh_connection ) use ( $table_prefix, &$cleared ): true|null {
				return clear_copied_safety_net_state( $ssh_connection, $table_prefix, $cleared );
			}
		);
		if ( true !== $done ) {
			$output->writeln( '<error>Could not check the clone for the record of an earlier Safety Net scrub.</error>' );
			return false;
		}
		if ( 0 < $cleared ) {
			$output->writeln( '<comment>Cleared the record of an earlier Safety Net scrub copied from the source site, so the clone is scrubbed again.</comment>' );
		}

		return true;
	}

	// endregion
}
