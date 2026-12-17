<?php

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

// region API

/**
 * List 1Password accounts.
 *
 * @param   array $global_flags The global flags to pass to the command.
 *
 * @link    https://developer.1password.com/docs/cli/reference/management-commands/account#account-list
 *
 * @return  object[]|null
 */
function list_1password_accounts( array $global_flags = array() ): ?array {
	$command   = _build_1password_command_args( array( 'op', 'account', 'list' ), array(), array(), $global_flags );
	$command[] = '--format';
	$command[] = 'json';

	$json = _run_op_command( $command );
	return is_null( $json ) ? null : decode_json_content( $json );
}

/**
 * Lists the 1Password vaults the signed-in account can access.
 *
 * @param   array $global_flags The global flags to pass to the command.
 *
 * @link    https://developer.1password.com/docs/cli/reference/management-commands/vault#vault-list
 *
 * @return  object[]|null
 */
function list_1password_vaults( array $global_flags = array() ): ?array {
	$command   = _build_1password_command_args( array( 'op', 'vault', 'list' ), array(), array(), $global_flags );
	$command[] = '--format';
	$command[] = 'json';

	$json = _run_op_command( $command );
	return is_null( $json ) ? null : decode_json_content( $json );
}

/**
 * Lists 1Password items.
 *
 * @param   array $flags        The flags to filter the results by.
 * @param   array $global_flags The global flags to pass to the command.
 *
 * @link    https://developer.1password.com/docs/cli/reference/management-commands/item#item-list
 *
 * @return  object[]|null
 */
function list_1password_items( array $flags = array(), array $global_flags = array() ): ?array {
	$flags     = array_intersect_key( $flags, array_flip( array( 'categories', 'tags', 'vault', 'favorite', 'include-archive' ) ) );
	$command   = _build_1password_command_args( array( 'op', 'item', 'list' ), $flags, array( 'categories', 'tags', 'vault' ), $global_flags );
	$command[] = '--format';
	$command[] = 'json';

	$json = _run_op_command( $command );
	return is_null( $json ) ? null : decode_json_content( $json );
}

/**
 * Filters 1Password items based on a given search function.
 *
 * @param   callable $search_func  The function to use to search for the item. Must resolve to true for a valid item, false otherwise, and
 *                                 null if it could not tell, which fails the whole search.
 * @param   array    $flags        The flags to filter the results by.
 * @param   array    $global_flags The global flags to pass to the command.
 *
 * @return  object[]|null
 */
function search_1password_items( callable $search_func, array $flags = array(), array $global_flags = array() ): ?array {
	static $op_items = array();

	// Cache the list of items to search through for performance/rate-limiting reasons.
	$flags_hash = hash( 'sha256', encode_json_content( array_merge( $flags, $global_flags ) ) );
	if ( ! isset( $op_items[ $flags_hash ] ) || true !== ( $global_flags['cache'] ?? true ) ) {
		$op_items[ $flags_hash ] = list_1password_items( $flags, $global_flags );
		if ( is_null( $op_items[ $flags_hash ] ) ) {
			unset( $op_items[ $flags_hash ] );
			return null;
		}
	}

	// Search through the cached list for matching items. An item that could not be checked may be the one the caller
	// is looking for, so the search fails rather than reporting it as missing.
	$matches = array();
	foreach ( $op_items[ $flags_hash ] as $key => $op_item ) {
		$is_match = $search_func( $op_item );
		if ( is_null( $is_match ) ) {
			return null;
		}
		if ( $is_match ) {
			$matches[ $key ] = $op_item;
		}
	}

	return $matches;
}

/**
 * Creates a new 1Password item.
 *
 * @param   array   $fields       The fields to set on the new item.
 * @param   array   $flags        The flags to pass on to the command.
 * @param   array   $global_flags The global flags to pass to the command.
 * @param   boolean $dry_run      Perform a dry run of the command and return a preview of the resulting item.
 *
 * @return  object|null
 */
function create_1password_item( array $fields, array $flags, array $global_flags = array(), bool $dry_run = false ): ?object {
	$flags   = array_intersect_key(
		array_merge( $flags, array( 'dry-run' => $dry_run ) ),
		array_flip( array( 'title', 'url', 'template', 'category', 'tags', 'generate-password', 'vault', 'dry-run' ) )
	);
	$command = _build_1password_command_args( array( 'op', 'item', 'create' ), $flags, array( 'title', 'url', 'template', 'category', 'tags', 'vault' ), $global_flags );

	foreach ( $fields as $field => $value ) {
		$command[] = "$field=$value";
	}
	$command[] = '--format';
	$command[] = 'json';

	$json = _run_op_command( $command );
	return is_null( $json ) ? null : decode_json_content( $json );
}

/**
 * Returns details about a given 1Password item.
 *
 * @param   string $item_id      The ID of the item to get.
 * @param   array  $flags        The flags to pass on to the command.
 * @param   array  $global_flags The global flags to pass to the command.
 *
 * @link    https://developer.1password.com/docs/cli/reference/management-commands/item#item-get
 *
 * @return  object|null
 */
function get_1password_item( string $item_id, array $flags = array(), array $global_flags = array() ): ?object {
	$flags     = array_intersect_key( $flags, array_flip( array( 'fields', 'include-archive', 'otp', 'share-link', 'vault' ) ) );
	$command   = _build_1password_command_args( array( 'op', 'item', 'get', $item_id ), $flags, array( 'fields', 'vault' ), $global_flags );
	$command[] = '--format';
	$command[] = 'json';

	$json = _run_op_command( $command );
	return is_null( $json ) ? null : decode_json_content( $json );
}

/**
 * Edits a given 1Password item.
 *
 * @param   string  $item_id      The ID of the item to update.
 * @param   array   $fields       The fields to set on the item.
 * @param   array   $flags        The flags to pass on to the command.
 * @param   array   $global_flags The global flags to pass to the command.
 * @param   boolean $dry_run      Perform a dry run of the command and return a preview of the resulting item.
 *
 * @link    https://developer.1password.com/docs/cli/reference/management-commands/item#item-edit
 *
 * @return  object|null
 */
function update_1password_item( string $item_id, array $fields, array $flags = array(), array $global_flags = array(), bool $dry_run = false ): ?object {
	$flags   = array_intersect_key(
		array_merge( $flags, array( 'dry-run' => $dry_run ) ),
		array_flip( array( 'title', 'url', 'tags', 'generate-password', 'vault', 'dry-run' ) )
	);
	$command = _build_1password_command_args( array( 'op', 'item', 'edit', $item_id ), $flags, array( 'title', 'url', 'tags', 'vault' ), $global_flags );

	foreach ( $fields as $field => $new_value ) {
		$command[] = "$field=$new_value";
	}
	$command[] = '--format';
	$command[] = 'json';

	$json = _run_op_command( $command );
	return is_null( $json ) ? null : decode_json_content( $json );
}

/**
 * Deletes a given 1Password item either permanently or by archiving it.
 *
 * @param   string $item_id      The ID of the item to delete.
 * @param   array  $flags        The flags to pass on to the command.
 * @param   array  $global_flags The global flags to pass to the command.
 *
 * @link    https://developer.1password.com/docs/cli/reference/management-commands/item#item-delete
 *
 * @return  void
 */
function delete_1password_item( string $item_id, array $flags = array(), array $global_flags = array() ): void {
	$flags   = array_intersect_key( $flags, array_flip( array( 'archive', 'vault' ) ) );
	$command = _build_1password_command_args( array( 'op', 'item', 'delete', $item_id ), $flags, array( 'vault' ), $global_flags );

	_run_op_command( $command );
}

/**
 * Runs an `op` (1Password CLI) command with type-safe output handling and
 * a small retry loop for transient failures.
 *
 * Returns the command's STDOUT on success, or null on either an empty result or
 * a non-zero exit. Auth/permission errors fail fast; transient errors (timeouts,
 * connection refused, "temporarily unavailable") are retried up to 3 times with
 * a 5-second pause between attempts.
 *
 * @param   string[] $command The fully-built `op` command argument vector to execute.
 *
 * @internal
 * @return  string|null
 */
function _run_op_command( array $command ): ?string {
	// `op item create`/`edit` read a piped stdin as a JSON item template and abort with
	// "invalid JSON in piped input" when it isn't one. Symfony Process always wires the child's
	// stdin to a pipe, so run op through a minimal `sh` that points its stdin at /dev/null.
	// Passing the argument vector as an array (never a shell string) also sidesteps shell quoting
	// and Symfony's `"${:VAR}"` placeholder substitution.
	$command = array_merge( array( 'sh', '-c', 'exec "$@" < /dev/null', 'op' ), $command );

	for ( $attempt = 1; $attempt <= 3; $attempt++ ) {
		$process = new Process( $command );
		$process->setTimeout( 60 ); // op should never legitimately take longer.

		try {
			$process->run();
		} catch ( ProcessTimedOutException $e ) {
			// A wall-clock timeout is the same shape of failure as op reporting one internally — treat as transient.
			if ( 3 === $attempt ) {
				console_writeln( '❌ 1Password CLI timed out after 60s on all 3 attempts.' );
				return null;
			}
			console_writeln( "<comment>1Password CLI exceeded the 60s timeout (attempt $attempt/3), retrying in 5s…</comment>" );
			sleep( 5 );
			continue;
		}

		if ( $process->isSuccessful() ) {
			$stdout = $process->getOutput();
			return '' === $stdout ? null : $stdout;
		}

		$stderr       = $process->getErrorOutput();
		$is_transient = str_contains( $stderr, 'timed out' )
			|| str_contains( $stderr, 'timeout' )
			|| str_contains( $stderr, 'connection refused' )
			|| str_contains( $stderr, 'temporarily unavailable' );

		if ( ! $is_transient || 3 === $attempt ) {
			console_writeln( "❌ 1Password CLI failed (exit {$process->getExitCode()}): " . trim( $stderr ) );
			return null;
		}

		console_writeln( "<comment>1Password CLI hit a transient error (attempt $attempt/3), retrying in 5s…</comment>" );
		sleep( 5 );
	}

	return null;
}

/**
 * Prepares a 1Password command argument vector.
 *
 * @param   string[] $command      The base command argument vector (e.g. `array( 'op', 'item', 'get', $item_id )`).
 * @param   array    $flags        The flags to filter the results by.
 * @param   array    $value_flags  The flags that can have a value.
 * @param   array    $global_flags The global flags to pass to the command.
 *
 * @internal
 * @return  string[]
 */
function _build_1password_command_args( array $command, array $flags, array $value_flags, array $global_flags ): array {
	$global_flags = array_intersect_key( $global_flags, array_flip( array( 'account', 'cache', 'config', 'debug', 'encoding', 'iso-timestamps', 'session' ) ) );

	foreach ( $flags as $flag => $value ) {
		if ( in_array( $flag, $value_flags, true ) ) {
			$command[] = "--$flag";
			$command[] = implode( ',', (array) $value );
		} elseif ( $value ) {
			$command[] = "--$flag";
		}
	}
	foreach ( $global_flags as $flag => $value ) {
		if ( in_array( $flag, array( 'account', 'config', 'encoding', 'session' ), true ) ) {
			$command[] = "--$flag";
			$command[] = implode( ',', (array) $value );
		} elseif ( $value ) {
			$command[] = "--$flag";
		}
	}

	return $command;
}

// endregion

// region HELPERS

/**
 * Returns true if the given 1Password item is a match for the given URL. False otherwise.
 *
 * @param   object $op_item   The 1Password item object.
 * @param   string $match_url The URL to match the item against.
 *
 * @return  boolean
 */
function is_1password_item_url_match( object $op_item, string $match_url ): bool {
	$result = false;

	$match_host = trim( $match_url );
	if ( str_contains( $match_host, 'http' ) ) { // Strip away everything but the domain itself.
		$match_host = parse_url( $match_host, PHP_URL_HOST );
	} else { // Strip away endings like /wp-admin or /wp-login.php.
		$match_host = explode( '/', $match_host, 2 )[0];
	}

	$op_item_urls = property_exists( $op_item, 'urls' ) ? (array) $op_item->urls : array();
	foreach ( $op_item_urls as $op_item_url ) {
		$op_item_host = trim( $op_item_url->href );
		if ( str_contains( $op_item_host, 'http' ) ) { // Strip away everything but the domain itself.
			$op_item_host = parse_url( $op_item_host, PHP_URL_HOST );
		} else { // Strip away endings like /wp-admin or /wp-login.php.
			$op_item_host = explode( '/', $op_item_host, 2 )[0];
		}

		$result = is_case_insensitive_match( $match_host, $op_item_host );
		if ( $result ) {
			break;
		}
	}

	return $result;
}

// endregion
