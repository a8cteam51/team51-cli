<?php

/**
 * Returns a Space of the team OpsOasis's Spacefast connection acts in.
 *
 * @param   string $space The Space's slug or id.
 *
 * @return  stdClass|null Null when OpsOasis could not answer, or when there is no such Space in the team, which `API_Helper::$last_http_code` tells apart as a 404.
 */
function get_spacefast_space( string $space ): ?stdClass {
	$result = API_Helper::make_spacefast_request( "spaces/$space", 'GET', null, array( 404 ) );
	return $result instanceof stdClass ? $result : null;
}

/**
 * Creates a Space in the team OpsOasis's Spacefast connection acts in, with the team's default access.
 *
 * @param   string $slug  The Space's slug, which is also its address.
 * @param   string $title The Space's title.
 *
 * @return  stdClass|null
 */
function create_spacefast_space( string $slug, string $title ): ?stdClass {
	$result = API_Helper::make_spacefast_request(
		'spaces',
		'POST',
		array(
			'slug'  => $slug,
			'title' => $title,
		)
	);
	return $result instanceof stdClass ? $result : null;
}

/**
 * Returns a Space's own variables. A secret one comes without its value.
 *
 * @param   string $space The Space's slug or id.
 *
 * @return  stdClass[]|null
 */
function get_spacefast_space_variables( string $space ): ?array {
	$result = API_Helper::make_spacefast_request( "spaces/$space/variables" );
	return is_array( $result ) ? $result : null;
}

/**
 * Creates or replaces one of a Space's variables.
 *
 * @param   string  $space  The Space's slug or id.
 * @param   string  $name   The variable's name.
 * @param   string  $value  The value.
 * @param   boolean $secret Whether the value is write-only once set.
 *
 * @return  stdClass|null
 */
function set_spacefast_space_variable( string $space, string $name, string $value, bool $secret = false ): ?stdClass {
	$result = API_Helper::make_spacefast_request(
		"spaces/$space/variables/$name",
		'PUT',
		array(
			'value'  => $value,
			'secret' => $secret,
		)
	);
	return $result instanceof stdClass ? $result : null;
}

/**
 * Connects a Space to a GitHub repository its team can read and, unless asked not to, starts a build of
 * the production branch.
 *
 * @param   string  $space          The Space's slug or id.
 * @param   string  $repository     The repository, as `owner/name`.
 * @param   string  $branch         The production branch, which is also the default branch.
 * @param   string  $root_directory The folder of the repository the Space builds from; empty for its root.
 * @param   boolean $previews       Whether pull requests get preview builds.
 * @param   boolean $build          Whether to start a build once connected.
 *
 * @return  stdClass|null
 */
function connect_spacefast_space_repository( string $space, string $repository, string $branch, string $root_directory = '', bool $previews = false, bool $build = true ): ?stdClass {
	$result = API_Helper::make_spacefast_request(
		"spaces/$space/repository",
		'PUT',
		array(
			'repository'     => $repository,
			'branch'         => $branch,
			'root_directory' => $root_directory,
			'previews'       => $previews,
			'build'          => $build,
		)
	);
	return $result instanceof stdClass ? $result : null;
}
