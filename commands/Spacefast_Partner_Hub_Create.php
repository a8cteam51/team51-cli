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
use WPCOMSpecialProjects\CLI\Helper\AutocompleteTrait;

/**
 * Creates a partner hub: a Space in the team-51 Spacefast team that builds the shared hub app in
 * a8cteam51/partner-hubs from trunk. The partner's name is a Space variable; everything else a hub
 * shows lives in its own database, so every hub runs the same code.
 *
 * It works through OpsOasis, whose Spacefast connection holds the team's API key, so it needs no
 * Spacefast login of its own.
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
				. \PHP_EOL . \PHP_EOL . 'It works through OpsOasis, which holds the team-51 Spacefast connection, so it needs no Spacefast login. The team\'s GitHub App installation on a8cteam51 has to be able to read a8cteam51/partner-hubs.'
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
		// Look for the Space first: a rerun finishes a hub that a stopped run left half made.
		$space = get_spacefast_space( $this->slug );
		if ( $space instanceof \stdClass ) {
			// HUB_PARTNER isn't secret, so OpsOasis answers it with its value.
			$variables = get_spacefast_space_variables( $this->slug );
			if ( null === $variables ) {
				$output->writeln( "<error>Could not read the variables of $this->slug.</error>" );
				return Command::FAILURE;
			}
			$current = \array_column( $variables, 'value', 'name' )['HUB_PARTNER'] ?? null;
			if ( null === $current ) {
				$output->writeln( "<error>$this->slug already exists and isn't a partner hub. Choose another slug.</error>" );
				return Command::FAILURE;
			}
			if ( $current !== $this->partner ) {
				$output->writeln( "<error>$this->slug is already the hub for " . OutputFormatter::escape( (string) $current ) . '. Choose another slug.</error>' );
				return Command::FAILURE;
			}
			$output->writeln( "<comment>$this->slug already exists. Finishing its setup.</comment>" );
		} elseif ( 404 === \API_Helper::$last_http_code ) {
			$output->writeln( "<fg=magenta;options=bold>Creating the Space $this->slug.</>" );
			$space = create_spacefast_space( $this->slug, "$this->partner hub" );
			if ( null === $space ) {
				$output->writeln( "<error>Could not create the Space $this->slug.</error>" );
				return Command::FAILURE;
			}
		} else {
			$output->writeln( "<error>Could not check whether $this->slug exists.</error>" );
			return Command::FAILURE;
		}

		// The variables come before the repository, so the first build already has them.
		$output->writeln( '<fg=magenta;options=bold>Setting the hub\'s variables.</>' );
		foreach ( array(
			'HUB_PARTNER'     => $this->partner,
			'HUB_ENVIRONMENT' => 'production',
		) as $name => $value ) {
			if ( null === set_spacefast_space_variable( $this->slug, $name, $value ) ) {
				$output->writeln( "<error>Could not set $name.</error>" );
				return Command::FAILURE;
			}
		}

		$output->writeln( '<fg=magenta;options=bold>Connecting ' . self::REPOSITORY . ' and starting a build.</>' );
		$connection = connect_spacefast_space_repository( $this->slug, self::REPOSITORY, self::BRANCH, self::ROOT_DIRECTORY );
		if ( null === $connection ) {
			$output->writeln( '<error>Could not connect ' . self::REPOSITORY . '.</error>' );
			return Command::FAILURE;
		}

		// Without a build the hub has nothing to serve until the next merge to trunk.
		if ( ! isset( $connection->build->id ) ) {
			$reason = OutputFormatter::escape( (string) ( $connection->build_error ?? 'no reason given' ) );
			$output->writeln( "<error>$this->slug is connected to " . self::REPOSITORY . ", but no build started: $reason Run the command again to retry.</error>" );
			return Command::FAILURE;
		}

		$url = ( $space->url ?? '' ) ?: "https://$this->slug.space.fast/";
		$output->writeln( "<fg=green;options=bold>The partner hub $this->slug is set up: $url</>" );
		$output->writeln( "Build {$connection->build->id} is {$connection->build->status}." );
		return Command::SUCCESS;
	}

	// endregion

	// region HELPERS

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
