<?php

namespace WPCOMSpecialProjects\CLI\Helper;

/**
 * What `site:scan-exposed-files` and `site:quarantine-exposed-files` share: the script that lists
 * candidate files on a site, the rules that say how risky each one is, and the HTTP check that says
 * whether the site serves it.
 *
 * The rules come from cleaning up the fleet in 2026: what was found, what turned out to hold
 * personal data, and what was only noise.
 */
final class Exposed_Files {
	// region FIELDS AND CONSTANTS

	/**
	 * Risk levels, most serious first. `harmless` files are listed only on request.
	 *
	 * @var string[]
	 */
	public const RISKS = array( 'high', 'medium', 'low', 'harmless' );

	/**
	 * Categories, most sensitive first.
	 *
	 * @var string[]
	 */
	public const CATEGORIES = array( 'sql', 'wxr', 'backup', 'log', 'csv' );

	/**
	 * The most files listed per site, so a site with a huge uploads directory can't flood the run. XML files
	 * that aren't WordPress exports don't count toward it, and plugin and theme folders, where most of the
	 * noise is, are listed last, so the cap cuts those before a leftover export elsewhere.
	 *
	 * @var int
	 */
	public const MAX_FILES = 20000;

	/**
	 * The most files checked over HTTP per site. The riskiest are checked first.
	 *
	 * @var int
	 */
	public const MAX_PROBES = 200;

	/**
	 * The user agent of every request, so the checks can be told apart in the site's logs.
	 *
	 * @var string
	 */
	public const USER_AGENT = 'team51-exposed-files-scan';

	/**
	 * The file names worth a look, matched case-insensitively by `find -iname`.
	 *
	 * @var string[]
	 */
	private const NAME_PATTERNS = array(
		// Database dumps.
		'*.sql',
		'*.sql.*',
		'*.mysql',
		'*.dump',
		'*.sqlite',
		'*.sqlite3',
		'*.db',
		// WordPress exports, told apart from sitemaps and feeds on the site.
		'*.xml',
		// Logs.
		'*.log',
		'*.log.*',
		'error_log',
		'php_errorlog',
		// Backups and archives.
		'*.wpress',
		'*.bak',
		'*.backup',
		'*.old',
		'*.orig',
		'*.save',
		'*.swp',
		'*.tar',
		'*.tgz',
		'*.gz',
		'*.bz2',
		'*.xz',
		'*.7z',
		'*.rar',
		'*.zip',
		'wp-config.php?*',
		'wp-config*.txt',
		// Data exports.
		'*.csv',
	);

	/**
	 * Directories never descended into: dependencies, repositories and the shared core symlink.
	 *
	 * @var string[]
	 */
	private const PRUNED_DIRECTORIES = array( 'node_modules', 'vendor', '.git', '__wp__' );

	/**
	 * Page caches, never descended into either. They hold thousands of compressed pages that would use up
	 * the listing cap before a real dump was reached.
	 *
	 * @var string[]
	 */
	private const PRUNED_PATHS = array( './wp-content/cache', './wp-content/boost-cache', './wp-content/et-cache', './wp-content/litespeed' );

	/**
	 * Code folders, listed after the rest of the site. They ship schema files, sample data and
	 * translations, nearly all of it noise, so they would otherwise use up the cap first.
	 *
	 * @var string[]
	 */
	private const CODE_DIRECTORIES = array( './wp-content/plugins', './wp-content/mu-plugins', './wp-content/themes' );

	/**
	 * Files that are public by design or hold nothing private, with the reason.
	 *
	 * @var array<string, string>
	 */
	private const HARMLESS = array(
		'#/wp-rollback#'           => 'WP Rollback plugin package (code only)',
		'#^wp-content/mmr/#'       => 'Merge Minify Refresh build log',
		'#demo-content|sample-data|/sample\.xml$|sample_products#i' => 'theme or plugin demo content',
		'#/complianz/cmp/#'        => 'Complianz public vendor list',
		'#/wpseo/sitemap#'         => 'Yoast sitemap copy',
		'#(^|/)README\.md\.bak$#i' => 'README backup',
	);

	/**
	 * Folders where plugins keep exports, imports, migrations and backups.
	 *
	 * @var string
	 */
	private const DATA_DIRECTORIES = '#/(wpallexport|wpallimport|wp-import-export(-lite)?|wp-migrate-db|ghost-exports|backups-dup-lite|backups-dup-pro|wpvividbackups|backwpup-[^/]+|ai1wm-backups|updraft|db-backup|backups?|content-exports|migration|imports?|webtoffee_export|smack_uci_uploads|admin-columns/export|mbe/csv|awesome-support/user_\d+)/#i';

	/**
	 * Folders a backup plugin writes to on a schedule. Deleting the files alone doesn't help.
	 *
	 * @var string
	 */
	private const SCHEDULED_BACKUPS = '#^wp-content/(backupwordpress-[^/]+-backups|updraft|ai1wm-backups|backups-dup-(lite|pro)|wpvividbackups|uploads/backwpup-[^/]+)/#';

	/**
	 * Folders that hold files people sent through a form.
	 *
	 * @var string
	 */
	private const FORM_UPLOADS = '#/(gravity_forms|wpforms|forminator|ninja-forms|fluentform)/#';

	/**
	 * Dated media library folders, old uploads folders and multisite ones included.
	 *
	 * @var string
	 */
	private const MEDIA_LIBRARY = '#^wp-content/[^/]*uploads[^/]*/(sites/\d+/)?\d{4}/\d{2}/|^wp-content/blogs\.dir/#';

	/**
	 * File names that suggest a dump, export or backup.
	 *
	 * @var string
	 */
	private const DATA_NAME = '/(\bdb\b|_db_|database|dump|backup|export|users?\b|members?|orders?|customers?|subscri|donor|payments?|\.sql)/i';

	/**
	 * File names that suggest a list of people.
	 *
	 * @var string
	 */
	private const PEOPLE_NAME = '/(user|member|donor|donation|payment|subscri|order|customer|guest|contact|email|attendee|registr|submission|survey|lead|youth|player|student|patient|client|comment)/i';

	/**
	 * The name WordPress.com gives an export download: `<site>.wordpress.com-YYYY-MM-DD-HH_MM_SS-<hash>.zip`.
	 * Anything may follow the timestamp, so copies renamed on download (`… (1).zip`, `…-1.zip`) still match.
	 *
	 * @var string
	 */
	private const WPCOM_EXPORT_NAME = '/\.wordpress\.com-\d{4}-\d{2}-\d{2}-\d{2}_\d{2}_\d{2}.*\.zip$/i';

	// endregion

	// region METHODS

	/**
	 * Builds the script run on a site. Each line it prints is one fact, tagged by prefix:
	 *
	 *   ROOT=<dir>                         the web root it listed
	 *   F=<wxr|->\t<size>\t<mtime>\t<path>  a matching file, path relative to the web root
	 *   TOTAL=<n>                          how many files matched before the cap
	 *   XML_SKIPPED=<n>                    how many XML files went unread, past the cap (only when some did)
	 *
	 * XML files are only reported, and counted toward the cap, when their first 4 KB look like a WordPress
	 * export. Only the first MAX_FILES XML files are read, so a site full of them can't run past the SSH
	 * timeout. Plugin and theme folders are listed after the rest of the site.
	 *
	 * @return  string
	 */
	public static function scan_script(): string {
		// phpcs:disable WordPress.WP.CapitalPDangit.MisspelledInText -- The export's namespace URL, matched literally.
		$script = <<<'SH'
ROOT=""
for d in /srv/htdocs htdocs /htdocs; do if [ -d "$d/wp-content" ]; then ROOT="$d"; break; fi; done
[ -z "$ROOT" ] && exit 0
cd "$ROOT" || exit 0
echo "ROOT=$ROOT"
{
	find . \( -type d \( {PRUNE} -o {CODE_PRUNE} \) -prune \) -o -type f \( {NAMES} \) -printf '%s\t%T@\t%p\n'
	for d in {CODE}; do
		[ -d "$d" ] && find "$d" \( -type d \( {PRUNE} \) -prune \) -o -type f \( {NAMES} \) -printf '%s\t%T@\t%p\n'
	done
} 2>/dev/null \
	| { xml=0; while IFS= read -r line; do
		p="${line#*	*	}"
		case "$p" in
			*.[xX][mM][lL])
				xml=$((xml + 1))
				[ "$xml" -gt {MAX} ] && continue
				if head -c 4096 -- "$p" 2>/dev/null | grep -qiE 'wxr_version|wordpress\.org/export'; then echo "F=wxr	$line"; fi ;;
			*) echo "F=-	$line" ;;
		esac
	done; [ "$xml" -gt {MAX} ] && echo "XML_SKIPPED=$((xml - {MAX}))"; } \
	| awk -v max={MAX} '/^F=/ { if (++n <= max) print; next } { print } END { print "TOTAL=" n + 0 }'
SH;
		// phpcs:enable WordPress.WP.CapitalPDangit.MisspelledInText

		return \strtr(
			$script,
			array(
				'{PRUNE}'      => \implode(
					' -o ',
					\array_merge(
						\array_map( static fn( string $name ) => '-name ' . \escapeshellarg( $name ), self::PRUNED_DIRECTORIES ),
						\array_map( static fn( string $path ) => '-path ' . \escapeshellarg( $path ), self::PRUNED_PATHS )
					)
				),
				'{CODE_PRUNE}' => \implode( ' -o ', \array_map( static fn( string $path ) => '-path ' . \escapeshellarg( $path ), self::CODE_DIRECTORIES ) ),
				'{CODE}'       => \implode( ' ', \array_map( 'escapeshellarg', self::CODE_DIRECTORIES ) ),
				'{NAMES}'      => \implode( ' -o ', \array_map( static fn( string $name ) => '-iname ' . \escapeshellarg( $name ), self::NAME_PATTERNS ) ),
				'{MAX}'        => (string) self::MAX_FILES,
			)
		);
	}

	/**
	 * What the script could not look at, ready to append to a note, or an empty string when it looked at
	 * everything. Either way the site can't be called clean.
	 *
	 * @param   array<string, string[]> $tags The script's output, by tag.
	 *
	 * @return  string
	 */
	public static function listing_gaps( array $tags ): string {
		$total   = (int) ( $tags['TOTAL'][0] ?? 0 );
		$skipped = (int) ( $tags['XML_SKIPPED'][0] ?? 0 );

		$gaps = array();
		if ( $total > self::MAX_FILES ) {
			$gaps[] = 'listing capped at ' . self::MAX_FILES . " of $total matches, so files past the cap were not looked at";
		}
		if ( 0 < $skipped ) {
			$gaps[] = "$skipped XML file(s) past the first " . self::MAX_FILES . ' were not read, so any WordPress exports among them were missed';
		}

		return empty( $gaps ) ? '' : '; ' . \implode( '; ', $gaps );
	}

	/**
	 * Turns the script's `F=` lines into files with a category and a risk, drops the expected noise, and
	 * sorts the rest, riskiest first.
	 *
	 * @param   string[] $lines The `F=` values: `<wxr|->\t<size>\t<mtime>\t<path>`.
	 *
	 * @return  array<int, array{ category: string, risk: string, reason: string, size: int, mtime: int, path: string }>
	 */
	public static function classify( array $lines ): array {
		$files = array();
		foreach ( $lines as $line ) {
			$parts = \explode( "\t", $line, 4 );
			if ( 4 !== \count( $parts ) ) {
				continue;
			}

			[ $flag, $size, $mtime, $path ] = $parts;

			$path     = \ltrim( (string) \preg_replace( '#^\./#', '', $path ), '/' );
			$category = self::category( $path, 'wxr' === $flag, (int) $size );
			if ( null === $category ) {
				continue;
			}

			[ $risk, $reason ] = self::assess( $path, $category );
			$files[]           = array(
				'category' => $category,
				'risk'     => $risk,
				'reason'   => $reason,
				'size'     => (int) $size,
				'mtime'    => (int) $mtime,
				'path'     => $path,
			);
		}

		\usort( $files, static fn( array $a, array $b ) => self::sort_key( $a ) <=> self::sort_key( $b ) );

		return $files;
	}

	/**
	 * How risky a file is, and why.
	 *
	 * @param   string $path     The path relative to the web root.
	 * @param   string $category The file's category.
	 *
	 * @return  array{ 0: string, 1: string } The risk (one of self::RISKS) and the reason.
	 */
	public static function assess( string $path, string $category ): array {
		$name = \basename( $path );

		foreach ( self::HARMLESS as $pattern => $reason ) {
			if ( 1 === \preg_match( $pattern, $path ) ) {
				return array( 'harmless', $reason );
			}
		}

		if ( 1 === \preg_match( '/^\.?wp-config/i', $name ) ) {
			return array( 'high', 'copy of wp-config.php: database password and salts' );
		}
		if ( 'log' === $category && 1 === \preg_match( '#^wp-content/(plugins|themes|mu-plugins)/#', $path ) ) {
			return array( 'low', 'log inside a plugin or theme, often shipped with it; remove it by hand if it holds site data' );
		}
		if ( 1 === \preg_match( self::SCHEDULED_BACKUPS, $path ) ) {
			return array( 'high', 'backup plugin archive; the plugin keeps writing new ones, so change its storage first' );
		}
		if ( 1 === \preg_match( self::FORM_UPLOADS, $path ) ) {
			return 1 === \preg_match( self::PEOPLE_NAME, $name )
				? array( 'high', 'form upload; name suggests a list of people' )
				: array( 'medium', 'file someone sent through a form; it belongs to a form entry' );
		}
		if ( 1 === \preg_match( self::MEDIA_LIBRARY, $path ) && \in_array( $category, array( 'csv', 'backup', 'log' ), true ) ) {
			return 1 === \preg_match( self::PEOPLE_NAME, $name )
				? array( 'high', 'media library file; name suggests a list of people' )
				: array( 'low', 'media library file; may be linked from a post on purpose' );
		}

		return match ( true ) {
			'sql' === $category => array( 'high', 'database dump' ),
			'wxr' === $category => array( 'high', 'WordPress export: authors\' emails, commenters\' emails and IPs, drafts' ),
			1 === \preg_match( self::DATA_DIRECTORIES, "/$path" ) => array( 'high', 'plugin or manual export, import or backup' ),
			\in_array( $category, array( 'backup', 'csv' ), true ) && 1 === \preg_match( self::DATA_NAME, $name ) => array( 'high', 'name suggests a dump, export or backup' ),
			'backup' === $category && 1 === \preg_match( '/\.wpress$/i', $name ) => array( 'high', 'All-in-One WP Migration site archive' ),
			'backup' === $category && 1 === \preg_match( self::WPCOM_EXPORT_NAME, $name ) => array( 'high', 'WordPress.com export download: authors\' emails, commenters\' emails and IPs, drafts' ),
			'backup' === $category && 1 === \preg_match( '/\.php\.(bak|backup|old|orig|save)$|\.php~$/i', $name ) => array( 'medium', 'renamed PHP file, served as readable source code' ),
			'csv' === $category && 1 === \preg_match( self::PEOPLE_NAME, $name ) => array( 'high', 'spreadsheet; name suggests a list of people' ),
			'csv' === $category => array( 'medium', 'spreadsheet; may list people' ),
			'log' === $category => array( 'low', 'log; may hold emails, IP addresses or server paths' ),
			default             => array( 'low', 'archive or leftover; contents unknown' ),
		};
	}

	/**
	 * The scheme and host files are requested from: the site URL without any subdirectory.
	 *
	 * @param   \stdClass $site The fleet site record.
	 *
	 * @return  string
	 */
	public static function base_url( \stdClass $site ): string {
		$url    = (string) ( $site->siteurl ?? '' );
		$scheme = \parse_url( $url, PHP_URL_SCHEME ) ?: 'https';
		$host   = \parse_url( $url, PHP_URL_HOST ) ?: normalize_wpcom_site_host( $url );

		return "$scheme://$host";
	}

	/**
	 * The public URL of a file.
	 *
	 * @param   string $base The scheme and host.
	 * @param   string $path The path relative to the web root.
	 *
	 * @return  string
	 */
	public static function file_url( string $base, string $path ): string {
		return $base . '/' . \implode( '/', \array_map( 'rawurlencode', \explode( '/', $path ) ) );
	}

	/**
	 * Asks for the first byte of a file and says whether the site serves it.
	 *
	 * A file served as-is answers 206 with a Content-Range, or 200 with a non-HTML body. Anything
	 * else (403, 404, a login page, an HTML error page) is not public.
	 *
	 * @param   string $base The scheme and host.
	 * @param   string $path The path relative to the web root.
	 *
	 * @return  array{ state: string, cache: string } The state (`public`, `blocked (<code>)`,
	 *          `html (<code>)` or `unreachable`), and which cache answered (`cloudflare`, `edge`, or empty).
	 */
	public static function probe( string $base, string $path ): array {
		$header = array();
		$handle = \curl_init( self::file_url( $base, $path ) );
		\curl_setopt_array(
			$handle,
			array(
				\CURLOPT_RANGE          => '0-0',
				// Some servers ignore the range and send the whole file, so stop at the first chunk.
				\CURLOPT_WRITEFUNCTION  => static fn( $curl, string $chunk ): int => 0, // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
				\CURLOPT_FOLLOWLOCATION => true,
				\CURLOPT_MAXREDIRS      => 3,
				\CURLOPT_CONNECTTIMEOUT => 10,
				\CURLOPT_TIMEOUT        => 20,
				\CURLOPT_USERAGENT      => self::USER_AGENT,
				\CURLOPT_HEADERFUNCTION => static function ( $curl, string $line ) use ( &$header ): int {
					// Each response in a redirect chain starts with a status line; only the last one's headers count.
					if ( \str_starts_with( $line, 'HTTP/' ) ) {
						$header = array();
					}
					$parts = \explode( ':', $line, 2 );
					if ( 2 === \count( $parts ) ) {
						$header[ \strtolower( \trim( $parts[0] ) ) ] = \trim( $parts[1] );
					}
					return \strlen( $line );
				},
			)
		);
		\curl_exec( $handle );
		$status = (int) \curl_getinfo( $handle, \CURLINFO_RESPONSE_CODE );
		\curl_close( $handle );

		$cache = match ( true ) {
			\in_array( \strtoupper( $header['cf-cache-status'] ?? '' ), array( 'HIT', 'STALE', 'UPDATING', 'REVALIDATED' ), true ) => 'cloudflare',
			1 === \preg_match( '/\b(HIT|STALE)\b/', $header['x-ac'] ?? '' ) => 'edge',
			default => '',
		};

		if ( 0 === $status ) {
			return array(
				'state' => 'unreachable',
				'cache' => '',
			);
		}

		$is_html = \str_contains( \strtolower( $header['content-type'] ?? '' ), 'text/html' );
		$state   = match ( true ) {
			// A redirect to a landing page also answers a range request, so HTML never counts.
			206 === $status && isset( $header['content-range'] ) && ! $is_html => 'public',
			200 === $status && ! $is_html                                      => 'public',
			$is_html && $status < 400                                          => "html ($status)",
			default                                                            => "blocked ($status)",
		};

		return array(
			'state' => $state,
			'cache' => $cache,
		);
	}

	/**
	 * Whether the site turns away the checks themselves, so "not public" can't be trusted.
	 *
	 * Asks for a file that doesn't exist. A site answers that with a 404; one behind a firewall or a bot
	 * challenge answers with the same refusal it gives every request, and one with a catch-all rule
	 * serves something for any path, so "public" would mean nothing either.
	 *
	 * @param   string $base The scheme and host.
	 *
	 * @return  string|null What the site answers every check with, e.g. `blocked (403)`, or null when the checks get through.
	 */
	public static function refuses_checks( string $base ): ?string {
		$state = self::probe( $base, 't51-probe-' . \bin2hex( \random_bytes( 6 ) ) . '.txt' )['state'];

		if ( 'public' === $state ) {
			return 'a file, even for paths that don\'t exist';
		}

		return 'unreachable' === $state || 1 === \preg_match( '/^blocked \((401|403|418|428|429|503)\)$/', $state ) ? $state : null;
	}

	/**
	 * Whether a URL for this file reaches a different file.
	 *
	 * The host serves the site's own uploads folder for any URL with `/wp-content/uploads/` in it,
	 * whatever comes before. So `old-site/wp-content/uploads/x.zip` answers with `wp-content/uploads/x.zip`,
	 * which says nothing about the leftover copy.
	 *
	 * @param   string $base The scheme and host.
	 * @param   string $path The path relative to the web root.
	 *
	 * @return  boolean
	 */
	public static function is_shadowed( string $base, string $path ): bool {
		if ( 1 !== \preg_match( '#^.+/(wp-content/uploads/.+)$#', $path, $matches ) ) {
			return false;
		}

		return 'public' === self::probe( $base, 't51-probe-' . \bin2hex( \random_bytes( 6 ) ) . '/' . $matches[1] )['state'];
	}

	/**
	 * A byte count, rounded for people.
	 *
	 * @param   int $bytes The size.
	 *
	 * @return  string
	 */
	public static function human_size( int $bytes ): string {
		$units = array( 'B', 'KB', 'MB', 'GB' );
		$power = $bytes > 0 ? \min( (int) \floor( \log( $bytes, 1024 ) ), \count( $units ) - 1 ) : 0;

		return \round( $bytes / ( 1024 ** $power ), 1 ) . ' ' . $units[ $power ];
	}

	// endregion

	// region HELPERS

	/**
	 * The category of one file, or null when it is expected noise.
	 *
	 * Inside plugins and themes, only logs, full backups and large dumps count: those directories ship
	 * schema files, sample data and translations. Pre-compressed assets, cache files and media archives
	 * in the dated uploads folders are left out.
	 *
	 * @param   string $path   The path relative to the web root.
	 * @param   bool   $is_wxr Whether the file looked like a WordPress export.
	 * @param   int    $size   The size in bytes.
	 *
	 * @return  string|null
	 */
	private static function category( string $path, bool $is_wxr, int $size ): ?string {
		$name = \strtolower( \basename( $path ) );

		if ( \str_ends_with( $name, '.xml' ) ) {
			$category = $is_wxr ? 'wxr' : null;
		} elseif ( 'thumbs.db' === $name || \str_ends_with( $name, '.php' ) || \preg_match( '/\.(js|css|html?|svg|json|map|txt|woff2?|ttf|eot)\.(gz|br)$/', $name ) ) {
			// Pre-compressed assets, and logs kept as PHP files so they execute instead of being served.
			$category = null;
		} elseif ( \preg_match( '/\.(sql(\..+)?|mysql|dump|sqlite3?|db)$/', $name ) ) {
			$category = 'sql';
		} elseif ( \preg_match( '/(\.log(\.[^\/]+)?|^error_log|^php_errorlog)$/', $name ) ) {
			$category = 'log';
		} elseif ( \str_ends_with( $name, '.csv' ) ) {
			$category = 'csv';
		} else {
			$category = 'backup';
		}

		if ( null === $category ) {
			return null;
		}

		// Page caches hold compressed copies of pages, but a log written there is still a log.
		if ( 'log' !== $category && \preg_match( '#^wp-content/(cache|boost-cache|et-cache|litespeed)/#', $path ) ) {
			return null;
		}

		// A zip in a dated media folder (any uploads directory, old ones included) came in through the media
		// library, as a download meant to be public.
		if ( 'backup' === $category && \preg_match( '#^wp-content/[^/]*uploads[^/]*/(sites/\d+/)?\d{4}/\d{2}/[^/]+\.zip$#', $path ) ) {
			return null;
		}

		// Feeds published on purpose for Facebook to fetch, and WooCommerce's bundled sample products.
		if ( 'csv' === $category && ( \str_contains( $path, '/facebook_for_woocommerce/' ) || 'sample_products.csv' === $name ) ) {
			return null;
		}

		if ( \preg_match( '#^wp-content/(plugins|themes|mu-plugins)/#', $path ) ) {
			$is_code_noise = match ( $category ) {
				'csv', 'wxr' => true,
				'sql'        => $size < 1048576,
				'backup'     => ! \preg_match( '/(\.wpress|wp-config.*)$/', $name ),
				default      => false,
			};
			if ( $is_code_noise ) {
				return null;
			}
		}

		return $category;
	}

	/**
	 * Sorts files by risk, then category, then size, largest first.
	 *
	 * @param   array $file The file.
	 *
	 * @return  array
	 */
	private static function sort_key( array $file ): array {
		return array( \array_search( $file['risk'], self::RISKS, true ), \array_search( $file['category'], self::CATEGORIES, true ), -$file['size'] );
	}

	// endregion
}
