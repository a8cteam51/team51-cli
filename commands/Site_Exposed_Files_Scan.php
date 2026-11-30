<?php
/**
 * Finds database dumps, WordPress exports, backups, logs and CSV exports on sites, and which of them anyone can download.
 *
 * @package WPCOMSpecialProjects\CLI\Command
 */

namespace WPCOMSpecialProjects\CLI\Command;

use phpseclib3\Net\SSH2;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use WPCOMSpecialProjects\CLI\Helper\Abstract_Fleet_Command;
use WPCOMSpecialProjects\CLI\Helper\Exposed_Files;
use WPCOMSpecialProjects\CLI\Helper\ExportTrait;

/**
 * Lists the files under a site's web root that tend to hold private data, rates how risky each one
 * is, then requests one byte of each over HTTPS to see whether the site serves it.
 *
 * Two ways to run it:
 * - Name one or more sites: prints a table of the public files, with `--all` for everything found and
 *   `--export` to save it. Nothing is written unless asked.
 * - `--sites=production` (or a list or CSV): scans the fleet with a resumable ledger and a CSV report,
 *   like every fleet command.
 *
 * Read-only. On the site it only lists files and reads the first few KB of XML files to tell a
 * WordPress export from a sitemap.
 *
 * Examples:
 *   team51 site:scan-exposed-files example.com
 *   team51 site:scan-exposed-files example.com --all --export=example-files.csv
 *   team51 site:scan-exposed-files --sites=production --log=scan-ledger.jsonl --report=scan-report.csv
 */
#[AsCommand( name: 'site:scan-exposed-files' )]
final class Site_Exposed_Files_Scan extends Abstract_Fleet_Command {
	use ExportTrait;

	// region FIELDS AND CONSTANTS

	/**
	 * {@inheritDoc}
	 */
	protected const READ_ONLY = true;

	/**
	 * Every outcome settles a site, so an interrupted fleet scan picks up where it stopped. Pass a
	 * fresh `--log` to scan the same sites again.
	 *
	 * @var string[]
	 */
	protected const SETTLED_STATUSES = array( 'exposed', 'unconfirmed', 'present', 'clean' );

	/**
	 * {@inheritDoc}
	 */
	protected const FOLLOW_UP_STATUSES = array( 'exposed', 'unconfirmed' );

	/**
	 * {@inheritDoc}
	 */
	protected const REPORT_COLUMNS = array( 'found', 'public', 'public_high', 'public_files', 'other_files' );

	/**
	 * Listing a big uploads directory takes a while.
	 *
	 * @var int
	 */
	protected const SSH_TIMEOUT = 300;

	/**
	 * The columns of the table and of the exported file.
	 *
	 * @var string[]
	 */
	private const COLUMNS = array( 'Site ID', 'Site', 'Public', 'Risk', 'Type', 'Path', 'Size', 'Modified', 'Why' );

	/**
	 * The sites named as arguments. Empty for a fleet scan.
	 *
	 * @var string[]
	 */
	private array $named_sites = array();

	/**
	 * Whether to list every file found, not only the public ones.
	 *
	 * @var bool
	 */
	private bool $show_all = false;

	// endregion

	// region INHERITED METHODS

	/**
	 * {@inheritDoc}
	 */
	protected function configure(): void {
		$this->setDescription( 'Finds database dumps, WordPress exports, backups, logs and CSV exports on sites, and which of them anyone can download (read-only).' )
			->setHelp( "Lists matching files under the web root over SSH, rates each one's risk, then requests one byte of each over HTTPS to see whether the site serves it.\n\nName a site to see its public files in a table. Use --sites for a fleet-wide scan with a ledger and a CSV report; sites with a public file are `exposed` and go on the follow-up list.\n\nTo copy the public files to your computer and remove them from the site, use site:quarantine-exposed-files." )
			->addArgument( 'site', InputArgument::OPTIONAL | InputArgument::IS_ARRAY, 'Domain or WPCOM ID of the site(s) to scan. Leave out for a fleet scan with --sites.' )
			->addOption( 'all', null, InputOption::VALUE_NONE, 'List every file found, including those that are not public and those known to be harmless.' );

		$this->configure_export_options( self::COLUMNS );

		parent::configure();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @throws \InvalidArgumentException If both or neither of named sites and --sites are given.
	 */
	protected function initialize( InputInterface $input, OutputInterface $output ): void {
		parent::initialize( $input, $output );

		$this->named_sites = \array_values( \array_filter( \array_map( 'trim', (array) $input->getArgument( 'site' ) ) ) );
		$this->show_all    = (bool) $input->getOption( 'all' );

		if ( ! empty( $this->named_sites ) && null !== $this->sites_spec ) {
			throw new \InvalidArgumentException( 'Name the sites as arguments or with --sites, not both.' );
		}
		if ( empty( $this->named_sites ) && null === $this->sites_spec ) {
			throw new \InvalidArgumentException( 'Name a site to scan, e.g. `team51 site:scan-exposed-files example.com`, or pass --sites=production for a fleet scan.' );
		}

		if ( ! empty( $this->named_sites ) ) {
			$this->initialize_export( $input, $output, 'exposed-files', self::COLUMNS );
		}
	}

	/**
	 * {@inheritDoc}
	 */
	protected function execute( InputInterface $input, OutputInterface $output ): int {
		if ( empty( $this->named_sites ) ) {
			return parent::execute( $input, $output );
		}

		$fleet = $this->fetch_fleet();
		if ( empty( $fleet ) ) {
			$output->writeln( '<error>Could not fetch the Jetpack-connected sites.</error>' );
			return Command::FAILURE;
		}

		[ $sites, $unmatched ] = resolve_wpcom_sites_from_identifiers( $this->named_sites, $fleet );
		foreach ( $unmatched as $identifier ) {
			$output->writeln( "<error>$identifier is not a Jetpack-connected site the CLI can reach.</error>" );
		}

		$rows    = array();
		$exposed = array();
		$failed  = ! empty( $unmatched );
		foreach ( $sites as $site ) {
			$label = $this->site_label( $site );
			$output->writeln( "<comment>Scanning $label ...</comment>" );

			try {
				$platform = $this->determine_platform( $site );
				$result   = null === $platform
					? $this->failure( self::REASON_EXTERNAL, 'Not on WordPress.com (Atomic) or Pressable, so out of the CLI\'s reach.' )
					: $this->run_site( $site, $platform );
			} catch ( \Throwable $e ) {
				$result = $this->failure( self::REASON_ERROR, 'Error: ' . $e->getMessage() );
			}

			if ( self::STATUS_FAILED === $result['status'] ) {
				$output->writeln( "<error>$label: {$result['note']}</error>" );
				$failed = true;
				continue;
			}

			$output->writeln( ( 'exposed' === $result['status'] ? '<comment>' : '<info>' ) . "$label: {$result['note']}" . ( 'exposed' === $result['status'] ? '</comment>' : '</info>' ) );
			if ( 'exposed' === $result['status'] ) {
				$exposed[] = normalize_wpcom_site_host( (string) $site->siteurl );
			}

			foreach ( $result['files'] ?? array() as $file ) {
				if ( $this->show_all || \in_array( $file['public'], array( 'yes', 'unconfirmed' ), true ) ) {
					$rows[] = array( $site->userblog_id, $label, $file['public'], $file['risk'], $file['category'], $file['path'], Exposed_Files::human_size( $file['size'] ), \gmdate( 'Y-m-d', $file['mtime'] ), $file['why'] );
				}
			}
		}

		if ( ! empty( $rows ) ) {
			// The site columns only matter when there is more than one site; the export always has them.
			$columns = \count( $sites ) > 1 ? \array_slice( self::COLUMNS, 1 ) : \array_slice( self::COLUMNS, 2 );
			output_table( $output, \array_map( static fn( array $row ) => \array_slice( $row, \count( self::COLUMNS ) - \count( $columns ) ), $rows ), $columns, $this->show_all ? 'Files found' : 'Public files' );
			$this->maybe_export( $output, self::COLUMNS, $rows );
		}

		if ( ! $this->show_all ) {
			$output->writeln( '<comment>Only public files are listed. Use --all to see every file found.</comment>' );
		}

		if ( ! empty( $exposed ) ) {
			$sites_argument = \implode( ' ', $exposed );
			$output->writeln( '' );
			$output->writeln( 'To copy the public files to your computer and remove them from the site, preview first, then run it for real:' );
			$output->writeln( "  team51 site:quarantine-exposed-files $sites_argument --dry-run" );
			$output->writeln( "  team51 site:quarantine-exposed-files $sites_argument --backup-dir=~/exposed-files-quarantine" );
		}

		return $failed ? Command::FAILURE : Command::SUCCESS;
	}

	/**
	 * {@inheritDoc}
	 */
	protected function process_site( \stdClass $site, SSH2 $ssh, string $platform ): array {
		$result = $this->exec( $ssh, Exposed_Files::scan_script() );
		$tags   = $this->parse_tagged( $result['output'] );

		if ( empty( $tags['ROOT'] ) ) {
			return $this->failure( self::REASON_ERROR, 'Could not find the web root over SSH (' . ( $result['error'] ?: 'no output' ) . ').' );
		}

		$files  = Exposed_Files::classify( $tags['F'] ?? array() );
		$total  = (int) ( $tags['TOTAL'][0] ?? \count( $files ) );
		$capped = $total > Exposed_Files::MAX_FILES ? '; listing capped at ' . Exposed_Files::MAX_FILES . " of $total matches, so files past the cap were not looked at" : '';
		if ( empty( $files ) ) {
			return array(
				'status'  => '' === $capped ? 'clean' : 'unconfirmed',
				'note'    => 'nothing found' . $capped,
				'columns' => array(
					'found'  => '0',
					'public' => '0',
				),
				'files'   => array(),
			);
		}

		$base    = Exposed_Files::base_url( $site );
		$refusal = Exposed_Files::refuses_checks( $base );
		$checked = 0;
		foreach ( $files as &$file ) {
			$file['why'] = $file['reason'];
			if ( 'harmless' === $file['risk'] ) {
				[ $file['public'], $file['state'] ] = array( 'skipped', 'not checked, harmless' );
			} elseif ( null !== $refusal ) {
				[ $file['public'], $file['state'] ] = array( 'unconfirmed', "the site answers every check with $refusal" );
			} elseif ( $checked >= Exposed_Files::MAX_PROBES ) {
				[ $file['public'], $file['state'] ] = array( 'unconfirmed', 'not checked, over the limit of ' . Exposed_Files::MAX_PROBES . ' checks' );
			} else {
				++$checked;
				$probe         = Exposed_Files::probe( $base, $file['path'] );
				$file['state'] = $probe['state'];
				if ( 'public' === $probe['state'] && Exposed_Files::is_shadowed( $base, $file['path'] ) ) {
					[ $file['public'], $file['state'] ] = array( 'no', 'its URL serves the site\'s own uploads folder instead' );
				} else {
					$file['public'] = 'public' === $probe['state'] ? 'yes' : 'no';
				}
			}
			if ( 'yes' !== $file['public'] && 'skipped' !== $file['public'] ) {
				$file['why'] .= " ({$file['state']})";
			}
		}
		unset( $file );

		$public = \array_filter( $files, static fn( array $file ) => 'yes' === $file['public'] );
		$high   = \array_filter( $public, static fn( array $file ) => 'high' === $file['risk'] );
		$lines  = \array_map( static fn( array $file ) => \sprintf( '%s %s:%s (%s, %s, %s)', $file['risk'], $file['category'], $file['path'], Exposed_Files::human_size( $file['size'] ), \gmdate( 'Y-m-d', $file['mtime'] ), $file['state'] ), $files );

		$harmless  = \count( \array_filter( $files, static fn( array $file ) => 'harmless' === $file['risk'] ) );
		$unchecked = null === $refusal ? \count( \array_filter( $files, static fn( array $file ) => 'unconfirmed' === $file['public'] ) ) : 0;
		$note      = \sprintf(
			'%d file(s) found, %d public (%d high risk)%s%s%s',
			\count( $files ),
			\count( $public ),
			\count( $high ),
			0 < $harmless ? ", $harmless known to be harmless" : '',
			0 < $unchecked ? ", $unchecked not checked (over the limit of " . Exposed_Files::MAX_PROBES . ' checks)' : '',
			$capped
		);
		if ( null !== $refusal ) {
			$note .= "; the site answers every check with $refusal, so whether the files are public is unconfirmed";
		}

		return array(
			// Anything the scan could not finish looking at puts the site on the follow-up list.
			'status'  => match ( true ) {
				! empty( $public )                                    => 'exposed',
				null !== $refusal || 0 < $unchecked || '' !== $capped => 'unconfirmed',
				default                                               => 'present',
			},
			'note'    => $note,
			'columns' => array(
				'found'        => (string) \count( $files ),
				'public'       => (string) \count( $public ),
				'public_high'  => (string) \count( $high ),
				'public_files' => \implode( "\n", \array_intersect_key( $lines, $public ) ),
				'other_files'  => \implode( "\n", \array_diff_key( $lines, $public ) ),
			),
			'files'   => $files,
		);
	}

	// endregion
}
