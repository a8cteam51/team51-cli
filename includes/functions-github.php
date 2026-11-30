<?php

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

const GITHUB_ACCESS_TIMEOUT = 'git did not answer within 60 seconds.';

// region API

/**
 * Gets a list of all GitHub repositories.
 *
 * @param   array $params An array of parameters to filter the results by.
 *
 * @return  stdClass[]|null
 */
function get_github_repositories( array $params = array() ): ?array {
	$endpoint = 'repositories';
	if ( ! empty( $params ) ) {
		$endpoint .= '?' . http_build_query( $params );
	}

	return API_Helper::make_github_request( $endpoint )?->records;
}

/**
 * Returns a given GitHub repository by name.
 *
 * @param   string $repository The name of the repository to retrieve.
 *
 * @return  stdClass|null
 */
function get_github_repository( string $repository ): ?stdClass {
	return API_Helper::make_github_request( "repositories/$repository" );
}

/**
 * Sets the topics for a given GitHub repository.
 *
 * @param   string   $repository The name of the repository to set the topics for.
 * @param   string[] $topics     The topics to set for the repository.
 *
 * @return  string[]|null
 */
function set_github_repository_topics( string $repository, array $topics ): ?array {
	return API_Helper::make_github_request( "repositories/$repository/topics", 'PUT', array( 'topics' => $topics ) )?->records;
}

/**
 * Creates a new GitHub repository.
 *
 * @param   string      $name              The name of the repository to create.
 * @param   string|null $type              The type of repository to create; OpsOasis generates it from that type's template. Null or `empty` creates an empty repository.
 * @param   string|null $homepage          A URL with more information about the repository.
 * @param   string|null $description       A short, human-friendly description for this project.
 * @param   array|null  $custom_properties The custom properties to set for the repository. Must be an array of key-value pairs and match the properties defined on GitHub.
 *
 * @return  stdClass|null
 */
function create_github_repository( string $name, ?string $type = null, ?string $homepage = null, ?string $description = null, ?array $custom_properties = null ): ?stdClass {
	return API_Helper::make_github_request(
		'repositories',
		'POST',
		array_filter(
			array(
				'name'              => $name,
				'description'       => $description,
				'homepage'          => $homepage,
				'type'              => 'empty' === $type ? null : $type,
				'custom_properties' => $custom_properties,
			)
		)
	);
}

/**
 * Returns a list of branches for a given GitHub repository.
 *
 * @param   string $repository The name of the repository to retrieve the branches for.
 *
 * @return  stdClass[]|null
 */
function get_github_repository_branches( string $repository ): ?array {
	return API_Helper::make_github_request( "repositories/$repository/branches" )?->records;
}

/**
 * Creates a new branch in a given GitHub repository.
 *
 * @param   string $repository The name of the repository to create the branch in.
 * @param   string $name       The name of the branch to create.
 * @param   string $source     The name of the branch to create the new branch from.
 *
 * @return  stdClass|null
 */
function create_github_repository_branch( string $repository, string $name, string $source ): ?stdClass {
	return API_Helper::make_github_request(
		"repositories/$repository/branches",
		'POST',
		array(
			'name'   => $name,
			'source' => $source,
		)
	);
}

/**
 * Creates a new webhook for a given GitHub repository.
 *
 * @param   string  $repository The name of the repository to create the webhook for.
 * @param   array   $config     The configuration of the webhook.
 * @param   array   $events     The events the webhook should trigger for.
 * @param   boolean $active     Whether the webhook is active.
 *
 * @return  stdClass|null
 */
function create_github_repository_webhook( string $repository, array $config, array $events, bool $active = true ): ?stdClass {
	return API_Helper::make_github_request(
		"repositories/$repository/webhooks",
		'POST',
		array(
			'config' => $config,
			'events' => $events,
			'active' => $active,
		)
	);
}

/**
 * Lists all secrets available in a repository without revealing their encrypted values.
 *
 * @param   string $repository The name of the repository. The name is not case-sensitive.
 *
 * @return  object[]|null
 */
function get_github_repository_secrets( string $repository ): ?array {
	return API_Helper::make_github_request( "repositories/$repository/secrets" )?->records;
}

// endregion

// region CONSOLE

/**
 * Grabs a value from the console input and validates it as a valid identifier for a GitHub repository.
 *
 * @param   InputInterface $input         The console input.
 * @param   callable|null  $no_input_func The function to call if no input is given.
 * @param   string         $name          The name of the value to grab.
 *
 * @return  stdClass
 */
function get_github_repository_input( InputInterface $input, ?callable $no_input_func = null, string $name = 'repository' ): stdClass {
	$repository = maybe_get_github_repository_input( $input, $no_input_func, $name );
	if ( is_null( $repository ) ) {
		throw new InvalidArgumentException( 'Invalid GitHub repository.' );
	}

	return $repository;
}

/**
 * Grabs a value from the console input and validates it as a valid identifier for a GitHub repository.
 * If the input is empty, returns null.
 *
 * @param   InputInterface $input         The console input.
 * @param   callable|null  $no_input_func The function to call if no input is given.
 * @param   string         $name          The name of the value to grab.
 *
 * @return  stdClass|null
 */
function maybe_get_github_repository_input( InputInterface $input, ?callable $no_input_func = null, string $name = 'repository' ): ?stdClass {
	$slug = maybe_get_string_input( $input, $name, $no_input_func );
	if ( is_null( $slug ) ) {
		return null;
	}

	$repository = get_github_repository( $slug );
	if ( is_null( $repository ) ) {
		throw new InvalidArgumentException( 'Invalid GitHub repository.' );
	}

	return $repository;
}

/**
 * Returns the names of all GitHub repositories, sorted for use as autocomplete values.
 *
 * Symfony's autocompleter accepts the first value that starts with the typed text when Enter is pressed,
 * so an exact name has to sort ahead of the longer names it prefixes (`julep-houston` before `julep-houston-2022`).
 *
 * @return  string[]
 */
function get_github_repository_autocomplete_values(): array {
	$names = array_column( get_github_repositories() ?? array(), 'name' );
	sort( $names, SORT_STRING );

	return $names;
}

// endregion

// region HELPERS

/**
 * Returns the URL the Pressable commands clone a GitHub repository from.
 *
 * @param   stdClass $repository The GitHub repository.
 *
 * @return  string
 */
function get_github_repository_git_url( stdClass $repository ): string {
	return (string) ( $repository->ssh_url ?? $repository->clone_url ?? "https://github.com/$repository->full_name.git" );
}

/**
 * Returns git's error when it cannot read a GitHub repository without asking for a passphrase or password, or null when it can.
 *
 * @param   string $git_url The repository's URL.
 *
 * @return  string|null The error output, or null on success.
 */
function probe_github_repository_access( string $git_url ): ?string {
	$ssh = (string) getenv( 'GIT_SSH_COMMAND' );
	if ( '' === $ssh ) {
		$configured = new Process( array( 'git', 'config', '--get', 'core.sshCommand' ), sys_get_temp_dir() );
		$configured->run();
		$ssh = trim( $configured->getOutput() );
	}

	// Git prefers GIT_SSH_COMMAND, then core.sshCommand, and only then GIT_SSH, a program that takes no options.
	$env = array( 'GIT_TERMINAL_PROMPT' => '0' );
	if ( '' !== $ssh || '' === (string) getenv( 'GIT_SSH' ) ) {
		$env['GIT_SSH_COMMAND'] = ( '' !== $ssh ? $ssh : 'ssh' ) . ' -o BatchMode=yes';
	}

	$process = new Process( array( 'git', 'ls-remote', $git_url, 'HEAD' ), sys_get_temp_dir(), $env, null, 60 );
	try {
		$process->run();
	} catch ( ProcessTimedOutException ) {
		return GITHUB_ACCESS_TIMEOUT;
	}
	if ( $process->isSuccessful() ) {
		return null;
	}

	return trim( $process->getErrorOutput() ) ?: "git exited with code {$process->getExitCode()}.";
}

/**
 * Returns the line of git's error output that says why it failed, passing over ssh's warnings.
 *
 * @param   string $error The error output.
 *
 * @return  string
 */
function summarize_github_access_error( string $error ): string {
	$lines = array_values( array_filter( array_map( 'trim', explode( "\n", $error ) ) ) );
	foreach ( $lines as $line ) {
		if ( 1 === preg_match( '/permission denied|host key verification failed|host key is known|^error:|^fatal:/i', $line ) ) {
			return $line;
		}
	}
	foreach ( $lines as $line ) {
		if ( ! str_starts_with( strtolower( $line ), 'warning:' ) ) {
			return $line;
		}
	}

	return $lines[0] ?? $error;
}

/**
 * Checks that git can read a GitHub repository before a command starts work that needs it, offering to load a locked SSH key into the agent.
 *
 * @param   stdClass        $repository The GitHub repository.
 * @param   Command         $command    The running command, whose question helper asks.
 * @param   InputInterface  $input      The input object.
 * @param   OutputInterface $output     The output object.
 *
 * @return  boolean
 */
function ensure_github_repository_readable( stdClass $repository, Command $command, InputInterface $input, OutputInterface $output ): bool {
	$git_url = get_github_repository_git_url( $repository );
	$error   = probe_github_repository_access( $git_url );
	if ( is_null( $error ) ) {
		return true;
	}

	$key_refused = static fn( string $error ): bool => 1 === preg_match( '/permission denied \(publickey/i', $error );
	if ( $key_refused( $error ) && $input->isInteractive() && Process::isTtySupported() ) {
		$output->writeln( "<comment>GitHub refused your SSH key for $repository->full_name, most likely because its passphrase is not loaded.</comment>" );
		$question = new ConfirmationQuestion( '<question>Load it now with `ssh-add`? You type the passphrase once, and git uses the key from then on. [Y/n]</question> ', true );
		if ( true === $command->getHelper( 'question' )->ask( $input, $output, $question ) ) {
			$add = new Process( array( 'ssh-add' ) );
			$add->setTty( true );
			$add->setTimeout( null );
			$add->run();

			$error = probe_github_repository_access( $git_url );
			if ( is_null( $error ) ) {
				return true;
			}
			if ( $add->isSuccessful() && $key_refused( $error ) ) {
				$output->writeln( '<comment>ssh-add loaded a key, but GitHub still refused it, so GitHub may know a different key.</comment>' );
			} elseif ( ! $add->isSuccessful() ) {
				$output->writeln( "<comment>ssh-add did not load a key (exit code {$add->getExitCode()}).</comment>" );
			}
		}
	}

	$reason = summarize_github_access_error( $error );
	$output->writeln(
		match ( true ) {
			$key_refused( $error ) => "<error>GitHub refused your SSH key for $repository->full_name: $reason</error>\n<error>Load the key GitHub knows with `ssh-add <key>`, such as `ssh-add ~/.ssh/id_ed25519` (on macOS, `--apple-use-keychain` keeps it loaded after a restart), then run the command again.</error>",
			1 === preg_match( '/host key verification failed|host key is known/i', $error ) => "<error>ssh does not know GitHub's host key yet: $reason</error>\n<error>Run `ssh -T git@github.com` once, accept the key if its fingerprint matches the one GitHub publishes, then run the command again.</error>",
			1 === preg_match( '/repository not found/i', $error ) => "<error>GitHub has no repository $repository->full_name that the account behind your SSH key can see: $reason</error>",
			GITHUB_ACCESS_TIMEOUT === $error => "<error>GitHub did not answer within 60 seconds when reading $repository->full_name. Check your network, then run the command again.</error>",
			default => "<error>git cannot read $repository->full_name from $git_url: $reason</error>",
		}
	);

	return false;
}

/**
 * Parses a GitHub repository URL into its components.
 *
 * @param   string $url The URL of the repository to parse.
 *
 * @return  stdClass|null
 */
function parse_github_remote_repository_url( string $url ): ?stdClass {
	$components = null;

	if ( str_starts_with( $url, 'git@github.com' ) && str_ends_with( $url, '.git' ) ) {
		$components = (object) array(
			'scheme' => 'ssh',
			'host'   => 'github.com',
			'path'   => explode( ':', $url )[1],
		);

		$components->user = explode( '/', $components->path )[0];
		$components->repo = explode( '/', $components->path )[1];
		$components->repo = substr( $components->repo, 0, -4 );
	} elseif ( str_starts_with( $url, 'https://github.com' ) && str_ends_with( $url, '.git' ) ) {
		$components = (object) parse_url( $url );
		if ( empty( $components->path ) ) {
			return null;
		}

		$components->user = explode( '/', $components->path )[1];
		$components->repo = explode( '/', $components->path )[2];
		$components->repo = substr( $components->repo, 0, -4 );
	}

	return $components;
}

/**
 * Returns the GitHub repository for a given DeployHQ project.
 *
 * @param   string $project The permalink of the project to get the GitHub repository for.
 *
 * @return  stdClass|null
 */
function get_github_repository_from_deployhq_project( string $project ): ?stdClass {
	$deployhq_project = get_deployhq_project( $project );
	if ( is_null( $deployhq_project ) ) {
		return null;
	}

	$gh_repo_url = parse_github_remote_repository_url( $deployhq_project->repository->url );
	if ( is_null( $gh_repo_url ) ) {
		return null;
	}

	return get_github_repository( $gh_repo_url->repo );
}

/**
 * Creates a new issue in a given GitHub repository.
 *
 * @param   string $repository The name of the repository to create the issue in.
 * @param   string $title      The title of the issue to create.
 * @param   string $issue_body The body of the issue to create.
 * @param   array  $labels     The labels to add to the issue.
 *
 * @return  stdClass|null
 */
function create_github_issue( string $repository, string $title, string $issue_body, array $labels = array() ): ?stdClass {
	$body = array(
		'repo'   => $repository,
		'title'  => $title,
		'body'   => $issue_body,
		'labels' => $labels,
	);

	return API_Helper::make_github_request(
		"repositories/{$repository}/issues",
		'POST',
		$body,
	);
}

/**
 * Creates a new sub-issue in a given GitHub repository.
 *
 * @param   string $repository The name of the repository to create the issue in.
 * @param   int    $issue_number      The number of the parent issue to create the sub-issue for.
 * @param   int    $sub_issue_id      The ID of the sub-issue to create.
 *
 * @return  stdClass|null
 */
function create_github_sub_issue( string $repository, int $issue_number, int $sub_issue_id ): ?stdClass {
	$body = array(
		'sub_issue_id' => $sub_issue_id,
	);

	return API_Helper::make_github_request(
		"repositories/{$repository}/issues/{$issue_number}/sub_issue",
		'POST',
		$body,
	);
}

/**
 * Returns a list of workflow runs for a given GitHub repository.
 *
 * @param   string $repository The name of the repository to get the workflow runs for.
 * @param   array  $params     The parameters to filter the results by.
 *
 * @return  stdClass[]|null
 *
 * @link    https://docs.github.com/en/rest/actions/workflow-runs#list-workflow-runs-for-a-repository
 */
function get_github_repository_workflow_runs( string $repository, array $params = array() ): ?array {
	$endpoint = "repositories/$repository/workflows/runs";
	if ( ! empty( $params ) ) {
		$endpoint .= '?' . http_build_query( $params );
	}

	return API_Helper::make_github_request( $endpoint )?->records;
}

/**
 * Waits for a workflow run to complete.
 *
 * @param   string          $repository    The name of the repository to wait for the workflow run in.
 * @param   string          $workflow_name The name of the workflow to wait for.
 * @param   OutputInterface $output        The output interface.
 *
 * @return  boolean
 */
function wait_for_github_repository_workflow_run_to_complete( string $repository, string $workflow_name, OutputInterface $output ): bool {
	$output->writeln( '<comment>Waiting for workflow run ' . $workflow_name . ' to complete it could take a few minutes...</comment>' );

	$progress_bar = new ProgressBar( $output );
	$progress_bar->start();

	$wait_time = 60 * 10; // 10 minutes

	for ( $try = 0; $try < $wait_time; $try++ ) {
		if ( 0 === $try % 10 ) {
			$runs = get_github_repository_workflow_runs( $repository, array( 'status' => 'completed' ) );
			foreach ( $runs as $run ) {
				if ( $workflow_name === $run->name ) {
					$output->writeln( '' );
					$output->writeln( '<fg=green;options=bold>Workflow run ' . $workflow_name . ' completed.</>' );
					return true;
				}
			}
		}

		$progress_bar->advance();
		sleep( 5 );
	}

	$progress_bar->finish();
	$output->writeln( '' ); // Empty line for UX purposes.

	return false;
}

// endregion
