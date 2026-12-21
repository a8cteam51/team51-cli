<?php

/**
 * Handles the connection and authentication to WordPress.com sites via SSH or SFTP.
 */
final class WPCOM_Connection_Helper extends Abstract_Connection_Helper {
	// region FIELDS AND CONSTANTS

	/**
	 * {@inheritdoc}
	 */
	public const SSH_HOST = 'ssh.atomicsites.net';

	/**
	 * {@inheritdoc}
	 */
	public const SFTP_HOST = 'sftp.wp.com';

	/**
	 * The credentials of the sites connected to in this run, by site identifier.
	 *
	 * @var \stdClass[]
	 */
	private static array $credentials = array();

	// endregion

	// region METHODS

	/**
	 * Makes the next connection to a site rotate its password again, for when another run has rotated it since.
	 *
	 * @param   string $site_identifier The site to forget the credentials of.
	 *
	 * @return  void
	 */
	public static function forget_credentials( string $site_identifier ): void {
		unset( self::$credentials[ $site_identifier ] );
	}

	// endregion

	// region HELPERS

	/**
	 * {@inheritdoc}
	 */
	protected static function get_credentials( string $site_identifier ): ?stdClass {
		if ( empty( self::$credentials[ $site_identifier ] ) ) {
			$ssh_username = get_wpcom_site_ssh_username( $site_identifier );
			if ( \is_null( $ssh_username ) ) {
				console_writeln( '❌ Could not get the site SSH username from WordPress.com. A 403 above usually means concierge is an administrator but not the site owner: WordPress.com only lets the owner manage SSH users through the API.' );
				return null;
			}

			self::$credentials[ $site_identifier ] = rotate_wpcom_site_sftp_user_password( $site_identifier, $ssh_username );
		}

		return self::$credentials[ $site_identifier ];
	}

	// endregion
}
