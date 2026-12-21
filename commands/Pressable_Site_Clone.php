<?php

namespace WPCOMSpecialProjects\CLI\Command;

use phpseclib3\Net\SSH2;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Question\Question;
use WPCOMSpecialProjects\CLI\Helper\AutocompleteTrait;

/**
 * Creates a development clone of an existing Pressable site.
 */
#[AsCommand( name: 'pressable:clone-site', aliases: array( 'pressable:create-development-site' ) )]
final class Pressable_Site_Clone extends Command implements SignalableCommandInterface {
	use AutocompleteTrait;

	// region FIELDS AND CONSTANTS

	/**
	 * The site to clone.
	 *
	 * @var \stdClass|null
	 */
	private ?\stdClass $site = null;

	/**
	 * The root name of the site to clone.
	 *
	 * @var string|null
	 */
	private ?string $site_root_name = null;

	/**
	 * The DeployHQ project for the given site.
	 *
	 * @var \stdClass|null
	 */
	private ?\stdClass $deployhq_project = null;

	/**
	 * The DeployHQ project server for the given site.
	 *
	 * @var \stdClass|null
	 */
	private ?\stdClass $site_deployhq_project_server = null;

	/**
	 * The GitHub repository the given site deploys from.
	 *
	 * @var \stdClass|null
	 */
	private ?\stdClass $gh_repository = null;

	/**
	 * The branch the given site deploys through Pressable's GitHub integration, or null when it does not deploy through it.
	 *
	 * @var string|null
	 */
	private ?string $source_git_branch = null;

	/**
	 * The GitHub branch to deploy to the site from.
	 *
	 * @var string|null
	 */
	private ?string $gh_repo_branch = null;

	/**
	 * The suffix to append to the site name.
	 *
	 * @var string|null
	 */
	private ?string $label = null;

	/**
	 * The datacenter to create the site in.
	 *
	 * @var string|null
	 */
	private ?string $datacenter = null;

	/**
	 * Whether to skip the installation of SafetyNet as a mu-plugin.
	 *
	 * @var bool|null
	 */
	private ?bool $skip_safety_net = null;

	/**
	 * Whether to keep the source site's users, orders and subscriptions on the clone.
	 *
	 * @var bool|null
	 */
	private ?bool $keep_data = null;

	/**
	 * The YYYY-MM-DD date after which Safety Net deletes the kept data.
	 *
	 * @var string|null
	 */
	private ?string $keep_until = null;

	/**
	 * Whether to clone without looking for the site's GitHub repository or connecting the clone to it.
	 *
	 * @var bool|null
	 */
	private ?bool $skip_repository = null;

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

	// region INHERITED METHODS

	/**
	 * {@inheritDoc}
	 */
	protected function configure(): void {
		$this->setDescription( 'Creates a development clone of an existing Pressable site.' )
			->setHelp( 'Use this command to create a development clone of an existing Pressable site. The clone deploys the way the site does: a site that deploys through Pressable\'s GitHub integration gets a clone connected to the branch, which is created from the site\'s branch when missing; a site that deploys through DeployHQ gets a clone with a DeployHQ server. While the clone is created, a small mu-plugin is added to the site and removed again: it does nothing there, and holds scheduled jobs and email on the clone until Safety Net has scrubbed it.' );

		$this->addArgument( 'site', InputArgument::REQUIRED, 'The site to clone.' )
			->addArgument( 'label', InputArgument::OPTIONAL, 'The suffix to append to the site name. Defaults to `development`.' )
			->addOption( 'datacenter', null, InputOption::VALUE_REQUIRED, 'The datacenter to clone the site in. Defaults to the datacenter of the given site.' )
			->addOption( 'branch', null, InputOption::VALUE_REQUIRED, 'The branch to deploy to the site from. Defaults to `develop`.' )
			->addOption( 'skip-repository', null, InputOption::VALUE_NONE, "Clone without looking for the site's GitHub repository or connecting the clone to it, and without asking about it." );

		$this->addOption( 'skip-safety-net', null, InputOption::VALUE_NONE, 'Skip the installation of SafetyNet as a mu-plugin.' )
			->addOption( 'keep-data', null, InputOption::VALUE_NONE, "Keep the source site's users, orders and subscriptions on the clone (sets SAFETY_NET_DELETE_DATA to false). Safety Net still scrubs credentials, deactivates risky plugins, blocks emails and blocks logins of copied customer accounts." )
			->addOption( 'keep-until', null, InputOption::VALUE_REQUIRED, 'With --keep-data: delete the kept data on the first page load after this date, YYYY-MM-DD (sets SAFETY_NET_KEEP_UNTIL). Without it, the data is kept until SAFETY_NET_DELETE_DATA is removed.' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @throws  \InvalidArgumentException If --keep-data or --keep-until is used in a combination that cannot work.
	 */
	protected function initialize( InputInterface $input, OutputInterface $output ): void {
		$this->site = get_pressable_site_input( $input, fn() => $this->prompt_site_input( $input, $output ) );
		$input->setArgument( 'site', $this->site );

		$this->site_root_name = get_pressable_site_root_name( $this->site->id );
		if ( \is_null( $this->site_root_name ) ) {
			$output->writeln( '<error>Failed to get the root name of the site.</error>' );

			$site_root_name = \str_replace( '-production', '', $this->site->name );

			$question = new ConfirmationQuestion( "<question>Do you want to continue with the root name `$site_root_name`? [y/N]</question> ", false );
			if ( true !== $this->getHelper( 'question' )->ask( $input, $output, $question ) ) {
				$output->writeln( '<comment>Command aborted by user.</comment>' );
				exit( 1 );
			}

			$this->site_root_name = $site_root_name;
		}

		$this->skip_repository = get_bool_input( $input, 'skip-repository' );
		$input->setOption( 'skip-repository', $this->skip_repository );
		if ( $this->skip_repository && ! \is_null( $input->getOption( 'branch' ) ) ) {
			throw new \InvalidArgumentException( '--branch needs the repository, which --skip-repository leaves out.' );
		}

		// Without a terminal to answer them, the questions below about a missing project or repository would
		// abort the clone, so a caller that does not need the repository skips them altogether.
		$source_git = $this->skip_repository ? null : get_pressable_site_git_config( $this->site->id );
		$git_unread = ! $this->skip_repository && \is_null( $source_git ) && 422 !== \API_Helper::$last_http_code;
		if ( $this->skip_repository ) {
			$output->writeln( '<comment>Cloning without the GitHub repository.</comment>' );
		} elseif ( ! empty( $source_git->connected ) ) {
			$this->find_git_repository( $input, $output, $source_git );
		} elseif ( $git_unread ) {
			$output->writeln( '<error>Failed to read the site\'s GitHub integration settings.</error>' );
			$this->confirm_without_repository( $input, $output );
		} else {
			if ( \is_null( $source_git ) ) {
				$output->writeln( '<comment>The 422 above means Pressable has not enrolled the site in its GitHub integration, so its DeployHQ project is looked up instead.</comment>' );
			}
			$this->find_deployhq_repository( $input, $output );
		}

		$this->label = slugify( get_string_input( $input, 'label', fn() => $this->prompt_label_input( $input, $output ) ) );
		$input->setArgument( 'label', $this->label );

		$this->datacenter = get_enum_input( $input, 'datacenter', array_keys( get_pressable_datacenters() ), fn() => $this->prompt_datacenter_input( $input, $output ), $this->site->datacenterCode );
		$input->setOption( 'datacenter', $this->datacenter );

		$this->skip_safety_net = get_bool_input( $input, 'skip-safety-net' );
		$input->setOption( 'skip-safety-net', $this->skip_safety_net );

		$this->keep_data = get_bool_input( $input, 'keep-data' );
		$input->setOption( 'keep-data', $this->keep_data );

		// Not maybe_get_string_input(): it reads '' and '0' as no date, which would keep the data with no expiry.
		$keep_until       = $input->getOption( 'keep-until' );
		$this->keep_until = \is_null( $keep_until ) ? null : (string) $keep_until;
		$input->setOption( 'keep-until', $this->keep_until );

		if ( ! \is_null( $this->keep_until ) && ! $this->keep_data ) {
			throw new \InvalidArgumentException( '--keep-until only works together with --keep-data.' );
		}
		if ( $this->keep_data && $this->skip_safety_net ) {
			throw new \InvalidArgumentException( '--keep-data needs Safety Net, which --skip-safety-net does not install.' );
		}

		// Safety Net deletes the kept data on the first load after this day, counted in UTC, so a past date would
		// have it delete the data on the clone's very first request instead of keeping it.
		if ( ! \is_null( $this->keep_until ) ) {
			validate_date_format( $this->keep_until, 'Y-m-d' );
			if ( $this->keep_until < \gmdate( 'Y-m-d' ) ) {
				throw new \InvalidArgumentException( 'The --keep-until date is in the past.' );
			}
		}
	}

	/**
	 * {@inheritDoc}
	 */
	protected function interact( InputInterface $input, OutputInterface $output ): void {
		$repo_query = $this->gh_repo_branch ? "and connect it to the branch `$this->gh_repo_branch` of {$this->gh_repository->full_name}" : 'without connecting it to a GitHub repository';
		$question   = new ConfirmationQuestion( "<question>Are you sure you want to create a development clone with the suffix `$this->label` of the Pressable site {$this->site->displayName} (ID {$this->site->id}, URL {$this->site->url}) in the $this->datacenter datacenter $repo_query? [y/N]</question> ", false );
		if ( true !== $this->getHelper( 'question' )->ask( $input, $output, $question ) ) {
			$output->writeln( '<comment>Command aborted by user.</comment>' );
			exit( 2 );
		}

		if ( $this->skip_safety_net ) {
			$question = new ConfirmationQuestion( '<question>Are you sure you want to <fg=red;options=bold>skip the installation of SafetyNet</>? [y/N]</question> ', false );
			if ( true !== $this->getHelper( 'question' )->ask( $input, $output, $question ) ) {
				$output->writeln( '<comment>Command aborted by user.</comment>' );
				exit( 2 );
			}
		}

		if ( $this->keep_data ) {
			$question = new ConfirmationQuestion( "<question>Are you sure you want to <fg=red;options=bold>keep the real users, orders and subscriptions</> of the source site on the clone ({$this->get_keep_data_duration()})? [y/N]</question> ", false );
			if ( true !== $this->getHelper( 'question' )->ask( $input, $output, $question ) ) {
				$output->writeln( '<comment>Command aborted by user.</comment>' );
				exit( 2 );
			}
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function getSubscribedSignals(): array {
		return \extension_loaded( 'pcntl' ) ? array( \SIGINT, \SIGTERM, \SIGHUP ) : array();
	}

	/**
	 * {@inheritDoc}
	 */
	public function handleSignal( int $signal, int|false $previous_exit_code = 0 ): int|false {
		console_writeln( "\n<comment>Interrupted. Cleaning up, please wait...</comment>" );
		if ( $this->cleaning_up ) {
			return false;
		}

		return 128 + $signal;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @noinspection PhpUnhandledExceptionInspection
	 */
	protected function execute( InputInterface $input, OutputInterface $output ): int {
		$created_site = null;
		$status       = Command::FAILURE;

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
				print_failed_clone_cleanup( $output, 'pressable', (string) $created_site->id, $created_site->url, $created_site->safety_net_confirmed );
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
			$status = $this->run_clone( $input, $output, $created_site );
		} finally {
			$finish();
		}

		return $status;
	}

	/**
	 * Runs the clone.
	 *
	 * @param   InputInterface  $input         The input object.
	 * @param   OutputInterface $output        The output object.
	 * @param   \stdClass|null  $created_site  Set to the clone's ID, URL and Safety Net state as soon as the clone exists.
	 *
	 * @return  integer
	 */
	private function run_clone( InputInterface $input, OutputInterface $output, ?\stdClass &$created_site ): int {
		if ( empty( list_1password_vaults() ) ) {
			$output->writeln( '<error>The 1Password CLI is not signed in or not responding, and the clone needs it to store its concierge password. Sign in with `op signin` and run the command again. Aborting!</error>' );
			return Command::FAILURE;
		}

		if ( $this->gh_repo_branch && \is_null( $this->deployhq_project ) && ! ensure_github_repository_readable( $this->gh_repository, $this, $input, $output ) ) {
			$output->writeln( '<error>Connecting the clone needs the repository, so nothing was created. Aborting!</error>' );
			return Command::FAILURE;
		}

		$repo_text = $this->gh_repo_branch ? "and connect it to the branch `$this->gh_repo_branch` of {$this->gh_repository->full_name}" : 'without connecting it to a GitHub repository';
		$output->writeln( "<fg=magenta;options=bold>Creating a development clone with the suffix `$this->label` of the Pressable site {$this->site->displayName} (ID {$this->site->id}, URL {$this->site->url}) in the $this->datacenter datacenter $repo_text.</>" );

		if ( ! $this->skip_safety_net && ! $this->add_source_copy_guard( $output ) ) {
			$question = new ConfirmationQuestion( '<question>Do you want to clone without it? Scheduled jobs and email can then run on the clone with real customer data until Safety Net is installed. [y/N]</question> ', false );
			if ( true !== $this->getHelper( 'question' )->ask( $input, $output, $question ) ) {
				$output->writeln( '<error>Nothing was created. Aborting!</error>' );
				return Command::FAILURE;
			}
		}

		// Create the site and wait for it to be deployed+cloned.
		$site_clone = create_pressable_site_clone( $this->site->id, "$this->site_root_name-$this->label", $this->datacenter );
		if ( \is_null( $site_clone ) ) {
			$output->writeln( '<error>Failed to clone the site. Aborting!</error>' );
			return Command::FAILURE;
		}

		$created_site = (object) array(
			'id'                   => $site_clone->id,
			'url'                  => (string) ( $site_clone->url ?? '' ),
			'safety_net_confirmed' => false,
		);

		$site_clone = wait_on_pressable_site_state( $site_clone->id, 'deploying', $output );
		if ( \is_null( $site_clone ) ) {
			$output->writeln( '<error>Failed to check on site deployment status.</error>' );
			return Command::FAILURE;
		}

		$site_clone = wait_on_pressable_site_state( $site_clone->id, 'cloning', $output );
		if ( \is_null( $site_clone ) ) {
			$output->writeln( '<error>Failed to check on site deployment status.</error>' );
			return Command::FAILURE;
		}

		$created_site->url = (string) ( $site_clone->url ?? $created_site->url );

		$this->remove_source_copy_guard( $output );

		// A clone does not always inherit the concierge collaborator, and without it every SSH and SFTP
		// connection below fails with `SFTP user not found.`
		if ( ! \Pressable_Connection_Helper::ensure_sftp_user( $site_clone->id ) ) {
			$output->writeln( "<error>No usable SFTP user for $site_clone->url yet. Still waiting for one; the steps below that need SSH will fail if it does not appear.</error>" );
		}

		// The wait keeps its full budget even after that warning. A failure to confirm the SFTP user does not
		// mean one will never appear - Pressable provisions them asynchronously, and the wait re-queries every
		// pass - so cutting it short here would strand a clone that was moments from being reachable, holding
		// unscrubbed production data. The reason is already on screen; the budget is the safety margin.
		wait_on_pressable_site_ssh( $site_clone->id, $output )?->disconnect();
		$this->ensure_clone_copy_guard( $site_clone, $output );

		// Must run before anything loads WordPress on the clone - the password rotation's WP-CLI fallback below
		// does - because Safety Net's first run there decides whether the data is kept or deleted.
		$keep_data_applied = configure_safety_net_keep_data(
			static function ( string $command ) use ( $site_clone ): string {
				// An empty reply fails the keep request closed, where a thrown site lookup would skip the cleanup.
				try {
					run_pressable_site_wp_cli_command( $site_clone->id, $command, true );
				} catch ( \Throwable ) {
					return '';
				}
				return (string) ( $GLOBALS['wp_cli_output'] ?? '' );
			},
			$this->keep_data,
			$this->keep_until,
			$output
		);

		run_pressable_site_wp_cli_command( $site_clone->id, 'config set WP_ENVIRONMENT_TYPE development --type=constant' );

		// This constant is what makes Safety Net treat the clone as non-production and scrub it, so its
		// outcome is read from the reply - the runner's exit code only covers the connection - and named in
		// the final banner if it failed.
		$environment_output = (string) ( $GLOBALS['wp_cli_output'] ?? '' );
		$environment_set    = ! is_wp_cli_error_output( $environment_output ) && is_wp_cli_success_output( $environment_output );

		$table_prefix  = $this->get_table_prefix( $site_clone );
		$state_cleared = true;

		if ( $this->skip_safety_net ) {
			$output->writeln( '<comment>Skipping the installation of SafetyNet as a mu-plugin.</comment>' );
		} else {
			$state_cleared = $this->clear_copied_safety_net_state( $site_clone, $table_prefix, $output );

			// The host can close a connection left idle since the SSH wait, so each attempt opens its own.
			install_safety_net_with_retries( static fn() => \Pressable_Connection_Helper::get_ssh_connection( (string) $site_clone->id ), $output );
		}

		$rotate_status = run_app_command_safely(
			Pressable_Site_WP_User_Password_Rotate::getDefaultName(),
			array(
				'site'   => $site_clone->id,
				'--user' => 'concierge@wordpress.com',
			)
		);

		$connect_problem = null;
		if ( ! \is_null( $this->deployhq_project ) ) {
			$server = create_deployhq_project_server_for_pressable_site(
				$site_clone,
				$this->deployhq_project,
				'Development' . ( 'development' !== $this->label ? "-$this->label" : '' ),
				$this->gh_repo_branch,
				$this->site_deployhq_project_server->branch,
			);
			if ( \is_null( $server ) ) {
				$connect_problem = "Creating the DeployHQ server on the project {$this->deployhq_project->permalink} failed, as reported above.";
			}
		} elseif ( ! \is_null( $this->source_git_branch ) ) {
			$connect_problem = $this->connect_clone( $site_clone, $output );
		}

		// Done last because it seems to cause issues sometimes with the connection breaking off.
		// The bare source domain also matches admin emails, so the users tables are skipped by name: escapeshellcmd breaks a `*` glob.
		$skip_users = \is_null( $table_prefix ) ? '' : " --skip-tables={$table_prefix}users,{$table_prefix}usermeta";
		run_pressable_site_wp_cli_command( $site_clone->id, "search-replace {$this->site->url} $site_clone->url$skip_users" );
		run_pressable_site_wp_cli_command( $site_clone->id, 'cache flush' );

		if ( \is_null( $table_prefix ) ) {
			$output->writeln( '<error>════════════════════════════════════════════════════════════════</error>' );
			$output->writeln( "<error>⚠  Could not read the clone's table prefix, so the search-replace also changed the users tables.</error>" );
			$output->writeln( "<error>    Admin emails on {$this->site->url} now end in $site_clone->url. To put them back, read the prefix, then replace in those two tables only:</error>" );
			$output->writeln( "<error>    team51 pressable:run-site-wp-cli-command \"db prefix\" $site_clone->id</error>" );
			$output->writeln( "<error>    team51 pressable:run-site-wp-cli-command \"search-replace $site_clone->url {$this->site->url} <prefix>users <prefix>usermeta\" $site_clone->id</error>" );
			$output->writeln( '<error>════════════════════════════════════════════════════════════════</error>' );
		}

		if ( Command::SUCCESS !== $rotate_status ) {
			$output->writeln( '<error>════════════════════════════════════════════════════════════════</error>' );
			$output->writeln( '<error>⚠  The WP user password rotation did not complete cleanly.</error>' );
			$output->writeln( '<error>    See the warning above for the password to record or the rotation to retry.</error>' );
			$output->writeln( '<error>════════════════════════════════════════════════════════════════</error>' );
		}

		if ( ! \is_null( $connect_problem ) ) {
			$output->writeln( '<error>════════════════════════════════════════════════════════════════</error>' );
			$output->writeln( "<error>⚠  The clone was created, but connecting it to `$this->gh_repo_branch` of {$this->gh_repository->full_name} did not complete.</error>" );
			$output->writeln( "<error>    $connect_problem</error>" );
			$output->writeln( '<error>════════════════════════════════════════════════════════════════</error>' );
		}

		// Asking the clone itself is only meaningful once it answers on its own URL, which the search-replace
		// above is what makes true. The file check only proves the files are present; this endpoint is the
		// authoritative signal that Safety Net actually booted and scrubbed, so it decides the final verdict
		// on every run - not just when the files were missing.
		$expect_kept_data     = $this->keep_data && $keep_data_applied;
		$safety_net_problem   = null;
		$safety_net_installed = $this->skip_safety_net ? true : is_safety_net_confirmed_via_http(
			$site_clone->url,
			$output,
			expect_kept_data: $expect_kept_data,
			expect_keep_until: $this->keep_until,
			problem: $safety_net_problem
		);

		// With an old record of a scrub still there, the clone reports itself safe whether or not it was scrubbed.
		if ( ! $state_cleared && true === $safety_net_installed ) {
			$safety_net_installed = null;
			$safety_net_problem   = 'Safety Net reports the clone as scrubbed, but that report may have been copied from the source site.';
		}

		// Repeated here because the banner of the failed keep request has long scrolled away, and the run would
		// otherwise end without saying that the data was not kept as asked.
		if ( $this->keep_data && ! $keep_data_applied ) {
			$output->writeln( "<error>The source site's users, orders and subscriptions were NOT kept on the clone: the request to keep them could not be applied.</error>" );
		}

		$created_site->safety_net_confirmed = ! $this->skip_safety_net && true === $safety_net_installed;

		if ( true !== $safety_net_installed ) {
			$headline = \is_null( $safety_net_installed )
				? "⚠  Could not verify SafetyNet on $site_clone->url."
				: "⚠  SafetyNet did not confirm that $site_clone->url is safe to hand off.";

			$output->writeln( '<error>════════════════════════════════════════════════════════════════</error>' );
			$output->writeln( "<error>$headline</error>" );
			if ( ! \is_null( $safety_net_problem ) ) {
				$output->writeln( "<error>    $safety_net_problem</error>" );
			}
			if ( ! $environment_set ) {
				$output->writeln( '<error>    Setting WP_ENVIRONMENT_TYPE failed, which alone keeps Safety Net from scrubbing.</error>' );
			}
			if ( $expect_kept_data ) {
				$output->writeln( '<error>    The clone was asked to keep customer data; check it before handing it off.</error>' );
			}
			$output->writeln( '<error>    Treat the clone as holding unscrubbed production data until you have checked it.</error>' );
			$output->writeln( '<error>════════════════════════════════════════════════════════════════</error>' );
			return Command::FAILURE;
		}

		if ( ! $this->skip_safety_net ) {
			$this->remove_clone_copy_guards( $site_clone, $output );
		}

		if ( $expect_kept_data ) {
			$output->writeln( '<comment>════════════════════════════════════════════════════════════════</comment>' );
			$output->writeln( "<comment>⚠  The clone keeps the source site's real users, orders and subscriptions ({$this->get_keep_data_duration()}).</comment>" );
			$output->writeln( '<comment>    Safety Net blocks emails, payments and customer logins on it. To delete the data, remove the constant: wp config delete SAFETY_NET_DELETE_DATA --type=constant</comment>' );
			$output->writeln( '<comment>════════════════════════════════════════════════════════════════</comment>' );
		}

		// The clone is safe, but it is not what was asked for, so the run must not exit 0 as though it were.
		if ( ( $this->keep_data && ! $keep_data_applied ) || ! \is_null( $connect_problem ) ) {
			return Command::FAILURE;
		}

		return Command::SUCCESS;
	}

	// endregion

	// region HELPERS

	/**
	 * Writes the guard to the source site, so that the clone has it from its first request.
	 *
	 * @param   OutputInterface $output The output object.
	 *
	 * @return  boolean  Whether the guard is in place.
	 */
	private function add_source_copy_guard( OutputInterface $output ): bool {
		$output->writeln( "<comment>Adding the copy guard to {$this->site->url}. It does nothing there and is removed once the clone exists.</comment>" );

		$written = run_on_pressable_site_ssh(
			(string) $this->site->id,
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

		$output->writeln( "<error>Could not add the copy guard to {$this->site->url}.</error>" );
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

		$output->writeln( "<comment>Removing the copy guard from {$this->site->url}...</comment>" );
		$removed                    = run_on_pressable_site_ssh( (string) $this->site->id, fn( SSH2 $ssh_connection ) => delete_copy_guard( $ssh_connection, $this->copy_guard ) );
		$this->copy_guard_on_source = false;
		if ( true === $removed ) {
			return;
		}

		$output->writeln( "<error>⚠  Could not confirm that the copy guard is gone from {$this->site->url}. It does nothing there, but remove it:</error>" );
		$this->print_copy_guard_removal( $output, (string) $this->site->id, $this->copy_guard->name );
	}

	/**
	 * Checks that the clone came with the guard, and writes it there if it did not.
	 *
	 * @param   \stdClass       $site_clone The clone.
	 * @param   OutputInterface $output     The output object.
	 *
	 * @return  void
	 */
	private function ensure_clone_copy_guard( \stdClass $site_clone, OutputInterface $output ): void {
		if ( \is_null( $this->copy_guard ) ) {
			return;
		}

		$copied = run_on_pressable_site_ssh( (string) $site_clone->id, fn( SSH2 $ssh_connection ) => has_copy_guard( $ssh_connection, $this->copy_guard ) );
		if ( true === $copied ) {
			$this->copy_guard_on_clone = true;
			$output->writeln( '<fg=green;options=bold>The copy guard holds scheduled jobs and email on the clone.</>' );
			return;
		}

		$written = run_on_pressable_site_ssh( (string) $site_clone->id, fn( SSH2 $ssh_connection ) => write_copy_guard( $ssh_connection, $this->copy_guard, false ) );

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
	 * @param   \stdClass       $site_clone The clone.
	 * @param   OutputInterface $output     The output object.
	 *
	 * @return  void
	 */
	private function remove_clone_copy_guards( \stdClass $site_clone, OutputInterface $output ): void {
		$removed                   = run_on_pressable_site_ssh( (string) $site_clone->id, static fn( SSH2 $ssh_connection ) => delete_copy_guard( $ssh_connection ) );
		$this->copy_guard_on_clone = false;
		if ( true === $removed ) {
			return;
		}

		$output->writeln( '<error>⚠  Could not confirm that the copy guard is gone from the clone. It holds scheduled jobs and email there for up to 24 hours. To release them now:</error>' );
		$this->print_copy_guard_removal( $output, (string) $site_clone->id, COPY_GUARD_PREFIX . '*.php' );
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
		$output->writeln( "    team51 pressable:open-site-shell $site_id" );
		$output->writeln( "    rm -vf {,/}htdocs/wp-content/mu-plugins/$name" );
	}

	/**
	 * Clears the record of an earlier scrub that the clone copied from its source site.
	 *
	 * @param   \stdClass       $site_clone   The clone.
	 * @param   string|null     $table_prefix The clone's database table prefix, if known.
	 * @param   OutputInterface $output       The output object.
	 *
	 * @return  boolean  Whether the clone is known to carry no such record.
	 */
	private function clear_copied_safety_net_state( \stdClass $site_clone, ?string $table_prefix, OutputInterface $output ): bool {
		$cleared = 0;
		$done    = \is_null( $table_prefix ) ? null : run_on_pressable_site_ssh(
			(string) $site_clone->id,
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

	/**
	 * Finds the repository and branch the given site deploys through Pressable's GitHub integration, and asks for the clone's branch.
	 *
	 * @param   InputInterface  $input  The input object.
	 * @param   OutputInterface $output The output object.
	 * @param   \stdClass       $git    The site's git configuration.
	 *
	 * @return  void
	 */
	private function find_git_repository( InputInterface $input, OutputInterface $output, \stdClass $git ): void {
		$destination = \trim( (string) ( $git->destinationPath ?? '' ), '/' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$subdir      = \trim( (string) ( $git->repositorySubdirectory ?? '' ), '/' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		if ( 'wp-content' !== $destination || '' !== $subdir ) {
			$from = '' === $subdir ? 'the repository root' : "`$subdir`";
			$into = '' === $destination ? 'the document root' : "`$destination`";
			$output->writeln( "<error>The site deploys $from into $into, and only the repository root deployed into wp-content can be connected here.</error>" );
			$this->confirm_without_repository( $input, $output );
			return;
		}

		$parsed     = parse_github_remote_repository_url( (string) ( $git->repository ?? '' ) );
		$repository = \is_null( $parsed ) ? null : get_github_repository( $parsed->repo );
		if ( \is_null( $repository ) || 0 !== \strcasecmp( "$parsed->user/$parsed->repo", (string) ( $repository->full_name ?? '' ) ) ) {
			$output->writeln( '<error>Failed to get the GitHub repository the site deploys from, or it is outside our GitHub organization.</error>' );
			$this->confirm_without_repository( $input, $output );
			return;
		}

		$this->gh_repository     = $repository;
		$this->source_git_branch = (string) ( $git->branch ?? '' );
		$output->writeln( "<comment>The site deploys the branch `$this->source_git_branch` of {$this->gh_repository->full_name} through Pressable's GitHub integration.</comment>", OutputInterface::VERBOSITY_VERBOSE );

		$this->gh_repo_branch = get_string_input( $input, 'branch', fn() => $this->prompt_branch_input( $input, $output ) );
		$input->setOption( 'branch', $this->gh_repo_branch );
	}

	/**
	 * Finds the DeployHQ project, server and repository the given site deploys through, and asks for the clone's branch.
	 *
	 * @param   InputInterface  $input  The input object.
	 * @param   OutputInterface $output The output object.
	 *
	 * @return  void
	 */
	private function find_deployhq_repository( InputInterface $input, OutputInterface $output ): void {
		$deployhq_config = get_pressable_site_deployhq_config( $this->site->id );
		if ( \is_null( $deployhq_config ) ) {
			$output->writeln( '<error>Unable to find a DeployHQ project for the site.</error>' );

			$question = new ConfirmationQuestion( '<question>Do you want to continue anyway? [y/N]</question> ', false );
			if ( true !== $this->getHelper( 'question' )->ask( $input, $output, $question ) ) {
				$output->writeln( '<comment>Command aborted by user.</comment>' );
				exit( 1 );
			}
			return;
		}

		$this->deployhq_project = $deployhq_config->project;
		$output->writeln( "<comment>Found DeployHQ project {$this->deployhq_project->name} (permalink {$this->deployhq_project->permalink}) for the given site.</comment>", OutputInterface::VERBOSITY_VERBOSE );

		$this->site_deployhq_project_server = $deployhq_config->server;
		if ( \is_null( $this->site_deployhq_project_server ) ) {
			$output->writeln( '<error>Failed to get the DeployHQ project server connected to the site.</error>' );
			$this->confirm_without_repository( $input, $output );
			$this->deployhq_project = null;
			return;
		}

		$this->gh_repository = get_github_repository_from_deployhq_project( $this->deployhq_project->permalink );
		if ( \is_null( $this->gh_repository ) ) {
			// A repository outside our GitHub organization cannot be looked up, but the clone does not need it.
			$output->writeln( '<error>Failed to get the GitHub repository connected to the project or invalid connected repository.</error>' );
			$this->confirm_without_repository( $input, $output );
			$this->deployhq_project = null;
			return;
		}

		$this->gh_repo_branch = get_string_input( $input, 'branch', fn() => $this->prompt_branch_input( $input, $output ) );
		$input->setOption( 'branch', $this->gh_repo_branch );
	}

	/**
	 * Asks whether to clone without connecting the clone to a repository, and aborts unless told to.
	 *
	 * @param   InputInterface  $input  The input object.
	 * @param   OutputInterface $output The output object.
	 *
	 * @return  void
	 */
	private function confirm_without_repository( InputInterface $input, OutputInterface $output ): void {
		$question = new ConfirmationQuestion( '<question>Do you want to continue without connecting the clone to a GitHub repository? [y/N]</question> ', false );
		if ( true !== $this->getHelper( 'question' )->ask( $input, $output, $question ) ) {
			$output->writeln( '<comment>Command aborted by user.</comment>' );
			exit( 1 );
		}
	}

	/**
	 * Connects the clone to its branch through Pressable's GitHub integration, creating the branch from the given site's when it is missing.
	 *
	 * @param   \stdClass       $site_clone The clone.
	 * @param   OutputInterface $output     The output object.
	 *
	 * @return  string|null Why nothing deploys to the clone, or null when something does.
	 */
	private function connect_clone( \stdClass $site_clone, OutputInterface $output ): ?string {
		$repository = $this->gh_repository->name;
		$connect    = "team51 pressable:connect-site-repository $site_clone->id $repository --branch=$this->gh_repo_branch";

		// Connecting exits the whole run, before the search-replace and the Safety Net verdict, on a branch GitHub does not list.
		$listed = $this->is_branch_listed();
		if ( \is_null( $listed ) ) {
			return "Could not read the branches of {$this->gh_repository->full_name}, so the clone was not connected. Run `$connect` once they can be read.";
		}
		if ( ! $listed ) {
			$output->writeln( "<comment>Creating the branch `$this->gh_repo_branch` from `$this->source_git_branch`...</comment>" );
			if ( \is_null( create_github_repository_branch( $repository, $this->gh_repo_branch, $this->source_git_branch ) ) || true !== $this->is_branch_listed() ) {
				return "Failed to create the branch `$this->gh_repo_branch` from `$this->source_git_branch`, or GitHub does not list it yet, so the clone was not connected. Create it, then run `$connect`.";
			}
		}

		$enrolled = is_pressable_site_git_enrolled( (string) $site_clone->id );
		if ( true !== $enrolled ) {
			return ( false === $enrolled ? 'Pressable has not enrolled the clone in its GitHub integration' : 'Could not read the clone\'s GitHub integration settings' ) . ", so it was not connected. Once it can be, run `$connect`.";
		}

		$status = run_app_command_safely(
			Pressable_Site_Repository_Connect::getDefaultName(),
			array(
				'site'           => (string) $site_clone->id,
				'repository'     => $repository,
				'--branch'       => $this->gh_repo_branch,
				'--snapshot-dir' => \sys_get_temp_dir(),
			)
		);
		if ( Command::SUCCESS === $status ) {
			return null;
		}

		return explain_pressable_site_git_connect_failure( (string) $site_clone->id, $this->gh_repository, $this->gh_repo_branch, $connect );
	}

	/**
	 * Returns whether GitHub lists the clone's branch among the repository's branches, as connecting checks.
	 *
	 * @return  boolean|null Null when the branches could not be read.
	 */
	private function is_branch_listed(): ?bool {
		$branches = get_github_repository_branches( $this->gh_repository->name );

		return \is_null( $branches ) ? null : \in_array( $this->gh_repo_branch, \array_column( $branches, 'name' ), true );
	}

	/**
	 * Returns the clone's database table prefix.
	 *
	 * @param   \stdClass $site_clone The clone to ask.
	 *
	 * @return  string|null Null when WP-CLI does not report one.
	 */
	private function get_table_prefix( \stdClass $site_clone ): ?string {
		try {
			if ( Command::SUCCESS !== run_pressable_site_wp_cli_command( $site_clone->id, 'db prefix', true ) ) {
				return null;
			}
		} catch ( \Throwable ) {
			return null;
		}

		$output_lines = \preg_split( '/\R/', \trim( (string) ( $GLOBALS['wp_cli_output'] ?? '' ) ) );
		$table_prefix = \end( $output_lines );

		return 1 === \preg_match( '/^\w+$/', $table_prefix ) ? $table_prefix : null;
	}

	/**
	 * Returns how long the kept data stays on the clone, for the messages that mention it.
	 *
	 * @return  string
	 */
	private function get_keep_data_duration(): string {
		return \is_null( $this->keep_until ) ? 'with no expiry date' : "until $this->keep_until";
	}

	/**
	 * Prompts the user for a site.
	 *
	 * @param   InputInterface  $input  The input object.
	 * @param   OutputInterface $output The output object.
	 *
	 * @return  string|null
	 */
	private function prompt_site_input( InputInterface $input, OutputInterface $output ): ?string {
		$question = new Question( '<question>Enter the domain or Pressable site ID to clone:</question> ' );
		if ( ! $input->getOption( 'no-autocomplete' ) ) {
			$question->setAutocompleterValues( \array_column( get_pressable_sites( include_aliases: true ) ?? array(), 'url' ) );
		}

		return $this->getHelper( 'question' )->ask( $input, $output, $question );
	}

	/**
	 * Prompts the user for a branch name.
	 *
	 * @param   InputInterface  $input  The input object.
	 * @param   OutputInterface $output The output object.
	 *
	 * @return  string|null
	 */
	private function prompt_branch_input( InputInterface $input, OutputInterface $output ): ?string {
		$question = new Question( '<question>Enter the branch to deploy from [develop]:</question> ', 'develop' );
		if ( ! $input->getOption( 'no-autocomplete' ) ) {
			$question->setAutocompleterValues( array_column( get_github_repository_branches( $this->gh_repository->name ) ?? array(), 'name' ) );
		}

		return $this->getHelper( 'question' )->ask( $input, $output, $question );
	}

	/**
	 * Prompts the user for a suffix.
	 *
	 * @param   InputInterface  $input  The input object.
	 * @param   OutputInterface $output The output object.
	 *
	 * @return  string|null
	 */
	private function prompt_label_input( InputInterface $input, OutputInterface $output ): ?string {
		$question = new Question( '<question>Enter the label to append to the site name [development]:</question> ', 'development' );
		return $this->getHelper( 'question' )->ask( $input, $output, $question );
	}

	/**
	 * Prompts the user for a datacenter.
	 *
	 * @param   InputInterface  $input  The input object.
	 * @param   OutputInterface $output The output object.
	 *
	 * @return  string|null
	 */
	private function prompt_datacenter_input( InputInterface $input, OutputInterface $output ): ?string {
		$choices = get_pressable_datacenters();

		$question = new ChoiceQuestion( '<question>Please select the datacenter to create the site in [' . $choices[ $this->site->datacenterCode ] . ']:</question> ', get_pressable_datacenters(), $this->site->datacenterCode );
		$question->setValidator( fn( $value ) => validate_user_choice( $value, $choices ) );
		return $this->getHelper( 'question' )->ask( $input, $output, $question );
	}

	// endregion
}
