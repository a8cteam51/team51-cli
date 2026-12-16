<?php

namespace WPCOMSpecialProjects\CLI\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Process\Process;
use WPCOMSpecialProjects\CLI\Helper\AutocompleteTrait;

/**
 * Creates a partner hub: a Space in the team-51 Spacefast team that builds the shared hub app in
 * a8cteam51/partner-hubs from trunk. The partner's name is a Space variable; everything else a hub
 * shows lives in its own database, so every hub runs the same code.
 *
 * It works through the Spacefast CLI (`sf`) and the signed-in user's own Spacefast access, as
 * `poseidon:pr-review` works through `gh`.
 */
#[AsCommand( name: 'spacefast:create-partner-hub' )]
final class Spacefast_Partner_Hub_Create extends Command {
	use AutocompleteTrait;

	// region FIELDS AND CONSTANTS

	/**
	 * The Spacefast team the hubs belong to.
	 */
	private const TEAM = 'team-51';

	/**
	 * The repository every hub builds from.
	 */
	private const REPOSITORY = 'a8cteam51/partner-hubs';

	/**
	 * The folder of the repository that holds the hub app.
	 */
	private const ROOT_DIRECTORY = 'app';

	/**
	 * The branch every hub builds from. A merge to it updates every hub.
	 */
	private const BRANCH = 'trunk';

	/**
	 * The Space's slug, which is also its address.
	 *
	 * @var string|null
	 */
	private ?string $slug = null;

	/**
	 * The partner's name, as the hub shows it.
	 *
	 * @var string|null
	 */
	private ?string $partner = null;

	// endregion

	// region INHERITED METHODS

	/**
	 * {@inheritDoc}
	 */
	protected function configure(): void {
		$this->setDescription( 'Creates a partner hub Space on Spacefast.' )
			->setHelp(
				'Use this command to create a partner hub: a Space in the team-51 Spacefast team that builds the shared hub app (app/ in a8cteam51/partner-hubs) from trunk, with the partner\'s name as its HUB_PARTNER variable. Every hub runs the same code, so a merge to trunk updates them all.'
				. \PHP_EOL . \PHP_EOL . 'The Space starts with the team\'s default access. Sharing it with the partner is a separate step.'
				. \PHP_EOL . \PHP_EOL . 'If a run stops part way, run it again with the same arguments to finish. It only finishes a Space whose HUB_PARTNER is already the same partner, so it can\'t take over another Space or another partner\'s hub.'
				. \PHP_EOL . \PHP_EOL . 'It needs the Spacefast CLI (`sf`), signed in with access to the team-51 team, and a Spacefast GitHub connection that can read a8cteam51/partner-hubs.'
			);

		$this->addArgument( 'slug', InputArgument::REQUIRED, 'The Space\'s slug, which is also its address (<slug>.space.fast). Lowercase letters, digits and hyphens.' )
			->addArgument( 'partner', InputArgument::REQUIRED, 'The partner\'s name, as the hub shows it.' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @throws \InvalidArgumentException When the slug isn't a valid Space slug.
	 */
	protected function initialize( InputInterface $input, OutputInterface $output ): void {
		$this->slug = get_string_input( $input, 'slug', fn() => $this->prompt_slug_input( $input, $output ) );
		if ( 1 !== \preg_match( '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/', $this->slug ) ) {
			throw new \InvalidArgumentException( "The slug must be lowercase letters, digits and hyphens, starting and ending with a letter or digit: $this->slug" );
		}
		$input->setArgument( 'slug', $this->slug );

		$this->partner = get_string_input( $input, 'partner', fn() => $this->prompt_partner_input( $input, $output ) );
		$input->setArgument( 'partner', $this->partner );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function interact( InputInterface $input, OutputInterface $output ): void {
		$question = new ConfirmationQuestion( "<question>Are you sure you want to create the partner hub $this->slug.space.fast for " . OutputFormatter::escape( $this->partner ) . ' in the ' . self::TEAM . ' Spacefast team? [y/N]</question> ', false );
		if ( true !== $this->getHelper( 'question' )->ask( $input, $output, $question ) ) {
			$output->writeln( '<comment>Command aborted by user.</comment>' );
			exit( 2 );
		}
	}

	/**
	 * {@inheritDoc}
	 */
	protected function execute( InputInterface $input, OutputInterface $output ): int {
		$version = new Process( array( 'sf', '--version' ) );
		$version->run();
		if ( ! $version->isSuccessful() ) {
			$output->writeln( '<error>This command needs the Spacefast CLI (`sf`). Install it, then sign in with `sf login`.</error>' );
			return Command::FAILURE;
		}

		$space = array( '--team', self::TEAM, '--space', $this->slug );

		// Look for the Space first: a rerun finishes a hub that a stopped run left half made.
		$existing = $this->run_sf( array_merge( array( 'share', 'show' ), $space ) );
		if ( null === $existing['error'] ) {
			// HUB_PARTNER isn't secret, so its value can be read back.
			$variables = $this->run_sf( array_merge( array( 'env', 'list', '--show-values' ), $space ) );
			if ( null !== $variables['error'] ) {
				return $this->fail( $output, "Could not read the variables of $this->slug", $variables['error'] );
			}
			$current = \array_column( $variables['data']['variables'] ?? array(), 'value', 'name' )['HUB_PARTNER'] ?? null;
			if ( null === $current ) {
				$output->writeln( "<error>$this->slug already exists and isn't a partner hub. Choose another slug.</error>" );
				return Command::FAILURE;
			}
			if ( $current !== $this->partner ) {
				$output->writeln( "<error>$this->slug is already the hub for " . OutputFormatter::escape( (string) $current ) . '. Choose another slug.</error>' );
				return Command::FAILURE;
			}
			$output->writeln( "<comment>$this->slug already exists. Finishing its setup.</comment>" );
		} elseif ( 'not_found' === ( $existing['error']['code'] ?? null ) ) {
			$output->writeln( "<fg=magenta;options=bold>Creating the Space $this->slug.</>" );
			$created = $this->run_sf( array( 'spaces', 'create', '--team', self::TEAM, '--name', "$this->partner hub", '--slug', $this->slug, '--no-save-state' ) );
			if ( null !== $created['error'] ) {
				return $this->fail( $output, "Could not create the Space $this->slug", $created['error'] );
			}
		} else {
			return $this->fail( $output, "Could not check whether $this->slug exists", $existing['error'] );
		}

		// The variables come before the repository, so the first build already has them.
		$output->writeln( '<fg=magenta;options=bold>Setting the hub\'s variables.</>' );
		foreach ( array(
			'HUB_PARTNER'     => $this->partner,
			'HUB_ENVIRONMENT' => 'production',
		) as $name => $value ) {
			$set = $this->run_sf( array_merge( array( 'env', 'set', $name, $value, '--no-secret' ), $space ) );
			if ( null !== $set['error'] ) {
				return $this->fail( $output, "Could not set $name", $set['error'] );
			}
		}

		$output->writeln( '<fg=magenta;options=bold>Connecting ' . self::REPOSITORY . ' and starting the first build.</>' );
		$connected = $this->run_sf(
			array_merge(
				array( 'git', 'connect' ),
				$space,
				array(
					'--provider',
					'github',
					'--repository',
					self::REPOSITORY,
					'--production-branch',
					self::BRANCH,
					'--default-branch',
					self::BRANCH,
					'--root-directory',
					self::ROOT_DIRECTORY,
					'--auto-deploy-production',
					'--no-auto-deploy-previews',
					'--sync',
					'--build-now',
				)
			)
		);
		if ( null !== $connected['error'] ) {
			return $this->fail( $output, 'Could not connect ' . self::REPOSITORY, $connected['error'] );
		}

		$output->writeln( "<fg=green;options=bold>The partner hub $this->slug is set up: https://$this->slug.space.fast/</>" );
		$output->writeln( 'Follow its build with: sf builds list --team ' . self::TEAM . " --space $this->slug" );
		return Command::SUCCESS;
	}

	// endregion

	// region HELPERS

	/**
	 * Runs a Spacefast CLI command and decodes its JSON result.
	 *
	 * @param   string[] $arguments The arguments after `sf`.
	 *
	 * @return  array{data: array|null, error: array|null}
	 */
	private function run_sf( array $arguments ): array {
		$process = new Process( \array_merge( array( 'sf' ), $arguments, array( '--json', '--non-interactive' ) ), \sys_get_temp_dir(), null, null, 300 );
		$process->run();

		// `sf` prints a result to stdout and an error to stderr, both as JSON.
		$result = \json_decode( $process->getOutput(), true );
		if ( ! \is_array( $result ) ) {
			$result = \json_decode( $process->getErrorOutput(), true );
		}
		if ( ! \is_array( $result ) ) {
			$message = \trim( $process->getErrorOutput() ) ?: 'sf exited with code ' . $process->getExitCode() . ' and no JSON result.';
			return array(
				'data'  => null,
				'error' => array( 'message' => $message ),
			);
		}

		if ( isset( $result['error'] ) || ! $process->isSuccessful() ) {
			return array(
				'data'  => null,
				'error' => (array) ( $result['error'] ?? array( 'message' => 'sf exited with code ' . $process->getExitCode() . '.' ) ),
			);
		}

		return array(
			'data'  => (array) ( $result['data'] ?? array() ),
			'error' => null,
		);
	}

	/**
	 * Reports a failed Spacefast CLI command.
	 *
	 * @param   OutputInterface $output  The output object.
	 * @param   string          $context What the command was doing.
	 * @param   array           $error   The error `sf` reported.
	 *
	 * @return  integer
	 */
	private function fail( OutputInterface $output, string $context, array $error ): int {
		$detail = $error['remoteMessage'] ?? $error['message'] ?? 'unknown error';
		$output->writeln( "<error>$context: $detail</error>" );
		return Command::FAILURE;
	}

	/**
	 * Prompts the user for the Space's slug.
	 *
	 * @param   InputInterface  $input  The input object.
	 * @param   OutputInterface $output The output object.
	 *
	 * @return  string|null
	 */
	private function prompt_slug_input( InputInterface $input, OutputInterface $output ): ?string {
		$question = new Question( '<question>Enter the hub\'s slug, which is also its address (<slug>.space.fast):</question> ' );
		return $this->getHelper( 'question' )->ask( $input, $output, $question );
	}

	/**
	 * Prompts the user for the partner's name.
	 *
	 * @param   InputInterface  $input  The input object.
	 * @param   OutputInterface $output The output object.
	 *
	 * @return  string|null
	 */
	private function prompt_partner_input( InputInterface $input, OutputInterface $output ): ?string {
		$question = new Question( '<question>Enter the partner\'s name, as the hub shows it:</question> ' );
		return $this->getHelper( 'question' )->ask( $input, $output, $question );
	}

	// endregion
}
