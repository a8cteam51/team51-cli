<?php

use phpseclib3\Net\SSH2;

// region CONSTANTS

const COPY_GUARD_PREFIX = '000-copy-guard-';

const COPY_GUARD_LIFETIME = 86400;

// endregion

// region API

/**
 * Runs a callback on a new SSH connection to a site, retrying while it returns null.
 *
 * @param   string   $platform The site's host, either `pressable` or `wpcom`.
 * @param   string   $site_id  The site's ID on that host.
 * @param   callable $callback Receives the connection and returns its result, or null to retry.
 * @param   integer  $attempts The number of attempts.
 *
 * @return  mixed  The callback's result, or null if every attempt failed.
 */
function run_on_site_ssh( string $platform, string $site_id, callable $callback, int $attempts = 3 ): mixed {
	$connection_helper = 'wpcom' === $platform ? WPCOM_Connection_Helper::class : Pressable_Connection_Helper::class;

	for ( $attempt = 1; $attempt <= $attempts; $attempt++ ) {
		if ( 1 < $attempt ) {
			sleep( 3 );
		}

		$ssh_connection = null;
		try {
			$ssh_connection = $connection_helper::get_ssh_connection( $site_id );
			if ( is_null( $ssh_connection ) ) {
				$connection_helper::forget_credentials( $site_id );
				continue;
			}

			$ssh_connection->setTimeout( 60 );
			$result = $callback( $ssh_connection );
			if ( ! is_null( $result ) ) {
				return $result;
			}
		} catch ( \Throwable $exception ) {
			console_writeln( '<comment>' . \Symfony\Component\Console\Formatter\OutputFormatter::escape( $exception->getMessage() ) . '</comment>' );
		} finally {
			$ssh_connection?->disconnect();
		}
	}

	return null;
}

/**
 * Builds the guard for copies of a site. Its expiry is counted on the server's clock.
 *
 * @param   SSH2 $ssh_connection The SSH connection to the source site.
 *
 * @return  stdClass|null  The guard's file `name` and `contents`, or null if the site's ID could not be read.
 */
function build_copy_guard( SSH2 $ssh_connection ): ?stdClass {
	$reply    = $ssh_connection->exec( "php -r 'echo \"SITE:\", getenv( \"ATOMIC_SITE_ID\" ), \":\", time(), \":\";'" );
	$scaffold = file_get_contents( __DIR__ . '/../scaffold/copy-guard.php' );
	if ( ! is_string( $reply ) || 1 !== preg_match( '/SITE:(\d+):(\d+):/', $reply, $matches ) || false === $scaffold ) {
		return null;
	}

	return (object) array(
		'name'     => COPY_GUARD_PREFIX . bin2hex( random_bytes( 4 ) ) . '.php',
		'contents' => strtr(
			$scaffold,
			array(
				'{{SOURCE_SITE_ID}}' => $matches[1],
				'{{EXPIRES}}'        => (string) ( (int) $matches[2] + COPY_GUARD_LIFETIME ),
			)
		),
	);
}

/**
 * Writes a guard to a site's mu-plugins directory, after checking it under a name WordPress does not load.
 *
 * On the source site the check runs the file: without WordPress it exits cleanly only if it does nothing there.
 *
 * @param   SSH2     $ssh_connection The SSH connection to the site.
 * @param   stdClass $guard          The guard to write.
 * @param   boolean  $is_source      Whether the site is the source rather than the copy.
 *
 * @return  boolean|null  Whether the guard is in place, or null if the reply could not be read.
 */
function write_copy_guard( SSH2 $ssh_connection, stdClass $guard, bool $is_source ): ?bool {
	$wp_content = get_ssh_site_root_path( $ssh_connection ) . '/wp-content';
	$mu_plugins = "$wp_content/mu-plugins";
	$temporary  = "$mu_plugins/.$guard->name.tmp";
	$check      = $is_source ? 'php' : 'php -l';
	$expired    = "find -H '$mu_plugins' -maxdepth 1 -type f -name '*" . COPY_GUARD_PREFIX . "*' -mmin +" . ( COPY_GUARD_LIFETIME / 60 ) . ' -delete';

	$reply = $ssh_connection->exec(
		"test -d '$wp_content' && mkdir -p '$mu_plugins'\n"
		. "$expired 2>/dev/null\n"
		. "cat > '$temporary' <<'TEAM51_COPY_GUARD'\n"
		. rtrim( $guard->contents ) . "\n"
		. "TEAM51_COPY_GUARD\n"
		. "if $check '$temporary' >/dev/null 2>&1 && mv -f '$temporary' '$mu_plugins/$guard->name' ; then echo 'GUARD:1' ; else rm -f '$temporary' ; echo 'GUARD:0' ; fi\n"
	);

	return read_copy_guard_reply( $reply );
}

/**
 * Returns whether a guard is in a site's mu-plugins directory.
 *
 * @param   SSH2     $ssh_connection The SSH connection to the site.
 * @param   stdClass $guard          The guard to look for.
 *
 * @return  boolean|null  Null if the reply could not be read.
 */
function has_copy_guard( SSH2 $ssh_connection, stdClass $guard ): ?bool {
	$file = get_ssh_site_root_path( $ssh_connection ) . "/wp-content/mu-plugins/$guard->name";

	return read_copy_guard_reply( $ssh_connection->exec( "test -f '$file' && echo 'GUARD:1' || echo 'GUARD:0'" ) );
}

/**
 * Deletes guards from a site's mu-plugins directory and checks that they are gone.
 *
 * @param   SSH2          $ssh_connection The SSH connection to the site.
 * @param   stdClass|null $guard          The guard to delete, or null for every guard, including ones the source carried.
 *
 * @return  true|null  Null if a guard is still there or the reply could not be read.
 */
function delete_copy_guard( SSH2 $ssh_connection, ?stdClass $guard = null ): true|null {
	$mu_plugins = get_ssh_site_root_path( $ssh_connection ) . '/wp-content/mu-plugins';
	$name       = $guard->name ?? COPY_GUARD_PREFIX . '*.php';
	$find       = "find -H '$mu_plugins' -maxdepth 1 -type f \\( -name '$name' -o -name '.$name.tmp' \\)";

	$reply = $ssh_connection->exec( "$find -delete ; if LEFT=$($find) && test -z \"\$LEFT\" ; then echo 'GUARD:0' ; else echo 'GUARD:1' ; fi" );

	return false === read_copy_guard_reply( $reply ) ? true : null;
}

/**
 * Reads the marker the guard commands print.
 *
 * @param   mixed $reply What the SSH connection returned.
 *
 * @return  boolean|null  Null if there is no marker.
 */
function read_copy_guard_reply( mixed $reply ): ?bool {
	return is_string( $reply ) && 1 === preg_match( '/GUARD:([01])/', $reply, $matches ) ? '1' === $matches[1] : null;
}

// endregion
