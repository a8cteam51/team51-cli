<?php

/**
 * Handles making and parsing the API calls to the central REST API server.
 */
final class API_Helper {
	// region FIELDS

	/**
	 * The HTTP status of the last request, so a caller can tell a 404 from other failures behind a null.
	 *
	 * @var int|null
	 */
	public static ?int $last_http_code = null;

	// endregion

	// region METHODS

	/**
	 * Calls a given DeployHQ endpoint and returns the response.
	 *
	 * @param   string $endpoint The endpoint to call.
	 * @param   string $method   The HTTP method to use. One of 'GET', 'POST', 'PUT', 'DELETE'.
	 * @param   mixed  $body     The body to send with the request.
	 *
	 * @return  stdClass|stdClass[]|true|null
	 */
	public static function make_deployhq_request( string $endpoint, string $method = 'GET', mixed $body = null ): stdClass|array|true|null {
		return self::make_request( self::get_request_base_url() . "deployhq/v1/$endpoint", $method, $body );
	}

	/**
	 * Calls a given GitHub endpoint and returns the response.
	 *
	 * @param   string $endpoint The endpoint to call.
	 * @param   string $method   The HTTP method to use. One of 'GET', 'POST', 'PUT', 'DELETE'.
	 * @param   mixed  $body     The body to send with the request.
	 *
	 * @return  stdClass|stdClass[]|true|null
	 */
	public static function make_github_request( string $endpoint, string $method = 'GET', mixed $body = null ): stdClass|array|true|null {
		return self::make_request( self::get_request_base_url() . "github/v1/$endpoint", $method, $body );
	}

	/**
	 * Calls a given Jetpack endpoint and returns the response.
	 *
	 * @param   string $endpoint The endpoint to call.
	 * @param   string $method   The HTTP method to use. One of 'GET', 'POST', 'PUT', 'DELETE'.
	 * @param   mixed  $body     The body to send with the request.
	 *
	 * @return  stdClass|stdClass[]|true|null
	 */
	public static function make_jetpack_request( string $endpoint, string $method = 'GET', mixed $body = null ): stdClass|array|true|null {
		return self::make_request( self::get_request_base_url() . "jetpack/v1/$endpoint", $method, $body );
	}

	/**
	 * Calls a given Pressable endpoint and returns the response.
	 *
	 * @param   string $endpoint     The endpoint to call.
	 * @param   string $method       The HTTP method to use. One of 'GET', 'POST', 'PUT', 'DELETE'.
	 * @param   mixed  $body         The body to send with the request.
	 * @param   int[]  $quiet_errors HTTP statuses the caller handles, which are not printed as errors.
	 *
	 * @return  stdClass|stdClass[]|true|null
	 */
	public static function make_pressable_request( string $endpoint, string $method = 'GET', mixed $body = null, array $quiet_errors = array() ): stdClass|array|true|null {
		return self::make_request( self::get_request_base_url() . "pressable/v1/$endpoint", $method, $body, $quiet_errors );
	}

	/**
	 * Calls a given Spacefast endpoint and returns the response.
	 *
	 * @param   string $endpoint     The endpoint to call.
	 * @param   string $method       The HTTP method to use. One of 'GET', 'POST', 'PUT', 'DELETE'.
	 * @param   mixed  $body         The body to send with the request.
	 * @param   int[]  $quiet_errors HTTP statuses the caller handles, which are not printed as errors.
	 *
	 * @return  stdClass|stdClass[]|true|null
	 */
	public static function make_spacefast_request( string $endpoint, string $method = 'GET', mixed $body = null, array $quiet_errors = array() ): stdClass|array|true|null {
		return self::make_request( self::get_request_base_url() . "spacefast/v1/$endpoint", $method, $body, $quiet_errors );
	}

	/**
	 * Calls a given WPCOM endpoint and returns the response.
	 *
	 * @param   string $endpoint The endpoint to call.
	 * @param   string $method   The HTTP method to use. One of 'GET', 'POST', 'PUT', 'DELETE'.
	 * @param   mixed  $body     The body to send with the request.
	 *
	 * @return  stdClass|stdClass[]|true|null
	 */
	public static function make_wpcom_request( string $endpoint, string $method = 'GET', mixed $body = null ): stdClass|array|true|null {
		return self::make_request( self::get_request_base_url() . "wpcom/v1/$endpoint", $method, $body );
	}

	/**
	 * Calls a given OpsOasis endpoint and returns the response.
	 *
	 * @param   string $endpoint The endpoint to call relative to /wp-json/wpcomsp/.
	 * @param   string $method   The HTTP method to use. One of 'GET', 'POST', 'PUT', 'DELETE'.
	 * @param   mixed  $body     The body to send with the request.
	 *
	 * @return  stdClass|stdClass[]|true|null
	 */
	public static function make_opsoasis_request( string $endpoint, string $method = 'GET', mixed $body = null ): stdClass|array|true|null {
		$base_url = rtrim( self::get_request_base_url(), '/' ) . '/';
		$endpoint = ltrim( $endpoint, '/' );
		return self::make_request( $base_url . $endpoint, $method, $body );
	}

	/**
	 * Calls a given WordPress.org endpoint and returns the response.
	 *
	 * @param   string $endpoint The endpoint to call.
	 * @param   string $method   The HTTP method to use. One of 'GET', 'POST', 'PUT', 'DELETE'.
	 * @param   mixed  $body     The body to send with the request.
	 *
	 * @return  stdClass|stdClass[]|true|null
	 */
	public static function make_wporg_request( string $endpoint, string $method = 'GET', mixed $body = null ): stdClass|array|true|null {
		return self::make_request( self::get_request_base_url() . "wporg/v1/$endpoint", $method, $body );
	}

	// endregion

	// region HELPERS

	/**
	 * Returns the base URL for the API endpoints.
	 * Allows for overriding the base URL via the TEAM51_OPSOASIS_BASE_URL environment variable.
	 *
	 * @return  string
	 */
	protected static function get_request_base_url(): string {
		$base_url = getenv( 'TEAM51_OPSOASIS_BASE_URL' ) ?: 'https://opsoasis.wpspecialprojects.com/wp-json/wpcomsp/';
		return rtrim( $base_url, '/' ) . '/';
	}

	/**
	 * Calls the given endpoint and returns the response.
	 *
	 * @param   string $endpoint     The endpoint to call.
	 * @param   string $method       The HTTP method to use. One of 'GET', 'POST', 'PUT', 'DELETE'.
	 * @param   mixed  $body         The body to send with the request.
	 * @param   int[]  $quiet_errors HTTP statuses the caller handles, which are not printed as errors.
	 *
	 * @return  stdClass|stdClass[]|true|null
	 */
	protected static function make_request( string $endpoint, string $method, mixed $body = null, array $quiet_errors = array() ): stdClass|array|true|null {
		$body   = is_null( $body ) ? null : encode_json_content( $body );
		$result = get_remote_content(
			$endpoint,
			array(
				'Accept'        => 'application/json',
				'Content-type'  => 'application/json',
				'Authorization' => 'Basic ' . base64_encode( OPSOASIS_WP_USERNAME . ':' . OPSOASIS_APP_PASSWORD ),
			),
			$method,
			$body
		);

		self::$last_http_code = (int) $result['headers']['http_code'];
		if ( ! str_starts_with( (string) $result['headers']['http_code'], '2' ) ) {
			if ( ! in_array( self::$last_http_code, $quiet_errors, true ) ) {
				console_writeln( "❌ API error ({$result['headers']['http_code']} $endpoint): " . $result['body'] );
			}

			// A refused site name comes back with the reason, for the caller to show. OpsOasis called every
			// refusal `site_already_exists` until it could tell why.
			$error = json_decode( (string) $result['body'] );
			return \is_object( $error ) && \in_array( $error->code ?? '', array( 'site_name_refused', 'site_already_exists' ), true ) ? $error : null;
		}

		$result['body'] = ( '' === $result['body'] ) ? null : decode_json_content( $result['body'] );
		if ( is_object( $result['body'] ) && property_exists( $result['body'], 'code' ) && 'success' !== $result['body']->code ) {
			console_writeln( "❌ API error ({$result['body']->code} $endpoint): {$result['body']->message}" );
			return null;
		}

		// Handles HTTP status codes like 201, 202, and especially 204.
		return is_null( $result['body'] ) ? true : $result['body'];
	}

	// endregion
}
