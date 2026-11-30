<?php
/**
 * Copies exposed files to the local disk, verifies each copy, then removes the file from the site.
 *
 * @package WPCOMSpecialProjects\CLI\Command
 */

namespace WPCOMSpecialProjects\CLI\Command;

use phpseclib3\Net\SFTP;
use phpseclib3\Net\SSH2;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use WPCOMSpecialProjects\CLI\Helper\Abstract_Fleet_Command;
use WPCOMSpecialProjects\CLI\Helper\Exposed_Files;

/**
 * Copies each exposed file down over SFTP, checks the copy against a SHA-256 taken on the server, and
 * only then deletes the file from the site. Every file is recorded in a manifest next to the copies,
 * so any of them can be handed back to the partner.
 *
 * Two ways to pick the files:
 * - Name one or more sites: the site is scanned as `site:scan-exposed-files` does, and every public
 *   file it finds is handled, harmless ones aside.
 * - `--files=<csv>`: the files listed, e.g. a scan's `--export`. Needs `site_id` and `path` columns.
 *
 * A file is never deleted unless its copy matches. Symlinks, directories, PHP files and WordPress
 * core, plugin and theme paths are refused. After a delete, the file is purged from the edge cache and
 * requested once over HTTPS to confirm it is no longer served.
 *
 * Examples:
 *   team51 site:quarantine-exposed-files example.com --dry-run
 *   team51 site:quarantine-exposed-files example.com --backup-dir=~/exposed-files-quarantine
 *   team51 site:quarantine-exposed-files --files=example-files.csv --risk=high --backup-dir=~/exposed-files-quarantine --download-only
 */
#[AsCommand( name: 'site:quarantine-exposed-files' )]
final class Site_Exposed_Files_Quarantine extends Abstract_Fleet_Command {
	// region FIELDS AND CONSTANTS

	/**
	 * A site is settled once its files are gone. A download-only run settles nothing, so the run that
	 * deletes still visits the site; the copies already made are reused, not downloaded again.
	 *
	 * @var string[]
	 */
	protected const SETTLED_STATUSES = array( 'removed', 'unchanged' );

	/**
	 * {@inheritDoc}
	 */
	protected const FOLLOW_UP_STATUSES = array( 'partial' );

	/**
	 * {@inheritDoc}
	 */
	protected const REPORT_COLUMNS = array( 'files', 'handled', 'bytes', 'details' );

	/**
	 * Listing a big uploads directory, or hashing a multi-gigabyte archive on the server, takes a while.
	 *
	 * @var int
	 */
	protected const SSH_TIMEOUT = 600;

	/**
	 * Free space kept on the local disk on top of what a download needs, in bytes.
	 *
	 * @var int
	 */
	private const DISK_MARGIN = 2147483648;

	/**
	 * Paths that are part of WordPress itself and never removed, whatever the CSV says.
	 *
	 * @var string[]
	 */
	private const PROTECTED_PREFIXES = array( 'wp-admin/', 'wp-includes/', '__wp__/', 'wp-content/plugins/', 'wp-content/themes/', 'wp-content/mu-plugins/' );

	/**
	 * The files to handle from `--files`, keyed by WPCOM site ID. Empty when the sites are named.
	 *
	 * @var array<string, string[]>
	 */
	private array $files = array();

	/**
	 * The sites named as arguments, whose public files are found by scanning them.
	 *
	 * @var string[]
	 */
	private array $named_sites = array();

	/**
	 * The risk levels to handle.
	 *
	 * @var string[]
	 */
	private array $risks = array();

	/**
	 * Where the copies go: `<backup-dir>/<host>/<path>`, with `manifest.jsonl` at the top.
	 *
	 * @var string
	 */
	private string $backup_dir = '';

	/**
	 * Whether to copy the files without removing them from the sites.
	 *
	 * @var bool
	 */
	private bool $download_only = false;

	/**
	 * The ledger made for a run on named sites, removed when the run ends.
	 *
	 * @var string|null
	 */
	private ?string $run_ledger = null;

	/**
	 * Where each file's outcome is printed as it happens, on a run on named sites.
	 *
	 * @var OutputInterface|null
	 */
	private ?OutputInterface $output = null;

	// endregion

	// region INHERITED METHODS

	/**
	 * {@inheritDoc}
	 */
	protected function configure(): void {
		$this->setDescription( 'Copies exposed files to your computer, verifies each copy, then removes the file from the site.' )
			->setHelp( "Name a site to scan it and handle every public file found (harmless ones aside), or pass --files with a CSV that has `site_id` and `path` columns, such as the export of site:scan-exposed-files.\n\nFor each file: hashes it on the server, downloads it over SFTP to `<backup-dir>/<host>/<path>`, checks the copy's SHA-256, deletes the file on the server, purges it from the edge cache, and confirms over HTTPS that it is no longer served. Every file is recorded in `<backup-dir>/manifest.jsonl`. Run with --dry-run first to see the list." )
			->addArgument( 'site', InputArgument::OPTIONAL | InputArgument::IS_ARRAY, 'Domain or WPCOM ID of the site(s) to clean up. Leave out to use --files.' )
			->addOption( 'files', null, InputOption::VALUE_REQUIRED, 'A CSV of the files to handle, with `site_id` and `path` columns (paths relative to the web root), e.g. the export of site:scan-exposed-files.' )
			->addOption( 'risk', null, InputOption::VALUE_REQUIRED, 'Only the files at these risk levels, comma-separated (`high`, `medium`, `low`, `harmless`), or `all`. Rows of a CSV without a `risk` or `priority` column are always handled.', 'high,medium,low' )
			->addOption( 'backup-dir', null, InputOption::VALUE_REQUIRED, 'Where the copies and the manifest go. Keep it on an encrypted disk, outside any synced folder. Required unless this is a dry run.' )
			->addOption( 'download-only', null, InputOption::VALUE_NONE, 'Copy and verify the files, but leave them on the sites.' );

		parent::configure();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @throws \InvalidArgumentException If both or neither of named sites and --files are given, or --risk is not understood.
	 */
	protected function initialize( InputInterface $input, OutputInterface $output ): void {
		parent::initialize( $input, $output );

		$this->named_sites = \array_values( \array_filter( \array_map( 'trim', (array) $input->getArgument( 'site' ) ) ) );
		$has_files         = '' !== (string) $input->getOption( 'files' );
		if ( ! empty( $this->named_sites ) && ( $has_files || null !== $this->sites_spec ) ) {
			throw new \InvalidArgumentException( 'Name the sites as arguments, or use --files (narrowed with --sites if needed), not both.' );
		}
		if ( empty( $this->named_sites ) && ! $has_files ) {
			throw new \InvalidArgumentException( 'Name a site, e.g. `team51 site:quarantine-exposed-files example.com --dry-run`, or pass a CSV of files with --files.' );
		}

		$this->risks = \array_values( \array_filter( \array_map( 'trim', \explode( ',', \strtolower( (string) $input->getOption( 'risk' ) ) ) ) ) );
		$unknown     = \array_diff( $this->risks, Exposed_Files::RISKS, array( 'all' ) );
		if ( empty( $this->risks ) || ! empty( $unknown ) ) {
			throw new \InvalidArgumentException( 'The --risk must list `high`, `medium`, `low` or `harmless`, or be `all`.' );
		}
		if ( \in_array( 'all', $this->risks, true ) ) {
			$this->risks = Exposed_Files::RISKS;
		}

		if ( ! empty( $this->named_sites ) ) {
			$this->sites_spec = \implode( ',', $this->named_sites );
			// Named sites are scanned afresh every time, so an earlier run must not skip them.
			if ( null === $input->getOption( 'log' ) ) {
				$this->run_ledger  = \tempnam( \sys_get_temp_dir(), 'team51-quarantine-' );
				$this->ledger_path = (string) $this->run_ledger;
			}
		}
	}

	/**
	 * {@inheritDoc}
	 */
	protected function execute( InputInterface $input, OutputInterface $output ): int {
		try {
			return parent::execute( $input, $output );
		} finally {
			if ( null !== $this->run_ledger && \is_file( $this->run_ledger ) ) {
				\unlink( $this->run_ledger );
			}
		}
	}

	/**
	 * {@inheritDoc}
	 */
	protected function prepare( InputInterface $input, OutputInterface $output ): bool {
		$this->download_only = (bool) $input->getOption( 'download-only' );

		$backup_dir = (string) $input->getOption( 'backup-dir' );
		if ( ! $this->dry_run ) {
			if ( '' === $backup_dir ) {
				$output->writeln( '<error>Pass --backup-dir: no file is removed without a copy.</error>' );
				return false;
			}
			$backup_dir = \rtrim( (string) \preg_replace( '#^~(?=/|$)#', (string) \getenv( 'HOME' ), $backup_dir ), '/' );
			if ( ! \is_dir( $backup_dir ) && ! \mkdir( $backup_dir, 0700, true ) ) {
				$output->writeln( "<error>Could not create the backup directory $backup_dir.</error>" );
				return false;
			}
			if ( ! \is_writable( $backup_dir ) ) {
				$output->writeln( "<error>The backup directory $backup_dir cannot be written.</error>" );
				return false;
			}
			$this->backup_dir = (string) \realpath( $backup_dir );
		}

		if ( ! empty( $this->named_sites ) ) {
			$this->output = $output;
			// The report of a run on named sites goes with the copies, rather than wherever the command ran.
			if ( null === $input->getOption( 'report' ) ) {
				$this->report_path    = ( '' !== $this->backup_dir ? $this->backup_dir : \sys_get_temp_dir() ) . '/report-' . \gmdate( 'Y-m-d-His' ) . '.csv';
				$this->follow_up_path = \preg_replace( '/\.csv$/', $this->dry_run ? '-dry-run-follow-up.csv' : '-follow-up.csv', $this->report_path );
			}
			return true;
		}

		$csv  = (string) $input->getOption( 'files' );
		$rows = \is_readable( $csv ) ? $this->read_csv( $csv, $output ) : null;
		if ( null === $rows ) {
			$output->writeln( "<error>Could not read the CSV of files at $csv.</error>" );
			return false;
		}

		foreach ( $rows as $row ) {
			// A scan export made with --all also lists files the scan found were not served; those stay. Harmless
			// files are exported as `skipped`, since they're never checked, so they stay unless asked for.
			$public = \strtolower( $row['public'] ?? '' );
			if ( 'no' === $public || ( 'skipped' === $public && ! \in_array( 'harmless', $this->risks, true ) ) ) {
				continue;
			}
			$risk = \strtolower( $row['risk'] ?? $row['priority'] ?? '' );
			if ( '' === $risk || \in_array( $risk, $this->risks, true ) ) {
				$this->files[ $row['site_id'] ][] = $row['path'];
			}
		}
		$this->files = \array_map( 'array_unique', $this->files );

		$count = \array_sum( \array_map( 'count', $this->files ) );
		$output->writeln( \sprintf( '<comment>%d file(s) on %d site(s) selected from %s.</comment>', $count, \count( $this->files ), $csv ) );

		return 0 < $count;
	}

	/**
	 * {@inheritDoc}
	 */
	protected function filter_sites( array $sites, OutputInterface $output ): array {
		if ( ! empty( $this->named_sites ) ) {
			return $sites;
		}

		$missing = \array_diff( \array_keys( $this->files ), \array_map( 'strval', \array_keys( $sites ) ) );
		if ( ! empty( $missing ) && null === $this->sites_spec ) {
			$output->writeln( '<comment>In the CSV but not in the connected fleet, left for a person: ' . \implode( ', ', $missing ) . '</comment>' );
		}

		return \array_filter( $sites, fn( \stdClass $site ) => isset( $this->files[ (string) $site->userblog_id ] ) );
	}

	/**
	 * {@inheritDoc}
	 */
	protected function confirmation_message( int $count ): string {
		$which = empty( $this->named_sites ) ? "the files on $count site(s)" : "every public file found on $count site(s) (risk: " . \implode( ', ', $this->risks ) . ')';

		return match ( true ) {
			$this->dry_run       => \ucfirst( empty( $this->named_sites ) ? "preview $which?" : "scan and list $which?" ) . ' Nothing will be downloaded or removed.',
			$this->download_only => "Download $which to $this->backup_dir? Nothing will be removed.",
			default              => "Download $which to $this->backup_dir, then DELETE each one from the site once its copy is verified?",
		};
	}

	/**
	 * {@inheritDoc}
	 */
	protected function process_site( \stdClass $site, SSH2 $ssh, string $platform ): array {
		$root = $this->parse_tagged( $this->exec( $ssh, 'for d in /srv/htdocs htdocs /htdocs; do if [ -d "$d/wp-content" ]; then echo "ROOT=$d"; break; fi; done' )['output'] )['ROOT'][0] ?? '';
		if ( '' === $root ) {
			return $this->failure( self::REASON_ERROR, 'Could not find the web root over SSH.' );
		}

		$host = normalize_wpcom_site_host( (string) ( $site->siteurl ?? '' ) );
		$base = Exposed_Files::base_url( $site );
		// What the scan of a named site could not finish looking at, so the site is followed up rather than settled.
		[ $paths, $unfinished ] = empty( $this->named_sites ) ? array( $this->files[ (string) $site->userblog_id ], '' ) : $this->find_public_files( $ssh, $base );
		if ( empty( $paths ) ) {
			return array(
				'status' => '' === $unfinished || $this->dry_run ? 'unchanged' : 'partial',
				'note'   => 'no public files found' . ( Exposed_Files::RISKS === $this->risks ? '' : ' at risk ' . \implode( ', ', $this->risks ) ) . $unfinished,
			);
		}

		$sftp     = null;
		$details  = array();
		$problems = array();
		$tally    = array();
		$bytes    = 0;
		$live     = $ssh; // Replaced by a fresh connection if the server drops this one during a long download.
		try {
			foreach ( $paths as $path ) {
				try {
					[ $outcome, $size, $message ] = $this->handle_file( $site, $live, $sftp, $platform, $root, $host, $base, $path );
				} catch ( \Throwable $e ) {
					[ $outcome, $size, $message ] = array( 'failed', 0, $e->getMessage() );
				}

				$tally[ $outcome ] = ( $tally[ $outcome ] ?? 0 ) + 1;
				$bytes            += $size;
				$line              = "$path: $outcome" . ( 0 < $size ? ' (' . Exposed_Files::human_size( $size ) . ')' : '' ) . ( '' !== $message ? " - $message" : '' );
				$details[]         = $line;
				if ( '' !== $message ) {
					$problems[] = $line;
				}
				$this->output?->writeln( "  $line" );
			}
		} finally {
			$sftp?->disconnect();
			if ( $live !== $ssh ) {
				$live->disconnect();
			}
		}

		$failed   = ( $tally['failed'] ?? 0 ) + ( $tally['still-served'] ?? 0 );
		$gone     = $tally['gone'] ?? 0;
		$all_gone = \count( $paths ) === $gone;
		$status   = match ( true ) {
			$this->dry_run                    => 'previewed',
			0 < $failed || '' !== $unfinished => 'partial',
			$all_gone                         => 'unchanged',
			$this->download_only              => 'downloaded',
			default                           => 'removed',
		};

		return array(
			'status'  => $status,
			'note'    => \sprintf( '%d file(s), %s', \count( $paths ), \implode( ', ', \array_map( static fn( string $outcome, int $count ) => "$count $outcome", \array_keys( $tally ), $tally ) ) )
				. $unfinished
				. ( empty( $problems ) ? '' : ': ' . \implode( ' | ', $problems ) ),
			'columns' => array(
				'files'   => (string) \count( $paths ),
				'handled' => (string) ( \count( $paths ) - $failed - $gone ),
				'bytes'   => Exposed_Files::human_size( $bytes ),
				'details' => \implode( "\n", $details ),
			),
		);
	}

	// endregion

	// region HELPERS

	/**
	 * Scans a site and returns the public files at the risk levels asked for.
	 *
	 * @param   SSH2   $ssh  The connection.
	 * @param   string $base The scheme and host files are requested from.
	 *
	 * @throws  \RuntimeException If the site answers every check the same way, so nothing can be confirmed public.
	 *
	 * @return  array{ 0: string[], 1: string } Paths relative to the web root, and what the scan could not
	 *          finish looking at (empty when it looked at everything), ready to append to a note.
	 */
	private function find_public_files( SSH2 $ssh, string $base ): array {
		$tags   = $this->parse_tagged( $this->exec( $ssh, Exposed_Files::scan_script() )['output'] );
		$total  = (int) ( $tags['TOTAL'][0] ?? 0 );
		$capped = $total > Exposed_Files::MAX_FILES ? '; listing capped at ' . Exposed_Files::MAX_FILES . " of $total matches, so files past the cap were not looked at" : '';

		// Files the quarantine refuses, such as logs inside plugins, would only show up as failures.
		$files = Exposed_Files::classify( $tags['F'] ?? array() );
		$files = \array_filter( $files, fn( array $file ) => \in_array( $file['risk'], $this->risks, true ) && null === $this->refusal( $file['path'] ) );
		if ( empty( $files ) ) {
			return array( array(), $capped );
		}

		$refusal = Exposed_Files::refuses_checks( $base );
		if ( null !== $refusal ) {
			throw new \RuntimeException( "The site answers every check with $refusal, so the scan can't tell which files are public. Use site:scan-exposed-files --all --export and pass the files to remove with --files." );
		}

		$public = array();
		foreach ( \array_slice( $files, 0, Exposed_Files::MAX_PROBES ) as $file ) {
			if ( 'public' === Exposed_Files::probe( $base, $file['path'] )['state'] && ! Exposed_Files::is_shadowed( $base, $file['path'] ) ) {
				$public[] = $file['path'];
			}
		}

		$unchecked = \count( $files ) - Exposed_Files::MAX_PROBES;
		return array( $public, ( 0 < $unchecked ? "; $unchecked more not checked (over the limit of " . Exposed_Files::MAX_PROBES . ' checks), run it again once these are gone' : '' ) . $capped );
	}

	/**
	 * Copies, verifies and removes one file.
	 *
	 * @param   \stdClass $site     The fleet site record.
	 * @param   SSH2      $ssh      The SSH connection, replaced here if the server has dropped it.
	 * @param   SFTP|null $sftp     The SFTP connection, opened on first use and reused for the site.
	 * @param   string    $platform The site's platform.
	 * @param   string    $root     The web root as SSH sees it.
	 * @param   string    $host     The site's host, used as the local folder name.
	 * @param   string    $base     The scheme and host the file is served from.
	 * @param   string    $path     The file's path relative to the web root.
	 *
	 * @throws  \RuntimeException When a step fails; the file is left on the site.
	 *
	 * @return  array{ 0: string, 1: int, 2: string } The outcome (`gone`, `would-download`, `would-remove`,
	 *          `downloaded`, `removed`, `still-served`), the file's size, and what a person needs to know, if anything.
	 */
	private function handle_file( \stdClass $site, SSH2 &$ssh, ?SFTP &$sftp, string $platform, string $root, string $host, string $base, string $path ): array {
		$refusal = $this->refusal( $path );
		if ( null !== $refusal ) {
			throw new \RuntimeException( $refusal );
		}

		// Every command starts in the web root with the path in $f, quoted once here.
		$in_root = 'cd ' . \escapeshellarg( $root ) . ' && f=' . \escapeshellarg( $path );
		$this->ensure_ssh( $site, $platform, $ssh );
		$facts = $this->parse_tagged(
			$this->exec(
				$ssh,
				"$in_root && if [ -L \"\$f\" ]; then echo STATE=symlink; elif [ ! -e \"\$f\" ]; then echo STATE=missing; elif [ ! -f \"\$f\" ]; then echo STATE=not-a-file; else echo STATE=file; echo SIZE=\$(stat -c %s -- \"\$f\")"
				. ( $this->dry_run ? '' : '; echo SHA=$(sha256sum -- "$f" | cut -d" " -f1)' ) . '; fi'
			)['output']
		);

		$state = $facts['STATE'][0] ?? '';
		$size  = (int) ( $facts['SIZE'][0] ?? 0 );
		if ( 'missing' === $state ) {
			return array( 'gone', 0, '' );
		}
		if ( 'file' !== $state ) {
			throw new \RuntimeException( '' === $state ? 'could not read the file on the server' : "refused, it is a $state" );
		}
		if ( $this->dry_run ) {
			return array( $this->download_only ? 'would-download' : 'would-remove', $size, '' );
		}

		$sha = $facts['SHA'][0] ?? '';
		if ( 1 !== \preg_match( '/^[0-9a-f]{64}$/', $sha ) ) {
			throw new \RuntimeException( 'could not hash the file on the server' );
		}

		$local = $this->download( $site, $sftp, $platform, $host, $path, $size, $sha );
		if ( $this->download_only ) {
			$this->record( $site, $path, $size, $sha, $local, false, '' );
			return array( 'downloaded', $size, '' );
		}

		// The SSH connection sat idle for the whole download, and servers drop idle connections.
		$this->ensure_ssh( $site, $platform, $ssh );
		$gone = $this->exec( $ssh, "$in_root && rm -f -- \"\$f\" && [ ! -e \"\$f\" ] && echo GONE=1" );
		if ( 'GONE=1' !== $gone['output'] ) {
			$this->record( $site, $path, $size, $sha, $local, false, '' );
			throw new \RuntimeException( 'downloaded, but the delete failed' . ( '' !== $gone['error'] ? ' (' . $gone['error'] . ')' : '' ) );
		}

		// The edge cache keeps serving a deleted file until it is purged.
		$this->wp( $ssh, 'edge-cache purge ' . \escapeshellarg( Exposed_Files::file_url( $base, $path ) ) );
		$served = Exposed_Files::probe( $base, $path );
		$this->record( $site, $path, $size, $sha, $local, true, $served['state'] );

		if ( 'public' !== $served['state'] ) {
			return array( 'removed', $size, '' );
		}

		return array(
			'still-served',
			$size,
			'cloudflare' === $served['cache']
				? 'deleted, but the site\'s own Cloudflare cache still serves a copy: purge the URL in Cloudflare, or wait for it to expire'
				: 'deleted, but still served after an edge cache purge; check again in a few minutes',
		);
	}

	/**
	 * Downloads a file over SFTP, unless a verified copy is already there, and checks it against the server's hash.
	 *
	 * @param   \stdClass $site     The fleet site record.
	 * @param   SFTP|null $sftp     The SFTP connection, opened here on first use.
	 * @param   string    $platform The site's platform.
	 * @param   string    $host     The site's host.
	 * @param   string    $path     The path relative to the web root.
	 * @param   int       $size     The size on the server.
	 * @param   string    $sha      The SHA-256 on the server.
	 *
	 * @throws  \RuntimeException When the download fails or the copy does not match.
	 *
	 * @return  string The local path of the verified copy.
	 */
	private function download( \stdClass $site, ?SFTP &$sftp, string $platform, string $host, string $path, int $size, string $sha ): string {
		$local = "$this->backup_dir/$host/$path";
		if ( \is_file( $local ) ) {
			if ( \filesize( $local ) === $size && \hash_file( 'sha256', $local ) === $sha ) {
				return $local;
			}
			// A different file was copied to this path before; keep it and store this one beside it.
			$local .= '.' . \substr( $sha, 0, 12 );
			if ( \is_file( $local ) && \hash_file( 'sha256', $local ) === $sha ) {
				return $local;
			}
		}

		$free = \disk_free_space( $this->backup_dir );
		if ( false !== $free && $free < $size + self::DISK_MARGIN ) {
			throw new \RuntimeException( 'not enough free disk space for ' . Exposed_Files::human_size( $size ) );
		}

		if ( ! \is_dir( \dirname( $local ) ) && ! \mkdir( \dirname( $local ), 0700, true ) ) {
			throw new \RuntimeException( 'could not create the local folder' );
		}

		// Two attempts, reconnecting in between, since the SFTP connection can also be dropped while idle.
		$partial = "$local.part";
		$fetched = false;
		for ( $attempt = 1; $attempt <= 2 && ! $fetched; $attempt++ ) {
			if ( null === $sftp || ! $this->is_sftp_alive( $sftp ) ) {
				$sftp = $this->open_connection( $site, $platform, true );
			}
			try {
				$fetched = (bool) $sftp->get( $this->sftp_path( $sftp, $path ), $partial );
			} catch ( \Throwable ) {
				$fetched = false;
			}
			if ( ! $fetched && \is_file( $partial ) ) {
				\unlink( $partial );
			}
		}
		if ( ! $fetched ) {
			throw new \RuntimeException( 'the SFTP download failed' );
		}
		\chmod( $partial, 0600 );

		if ( \hash_file( 'sha256', $partial ) !== $sha ) {
			\unlink( $partial );
			throw new \RuntimeException( 'the copy does not match the file on the server' );
		}
		if ( ! \rename( $partial, $local ) ) {
			throw new \RuntimeException( 'could not move the verified copy into place' );
		}

		return $local;
	}

	/**
	 * Replaces the SSH connection with a fresh one if the server has dropped it.
	 *
	 * @param   \stdClass $site     The fleet site record.
	 * @param   string    $platform The site's platform.
	 * @param   SSH2      $ssh      The connection, replaced in place.
	 *
	 * @return  void
	 */
	private function ensure_ssh( \stdClass $site, string $platform, SSH2 &$ssh ): void {
		try {
			$alive = 'OK' === $this->exec( $ssh, 'echo OK' )['output'];
		} catch ( \Throwable ) {
			$alive = false;
		}

		if ( ! $alive ) {
			$ssh = $this->open_connection( $site, $platform, false );
		}
	}

	/**
	 * Whether an SFTP connection still answers.
	 *
	 * @param   SFTP $sftp The connection.
	 *
	 * @return  boolean
	 */
	private function is_sftp_alive( SFTP $sftp ): bool {
		try {
			return $sftp->isConnected() && false !== $sftp->stat( '.' );
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * Opens a connection with the identifier the base class used, so the cached credentials are reused
	 * and the site's password is not rotated again.
	 *
	 * @param   \stdClass $site     The fleet site record.
	 * @param   string    $platform The site's platform.
	 * @param   bool      $sftp     Whether to open SFTP rather than SSH.
	 *
	 * @throws  \RuntimeException If the connection cannot be opened.
	 *
	 * @return  SSH2 An SFTP connection when $sftp is true.
	 */
	private function open_connection( \stdClass $site, string $platform, bool $sftp ): SSH2 {
		$connection = match ( $platform ) {
			self::PLATFORM_WPCOM     => $sftp ? \WPCOM_Connection_Helper::get_sftp_connection( (string) $site->userblog_id ) : \WPCOM_Connection_Helper::get_ssh_connection( (string) $site->userblog_id ),
			self::PLATFORM_PRESSABLE => $sftp ? \Pressable_Connection_Helper::get_sftp_connection( $this->pressable_identifier( $site ) ) : \Pressable_Connection_Helper::get_ssh_connection( $this->pressable_identifier( $site ) ),
		};
		if ( null === $connection ) {
			throw new \RuntimeException( 'could not ' . ( $sftp ? 'open an SFTP' : 'reopen the SSH' ) . ' connection' );
		}
		$connection->setTimeout( self::SSH_TIMEOUT );

		return $connection;
	}

	/**
	 * The path of a file as the SFTP server sees it. The SFTP root differs from the SSH login directory.
	 *
	 * @param   SFTP   $sftp The connection.
	 * @param   string $path The path relative to the web root.
	 *
	 * @throws  \RuntimeException When the web root cannot be found over SFTP.
	 *
	 * @return  string
	 */
	private function sftp_path( SFTP $sftp, string $path ): string {
		foreach ( array( '/htdocs', 'htdocs', '/srv/htdocs' ) as $root ) {
			if ( $sftp->is_dir( "$root/wp-content" ) ) {
				return "$root/$path";
			}
		}

		throw new \RuntimeException( 'could not find the web root over SFTP' );
	}

	/**
	 * Why a path must not be touched, or null when it may be.
	 *
	 * @param   string $path The path relative to the web root.
	 *
	 * @return  string|null
	 */
	private function refusal( string $path ): ?string {
		$name = \strtolower( \basename( $path ) );

		return match ( true ) {
			'' === $path || \str_starts_with( $path, '/' ) || 1 === \preg_match( '#(^|/)\.\.?(/|$)|[\x00-\x1f]#', $path ) => 'refused, not a plain relative path',
			\str_ends_with( $name, '.php' ) || \in_array( $name, array( '.htaccess', '.user.ini', 'php.ini' ), true ) => 'refused, a file the site runs on',
			! empty( \array_filter( self::PROTECTED_PREFIXES, static fn( string $prefix ) => \str_starts_with( $path, $prefix ) ) ) => 'refused, inside WordPress core, a plugin or a theme',
			default => null,
		};
	}

	/**
	 * Appends one file to the manifest next to the copies.
	 *
	 * @param   \stdClass $site    The fleet site record.
	 * @param   string    $path    The path relative to the web root.
	 * @param   int       $size    The size in bytes.
	 * @param   string    $sha     The SHA-256.
	 * @param   string    $local   The local copy.
	 * @param   bool      $removed Whether the file was deleted from the site.
	 * @param   string    $served  What a request for it returned after the delete.
	 *
	 * @throws  \RuntimeException If the manifest cannot be written, since the copy would then be unaccounted for.
	 *
	 * @return  void
	 */
	private function record( \stdClass $site, string $path, int $size, string $sha, string $local, bool $removed, string $served ): void {
		$entry = \json_encode(
			array(
				'site_id'    => $site->userblog_id,
				'site'       => $site->siteurl ?? null,
				'path'       => $path,
				'size'       => $size,
				'sha256'     => $sha,
				'local'      => $local,
				'removed'    => $removed,
				'http_after' => $served,
				'timestamp'  => \gmdate( 'c' ),
			),
			JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
		);

		$manifest = "$this->backup_dir/manifest.jsonl";
		if ( false === $entry || false === \file_put_contents( $manifest, $entry . "\n", FILE_APPEND | LOCK_EX ) ) {
			throw new \RuntimeException( 'could not write the manifest' );
		}
		\chmod( $manifest, 0600 );
	}

	/**
	 * Reads the CSV of files, keeping the rows with a site ID and a path.
	 *
	 * Headers are matched loosely, so the scan's export (`Site ID`, `Path`, `Risk`) reads the same as
	 * `site_id`, `path`, `risk`.
	 *
	 * @param   string          $csv    The CSV path.
	 * @param   OutputInterface $output The output object.
	 *
	 * @return  array<int, array<string, string>>|null
	 */
	private function read_csv( string $csv, OutputInterface $output ): ?array {
		$handle = \fopen( $csv, 'r' );
		$header = false === $handle ? false : \fgetcsv( $handle, null, ',', '"', '' );
		$header = false === $header ? false : \array_map( static fn( ?string $column ) => \trim( (string) \preg_replace( '/[^a-z0-9]+/', '_', \strtolower( (string) $column ) ), '_' ), $header );
		if ( false === $header || ! \in_array( 'site_id', $header, true ) || ! \in_array( 'path', $header, true ) ) {
			$output->writeln( '<error>The CSV needs a header row with `site_id` and `path` columns.</error>' );
			false !== $handle && \fclose( $handle );
			return null;
		}

		$rows = array();
		while ( false !== ( $line = \fgetcsv( $handle, null, ',', '"', '' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			if ( \count( $line ) !== \count( $header ) ) {
				continue;
			}
			$row = \array_combine( $header, $line );
			if ( '' !== \trim( $row['site_id'] ) && '' !== \trim( $row['path'] ) ) {
				$rows[] = $row;
			}
		}
		\fclose( $handle );

		return $rows;
	}

	// endregion
}
