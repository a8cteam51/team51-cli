<?php

namespace WPCOMSpecialProjects\CLI\Mcp;

use PhpMcp\Server\Attributes\McpTool;
use PhpMcp\Schema\ToolAnnotations;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

/**
 * MCP Tool definitions for the Team51 CLI.
 *
 * These tools expose read-only and low/medium-risk write operations from the
 * Team51 CLI as MCP tools, allowing AI assistants to interact with WPCOM,
 * Pressable, GitHub, Jetpack, and DeployHQ services.
 *
 * High-risk operations are exposed only when explicitly needed and are marked
 * with ToolAnnotations so MCP clients can prompt/guard appropriately. This
 * includes WP-CLI execution tools, which are allowlisted and audit-logged.
 *
 * IMPORTANT: When adding new tools, keep in mind that STDOUT is reserved for
 * JSON-RPC communication. Use STDERR for any debug output.
 */
final class Team51McpTools {

	/**
	 * Seconds a clone tool waits for its clone command: creating the copy, waiting for SSH, installing Safety Net
	 * and confirming it usually takes 10-25 minutes, and connecting a Pressable clone to its branch waits up to
	 * 11 more for the first deploy.
	 *
	 * @var float
	 */
	private const CLONE_TIMEOUT = 3600;

	// region IDENTITY

	/**
	 * Whether the 1Password identity has been loaded.
	 *
	 * @var bool
	 */
	private static bool $identity_loaded = false;

	/**
	 * Ensures the Team51 identity (1Password credentials) is loaded.
	 *
	 * This is called lazily on the first tool invocation rather than at server
	 * startup, so that Cursor does not prompt for 1Password unlock just by
	 * opening a project.
	 *
	 * @return array|null Returns an error array if identity loading fails, null on success.
	 */
	private static function ensure_identity(): ?array {
		if ( self::$identity_loaded ) {
			return null;
		}

		try {
			require_once TEAM51_CLI_ROOT_DIR . '/load-identity.php';
			self::$identity_loaded = true;
			fwrite( STDERR, "[MCP] Identity loaded successfully.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			return null;
		} catch ( \Throwable $e ) {
			return array( 'error' => 'Failed to load Team51 identity (1Password): ' . $e->getMessage() );
		}
	}

	/**
	 * Runs a Team51 CLI command and returns a structured result.
	 *
	 * @param string     $command_name The command name, e.g. wpcom:create-site.
	 * @param array      $args         Positional/flag arguments as a flat list.
	 * @param float|null $timeout      Seconds before the command is stopped, or null for no limit.
	 *
	 * @return array
	 */
	private static function run_cli_command( string $command_name, array $args = array(), ?float $timeout = 60 ): array {
		try {
			$process = run_system_command(
				array_merge(
					array(
						PHP_BINARY,
						TEAM51_CLI_FILE,
						$command_name,
						'--no-interaction',
						'--no-ansi',
					),
					$args
				),
				TEAM51_CLI_ROOT_DIR,
				false,
				$timeout
			);
		} catch ( ProcessTimedOutException $exception ) {
			// The command is stopped part way, so what it did so far is all the caller can be told about.
			return array(
				'ok'           => false,
				'exit_code'    => null,
				'timed_out'    => true,
				'error'        => "The command was stopped after $timeout seconds and may have done only part of its work.",
				'output'       => trim( $exception->getProcess()->getOutput() ),
				'error_output' => trim( $exception->getProcess()->getErrorOutput() ),
			);
		}

		return array(
			'ok'           => 0 === $process->getExitCode(),
			'exit_code'    => $process->getExitCode(),
			'output'       => trim( $process->getOutput() ),
			'error_output' => trim( $process->getErrorOutput() ),
		);
	}

	/**
	 * Builds the options and arguments of a clone command run without a terminal.
	 *
	 * Without a branch the clone skips the repository, since the questions about a missing one could not be
	 * answered and would abort it. Options come before `--`, which stops the arguments being read as options.
	 *
	 * @param array       $arguments  The positional arguments.
	 * @param bool        $keep_data  Whether to keep the users, orders and subscriptions.
	 * @param string|null $keep_until The YYYY-MM-DD date until which to keep them, if any.
	 * @param string|null $branch     The branch to deploy, if any.
	 *
	 * @return array
	 */
	private static function get_clone_arguments( array $arguments, bool $keep_data, ?string $keep_until, ?string $branch ): array {
		$options = null === $branch || '' === $branch ? array( '--skip-repository' ) : array( "--branch=$branch" );
		if ( $keep_data ) {
			$options[] = '--keep-data';
		}
		if ( null !== $keep_until && '' !== $keep_until ) {
			$options[] = "--keep-until=$keep_until";
		}

		return array_merge( $options, array( '--' ), $arguments );
	}

	/**
	 * Adds a warning to a clone command's result when it was stopped before it finished.
	 *
	 * @param array $result The result of run_cli_command().
	 *
	 * @return array
	 */
	private static function with_clone_timeout_warning( array $result ): array {
		if ( ! empty( $result['timed_out'] ) ) {
			$result['warning'] = 'The copy may already exist without Safety Net installed or confirmed. Treat it as holding unscrubbed production data until it has been checked. A 000-copy-guard-*.php file may also be left in wp-content/mu-plugins on the source site, where it does nothing and can be deleted, and on the copy, where it holds scheduled jobs and email for up to 24 hours.';
		}

		return $result;
	}

	/**
	 * Restrictive allowlist for WP-CLI commands exposed through MCP.
	 *
	 * @param string $wp_cli_command Raw WP-CLI command (without leading `wp`).
	 *
	 * @return bool
	 */
	private static function is_allowed_wp_cli_command( string $wp_cli_command ): bool {
		$command = trim( preg_replace( '/^wp\s+/', '', trim( $wp_cli_command ) ) ?? '' );
		if ( '' === $command ) {
			return false;
		}

		// Block known WP-CLI global flags, but allow command-specific flags.
		$tokens               = preg_split( '/\s+/', $command ) ?: array();
		$blocked_global_flags = array(
			'--path',
			'--url',
			'--ssh',
			'--http',
			'--user',
			'--require',
			'--exec',
			'--context',
			'--prompt',
			'--quiet',
			'--debug',
			'--allow-root',
			'--color',
			'--no-color',
		);

		foreach ( $tokens as $token ) {
			$token = trim( $token );
			if ( ! str_starts_with( $token, '--' ) ) {
				continue;
			}

			$token_name = explode( '=', $token )[0];
			if ( in_array( strtolower( $token_name ), $blocked_global_flags, true ) ) {
				return false;
			}
		}

		$allowed_prefixes = array(
			'option get ',
			'plugin list',
			'theme list',
			'core version',
			'site health',
			'user list',
			'post list',
			'term list',
			'comment list',
			'transient get ',
		);

		foreach ( $allowed_prefixes as $prefix ) {
			if ( str_starts_with( $command, $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a site identifier is safe to pass to a CLI subprocess as an argument.
	 *
	 * Both team51-cli.php and self-update.php scan raw argv before Symfony parses it and ignore `--`, so values
	 * such as `--mcp`, `--shell`, `--force-update` or `completion` would change how the subprocess boots.
	 *
	 * @param string $site_id_or_url Site identifier passed by caller.
	 *
	 * @return bool
	 */
	private static function is_safe_site_argument( string $site_id_or_url ): bool {
		return ! str_starts_with( ltrim( $site_id_or_url ), '-' )
			&& ! in_array( $site_id_or_url, array( 'completion', '_complete', 'ssh-worker' ), true );
	}

	/**
	 * Emits a structured audit entry for high-risk WP-CLI execution.
	 *
	 * @param string $provider       Either wpcom or pressable.
	 * @param string $site_id_or_url Site identifier passed by caller.
	 * @param string $wp_cli_command WP-CLI command.
	 *
	 * @return void
	 */
	private static function audit_wp_cli_command( string $provider, string $site_id_or_url, string $wp_cli_command ): void {
		$actor = defined( 'OPSOASIS_WP_USERNAME' ) ? OPSOASIS_WP_USERNAME : 'unknown';

		error_log( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			'[MCP WP-CLI AUDIT] ' . ( encode_json_content(
				array(
					'provider'  => $provider,
					'site'      => $site_id_or_url,
					'command'   => trim( $wp_cli_command ),
					'actor'     => $actor,
					'timestamp' => gmdate( DATE_ATOM ),
				)
			) ?? '' )
		);
	}

	/**
	 * Filters sites by deny-list.
	 *
	 * @param array $sites The source sites array.
	 * @param array $deny  Domain fragments to exclude.
	 *
	 * @return array
	 */
	private static function filter_sites_by_deny_list( array $sites, array $deny ): array {
		return array_filter(
			$sites,
			static function ( $site ) use ( $deny ) {
				$site_url = $site->URL ?? $site->siteurl ?? '';
				$host     = parse_url( $site_url, PHP_URL_HOST );
				if ( ! is_string( $host ) || '' === $host ) {
					// Some site URLs are schemeless (e.g. example.com); add a default
					// scheme so parse_url can reliably extract the host.
					$host = parse_url( 'https://' . ltrim( (string) $site_url, '/' ), PHP_URL_HOST );
				}
				$host = is_string( $host ) ? strtolower( $host ) : '';
				if ( '' === $host ) {
					return true;
				}

				foreach ( $deny as $item ) {
					$item = strtolower( $item );
					if ( $host === $item || str_ends_with( $host, '.' . $item ) ) {
						return false;
					}
				}
				return true;
			}
		);
	}

	/**
	 * Re-indexes site objects by `userblog_id`.
	 *
	 * @param array $sites List of site objects.
	 *
	 * @return array
	 */
	private static function index_sites_by_userblog_id( array $sites ): array {
		$indexed = array();
		foreach ( $sites as $site ) {
			if ( isset( $site->userblog_id ) ) {
				$indexed[ $site->userblog_id ] = $site;
			}
		}

		return $indexed;
	}

	// endregion

	// region WPCOM TOOLS

	/**
	 * List all sites connected to the team's WordPress.com account.
	 * Returns site ID, name, URL, and connection type for each site.
	 *
	 * @param string $type Filter by site type: 'all' (default), 'jetpack', or 'agency'.
	 */
	#[McpTool( name: 'wpcom_list_sites' )]
	public function wpcom_list_sites( string $type = 'all' ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$params = array();
		if ( 'all' !== $type ) {
			$params['type'] = $type;
		}

		$sites = get_wpcom_sites( $params );
		if ( null === $sites ) {
			return array( 'error' => 'Failed to fetch WPCOM sites.' );
		}

		return array(
			'count' => count( $sites ),
			'sites' => array_map(
				static function ( $site ) {
					return array(
						'id'              => $site->ID ?? $site->userblog_id ?? $site->id ?? null,
						'name'            => $site->name ?? null,
						'url'             => $site->URL ?? $site->siteurl ?? null, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
						'is_private'      => $site->is_private ?? null,
						'is_coming_soon'  => $site->is_coming_soon ?? null,
						'is_wpcom_atomic' => $site->is_wpcom_atomic ?? null,
						'jetpack'         => $site->jetpack ?? null,
					);
				},
				array_values( $sites )
			),
		);
	}

	/**
	 * Get details about a specific WordPress.com site by domain or site ID.
	 *
	 * @param string $site_id_or_url The domain name or WPCOM site ID.
	 */
	#[McpTool( name: 'wpcom_get_site' )]
	public function wpcom_get_site( string $site_id_or_url ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$site = get_wpcom_site( $site_id_or_url );
		if ( null === $site ) {
			return array( 'error' => "Failed to fetch WPCOM site: $site_id_or_url" );
		}

		return (array) $site;
	}

	/**
	 * Report the status of the Atlantis plugin and its modules across
	 * Jetpack-connected WordPress.com sites.
	 *
	 * When `$site_id_or_url` is provided, returns the status for that single
	 * site only and `$exclude_staging` is ignored. Otherwise queries the full
	 * Jetpack-connected fleet. Sites without Atlantis are reported with
	 * `atlantis_installed: false`.
	 *
	 * `managed` says whether Atlantis treats the site as one of the team's (null on a
	 * release older than the flag). A site reporting `managed: false`, or an autoupdates
	 * module reading `on (no settings address)`, counts as an issue.
	 *
	 * @param string|null $site_id_or_url     Optional. Single site URL or WPCOM numeric ID.
	 * @param string|null $module             Optional. Restrict the report to a single module column. One of: messages, colophon, tracking, autoupdates, bot-protection.
	 * @param bool        $exclude_staging    Exclude sites whose URL contains "staging" (case-insensitive). Ignored in single-site mode.
	 * @param bool        $issues_only        Only return sites where Atlantis is not installed or at least one module is not on.
	 * @param bool        $with_messages_only Only return sites that have at least one stored Atlantis custom message.
	 */
	#[McpTool( name: 'wpcom_get_atlantis_status' )]
	public function wpcom_get_atlantis_status(
		?string $site_id_or_url = null,
		?string $module = null,
		bool $exclude_staging = false,
		bool $issues_only = false,
		bool $with_messages_only = false
	): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		// Keep this list in sync with WPCOM_Atlantis_Status::KNOWN_MODULE_KEYS.
		// Bot Protection is mandatory and reported by enforcement state, not an
		// enabled flag, so it is special-cased below (as in the CLI command).
		$known_modules      = array( 'messages', 'colophon', 'tracking', 'autoupdates', 'bot-protection' );
		$bot_protection_key = 'bot-protection';

		$module_keys = $known_modules;
		if ( ! \is_null( $module ) ) {
			$module = \strtolower( $module );
			if ( ! \in_array( $module, $known_modules, true ) ) {
				return array(
					'error' => "Unknown module '$module'. Accepted values: " . \implode( ', ', $known_modules ) . '.',
				);
			}
			$module_keys = array( $module );
		}

		$sites = get_wpcom_jetpack_sites();
		if ( null === $sites ) {
			return array( 'error' => 'Failed to fetch Jetpack-connected sites.' );
		}

		if ( ! \is_null( $site_id_or_url ) ) {
			$lookup = $site_id_or_url;
			$host   = \parse_url( $lookup, PHP_URL_HOST );
			if ( ! \is_string( $host ) || '' === $host ) {
				$host = \parse_url( 'https://' . \ltrim( $lookup, '/' ), PHP_URL_HOST );
			}
			if ( \is_string( $host ) && '' !== $host ) {
				$lookup = $host;
			}

			$matched = null;
			if ( \ctype_digit( $lookup ) ) {
				$matched = $sites[ (int) $lookup ] ?? null;
			} else {
				$lookup_lc = \strtolower( $lookup );
				foreach ( $sites as $site ) {
					$candidate_host = \parse_url( (string) ( $site->siteurl ?? '' ), PHP_URL_HOST );
					if ( \is_string( $candidate_host ) && \strtolower( $candidate_host ) === $lookup_lc ) {
						$matched = $site;
						break;
					}
				}
			}

			if ( null === $matched ) {
				return array( 'error' => "Site '$site_id_or_url' is not in the connected Jetpack sites list." );
			}

			$site_id = (int) ( $matched->userblog_id ?? 0 );
			if ( 0 === $site_id ) {
				return array( 'error' => "Resolved site '$site_id_or_url' has no usable ID." );
			}

			$sites = array( $site_id => $matched );
		} elseif ( $exclude_staging ) {
			$sites = \array_filter(
				$sites,
				static fn( $site ) => false === \stripos( (string) ( $site->siteurl ?? '' ), 'staging' )
			);
		}

		$errors   = array();
		$statuses = get_wpcom_sites_atlantis_status_batch( \array_column( $sites, 'userblog_id' ), $errors );
		if ( null === $statuses ) {
			return array( 'error' => 'Failed to fetch Atlantis status batch.' );
		}

		$rows                      = array();
		$installed_count           = 0;
		$issue_count               = 0;
		$sites_with_messages_count = 0;
		$module_enabled_counts     = \array_fill_keys(
			\array_filter( $module_keys, static fn( string $key ) => $bot_protection_key !== $key ),
			0
		);
		$bot_protection_tally      = array(
			'off'          => 0,
			'inherit'      => 0,
			'inapplicable' => 0,
			'absent'       => 0,
		);

		foreach ( $sites as $site_id => $site ) {
			$status = $statuses[ $site_id ] ?? null;

			$row = array(
				'site_id'               => (int) $site->userblog_id,
				'site_url'              => $site->siteurl ?? null,
				'atlantis_installed'    => false,
				'atlantis_version'      => null,
				'managed'               => null,
				'custom_messages_count' => null,
				'modules'               => \array_fill_keys( $module_keys, null ),
			);

			$has_issue      = true;
			$messages_count = 0;

			if ( \is_object( $status ) ) {
				++$installed_count;
				$has_issue                 = false;
				$row['atlantis_installed'] = true;
				$row['atlantis_version']   = $status->plugin->version ?? 'unknown';

				// Null on a release older than the flag, which still behaves as managed.
				$managed = $status->plugin->managed ?? null;
				if ( \is_bool( $managed ) ) {
					$row['managed'] = $managed;
					$has_issue      = ! $managed;
				}

				$count_raw = $status->modules->messages->count ?? null;
				if ( \is_int( $count_raw ) || ( \is_string( $count_raw ) && \ctype_digit( $count_raw ) ) ) {
					$messages_count               = (int) $count_raw;
					$row['custom_messages_count'] = $messages_count;
					if ( $messages_count > 0 ) {
						++$sites_with_messages_count;
					}
				}

				foreach ( $module_keys as $module_key ) {
					if ( $bot_protection_key === $module_key ) {
						// Mandatory module: reported as an enforcement descriptor, not an
						// enabled flag, and never counted as an issue.
						$bot_protection                = $this->atlantis_bot_protection_status( $status );
						$row['modules'][ $module_key ] = $bot_protection;
						++$bot_protection_tally[ $bot_protection['effective'] ];
						continue;
					}

					$enabled = $status->modules->$module_key->enabled ?? null;
					if ( true === $enabled ) {
						$row['modules'][ $module_key ] = 'on';
						++$module_enabled_counts[ $module_key ];

						// Running, but never told where the fleet's settings are.
						if ( false === ( $status->modules->$module_key->settings_url_configured ?? null ) ) {
							$row['modules'][ $module_key ] = 'on (no settings address)';
							$has_issue                     = true;
						}
					} elseif ( false === $enabled ) {
						$row['modules'][ $module_key ] = 'off';
						$has_issue                     = true;
					} else {
						$has_issue = true;
					}
				}
			}

			if ( $has_issue ) {
				++$issue_count;
			}

			if ( $issues_only && ! $has_issue ) {
				continue;
			}
			if ( $with_messages_only && $messages_count <= 0 ) {
				continue;
			}

			$rows[] = $row;
		}

		$summary = array(
			'total_sites_queried' => count( $sites ),
			'sites_with_atlantis' => $installed_count,
			'sites_with_issues'   => $issue_count,
			'sites_with_messages' => $sites_with_messages_count,
			'modules_on'          => $module_enabled_counts,
			'errors_count'        => count( $errors ),
		);
		if ( \in_array( $bot_protection_key, $module_keys, true ) ) {
			$summary['bot_protection'] = array(
				'forced_off'   => $bot_protection_tally['off'],
				'inherit'      => $bot_protection_tally['inherit'],
				'inapplicable' => $bot_protection_tally['inapplicable'],
				'not_reported' => $bot_protection_tally['absent'],
			);
		}

		return array(
			'count'   => count( $rows ),
			'sites'   => $rows,
			'errors'  => $errors,
			'summary' => $summary,
		);
	}

	/**
	 * Derives the Bot Protection enforcement descriptor for a site's status payload.
	 *
	 * Bot Protection is mandatory, so its shared `enabled` flag is always true and
	 * is not a useful signal; `state` (inherit|off) is authoritative, and
	 * `wp_cloud` / `mu_plugin_present` decide whether the setting has any effect on
	 * the host (both `off` and `inherit` are no-ops without both). A site running
	 * Atlantis older than 1.3.0 omits the key entirely.
	 *
	 * @param \stdClass $status The site's Atlantis status payload.
	 *
	 * @return array{ state: string|null, wp_cloud: bool, mu_plugin_present: bool, effective: string }
	 *               The `effective` bucket is one of: off, inherit, inapplicable, absent.
	 */
	private function atlantis_bot_protection_status( \stdClass $status ): array {
		$bot_protection = $status->modules->{'bot-protection'} ?? null;
		if ( ! \is_object( $bot_protection ) || ! \is_string( $bot_protection->state ?? null ) ) {
			return array(
				'state'             => null,
				'wp_cloud'          => false,
				'mu_plugin_present' => false,
				'effective'         => 'absent',
			);
		}

		$state      = (string) $bot_protection->state;
		$wp_cloud   = ! empty( $bot_protection->wp_cloud );
		$mu_present = ! empty( $bot_protection->mu_plugin_present );
		$has_effect = $wp_cloud && $mu_present;

		if ( ! $has_effect ) {
			$effective = 'inapplicable';
		} elseif ( 'off' === $state ) {
			$effective = 'off';
		} else {
			$effective = 'inherit';
		}

		return array(
			'state'             => $state,
			'wp_cloud'          => $wp_cloud,
			'mu_plugin_present' => $mu_present,
			'effective'         => $effective,
		);
	}

	/**
	 * List plugins installed on a specific WordPress.com or Jetpack-connected site.
	 *
	 * @param string $site_id_or_domain The domain name or WPCOM site ID.
	 */
	#[McpTool( name: 'jetpack_list_site_plugins' )]
	public function jetpack_list_site_plugins( string $site_id_or_domain ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$plugins = get_wpcom_site_plugins( $site_id_or_domain );
		if ( null === $plugins ) {
			return array( 'error' => "Failed to fetch plugins for site: $site_id_or_domain" );
		}

		return array(
			'count'   => count( $plugins ),
			'plugins' => array_map(
				static function ( string $plugin_file, $plugin_data ) {
					$plugin_dir = dirname( $plugin_file );
					$slug       = ( '.' === $plugin_dir || '' === $plugin_dir )
						? basename( $plugin_file, '.php' )
						: $plugin_dir;

					return array(
						'file'        => $plugin_file,
						'name'        => $plugin_data->Name, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
						'slug'        => $slug,
						'version'     => $plugin_data->Version, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
						'active'      => $plugin_data->active,
						'text_domain' => $plugin_data->TextDomain ?? null, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
					);
				},
				array_keys( $plugins ),
				array_values( $plugins )
			),
		);
	}

	/**
	 * List stickers (tags/labels) associated with a WordPress.com site.
	 *
	 * @param string $site_id_or_domain The domain name or WPCOM site ID.
	 */
	#[McpTool( name: 'wpcom_list_site_stickers' )]
	public function wpcom_list_site_stickers( string $site_id_or_domain ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$stickers = get_wpcom_site_stickers( $site_id_or_domain );
		if ( null === $stickers ) {
			return array( 'error' => "Failed to fetch stickers for site: $site_id_or_domain" );
		}

		return array(
			'count'    => count( $stickers ),
			'stickers' => $stickers,
		);
	}

	/**
	 * List all WordPress.com sites that have a specific sticker applied.
	 *
	 * @param string $sticker The sticker name to search for.
	 */
	#[McpTool( name: 'wpcom_list_sites_with_sticker' )]
	public function wpcom_list_sites_with_sticker( string $sticker ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$sites = get_wpcom_sites_with_sticker( $sticker );
		if ( null === $sites ) {
			return array( 'error' => "Failed to fetch sites with sticker: $sticker" );
		}

		return array(
			'count' => count( $sites ),
			'sites' => array_map(
				static function ( $site ) {
					return array(
						'id'   => $site->userblog_id ?? $site->ID ?? null,
						'name' => $site->blogname ?? $site->name ?? null,
						'url'  => $site->siteurl ?? $site->URL ?? null, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
					);
				},
				array_values( $sites )
			),
		);
	}

	/**
	 * Get site statistics summary for a WordPress.com site.
	 *
	 * @param string $site_id_or_url The domain name or WPCOM site ID.
	 */
	#[McpTool( name: 'wpcom_get_site_stats' )]
	public function wpcom_get_site_stats( string $site_id_or_url ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$stats = get_wpcom_site_stats( $site_id_or_url );
		if ( null === $stats ) {
			return array( 'error' => "Failed to fetch stats for site: $site_id_or_url" );
		}

		return (array) $stats;
	}

	/**
	 * List WordPress users on a WPCOM or Jetpack-connected site.
	 *
	 * @param string $site_id_or_url The domain name or WPCOM site ID.
	 */
	#[McpTool( name: 'wpcom_list_site_users' )]
	public function wpcom_list_site_users( string $site_id_or_url ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$users = get_wpcom_site_users( $site_id_or_url );
		if ( null === $users ) {
			return array( 'error' => "Failed to fetch users for site: $site_id_or_url" );
		}
		if ( ! is_array( $users ) ) {
			return array(
				'error'   => 'Unexpected response from get_wpcom_site_users',
				'details' => $users,
			);
		}

		return array(
			'count' => count( $users ),
			'users' => array_map(
				static fn( $user ) => (array) $user,
				$users
			),
		);
	}

	/**
	 * Add a sticker (tag/label) to a WordPress.com site.
	 *
	 * @param string $site_id_or_domain The domain name or WPCOM site ID.
	 * @param string $sticker           The sticker name to add.
	 */
	#[McpTool(
		name: 'wpcom_add_sticker',
		annotations: new ToolAnnotations(
			title: 'Add WPCOM Site Sticker',
			readOnlyHint: false,
			destructiveHint: false,
			idempotentHint: true,
			openWorldHint: true,
		)
	)]
	public function wpcom_add_sticker( string $site_id_or_domain, string $sticker ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$result = add_wpcom_site_sticker( $site_id_or_domain, $sticker );
		if ( null === $result ) {
			return array( 'error' => "Failed to add sticker '$sticker' to site: $site_id_or_domain" );
		}

		return array(
			'success' => true,
			'site'    => $site_id_or_domain,
			'sticker' => $sticker,
			'action'  => 'added',
		);
	}

	/**
	 * Remove a sticker (tag/label) from a WordPress.com site.
	 *
	 * @param string $site_id_or_domain The domain name or WPCOM site ID.
	 * @param string $sticker           The sticker name to remove.
	 */
	#[McpTool(
		name: 'wpcom_remove_sticker',
		annotations: new ToolAnnotations(
			title: 'Remove WPCOM Site Sticker',
			readOnlyHint: false,
			destructiveHint: false,
			idempotentHint: true,
			openWorldHint: true,
		)
	)]
	public function wpcom_remove_sticker( string $site_id_or_domain, string $sticker ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$result = remove_wpcom_site_sticker( $site_id_or_domain, $sticker );
		if ( null === $result ) {
			return array( 'error' => "Failed to remove sticker '$sticker' from site: $site_id_or_domain" );
		}

		return array(
			'success' => true,
			'site'    => $site_id_or_domain,
			'sticker' => $sticker,
			'action'  => 'removed',
		);
	}

	/**
	 * Update settings for a WordPress.com site.
	 *
	 * @param string $site_id_or_url The domain name or WPCOM site ID.
	 * @param string $settings_json  JSON object of settings to update (e.g. {"blogname": "New Name"}).
	 */
	#[McpTool(
		name: 'wpcom_update_site',
		annotations: new ToolAnnotations(
			title: 'Update WPCOM Site Settings',
			readOnlyHint: false,
			destructiveHint: false,
			idempotentHint: true,
			openWorldHint: true,
		)
	)]
	public function wpcom_update_site( string $site_id_or_url, string $settings_json ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$settings = json_decode( $settings_json, true );
		if ( null === $settings || ! is_array( $settings ) ) {
			return array( 'error' => 'Invalid settings_json. Must be a valid JSON object.' );
		}

		$result = update_wpcom_site( $site_id_or_url, $settings );
		if ( null === $result ) {
			return array( 'error' => "Failed to update site settings for: $site_id_or_url" );
		}

		return array(
			'success'          => true,
			'site'             => $site_id_or_url,
			'updated_settings' => $settings,
		);
	}

	/**
	 * Rotate the SFTP user password for a WordPress.com site.
	 * Returns the new credentials.
	 *
	 * @param string $site_id_or_url The domain name or WPCOM site ID.
	 * @param string $username       The SFTP username to rotate the password for.
	 */
	#[McpTool(
		name: 'wpcom_rotate_sftp_password',
		annotations: new ToolAnnotations(
			title: 'Rotate WPCOM SFTP Password',
			readOnlyHint: false,
			destructiveHint: true,
			idempotentHint: false,
			openWorldHint: true,
		)
	)]
	public function wpcom_rotate_sftp_password( string $site_id_or_url, string $username ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$result = rotate_wpcom_site_sftp_user_password( $site_id_or_url, $username );
		if ( null === $result ) {
			return array( 'error' => "Failed to rotate SFTP password for user '$username' on site: $site_id_or_url" );
		}

		return (array) $result;
	}

	/**
	 * Create a deployment webhook for a WordPress.com code deployment and optionally
	 * sync its one-time secret to OpsOasis.
	 *
	 * @param string $site_id_or_url The domain name or WPCOM site ID.
	 * @param string $deployment_id  The code deployment ID.
	 * @param string $url            Optional webhook destination URL.
	 * @param string $events         Optional comma-separated webhook events.
	 * @param bool   $sync_secret    Whether to immediately sync the webhook secret to OpsOasis.
	 */
	#[McpTool(
		name: 'wpcom_create_deployment_webhook',
		annotations: new ToolAnnotations(
			title: 'Create WPCOM Deployment Webhook',
			readOnlyHint: false,
			destructiveHint: false,
			idempotentHint: false,
			openWorldHint: true,
		)
	)]
	public function wpcom_create_deployment_webhook(
		string $site_id_or_url,
		string $deployment_id,
		string $url = '',
		string $events = '',
		bool $sync_secret = true
	): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$url    = '' !== trim( $url ) ? $url : get_wpcom_site_code_deployment_webhook_default_url();
		$events = '' !== trim( $events ) ? $events : get_wpcom_site_code_deployment_webhook_default_events();
		$site   = get_wpcom_site( $site_id_or_url );
		if ( null === $site || ! isset( $site->ID ) ) {
			return array( 'error' => "Failed to fetch WPCOM site: $site_id_or_url" );
		}

		$site_id          = (string) $site->ID;
		$webhook_response = create_wpcom_site_code_deployment_webhook( $site_id_or_url, $deployment_id, $url, $events );
		if ( null === $webhook_response ) {
			return array( 'error' => 'Failed to create WPCOM deployment webhook.' );
		}

		$webhook = get_wpcom_site_code_deployment_webhook_from_response( $webhook_response );
		$secret  = get_wpcom_site_code_deployment_webhook_secret_from_response( $webhook_response );
		if ( null === $secret || '' === trim( $secret ) ) {
			return array(
				'error'    => 'Webhook was created but no secret was returned by WPCOM.',
				'webhook'  => (array) $webhook,
				'response' => (array) $webhook_response,
			);
		}

		$webhook_url    = $webhook->url ?? $url;
		$webhook_events = normalize_wpcom_site_code_deployment_webhook_events( $webhook->events ?? $events );
		$sync_succeeded = null;
		if ( $sync_secret ) {
			$sync_succeeded = true === sync_wpcom_site_code_deployment_webhook_secret(
				$site_id,
				$deployment_id,
				(string) $webhook->id,
				$webhook_url,
				$webhook_events,
				$secret
			);
		}

		$result = array(
			'success'               => true,
			'site_id_or_url'        => $site_id_or_url,
			'deployment_id'         => $deployment_id,
			'webhook'               => (array) $webhook,
			'events'                => $webhook_events,
			'secret_sync_attempted' => $sync_secret,
			'secret_sync_succeeded' => $sync_succeeded,
		);

		if ( ! $sync_secret || true !== $sync_succeeded ) {
			$result['manual_sync_payload'] = array(
				'site_id'       => (int) $site_id,
				'deployment_id' => $deployment_id,
				'webhook_id'    => (string) $webhook->id,
				'url'           => $webhook_url,
				'events'        => $webhook_events,
				'secret'        => $secret,
			);
		}

		return $result;
	}

	/**
	 * List deployment webhooks configured for a WordPress.com code deployment.
	 *
	 * @param string $site_id_or_url The domain name or WPCOM site ID.
	 * @param string $deployment_id  The code deployment ID.
	 */
	#[McpTool( name: 'wpcom_list_deployment_webhooks' )]
	public function wpcom_list_deployment_webhooks( string $site_id_or_url, string $deployment_id ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$webhooks = get_wpcom_site_code_deployment_webhooks( $site_id_or_url, $deployment_id );
		if ( null === $webhooks ) {
			return array( 'error' => 'Failed to list WPCOM deployment webhooks.' );
		}

		return array(
			'count'    => count( $webhooks ),
			'webhooks' => array_map(
				static fn( $w ) => (array) $w,
				$webhooks
			),
		);
	}

	/**
	 * Delete a deployment webhook from a WordPress.com code deployment.
	 *
	 * @param string $site_id_or_url The domain name or WPCOM site ID.
	 * @param string $deployment_id  The code deployment ID.
	 * @param string $webhook_id     The webhook ID.
	 */
	#[McpTool(
		name: 'wpcom_delete_deployment_webhook',
		annotations: new ToolAnnotations(
			title: 'Delete WPCOM Deployment Webhook',
			readOnlyHint: false,
			destructiveHint: true,
			idempotentHint: true,
			openWorldHint: true,
		)
	)]
	public function wpcom_delete_deployment_webhook( string $site_id_or_url, string $deployment_id, string $webhook_id ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$raw_response = null;
		$result       = delete_wpcom_site_code_deployment_webhook( $site_id_or_url, $deployment_id, $webhook_id, $raw_response );
		if ( true !== $result ) {
			return array(
				'error'        => 'Failed to delete WPCOM deployment webhook.',
				'raw_response' => is_object( $raw_response ) ? (array) $raw_response : $raw_response,
			);
		}

		return array(
			'success'      => true,
			'webhook_id'   => $webhook_id,
			'raw_response' => is_object( $raw_response ) ? (array) $raw_response : $raw_response,
		);
	}

	/**
	 * Persist a WPCOM deployment webhook secret in OpsOasis.
	 *
	 * @param string $site_id       The WPCOM site ID.
	 * @param string $deployment_id The code deployment ID.
	 * @param string $webhook_id    The webhook ID.
	 * @param string $secret        The one-time webhook secret returned by WPCOM.
	 * @param string $url           Optional webhook destination URL.
	 * @param string $events        Optional comma-separated webhook events.
	 */
	#[McpTool(
		name: 'wpcom_sync_deployment_webhook_secret',
		annotations: new ToolAnnotations(
			title: 'Sync WPCOM Deployment Webhook Secret',
			readOnlyHint: false,
			destructiveHint: false,
			idempotentHint: true,
			openWorldHint: true,
		)
	)]
	public function wpcom_sync_deployment_webhook_secret(
		string $site_id,
		string $deployment_id,
		string $webhook_id,
		string $secret,
		string $url = '',
		string $events = ''
	): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$url            = '' !== trim( $url ) ? $url : get_wpcom_site_code_deployment_webhook_default_url();
		$events         = '' !== trim( $events ) ? $events : get_wpcom_site_code_deployment_webhook_default_events();
		$events_list    = normalize_wpcom_site_code_deployment_webhook_events( $events );
		$sync_succeeded = true === sync_wpcom_site_code_deployment_webhook_secret( $site_id, $deployment_id, $webhook_id, $url, $events_list, $secret );
		if ( ! $sync_succeeded ) {
			return array( 'error' => 'Failed to sync WPCOM deployment webhook secret to OpsOasis.' );
		}

		return array(
			'success'       => true,
			'site_id'       => is_numeric( $site_id ) ? (int) $site_id : $site_id,
			'deployment_id' => $deployment_id,
			'webhook_id'    => $webhook_id,
			'url'           => $url,
			'events'        => $events_list,
		);
	}

	// endregion

	// region PRESSABLE TOOLS

	/**
	 * List all Pressable hosting sites.
	 */
	#[McpTool( name: 'pressable_list_sites' )]
	public function pressable_list_sites(): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$sites = get_pressable_sites();
		if ( null === $sites ) {
			return array( 'error' => 'Failed to fetch Pressable sites.' );
		}

		return array(
			'count' => count( $sites ),
			'sites' => array_map(
				static function ( $site ) {
					return array(
						'id'         => $site->id,
						'name'       => $site->name,
						'url'        => $site->url,
						'state'      => $site->state ?? null,
						'datacenter' => $site->datacenterCode ?? null, // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
					);
				},
				$sites
			),
		);
	}

	/**
	 * Get details about a specific Pressable site by ID or URL.
	 *
	 * @param string $site_id_or_url The Pressable site ID or URL.
	 */
	#[McpTool( name: 'pressable_get_site' )]
	public function pressable_get_site( string $site_id_or_url ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$site = get_pressable_site( $site_id_or_url );
		if ( null === $site ) {
			return array( 'error' => "Failed to fetch Pressable site: $site_id_or_url" );
		}

		return (array) $site;
	}

	/**
	 * Get PHP error logs for a Pressable site.
	 *
	 * @param string $site_id      The Pressable site ID.
	 * @param int    $max_entries  Maximum number of log entries to return (default: 200).
	 */
	#[McpTool( name: 'pressable_get_php_errors' )]
	public function pressable_get_php_errors( string $site_id, int $max_entries = 200 ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		if ( $max_entries < 1 ) {
			return array( 'error' => 'max_entries must be a positive integer' );
		}

		$errors = get_pressable_site_php_logs( $site_id, null, $max_entries );
		if ( null === $errors ) {
			return array( 'error' => "Failed to fetch PHP errors for Pressable site: $site_id" );
		}

		return array(
			'count'  => count( $errors ),
			'errors' => $errors,
		);
	}

	/**
	 * List collaborators on a Pressable account.
	 */
	#[McpTool( name: 'pressable_list_collaborators' )]
	public function pressable_list_collaborators(): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$collaborators = get_pressable_collaborators();
		if ( null === $collaborators ) {
			return array( 'error' => 'Failed to fetch Pressable collaborators.' );
		}

		return array(
			'count'         => count( $collaborators ),
			'collaborators' => array_map(
				static fn( $c ) => (array) $c,
				$collaborators
			),
		);
	}

	/**
	 * List SFTP users for a Pressable site.
	 *
	 * @param string $site_id_or_url The Pressable site ID or URL.
	 */
	#[McpTool( name: 'pressable_list_sftp_users' )]
	public function pressable_list_sftp_users( string $site_id_or_url ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$users = get_pressable_site_sftp_users( $site_id_or_url );
		if ( null === $users ) {
			return array( 'error' => "Failed to fetch SFTP users for site: $site_id_or_url" );
		}

		return array(
			'count' => count( $users ),
			'users' => array_map(
				static fn( $u ) => (array) $u,
				$users
			),
		);
	}

	/**
	 * List domains configured for a Pressable site.
	 *
	 * @param string $site_id_or_url The Pressable site ID or URL.
	 */
	#[McpTool( name: 'pressable_list_site_domains' )]
	public function pressable_list_site_domains( string $site_id_or_url ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$domains = get_pressable_site_domains( $site_id_or_url );
		if ( null === $domains ) {
			return array( 'error' => "Failed to fetch domains for site: $site_id_or_url" );
		}

		return array(
			'count'   => count( $domains ),
			'domains' => array_map(
				static fn( $d ) => (array) $d,
				$domains
			),
		);
	}

	/**
	 * Create a note on a Pressable site. Useful for documenting changes or issues.
	 *
	 * @param string $site_id_or_url The Pressable site ID or URL.
	 * @param string $subject        The note subject/title.
	 * @param string $content        The note content/body.
	 */
	#[McpTool(
		name: 'pressable_create_site_note',
		annotations: new ToolAnnotations(
			title: 'Create Pressable Site Note',
			readOnlyHint: false,
			destructiveHint: false,
			idempotentHint: false,
			openWorldHint: true,
		)
	)]
	public function pressable_create_site_note( string $site_id_or_url, string $subject, string $content ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$result = create_pressable_site_note( $site_id_or_url, $subject, $content );
		if ( null === $result ) {
			return array( 'error' => "Failed to create note on Pressable site: $site_id_or_url" );
		}

		return (array) $result;
	}

	/**
	 * Add a collaborator to a Pressable site by email address.
	 *
	 * @param string $site_id_or_url    The Pressable site ID or URL.
	 * @param string $collaborator_email The email address of the collaborator to add.
	 */
	#[McpTool(
		name: 'pressable_add_collaborator',
		annotations: new ToolAnnotations(
			title: 'Add Pressable Site Collaborator',
			readOnlyHint: false,
			destructiveHint: false,
			idempotentHint: true,
			openWorldHint: true,
		)
	)]
	public function pressable_add_collaborator( string $site_id_or_url, string $collaborator_email ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$result = create_pressable_site_collaborator( $site_id_or_url, $collaborator_email );
		if ( null === $result ) {
			return array( 'error' => "Failed to add collaborator '$collaborator_email' to site: $site_id_or_url" );
		}

		return (array) $result;
	}

	/**
	 * Remove a collaborator from a Pressable site.
	 *
	 * @param string $site_id_or_url The Pressable site ID or URL.
	 * @param string $collaborator   The collaborator ID or email to remove.
	 * @param bool   $delete_wp_user Whether to also delete the collaborator's WordPress user account.
	 */
	#[McpTool(
		name: 'pressable_remove_collaborator',
		annotations: new ToolAnnotations(
			title: 'Remove Pressable Site Collaborator',
			readOnlyHint: false,
			destructiveHint: true,
			idempotentHint: true,
			openWorldHint: true,
		)
	)]
	public function pressable_remove_collaborator( string $site_id_or_url, string $collaborator, bool $delete_wp_user = false ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$result = delete_pressable_site_collaborator( $site_id_or_url, $collaborator, $delete_wp_user );
		if ( null === $result ) {
			return array( 'error' => "Failed to remove collaborator '$collaborator' from site: $site_id_or_url" );
		}

		return array(
			'success'         => true,
			'site'            => $site_id_or_url,
			'collaborator'    => $collaborator,
			'wp_user_deleted' => $delete_wp_user,
		);
	}

	/**
	 * Add a domain to a Pressable site.
	 *
	 * @param string $site_id_or_url The Pressable site ID or URL.
	 * @param string $domain         The domain name to add (e.g., 'example.com').
	 */
	#[McpTool(
		name: 'pressable_add_domain',
		annotations: new ToolAnnotations(
			title: 'Add Domain to Pressable Site',
			readOnlyHint: false,
			destructiveHint: false,
			idempotentHint: true,
			openWorldHint: true,
		)
	)]
	public function pressable_add_domain( string $site_id_or_url, string $domain ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$result = add_pressable_site_domain( $site_id_or_url, $domain );
		if ( null === $result ) {
			return array( 'error' => "Failed to add domain '$domain' to site: $site_id_or_url" );
		}

		return array(
			'success' => true,
			'site'    => $site_id_or_url,
			'domain'  => $domain,
			'domains' => $result,
		);
	}

	/**
	 * Rotate the SFTP user password for a Pressable site.
	 * Returns the new credentials.
	 *
	 * @param string $site_id_or_url The Pressable site ID or URL.
	 * @param string $username       The SFTP username to rotate the password for.
	 */
	#[McpTool(
		name: 'pressable_rotate_sftp_password',
		annotations: new ToolAnnotations(
			title: 'Rotate Pressable SFTP Password',
			readOnlyHint: false,
			destructiveHint: true,
			idempotentHint: false,
			openWorldHint: true,
		)
	)]
	public function pressable_rotate_sftp_password( string $site_id_or_url, string $username ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$result = rotate_pressable_site_sftp_user_password( $site_id_or_url, $username );
		if ( null === $result ) {
			return array( 'error' => "Failed to rotate SFTP password for user '$username' on site: $site_id_or_url" );
		}

		return (array) $result;
	}

	// endregion

	// region GITHUB TOOLS

	/**
	 * List all GitHub repositories in the organization.
	 */
	#[McpTool( name: 'github_list_repositories' )]
	public function github_list_repositories(): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$repos = get_github_repositories();
		if ( null === $repos ) {
			return array( 'error' => 'Failed to fetch GitHub repositories.' );
		}

		return array(
			'count'        => count( $repos ),
			'repositories' => array_map(
				static function ( $repo ) {
					return array(
						'name'        => $repo->name ?? null,
						'full_name'   => $repo->full_name ?? null,
						'description' => $repo->description ?? null,
						'url'         => $repo->html_url ?? null,
						'private'     => $repo->private ?? null,
						'archived'    => $repo->archived ?? null,
					);
				},
				$repos
			),
		);
	}

	/**
	 * Get details about a specific GitHub repository.
	 *
	 * @param string $repository The repository name (e.g., 'my-repo' without the org prefix).
	 */
	#[McpTool( name: 'github_get_repository' )]
	public function github_get_repository( string $repository ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$repo = get_github_repository( $repository );
		if ( null === $repo ) {
			return array( 'error' => "Failed to fetch GitHub repository: $repository" );
		}

		return (array) $repo;
	}

	/**
	 * List branches of a GitHub repository.
	 *
	 * @param string $repository The repository name.
	 */
	#[McpTool( name: 'github_list_branches' )]
	public function github_list_branches( string $repository ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$branches = get_github_repository_branches( $repository );
		if ( null === $branches ) {
			return array( 'error' => "Failed to fetch branches for repository: $repository" );
		}

		return array(
			'count'    => count( $branches ),
			'branches' => array_map(
				static fn( $b ) => (array) $b,
				$branches
			),
		);
	}

	/**
	 * List secrets configured for a GitHub repository.
	 *
	 * @param string $repository The repository name.
	 */
	#[McpTool( name: 'github_list_secrets' )]
	public function github_list_secrets( string $repository ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$secrets = get_github_repository_secrets( $repository );
		if ( null === $secrets ) {
			return array( 'error' => "Failed to fetch secrets for repository: $repository" );
		}

		return array(
			'count'   => count( $secrets ),
			'secrets' => array_map(
				static fn( $s ) => (array) $s,
				$secrets
			),
		);
	}

	/**
	 * List recent workflow runs for a GitHub repository.
	 *
	 * @param string $repository The repository name.
	 */
	#[McpTool( name: 'github_list_workflow_runs' )]
	public function github_list_workflow_runs( string $repository ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$runs = get_github_repository_workflow_runs( $repository );
		if ( null === $runs ) {
			return array( 'error' => "Failed to fetch workflow runs for repository: $repository" );
		}

		return array(
			'count' => count( $runs ),
			'runs'  => array_map(
				static fn( $r ) => (array) $r,
				$runs
			),
		);
	}

	/**
	 * Set topics/tags for a GitHub repository. Replaces all existing topics.
	 *
	 * @param string $repository  The repository name.
	 *
	 * @phpcs:ignore WordPress.WP.CapitalPDangit -- GitHub topic literals must be lowercase.
	 * @param string $topics_json JSON array of topic strings (e.g., ["wordpress", "plugin"]).
	 */
	#[McpTool(
		name: 'github_set_topics',
		annotations: new ToolAnnotations(
			title: 'Set GitHub Repository Topics',
			readOnlyHint: false,
			destructiveHint: false,
			idempotentHint: true,
			openWorldHint: true,
		)
	)]
	public function github_set_topics( string $repository, string $topics_json ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$topics = json_decode( $topics_json, true );
		if ( null === $topics || ! is_array( $topics ) ) {
			return array( 'error' => 'Invalid topics_json. Must be a JSON array of strings.' );
		}

		$result = set_github_repository_topics( $repository, $topics );
		if ( null === $result ) {
			return array( 'error' => "Failed to set topics for repository: $repository" );
		}

		return array(
			'success'    => true,
			'repository' => $repository,
			'topics'     => $result,
		);
	}

	/**
	 * Create a new branch in a GitHub repository.
	 *
	 * @param string $repository The repository name.
	 * @param string $name       The name for the new branch.
	 * @param string $source     The source branch to create from (e.g., 'trunk').
	 */
	#[McpTool(
		name: 'github_create_branch',
		annotations: new ToolAnnotations(
			title: 'Create GitHub Branch',
			readOnlyHint: false,
			destructiveHint: false,
			idempotentHint: false,
			openWorldHint: true,
		)
	)]
	public function github_create_branch( string $repository, string $name, string $source = 'trunk' ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$result = create_github_repository_branch( $repository, $name, $source );
		if ( null === $result ) {
			return array( 'error' => "Failed to create branch '$name' in repository: $repository" );
		}

		return (array) $result;
	}

	/**
	 * Create a new issue in a GitHub repository.
	 *
	 * @param string $repository The repository name.
	 * @param string $title      The issue title.
	 * @param string $body       The issue body/description (supports Markdown).
	 * @param string $labels_json JSON array of label strings (e.g., ["bug", "urgent"]). Optional, defaults to [].
	 */
	#[McpTool(
		name: 'github_create_issue',
		annotations: new ToolAnnotations(
			title: 'Create GitHub Issue',
			readOnlyHint: false,
			destructiveHint: false,
			idempotentHint: false,
			openWorldHint: true,
		)
	)]
	public function github_create_issue( string $repository, string $title, string $body, string $labels_json = '[]' ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$labels = json_decode( $labels_json, true );
		if ( null === $labels || ! is_array( $labels ) ) {
			$labels = array();
		}

		$result = create_github_issue( $repository, $title, $body, $labels );
		if ( null === $result ) {
			return array( 'error' => "Failed to create issue in repository: $repository" );
		}

		return (array) $result;
	}

	// endregion

	// region JETPACK TOOLS

	/**
	 * List all available Jetpack modules with their descriptions and status info.
	 */
	#[McpTool( name: 'jetpack_list_modules' )]
	public function jetpack_list_modules(): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$modules = get_jetpack_modules();
		if ( null === $modules ) {
			return array( 'error' => 'Failed to fetch Jetpack modules.' );
		}

		return array(
			'count'   => count( $modules ),
			'modules' => array_map(
				static fn( $m ) => (array) $m,
				$modules
			),
		);
	}

	/**
	 * List Jetpack modules and their status for a specific site.
	 *
	 * @param string $site_id_or_url The WPCOM site ID or domain.
	 */
	#[McpTool( name: 'jetpack_list_site_modules' )]
	public function jetpack_list_site_modules( string $site_id_or_url ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$modules = get_jetpack_site_modules( $site_id_or_url );
		if ( null === $modules ) {
			return array( 'error' => "Failed to fetch Jetpack modules for site: $site_id_or_url" );
		}

		return array(
			'count'   => count( $modules ),
			'modules' => array_map(
				static fn( $m ) => (array) $m,
				$modules
			),
		);
	}

	/**
	 * Update Jetpack module settings for a site. Use this to enable or disable
	 * specific Jetpack modules.
	 *
	 * @param string $site_id_or_url The WPCOM site ID or domain.
	 * @param string $settings_json  JSON object of module settings (e.g., {"module-name": true} to enable, false to disable).
	 */
	#[McpTool(
		name: 'jetpack_update_module_settings',
		annotations: new ToolAnnotations(
			title: 'Update Jetpack Module Settings',
			readOnlyHint: false,
			destructiveHint: false,
			idempotentHint: true,
			openWorldHint: true,
		)
	)]
	public function jetpack_update_module_settings( string $site_id_or_url, string $settings_json ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$settings = json_decode( $settings_json, true );
		if ( null === $settings || ! is_array( $settings ) ) {
			return array( 'error' => 'Invalid settings_json. Must be a valid JSON object (e.g., {"module-name": true}).' );
		}

		$result = update_jetpack_site_modules_settings( $site_id_or_url, $settings );
		if ( null === $result ) {
			return array( 'error' => "Failed to update Jetpack module settings for site: $site_id_or_url" );
		}

		return array(
			'success'          => $result,
			'site'             => $site_id_or_url,
			'updated_settings' => $settings,
		);
	}

	// endregion

	// region DEPLOYHQ TOOLS

	/**
	 * List all DeployHQ projects.
	 */
	#[McpTool( name: 'deployhq_list_projects' )]
	public function deployhq_list_projects(): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$projects = get_deployhq_projects();
		if ( null === $projects ) {
			return array( 'error' => 'Failed to fetch DeployHQ projects.' );
		}

		return array(
			'count'    => count( $projects ),
			'projects' => array_map(
				static fn( $p ) => (array) $p,
				$projects
			),
		);
	}

	/**
	 * Get details about a specific DeployHQ project.
	 *
	 * @param string $project The DeployHQ project permalink/slug.
	 */
	#[McpTool( name: 'deployhq_get_project' )]
	public function deployhq_get_project( string $project ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$proj = get_deployhq_project( $project );
		if ( null === $proj ) {
			return array( 'error' => "Failed to fetch DeployHQ project: $project" );
		}

		return (array) $proj;
	}

	/**
	 * List servers configured for a DeployHQ project.
	 *
	 * @param string $project The DeployHQ project permalink/slug.
	 */
	#[McpTool( name: 'deployhq_list_project_servers' )]
	public function deployhq_list_project_servers( string $project ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$servers = get_deployhq_project_servers( $project );
		if ( null === $servers ) {
			return array( 'error' => "Failed to fetch servers for project: $project" );
		}

		return array(
			'count'   => count( $servers ),
			'servers' => array_map(
				static fn( $s ) => (array) $s,
				$servers
			),
		);
	}

	/**
	 * Rotate the SSH private key for a DeployHQ project.
	 *
	 * @param string $project The DeployHQ project permalink/slug.
	 */
	#[McpTool(
		name: 'deployhq_rotate_private_key',
		annotations: new ToolAnnotations(
			title: 'Rotate DeployHQ Project Private Key',
			readOnlyHint: false,
			destructiveHint: true,
			idempotentHint: false,
			openWorldHint: true,
		)
	)]
	public function deployhq_rotate_private_key( string $project ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$result = rotate_deployhq_project_private_key( $project );
		if ( null === $result ) {
			return array( 'error' => "Failed to rotate private key for DeployHQ project: $project" );
		}

		return (array) $result;
	}

	/**
	 * Update the connected GitHub repository for a DeployHQ project.
	 *
	 * @param string $project    The DeployHQ project permalink/slug.
	 * @param string $repository The SSH URL of the GitHub repository to connect.
	 */
	#[McpTool(
		name: 'deployhq_connect_repository',
		annotations: new ToolAnnotations(
			title: 'Connect Repository to DeployHQ Project',
			readOnlyHint: false,
			destructiveHint: false,
			idempotentHint: true,
			openWorldHint: true,
		)
	)]
	public function deployhq_connect_repository( string $project, string $repository ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$result = update_deployhq_project_repository( $project, $repository );
		if ( null === $result ) {
			return array( 'error' => "Failed to connect repository to DeployHQ project: $project" );
		}

		return (array) $result;
	}

	// endregion

	// region ADDITIONAL LEGACY COMMAND TOOLS

	#[McpTool(
		name: 'wpcom_create_site',
		annotations: new ToolAnnotations(
			title: 'Create WPCOM Site',
			readOnlyHint: false,
			destructiveHint: true,
			idempotentHint: false,
			openWorldHint: true,
		)
	)]
	public function wpcom_create_site( string $name ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$site = create_wpcom_site( $name );
		if ( \in_array( $site->code ?? '', array( 'site_name_refused', 'site_already_exists' ), true ) ) {
			return array( 'error' => "Failed to create WPCOM site. {$site->message}" );
		}

		return $site ? (array) $site : array( 'error' => 'Failed to create WPCOM site.' );
	}

	/**
	 * Creates a WordPress.com staging site of a site and secures it with Safety Net, which deletes its users, orders and subscriptions unless keep_data is set. Takes 10-25 minutes; the result says whether Safety Net confirmed the copy. Leave keep_data off unless the user explicitly asked to keep the real customer data on the copy, and confirm that with them first.
	 *
	 * @param string      $site_id_or_url The site to copy.
	 * @param bool        $keep_data      Keep the real users, orders and subscriptions on the copy. Only when the user explicitly asked for it.
	 * @param string|null $keep_until     With keep_data: a YYYY-MM-DD date after which Safety Net deletes the kept data.
	 * @param string|null $branch         The repository branch to deploy; without it the copy is not connected to the repository. A site with several GitHub deployments deploys the first one.
	 *
	 * @return array
	 */
	#[McpTool(
		name: 'wpcom_clone_site',
		annotations: new ToolAnnotations(
			title: 'Clone WPCOM Site',
			readOnlyHint: false,
			destructiveHint: true,
			idempotentHint: false,
			openWorldHint: true,
		)
	)]
	public function wpcom_clone_site( string $site_id_or_url, bool $keep_data = false, ?string $keep_until = null, ?string $branch = null ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		if ( ! self::is_safe_site_argument( $site_id_or_url ) ) {
			return array( 'error' => 'Invalid site identifier.' );
		}

		return self::with_clone_timeout_warning( self::run_cli_command( 'wpcom:clone-site', self::get_clone_arguments( array( $site_id_or_url ), $keep_data, $keep_until, $branch ), self::CLONE_TIMEOUT ) );
	}

	#[McpTool(
		name: 'wpcom_rotate_wp_user_password',
		annotations: new ToolAnnotations(
			title: 'Rotate WPCOM WP User Password',
			readOnlyHint: false,
			destructiveHint: true,
			idempotentHint: false,
			openWorldHint: true,
		)
	)]
	public function wpcom_rotate_wp_user_password( string $site_id_or_url, string $user = 'concierge@wordpress.com' ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$credentials = rotate_wpcom_site_wp_user_password( $site_id_or_url, $user );
		return $credentials ? (array) $credentials : array( 'error' => 'Failed to rotate WPCOM WP user password.' );
	}

	#[McpTool(
		name: 'wpcom_run_wp_cli_command',
		annotations: new ToolAnnotations(
			title: 'Run WPCOM WP-CLI Command (High Risk)',
			readOnlyHint: false,
			destructiveHint: true,
			idempotentHint: false,
			openWorldHint: true,
		)
	)]
	public function wpcom_run_wp_cli_command( string $site_id_or_url, string $wp_cli_command ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		if ( ! self::is_allowed_wp_cli_command( $wp_cli_command ) ) {
			return array(
				'error'          => 'Command is not allowed by MCP WP-CLI allowlist.',
				'allowed_prefix' => array( 'option get', 'plugin list', 'theme list', 'core version', 'site health', 'user list', 'post list', 'term list', 'comment list', 'transient get' ),
			);
		}

		if ( ! self::is_safe_site_argument( $site_id_or_url ) ) {
			return array( 'error' => 'Invalid site identifier.' );
		}

		self::audit_wp_cli_command( 'wpcom', $site_id_or_url, $wp_cli_command );

		// Run out of process: the MCP server has no console application for run_app_command(), and the command
		// can exit(). The `--` stops Symfony parsing the arguments as options; is_safe_site_argument() covers
		// the raw argv scans that run before it.
		return self::run_cli_command(
			'wpcom:run-site-wp-cli-command',
			array( '--', $site_id_or_url, $wp_cli_command )
		);
	}

	#[McpTool(
		name: 'wpcom_connect_site_repository',
		annotations: new ToolAnnotations(
			title: 'Connect WPCOM Site Repository',
			readOnlyHint: false,
			destructiveHint: true,
			idempotentHint: false,
			openWorldHint: true,
		)
	)]
	public function wpcom_connect_site_repository( string $site_id_or_url, string $repository, string $branch = 'trunk', string $target_dir = '/wp-content/', bool $deploy = false, string $branch_source = '' ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$gh_repository = get_github_repository( $repository );
		if ( null === $gh_repository ) {
			return array( 'error' => "GitHub repository not found: $repository" );
		}

		$site = get_wpcom_site( $site_id_or_url );
		if ( null === $site || ! isset( $site->ID ) ) {
			return array( 'error' => "Failed to fetch WPCOM site: $site_id_or_url" );
		}

		$existing_branches = get_github_repository_branches( $gh_repository->name );
		if ( null !== $existing_branches && ! in_array( $branch, array_column( $existing_branches, 'name' ), true ) ) {
			if ( '' === $branch_source ) {
				$branch_source = $gh_repository->default_branch ?? 'trunk';
			}
			$created = create_github_repository_branch( $gh_repository->name, $branch, $branch_source );
			if ( null === $created ) {
				return array( 'error' => "Failed to create GitHub branch `$branch` off of `$branch_source`." );
			}
		}

		$site_id    = (string) $site->ID;
		$deployment = create_wpcom_site_code_deployment( $site_id_or_url, $gh_repository->id, $branch, $target_dir );
		if ( null === $deployment ) {
			return array( 'error' => 'Failed to connect WPCOM site repository.' );
		}

		$webhook_events_csv = get_wpcom_site_code_deployment_webhook_default_events();
		$webhook_response   = create_wpcom_site_code_deployment_webhook(
			(string) $site_id_or_url,
			(string) $deployment->id,
			get_wpcom_site_code_deployment_webhook_default_url(),
			$webhook_events_csv
		);
		if ( null === $webhook_response ) {
			return array(
				'error'      => 'Repository was connected but deployment webhook creation failed.',
				'deployment' => (array) $deployment,
			);
		}

		$webhook = get_wpcom_site_code_deployment_webhook_from_response( $webhook_response );
		$secret  = get_wpcom_site_code_deployment_webhook_secret_from_response( $webhook_response );
		if ( null === $secret || '' === trim( $secret ) ) {
			return array(
				'error'      => 'Deployment webhook was created but no secret was returned by WPCOM.',
				'deployment' => (array) $deployment,
				'webhook'    => (array) $webhook,
			);
		}

		$webhook_events        = normalize_wpcom_site_code_deployment_webhook_events( $webhook->events ?? $webhook_events_csv );
		$secret_sync_succeeded = true === sync_wpcom_site_code_deployment_webhook_secret(
			$site_id,
			(string) $deployment->id,
			(string) $webhook->id,
			$webhook->url ?? get_wpcom_site_code_deployment_webhook_default_url(),
			$webhook_events,
			$secret
		);

		$result = array(
			'deployment'            => (array) $deployment,
			'webhook'               => (array) $webhook,
			'webhook_events'        => $webhook_events,
			'secret_sync_succeeded' => $secret_sync_succeeded,
		);
		if ( ! $secret_sync_succeeded ) {
			$result['manual_sync_payload'] = array(
				'site_id'       => (int) $site_id,
				'deployment_id' => (string) $deployment->id,
				'webhook_id'    => (string) $webhook->id,
				'url'           => $webhook->url ?? get_wpcom_site_code_deployment_webhook_default_url(),
				'events'        => $webhook_events,
				'secret'        => $secret,
			);
		}
		if ( $deploy ) {
			$run                      = create_wpcom_site_code_deployment_run( $site_id_or_url, $deployment->id );
			$result['deployment_run'] = $run ? (array) $run : array( 'error' => 'Failed to trigger deployment run.' );
		}

		return $result;
	}

	#[McpTool( name: 'wpcom_list_sites_stats_summary' )]
	public function wpcom_list_sites_stats_summary( int $num = 1, string $period = 'day', ?string $date = null ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$date          = $date ?: gmdate( 'Y-m-d' );
		$jetpack_sites = get_wpcom_jetpack_sites();
		if ( null === $jetpack_sites ) {
			return array( 'error' => 'Failed to fetch Jetpack sites from WPCOM.' );
		}

		$sites = self::index_sites_by_userblog_id(
			self::filter_sites_by_deny_list(
				$jetpack_sites,
				array( 'mystagingwebsite.com', 'go-vip.co', 'wpcomstaging.com', 'wpengine.com', 'jurassic.ninja', 'woocommerce.com', 'atomicsites.blog', 'ninomihovilic.com', 'team51.blog' )
			)
		);

		$stats = get_wpcom_site_stats_batch(
			array_column( $sites, 'userblog_id' ),
			array_combine(
				array_column( $sites, 'userblog_id' ),
				array_fill(
					0,
					count( $sites ),
					array(
						'num'    => $num,
						'period' => $period,
						'date'   => $date,
					)
				)
			),
			'summary',
			$errors
		);
		$stats = array_filter( $stats ?? array(), static fn( $s ) => 0 < ( $s->views ?? 0 ) );

		return array(
			'count'  => count( $stats ),
			'sites'  => array_map(
				static fn( $s, $id ) => array(
					'site_id'   => $id,
					'site_url'  => $sites[ $id ]->siteurl ?? null,
					'views'     => $s->views ?? 0,
					'visitors'  => $s->visitors ?? 0,
					'comments'  => $s->comments ?? 0,
					'followers' => $s->followers ?? 0,
				),
				$stats,
				array_keys( $stats )
			),
			'errors' => array_map( static fn( $e ) => (array) $e, $errors ?? array() ),
		);
	}

	#[McpTool( name: 'wpcom_list_sites_stats_orders' )]
	public function wpcom_list_sites_stats_orders( string $unit = 'day', ?string $date = null ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$date = $date ?: gmdate(
			match ( $unit ) {
			'week' => 'Y-\WW',
			'month' => 'Y-m',
			'year' => 'Y',
			default => 'Y-m-d',
			}
		);
		$jetpack_sites = get_wpcom_jetpack_sites();
		if ( null === $jetpack_sites ) {
			return array( 'error' => 'Failed to fetch Jetpack sites from WPCOM.' );
		}

		$sites = self::index_sites_by_userblog_id(
			self::filter_sites_by_deny_list(
				$jetpack_sites,
				array( 'mystagingwebsite.com', 'go-vip.co', 'wpcomstaging.com', 'wpengine.com', 'jurassic.ninja', 'woocommerce.com', 'atomicsites.blog', 'ninomihovilic.com', 'team51.blog' )
			)
		);

		$plugins = get_wpcom_site_plugins_batch( array_column( $sites, 'userblog_id' ), $plugin_errors ) ?? array();
		$sites   = array_filter(
			$sites,
			static fn( $site ) => isset( $plugins[ $site->userblog_id ] ) && array_reduce(
				$plugins[ $site->userblog_id ],
				static fn( $carry, $plugin ) => $carry || ( 'woocommerce' === ( $plugin->TextDomain ?? '' ) && true === ( $plugin->active ?? false ) ),
				false
			)
		);
		$sites   = self::index_sites_by_userblog_id( $sites );

		$stats = get_wpcom_site_stats_batch(
			array_column( $sites, 'userblog_id' ),
			array_combine(
				array_column( $sites, 'userblog_id' ),
				array_fill(
					0,
					count( $sites ),
					array(
						'unit'     => $unit,
						'date'     => $date,
						'quantity' => 1,
					)
				)
			),
			'orders',
			$errors
		);
		$stats = array_filter( $stats ?? array(), static fn( $s ) => 0 < ( $s->total_gross_sales ?? 0 ) && 0 < ( $s->total_orders ?? 0 ) );

		return array(
			'count'  => count( $stats ),
			'sites'  => array_map(
				static fn( $s, $id ) => array(
					'site_id'           => $id,
					'site_url'          => $sites[ $id ]->siteurl ?? null,
					'total_gross_sales' => $s->total_gross_sales ?? 0,
					'total_net_sales'   => $s->total_net_sales ?? 0,
					'total_orders'      => $s->total_orders ?? 0,
					'total_products'    => $s->total_products ?? 0,
				),
				$stats,
				array_keys( $stats )
			),
			'errors' => array_map( static fn( $e ) => (array) $e, array_merge( $errors ?? array(), $plugin_errors ?? array() ) ),
		);
	}

	#[McpTool(
		name: 'pressable_create_site',
		annotations: new ToolAnnotations(
			title: 'Create Pressable Site',
			readOnlyHint: false,
			destructiveHint: true,
			idempotentHint: false,
			openWorldHint: true,
		)
	)]
	public function pressable_create_site( string $name, string $datacenter = 'DFW' ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}
		$site = create_pressable_site( $name, $datacenter );
		return $site ? (array) $site : array( 'error' => 'Failed to create Pressable site.' );
	}

	/**
	 * Creates a development clone of a Pressable site and secures it with Safety Net, which deletes its users, orders and subscriptions unless keep_data is set. Takes 10-25 minutes, plus the first deploy when the clone is connected to a branch; the result says whether Safety Net confirmed the clone. Leave keep_data off unless the user explicitly asked to keep the real customer data on the clone, and confirm that with them first.
	 *
	 * @param string      $site_id_or_url The site to clone.
	 * @param string      $label          The suffix of the clone's name, e.g. development.
	 * @param string|null $datacenter     The datacenter code; defaults to the source site's.
	 * @param bool        $keep_data      Keep the real users, orders and subscriptions on the clone. Only when the user explicitly asked for it.
	 * @param string|null $keep_until     With keep_data: a YYYY-MM-DD date after which Safety Net deletes the kept data.
	 * @param string|null $branch         The repository branch to deploy; without it the clone is not connected to the repository.
	 *
	 * @return array
	 */
	#[McpTool(
		name: 'pressable_clone_site',
		annotations: new ToolAnnotations(
			title: 'Clone Pressable Site',
			readOnlyHint: false,
			destructiveHint: true,
			idempotentHint: false,
			openWorldHint: true,
		)
	)]
	public function pressable_clone_site( string $site_id_or_url, string $label = 'development', ?string $datacenter = null, bool $keep_data = false, ?string $keep_until = null, ?string $branch = null ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		if ( ! self::is_safe_site_argument( $site_id_or_url ) || ! self::is_safe_site_argument( $label ) ) {
			return array( 'error' => 'Invalid site identifier or label.' );
		}

		$options = null === $datacenter ? array() : array( "--datacenter=$datacenter" );
		return self::with_clone_timeout_warning( self::run_cli_command( 'pressable:clone-site', array_merge( $options, self::get_clone_arguments( array( $site_id_or_url, $label ), $keep_data, $keep_until, $branch ) ), self::CLONE_TIMEOUT ) );
	}

	#[McpTool( name: 'pressable_rotate_wp_user_password' )]
	public function pressable_rotate_wp_user_password( string $site_id_or_url, string $user = 'concierge@wordpress.com' ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}
		$credentials = rotate_pressable_site_wp_user_password( $site_id_or_url, $user );
		return $credentials ? (array) $credentials : array( 'error' => 'Failed to rotate Pressable WP user password.' );
	}

	#[McpTool(
		name: 'pressable_run_wp_cli_command',
		annotations: new ToolAnnotations(
			title: 'Run Pressable WP-CLI Command (High Risk)',
			readOnlyHint: false,
			destructiveHint: true,
			idempotentHint: false,
			openWorldHint: true,
		)
	)]
	public function pressable_run_wp_cli_command( string $site_id_or_url, string $wp_cli_command ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		if ( ! self::is_allowed_wp_cli_command( $wp_cli_command ) ) {
			return array(
				'error'          => 'Command is not allowed by MCP WP-CLI allowlist.',
				'allowed_prefix' => array( 'option get', 'plugin list', 'theme list', 'core version', 'site health', 'user list', 'post list', 'term list', 'comment list', 'transient get' ),
			);
		}

		if ( ! self::is_safe_site_argument( $site_id_or_url ) ) {
			return array( 'error' => 'Invalid site identifier.' );
		}

		self::audit_wp_cli_command( 'pressable', $site_id_or_url, $wp_cli_command );

		// Run out of process: the MCP server has no console application for run_app_command(), and the command
		// can exit(). The `--` stops Symfony parsing the arguments as options; is_safe_site_argument() covers
		// the raw argv scans that run before it.
		return self::run_cli_command(
			'pressable:run-site-wp-cli-command',
			array( '--', $wp_cli_command, $site_id_or_url )
		);
	}

	#[McpTool( name: 'pressable_open_site_shell' )]
	public function pressable_open_site_shell( string $site_id_or_url, string $shell_type = 'ssh' ): array {
		return array(
			'error'      => 'Unsupported operation in MCP context: interactive shell sessions are not supported over JSON-RPC.',
			'site'       => $site_id_or_url,
			'shell_type' => $shell_type,
		);
	}

	#[McpTool( name: 'pressable_upload_site_icon' )]
	public function pressable_upload_site_icon( string $site_id_or_url ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		return self::run_cli_command(
			'pressable:upload-site-icon',
			array( $site_id_or_url )
		);
	}

	#[McpTool(
		name: 'github_create_repository',
		annotations: new ToolAnnotations(
			title: 'Create GitHub Repository',
			readOnlyHint: false,
			destructiveHint: true,
			idempotentHint: false,
			openWorldHint: true,
		)
	)]
	public function github_create_repository( string $name, ?string $type = null, ?string $homepage = null, ?string $description = null, string $custom_properties_json = '{}' ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$custom_properties = decode_json_content( $custom_properties_json, true );
		if ( ! is_array( $custom_properties ) ) {
			return array( 'error' => 'Invalid custom_properties_json. Expected a JSON object.' );
		}

		$repository = create_github_repository( $name, $type, $homepage, $description, $custom_properties );
		if ( null === $repository ) {
			return array( 'error' => 'Failed to create GitHub repository.' );
		}

		$topics        = array( 'team51-' . ( $type ?: 'empty' ) );
		$topics_result = null;
		try {
			$topics_result = set_github_repository_topics( $repository->name, $topics );
		} catch ( \Throwable $e ) {
			error_log( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				'[MCP] Failed to set GitHub repository topics: ' . ( encode_json_content(
					array(
						'repository' => $repository->name,
						'topics'     => $topics,
						'error'      => $e->getMessage(),
					)
				) ?? '' )
			);
		}

		if ( null === $topics_result ) {
			error_log( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				'[MCP] GitHub topics not applied: ' . ( encode_json_content(
					array(
						'repository' => $repository->name,
						'topics'     => $topics,
						'result'     => $topics_result,
					)
				) ?? '' )
			);
		}

		return (array) $repository;
	}

	#[McpTool( name: 'github_add_checklist' )]
	public function github_add_checklist( string $checklist, string $repository, string $host = 'pressable', bool $skip_issue = false, string $conditional_tags_json = '{}' ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$tags = decode_json_content( $conditional_tags_json, true );
		if ( ! is_array( $tags ) ) {
			return array( 'error' => 'Invalid conditional_tags_json. Expected a JSON object.' );
		}

		$args = array( $checklist, $repository, $host );
		if ( $skip_issue ) {
			$args[] = '--skip-issue';
		}
		foreach ( $tags as $tag => $enabled ) {
			if ( true === $enabled ) {
				$args[] = '--' . $tag;
			}
		}

		return self::run_cli_command( 'github:add-checklist', $args );
	}

	#[McpTool(
		name: 'deployhq_create_project',
		annotations: new ToolAnnotations(
			title: 'Create DeployHQ Project',
			readOnlyHint: false,
			destructiveHint: true,
			idempotentHint: false,
			openWorldHint: true,
		)
	)]
	public function deployhq_create_project( string $name, int $zone_id = 6, string $template_id = 'pressable-included-integration', ?string $repository = null ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$project = create_deployhq_project( $name, $zone_id, array( 'template_id' => $template_id ) );
		if ( null === $project ) {
			return array( 'error' => 'Failed to create DeployHQ project.' );
		}

		if ( $repository ) {
			$connected = update_deployhq_project_repository( $project->permalink, "git@github.com:a8cteam51/$repository.git" );
			return array(
				'project'            => (array) $project,
				'repository_connect' => $connected ? (array) $connected : array( 'error' => 'Failed to connect repository.' ),
			);
		}

		return (array) $project;
	}

	#[McpTool(
		name: 'deployhq_create_project_server',
		annotations: new ToolAnnotations(
			title: 'Create DeployHQ Project Server',
			readOnlyHint: false,
			destructiveHint: true,
			idempotentHint: false,
			openWorldHint: true,
		)
	)]
	public function deployhq_create_project_server( string $project, string $site_id_or_url, string $name, string $branch = 'trunk', string $branch_source = 'trunk' ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$gh_repository = get_github_repository_from_deployhq_project( $project );
		$site          = get_pressable_site( $site_id_or_url );
		$sftp_owner    = $site ? get_pressable_site_sftp_owner( $site->id ) : null;

		if ( ! $gh_repository || ! $site || ! $sftp_owner ) {
			return array( 'error' => 'Failed to resolve DeployHQ project repository or Pressable site owner.' );
		}

		$branches = get_github_repository_branches( $gh_repository->name ) ?? array();
		if ( ! in_array( $branch, array_column( $branches, 'name' ), true ) ) {
			$created = create_github_repository_branch( $gh_repository->name, $branch, $branch_source );
			if ( null === $created ) {
				return array( 'error' => "Failed to create GitHub branch: $branch" );
			}
		}

		$server = create_deployhq_project_server(
			$project,
			$name,
			array(
				'protocol_type'      => 'ssh',
				'server_path'        => 'wp-content',
				'email_notify_on'    => 'never',
				'root_path'          => '',
				'auto_deploy'        => true,
				'notification_email' => '',
				'branch'             => $branch,
				'environment'        => 'trunk' === $branch ? 'production' : 'development',
				'hostname'           => \Pressable_Connection_Helper::SSH_HOST,
				'username'           => $sftp_owner->username,
				'port'               => 22,
				'use_ssh_keys'       => true,
			)
		);

		return $server ? (array) $server : array( 'error' => 'Failed to create DeployHQ project server.' );
	}

	/**
	 * Update a plugin across connected Jetpack sites (wraps `jetpack:plugin-update`).
	 *
	 * DEFAULTS TO A DRY RUN — nothing is changed unless `dry_run` is explicitly set to false. Updates each
	 * targeted site via the WPCOM plugin update endpoint (the detection path): a site only moves forward to
	 * a version its own update source already offers. Optionally forces a fresh update-check first via the
	 * Atlantis lever. Calls the same shared planner/executor the CLI command uses. Returns a structured plan
	 * (and, when applied, per-site results) rather than a text blob.
	 *
	 * @param string      $plugin      The plugin term, matched exactly against folder / main file / textdomain.
	 * @param string      $sites       `all`, a comma-separated list of site URLs and/or numeric WPCOM IDs, or a CSV path. Required — never implicitly all.
	 * @param string|null $environment Optional environment filter: `staging` (only URLs containing "staging") or `production` (skips them).
	 * @param string|null $release     Optional version being published; when set, each site is reported as updated / current / ahead / behind relative to it.
	 * @param bool        $refresh     Force a fresh update-check (Atlantis lever) before the detection-based update.
	 * @param bool        $dry_run     Plan only, without changing anything. Defaults to true for safety.
	 *
	 * @return array The plan summary (and per-site results when applied), or an `error` entry.
	 */
	#[McpTool(
		name: 'jetpack_plugin_update',
		annotations: new ToolAnnotations(
			title: 'Update a Plugin Across Sites',
			readOnlyHint: false,
			destructiveHint: true,
			idempotentHint: false,
			openWorldHint: true,
		)
	)]
	public function jetpack_plugin_update(
		string $plugin,
		string $sites,
		?string $environment = null,
		?string $release = null,
		bool $refresh = false,
		bool $dry_run = true
	): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		// Resolve + plan via the SAME shared functions the CLI command uses. Option/validation errors
		// come back as a structured error.
		try {
			validate_wpcom_plugin_update_options( $environment );
			$plan = build_wpcom_plugin_update_plan( $plugin, $sites, $environment );
		} catch ( \Throwable $throwable ) {
			return array( 'error' => $throwable->getMessage() );
		}

		$plan_rows = array();
		$counts    = array();
		foreach ( $plan['targets'] as $site_id => $target ) {
			$plan_rows[]      = array(
				'site_id'   => $site_id,
				'site_url'  => $target['siteurl'],
				'plugin'    => $target['name'],
				'installed' => $target['installed'],
				'plan'      => 'update',
			);
			$counts['update'] = ( $counts['update'] ?? 0 ) + 1;
		}

		// Sites that share their plugin files with a target are updated through it.
		$shared_rows = array();
		foreach ( $plan['shared'] as $site_id => $site ) {
			$shared_rows[] = array(
				'site_id'         => $site_id,
				'site_url'        => $site['siteurl'],
				'updated_through' => $site['updated_through'],
			);
		}

		$response = array(
			'dry_run'        => $dry_run,
			'plugin'         => $plugin,
			'fetched_count'  => $plan['fetched_count'],
			'matched_count'  => $plan['matched_count'],
			'targeted_count' => \count( $plan['targets'] ),
			'plan_counts'    => $counts,
			'plan'           => $plan_rows,
			'shared'         => $shared_rows,
			'unqueryable'    => \array_keys( $plan['unqueryable'] ),
			'unmatched'      => $plan['unmatched'],
		);

		if ( $dry_run ) {
			$response['note'] = 'Dry run: no sites were changed. Set dry_run=false to apply.';
			return $response;
		}

		// Apply: refresh first (optional), then update via the shared executor.
		// Wrapped so the tool returns a structured error rather than throwing (add-mcp-tool.md §4).
		try {
			if ( $refresh ) {
				$response['refresh'] = run_wpcom_plugin_update_refresh( \array_keys( $plan['targets'] ) );
			}
			$execution = execute_wpcom_plugin_update_plan( $plan );
		} catch ( \Throwable $throwable ) {
			$response['error'] = $throwable->getMessage();
			return $response;
		}

		$results = array();
		foreach ( $plan['targets'] as $site_id => $target ) {
			$was = $target['installed'];
			if ( isset( $execution['errors'][ $site_id ] ) ) {
				$results[] = array(
					'site_id'  => $site_id,
					'site_url' => $target['siteurl'],
					'was'      => $was,
					'result'   => 'failed',
					'error'    => encode_json_content( $execution['errors'][ $site_id ]->errors ?? $execution['errors'][ $site_id ] ),
				);
			} elseif ( isset( $execution['results'][ $site_id ] ) ) {
				$now       = (string) ( $execution['results'][ $site_id ]->version ?? $was );
				$results[] = array(
					'site_id'  => $site_id,
					'site_url' => $target['siteurl'],
					'was'      => $was,
					'now'      => $now,
					// Classify against $release so a client verifying a rollout gets updated/current/ahead/behind
					// (a site the release has not reached succeeds with an unchanged version and reads `behind`).
					'result'   => classify_wpcom_plugin_update_result( $was, $now, $release ),
				);
			} else {
				// Reachable only when the batch request returned null (a genuine failure) now that force mode's
				// intentional skips are gone; report it as failed so the MCP tool and the CLI agree.
				$results[] = array(
					'site_id'  => $site_id,
					'site_url' => $target['siteurl'],
					'was'      => $was,
					'result'   => 'failed',
					'error'    => 'The update request failed for this site\'s batch.',
				);
			}
		}
		$response['results'] = $results;

		return $response;
	}

	#[McpTool( name: 'jetpack_connection_triage' )]
	public function jetpack_connection_triage( ?string $csv_path = null ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$args = array();
		if ( $csv_path ) {
			$args[] = $csv_path;
		}
		return self::run_cli_command( 'jetpack:connection-triage', $args );
	}

	#[McpTool( name: 'jetpack_export_site_plugins' )]
	public function jetpack_export_site_plugins( ?string $site_id_or_url = null, ?string $multiple = null ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$sites = array();
		if ( $site_id_or_url ) {
			$site = get_wpcom_site( $site_id_or_url );
			if ( $site ) {
				$sites = array(
					$site->ID => (object) array(
						'userblog_id' => $site->ID,
						'siteurl'     => $site->URL,
					),
				);
			}
		} elseif ( 'all' === $multiple || null === $multiple ) {
			$jetpack_sites = get_wpcom_jetpack_sites();
			if ( null === $jetpack_sites ) {
				return array( 'error' => 'Failed to fetch Jetpack sites from WPCOM.' );
			}

			$all_sites = self::filter_sites_by_deny_list(
				$jetpack_sites,
				array( 'mystagingwebsite.com', 'go-vip.co', 'wpcomstaging.com', 'wpengine.com', 'jurassic.ninja', 'atomicsites.blog', 'woocommerce.com', 'woo.com' )
			);
			$sites     = array();
			foreach ( $all_sites as $site ) {
				$sites[ $site->userblog_id ] = (object) array(
					'userblog_id' => $site->userblog_id,
					'siteurl'     => $site->siteurl,
				);
			}
		} else {
			foreach ( array_map( 'trim', explode( ',', $multiple ) ) as $identifier ) {
				$site = get_wpcom_site( $identifier );
				if ( $site ) {
					$sites[ $site->ID ] = (object) array(
						'userblog_id' => $site->ID,
						'siteurl'     => $site->URL,
					);
				}
			}
		}

		$plugins = get_wpcom_site_plugins_batch( array_column( $sites, 'userblog_id' ), $errors ) ?? array();
		$rows    = array();
		foreach ( $plugins as $site_id => $site_plugins ) {
			foreach ( $site_plugins as $plugin_file => $plugin_data ) {
				$rows[] = array(
					'site_id'  => $sites[ $site_id ]->userblog_id,
					'site_url' => $sites[ $site_id ]->siteurl,
					'name'     => $plugin_data->Name,
					'slug'     => dirname( $plugin_file ),
					'version'  => $plugin_data->Version,
					'status'   => ( $plugin_data->active ?? false ) ? 'Active' : 'Inactive',
				);
			}
		}

		return array(
			'count'  => count( $rows ),
			'sites'  => count( $sites ),
			'rows'   => $rows,
			'errors' => array_map( static fn( $e ) => (array) $e, $errors ?? array() ),
		);
	}

	/**
	 * Download all regular plugins (excluding mu-plugins) from a Pressable site.
	 *
	 * @param string      $site_id_or_url Pressable site ID or domain.
	 * @param string|null $destination    Optional local destination path for the .tar.gz file.
	 */
	#[McpTool(
		name: 'pressable_download_site_plugins',
		annotations: new ToolAnnotations(
			title: 'Download Pressable Site Plugins',
			readOnlyHint: false,
			destructiveHint: false,
			idempotentHint: false,
			openWorldHint: true,
		)
	)]
	public function pressable_download_site_plugins( string $site_id_or_url, ?string $destination = null ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		if ( null === $destination ) {
			$destination = get_user_folder_path( 'Downloads/pressable-plugins-' . slugify( $site_id_or_url ) . '-' . \gmdate( 'Y-m-d-H-i-s' ) . '.tar.gz' );
		}

		$result = self::run_cli_command(
			'pressable:download-site-plugins',
			array(
				$site_id_or_url,
				'--destination',
				$destination,
			)
		);

		$result['destination'] = $destination;
		return $result;
	}

	/**
	 * Download all regular plugins (excluding mu-plugins) from a WPCOM site.
	 *
	 * @param string      $site_id_or_url WPCOM site ID or domain.
	 * @param string|null $destination    Optional local destination path for the .tar.gz file.
	 */
	#[McpTool(
		name: 'wpcom_download_site_plugins',
		annotations: new ToolAnnotations(
			title: 'Download WPCOM Site Plugins',
			readOnlyHint: false,
			destructiveHint: false,
			idempotentHint: false,
			openWorldHint: true,
		)
	)]
	public function wpcom_download_site_plugins( string $site_id_or_url, ?string $destination = null ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		if ( null === $destination ) {
			$destination = get_user_folder_path( 'Downloads/wpcom-plugins-' . slugify( $site_id_or_url ) . '-' . \gmdate( 'Y-m-d-H-i-s' ) . '.tar.gz' );
		}

		$result = self::run_cli_command(
			'wpcom:download-site-plugins',
			array(
				$site_id_or_url,
				'--destination',
				$destination,
			)
		);

		$result['destination'] = $destination;
		return $result;
	}

	#[McpTool( name: 'cli_export_commands' )]
	public function cli_export_commands( string $format = 'md', ?string $destination = null ): array {
		$identity_error = self::ensure_identity();
		if ( $identity_error ) {
			return $identity_error;
		}

		$args = array( '--format', $format );
		if ( $destination ) {
			$args[] = '--destination';
			$args[] = $destination;
		}

		return self::run_cli_command( 'export-commands', $args );
	}

	// endregion
}
