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
use WPCOMSpecialProjects\CLI\Helper\CopyGuardTrait;

/**
 * Creates a new staging site for a WPCOM site.
 */
#[AsCommand( name: 'wpcom:clone-site' )]
final class WPCOM_Site_Clone extends Command implements SignalableCommandInterface {
	use AutocompleteTrait;
	use CopyGuardTrait;

	// region FIELDS AND CONSTANTS

	/**
	 * The site to create the staging site for.
	 *
	 * @var \stdClass|null
	 */
	private ?\stdClass $site = null;

	/**
	 * The GitHub repository name to deploy to the site.
	 *
	 * @var string|null
	 */
	private ?string $gh_repository_name = null;

	/**
	 * The GitHub branch to deploy to the site from.
	 *
	 * @var string|null
	 */
	private ?string $gh_repo_branch = null;

	/**
	 * Whether to skip the installation of SafetyNet as a mu-plugin.
	 *
	 * @var bool|null
	 */
	private ?bool $skip_safety_net = null;

	/**
	 * Whether to keep the source site's users, orders and subscriptions on the staging site.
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
	 * Whether to create the staging site without looking for or connecting the site's GitHub deployment.
	 *
	 * @var bool|null
	 */
	private ?bool $skip_repository = null;

	// endregion

	// region INHERITED METHODS

	/**
	 * {@inheritDoc}
	 */
	protected function configure(): void {
		$this->setDescription( 'Creates a new staging site for a WordPress.com site.' )
			->setHelp( 'Use this command to create a staging staging site for an existing WordPress.com site.' );

		$this->addArgument( 'site', InputArgument::REQUIRED, 'The site for which to create the staging site.' )
			->addOption( 'branch', null, InputOption::VALUE_REQUIRED, 'The branch to deploy to the site from. Defaults to `develop`. Created off the repository default branch if it does not exist.' )
			->addOption( 'skip-repository', null, InputOption::VALUE_NONE, "Create the staging site without the site's GitHub deployment, and without asking about it." );

		$this->addOption( 'skip-safety-net', null, InputOption::VALUE_NONE, 'Skip the installation of SafetyNet as a mu-plugin.' )
			->addOption( 'keep-data', null, InputOption::VALUE_NONE, "Keep the source site's users, orders and subscriptions on the staging site (sets SAFETY_NET_DELETE_DATA to false). Safety Net still scrubs credentials, deactivates risky plugins, blocks emails and blocks logins of copied customer accounts." )
			->addOption( 'keep-until', null, InputOption::VALUE_REQUIRED, 'With --keep-data: delete the kept data on the first page load after this date, YYYY-MM-DD (sets SAFETY_NET_KEEP_UNTIL). Without it, the data is kept until SAFETY_NET_DELETE_DATA is removed.' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @throws  \InvalidArgumentException If --keep-data or --keep-until is used in a combination that cannot work.
	 */
	protected function initialize( InputInterface $input, OutputInterface $output ): void {
		$this->site = get_wpcom_site_input( $input, fn() => $this->prompt_site_input( $input, $output ) );
		$input->setArgument( 'site', $this->site );

		$this->skip_repository = get_bool_input( $input, 'skip-repository' );
		$input->setOption( 'skip-repository', $this->skip_repository );
		if ( $this->skip_repository && ! \is_null( $input->getOption( 'branch' ) ) ) {
			throw new \InvalidArgumentException( '--branch needs the repository, which --skip-repository leaves out.' );
		}

		// Without a terminal to answer it, the question below about a missing deployment would abort the run, so
		// a caller that does not need the repository skips it altogether.
		$wpcom_gh_repositories = $this->skip_repository ? array() : get_wpcom_site_code_deployments( $this->site->ID );

		if ( $this->skip_repository ) {
			$output->writeln( '<comment>Creating the staging site without its GitHub deployment.</comment>' );
		} elseif ( empty( $wpcom_gh_repositories ) ) {
			$output->writeln( '<error>Unable to find a WPCOM GitHub Deployments for the site.</error>' );

			$question = new ConfirmationQuestion( '<question>Do you want to continue anyway? [y/N]</question> ', false );
			if ( true !== $this->getHelper( 'question' )->ask( $input, $output, $question ) ) {
				$output->writeln( '<comment>Command aborted by user.</comment>' );
				exit( 1 );
			}
		}

		if ( $wpcom_gh_repositories && 1 < count( $wpcom_gh_repositories ) ) {
			$output->writeln( '<comment>Found multiple WPCOM GitHub Deployments for the site.</comment>' );

			$question = new ChoiceQuestion(
				'<question>Choose from which repository you want to deploy to the staging site:</question> ',
				\array_column( $wpcom_gh_repositories, 'repository_name' ),
				0
			);
			$question->setErrorMessage( 'Repository %s is invalid.' );

			$this->gh_repository_name = $this->get_repository_slug_from_repository_name( $this->getHelper( 'question' )->ask( $input, $output, $question ) );
		} elseif ( $wpcom_gh_repositories && 1 === count( $wpcom_gh_repositories ) ) {
			$this->gh_repository_name = $this->get_repository_slug_from_repository_name( $wpcom_gh_repositories[0]->repository_name );
		}

		if ( $this->gh_repository_name ) {
			$this->gh_repo_branch = get_string_input( $input, 'branch', fn() => $this->prompt_branch_input( $input, $output ) );
			$input->setOption( 'branch', $this->gh_repo_branch );
		}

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
		// have it delete the data on the staging site's very first request instead of keeping it.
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
		if ( ! $this->skip_safety_net ) {
			$output->writeln( "<comment>This connects to {$this->site->URL} over SSH, which turns SSH access on if it is off, and creates the site's SSH/SFTP user or resets its password. SSH access stays on afterwards.</comment>" );
		}

		$repo_query = $this->gh_repo_branch ? "and connect it to the branch `$this->gh_repo_branch` of {$this->gh_repository_name}" : 'without connecting it to a GitHub repository';
		$question   = new ConfirmationQuestion( "<question>Are you sure you want to create a staging site for the WordPress.com site {$this->site->name} (ID {$this->site->ID}, URL {$this->site->URL}) $repo_query? [y/N]</question> ", false );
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
			$question = new ConfirmationQuestion( "<question>Are you sure you want to <fg=red;options=bold>keep the real users, orders and subscriptions</> of the source site on the staging site ({$this->get_keep_data_duration()})? [y/N]</question> ", false );
			if ( true !== $this->getHelper( 'question' )->ask( $input, $output, $question ) ) {
				$output->writeln( '<comment>Command aborted by user.</comment>' );
				exit( 2 );
			}
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * @noinspection PhpUnhandledExceptionInspection
	 */
	protected function execute( InputInterface $input, OutputInterface $output ): int {
		return $this->run_with_copy_guard(
			$output,
			'wpcom',
			(string) $this->site->ID,
			$this->site->URL,
			function ( ?\stdClass &$created_site ) use ( $input, $output ): int {
				return $this->run_clone( $input, $output, $created_site );
			}
		);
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
			$output->writeln( '<error>The 1Password CLI is not signed in or not responding, and the staging site needs it to store its concierge password. Sign in with `op signin` and run the command again. Aborting!</error>' );
			return Command::FAILURE;
		}

		$repo_text = $this->gh_repo_branch ? "and connect it to the branch `$this->gh_repo_branch` of {$this->gh_repository_name}" : 'without connecting it to a GitHub repository';
		$output->writeln( "<fg=magenta;options=bold>Creating a staging site of the WordPress.com site {$this->site->name} (ID {$this->site->ID}, URL {$this->site->URL}) $repo_text.</>" );

		if ( ! $this->skip_safety_net && ! $this->add_copy_guard_or_confirm( $input, $output ) ) {
			return Command::FAILURE;
		}

		// Create the site and wait for it to be deployed+cloned.
		$staging_site = create_wpcom_staging_site( $this->site->ID );
		if ( \is_null( $staging_site ) ) {
			$output->writeln( '<error>Failed to create the staging site. Aborting!</error>' );
			return Command::FAILURE;
		}

		// Replace http with https in staging site URL
		$staging_site_https_url = str_replace( 'http://', 'https://', $staging_site->url );

		if ( isset( $staging_site->error ) ) {
			$output->writeln( "<error>$staging_site->error</error>" );
			return Command::FAILURE;
		}

		$created_site = (object) array(
			'id'                   => $staging_site->id,
			'url'                  => (string) $staging_site_https_url,
			'safety_net_confirmed' => false,
		);

		$transfer = wait_until_wpcom_site_transfer_state( $staging_site->id, 'complete', $output );
		if ( \is_null( $transfer ) ) {
			$output->writeln( '<error>Failed to check on site transfer status.</error>' );
			return Command::FAILURE;
		}

		$this->remove_source_copy_guard( $output );

		wait_on_wpcom_site_ssh( $staging_site->id, $output )?->disconnect();
		$this->ensure_clone_copy_guard( (string) $staging_site->id, $output );

		// Sent over SSH because the WP-CLI command looks the site up first, which can fail until its Jetpack token is
		// regenerated below. An empty reply counts as a failure everywhere it is read.
		$run_wp_cli = static fn( string $command ): string => (string) run_on_site_ssh(
			'wpcom',
			(string) $staging_site->id,
			static function ( SSH2 $ssh_connection ) use ( $command ): ?string {
				$ssh_connection->setTimeout( 0 ); // A search-replace can take long.
				$root_path = get_ssh_site_root_path( $ssh_connection );
				$reply     = $ssh_connection->exec( "cd '$root_path' && wp " . \escapeshellcmd( $command ) );
				return \is_string( $reply ) ? $reply : null;
			}
		);

		// Must run before Safety Net is installed, because its first run decides whether the data is kept or deleted.
		$keep_data_applied = configure_safety_net_keep_data( $run_wp_cli, $this->keep_data, $this->keep_until, $output );

		// This constant is what makes Safety Net treat the site as non-production and scrub it.
		$environment_set = is_wp_cli_success_output( $run_wp_cli( 'config set WP_ENVIRONMENT_TYPE development --type=constant' ) );

		// Safety Net only spares the Jetpack connection of a site that already answers on its staging address.
		$output->writeln( "<comment>Replacing {$this->site->URL} with $staging_site_https_url in the staging site's database.</comment>" );
		if ( ! is_wp_cli_success_output( $run_wp_cli( "search-replace {$this->site->URL} $staging_site_https_url" ) ) ) {
			$output->writeln( '<error>Could not confirm that the search-replace finished.</error>' );
		}
		$run_wp_cli( 'cache flush' );

		$state_cleared = true;
		if ( $this->skip_safety_net ) {
			$output->writeln( '<comment>Skipping the installation of SafetyNet as a mu-plugin.</comment>' );
		} else {
			$state_cleared = $this->clear_copied_safety_net_state( (string) $staging_site->id, $this->get_table_prefix( (string) $staging_site->id ), $output );

			// The host can close a connection left idle since the SSH wait, so each attempt opens its own.
			install_safety_net_with_retries( static fn() => \WPCOM_Connection_Helper::get_ssh_connection( (string) $staging_site->id ), $output );
		}

		$output->writeln( "<fg=magenta;options=bold>Updating site name to {$this->site->name}-staging.</>" );
		$update = update_wpcom_site( $staging_site->id, array( 'blogname' => "{$this->site->name}-staging" ) );
		if ( $update && isset( $update->blogname ) && "{$this->site->name}-staging" === $update->blogname ) {
			$output->writeln( "<fg=green;options=bold>Staging site $staging_site->id name successfully updated to {$this->site->name}-staging.</>" );
		} else {
			$output->writeln( '<error>Failed to set site name.</error>' );
		}

		// Run a few commands to set up the site.
		$rotate_status = run_app_command_safely(
			WPCOM_Site_WP_User_Password_Rotate::getDefaultName(),
			array(
				'site'   => $staging_site->id,
				'--user' => 'concierge@wordpress.com',
			)
		);

		$deployment_failed = false;

		// Ping site to regenerate Jetpack user token. This will cause an error and the token will be regenerated.
		$regenerated = wait_until_jetpack_token_regenerated( $staging_site->id, $output );

		if ( $regenerated ) {
			$output->writeln( '<fg=green;options=bold>Jetpack user token regenerated.</>' );
		}

		if ( ! \is_null( $this->gh_repository_name ) ) {
			if ( $regenerated ) {
				/* @noinspection PhpUnhandledExceptionInspection */
				$status = run_app_command(
					WPCOM_Site_Repository_Connect::getDefaultName(),
					array(
						'site'         => $staging_site->id,
						'repository'   => $this->gh_repository_name,
						'--branch'     => $this->gh_repo_branch,
						'--target_dir' => '/wp-content/',
						'--deploy'     => true,
					)
				);
				if ( Command::SUCCESS !== $status ) {
					// Reported here but returned at the end: the SafetyNet verdict below must run - and be
					// heard - even when the deployment failed.
					$output->writeln( '<error>Failed to connect the staging site to the repository.</error>' );
					$deployment_failed = true;
				}
			} else {
				// A requested deployment that was skipped is still a deployment that did not happen, and the
				// run must not exit 0 as though it had.
				$output->writeln( '<error>════════════════════════════════════════════════════════════════</error>' );
				$output->writeln( '<error>⚠  Jetpack user token not regenerated. Skipping deployment of the GitHub repository.</error>' );
				$output->writeln( '<error>    Deploy it manually.</error>' );
				$output->writeln( '<error>════════════════════════════════════════════════════════════════</error>' );
				$deployment_failed = true;
			}
		}

		if ( Command::SUCCESS !== $rotate_status ) {
			$output->writeln( '<error>════════════════════════════════════════════════════════════════</error>' );
			$output->writeln( '<error>⚠  The WP user password rotation did not complete cleanly.</error>' );
			$output->writeln( '<error>    See the warning above for the password to record or the rotation to retry.</error>' );
			$output->writeln( '<error>════════════════════════════════════════════════════════════════</error>' );
		}

		// Checked last - after the Jetpack token regeneration and the repository deployment that writes into
		// wp-content - so the verdict reflects the site as it is handed off. The endpoint is the authoritative
		// signal that Safety Net actually booted and scrubbed, so it decides on every run.
		$expect_kept_data     = $this->keep_data && $keep_data_applied;
		$safety_net_problem   = null;
		$safety_net_installed = $this->skip_safety_net ? true : is_safety_net_confirmed_via_http(
			$staging_site_https_url,
			$output,
			expect_kept_data: $expect_kept_data,
			expect_keep_until: $this->keep_until,
			problem: $safety_net_problem
		);

		// With an old record of a scrub still there, the staging site reports itself safe whether or not it was scrubbed.
		if ( ! $state_cleared && true === $safety_net_installed ) {
			$safety_net_installed = null;
			$safety_net_problem   = 'Safety Net reports the staging site as scrubbed, but that report may have been copied from the source site.';
		}

		// Repeated here because the banner of the failed keep request has long scrolled away, and the run would
		// otherwise end without saying that the data was not kept as asked.
		if ( $this->keep_data && ! $keep_data_applied ) {
			$output->writeln( "<error>The source site's users, orders and subscriptions were NOT kept on the staging site: the request to keep them could not be applied.</error>" );
		}

		$created_site->safety_net_confirmed = ! $this->skip_safety_net && true === $safety_net_installed;

		if ( true !== $safety_net_installed ) {
			$headline = \is_null( $safety_net_installed )
				? "⚠  Could not verify SafetyNet on $staging_site_https_url."
				: "⚠  SafetyNet did not confirm that $staging_site_https_url is safe to hand off.";

			$output->writeln( '<error>════════════════════════════════════════════════════════════════</error>' );
			$output->writeln( "<error>$headline</error>" );
			if ( ! \is_null( $safety_net_problem ) ) {
				$output->writeln( "<error>    $safety_net_problem</error>" );
			}
			if ( ! $environment_set ) {
				$output->writeln( '<error>    Setting WP_ENVIRONMENT_TYPE failed, which alone keeps Safety Net from scrubbing.</error>' );
			}
			if ( $expect_kept_data ) {
				$output->writeln( '<error>    The staging site was asked to keep customer data; check it before handing it off.</error>' );
			}
			$output->writeln( '<error>    Treat the staging site as holding unscrubbed production data until you have checked it.</error>' );
			$output->writeln( '<error>════════════════════════════════════════════════════════════════</error>' );
			return Command::FAILURE;
		}

		if ( ! $this->skip_safety_net ) {
			$this->remove_clone_copy_guards( (string) $staging_site->id, $output );
		}

		if ( $expect_kept_data ) {
			$output->writeln( '<comment>════════════════════════════════════════════════════════════════</comment>' );
			$output->writeln( "<comment>⚠  The staging site keeps the source site's real users, orders and subscriptions ({$this->get_keep_data_duration()}).</comment>" );
			$output->writeln( '<comment>    Safety Net blocks emails, payments and customer logins on it. To delete the data, remove the constant: wp config delete SAFETY_NET_DELETE_DATA --type=constant</comment>' );
			$output->writeln( '<comment>════════════════════════════════════════════════════════════════</comment>' );
		}

		// A staging site that does not keep the data it was asked to keep is safe, but not what was asked for.
		if ( $deployment_failed || ( $this->keep_data && ! $keep_data_applied ) ) {
			return Command::FAILURE;
		}

		$output->writeln( "<fg=green;options=bold>Staging site created successfully at $staging_site_https_url.</>" );

		return Command::SUCCESS;
	}

	// endregion

	// region HELPERS

	/**
	 * Returns how long the kept data stays on the staging site, for the messages that mention it.
	 *
	 * @return  string
	 */
	private function get_keep_data_duration(): string {
		return \is_null( $this->keep_until ) ? 'with no expiry date' : "until $this->keep_until";
	}

	/**
	 * Prompts the user for a site name.
	 *
	 * @param   InputInterface  $input  The input object.
	 * @param   OutputInterface $output The output object.
	 *
	 * @return  string|null
	 */
	private function prompt_site_input( InputInterface $input, OutputInterface $output ): ?string {
		$question = new Question( '<question>Please enter the domain or id of the site for which to create the staging site:</question> ' );
		$question->setAutocompleterValues( \array_column( get_wpcom_agency_sites() ?? array(), 'url' ) );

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
		$question->setAutocompleterValues( array_column( get_github_repository_branches( $this->gh_repository_name ) ?? array(), 'name' ) );

		return $this->getHelper( 'question' )->ask( $input, $output, $question );
	}

	/**
	 * Gets the repository slug from the owner/repo-slug name.
	 *
	 * @param string $repository_name The repository name.
	 *
	 * @return string|null
	 */
	private function get_repository_slug_from_repository_name( string $repository_name ): ?string {
		$repository_parts = explode( '/', $repository_name );

		return $repository_parts[1] ?? null;
	}

	// endregion
}
