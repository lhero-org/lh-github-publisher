<?php
/**
 * LH_GHP_Ability_Fork
 *
 * MCP ability: {namespace}/fork-repo
 *
 * Idempotent fork of an upstream repo to Peter's account (or a specified
 * org). GitHub's fork endpoint is itself idempotent — calling it again on
 * an existing fork just returns that fork rather than erroring — but fork
 * creation is asynchronous, so a fresh fork may return before the repo is
 * fully ready to branch from.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LH_GHP_Ability_Fork {

	use LH_GHP_Identity;

	private static ?self $instance = null;

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function register_abilities(): void {
		$ns = self::return_plugin_namespace();
		$td = self::return_plugin_text_domain();

		wp_register_ability( "{$ns}/fork-repo", [
			'category'    => $ns,
			'label'       => __( 'Fork an Upstream Repo', $td ),
			'description' => __( 'Idempotently forks an upstream repo to Peter\'s GitHub account (or the given org). No-op if the fork already exists. Fork creation is async on GitHub\'s side — a brand-new fork may need a few seconds before it can be branched from.', $td ),
			'input_schema' => [
				'type'       => 'object',
				'properties' => [
					'owner'         => [ 'type' => 'string', 'description' => 'GitHub user or organisation that owns the upstream repository.' ],
					'repo'          => [ 'type' => 'string', 'description' => 'Repository name to fork.' ],
					'fork_into_org' => [ 'type' => 'string', 'description' => 'Optional org to fork into. Defaults to the authenticated user\'s own account.' ],
				],
				'required' => [ 'owner', 'repo' ],
			],
			'permission_callback' => fn() => current_user_can( 'install_plugins' ),
			'execute_callback'    => [ $this, 'fork_repo' ],
			'meta'                => [ 'mcp' => [ 'public' => true ] ],
		] );
	}

	/**
	 * @return array{ success: bool, fork_owner?: string, full_name?: string, url?: string, newly_created?: bool, pending?: bool, message?: string }
	 */
	public function fork_repo( array $params ): array {
		$owner        = sanitize_text_field( $params['owner'] ?? '' );
		$repo         = sanitize_text_field( $params['repo']  ?? '' );
		$fork_into    = sanitize_text_field( $params['fork_into_org'] ?? '' );

		if ( ! $owner || ! $repo ) {
			return [ 'success' => false, 'message' => 'Missing required parameter(s): owner, repo.' ];
		}

		$api         = LH_GHP_Github_Api::get_instance();
		$fork_owner  = $fork_into ?: $api->get_authenticated_login();

		if ( ! $fork_owner ) {
			return [ 'success' => false, 'message' => 'Could not determine the authenticated GitHub user — check the stored PAT.' ];
		}

		// Idempotency check: does the fork already exist and point at this upstream?
		$existing = $api->request( 'GET', "repos/{$fork_owner}/{$repo}" );
		if ( $existing['success'] ) {
			$parent = $existing['body']['parent']['full_name'] ?? '';
			if ( strtolower( $parent ) === strtolower( "{$owner}/{$repo}" ) ) {
				return [
					'success'       => true,
					'fork_owner'    => $fork_owner,
					'full_name'     => $existing['body']['full_name']    ?? "{$fork_owner}/{$repo}",
					'url'           => $existing['body']['html_url']    ?? "https://github.com/{$fork_owner}/{$repo}",
					'default_branch'=> $existing['body']['default_branch'] ?? 'main',
					'newly_created' => false,
					'pending'       => false,
				];
			}
			// A repo with this name exists but isn't a fork of the requested upstream — don't clobber it.
			return [
				'success' => false,
				'message' => "A repository named {$fork_owner}/{$repo} already exists and is not a fork of {$owner}/{$repo}. Refusing to proceed.",
			];
		}

		$body = [];
		if ( $fork_into ) {
			$body['organization'] = $fork_into;
		}

		$create = $api->request( 'POST', "repos/{$owner}/{$repo}/forks", [ 'body' => $body ] );

		if ( ! $create['success'] ) {
			return [ 'success' => false, 'message' => $create['message'] ];
		}

		return [
			'success'        => true,
			'fork_owner'     => $fork_owner,
			'full_name'      => $create['body']['full_name']      ?? "{$fork_owner}/{$repo}",
			'url'            => $create['body']['html_url']       ?? "https://github.com/{$fork_owner}/{$repo}",
			'default_branch' => $create['body']['default_branch'] ?? 'main',
			'newly_created'  => true,
			'pending'        => ( 202 === $create['code'] ),
			'message'        => ( 202 === $create['code'] )
				? 'Fork accepted and being created asynchronously. If a subsequent branch/commit call fails with a 404, wait a few seconds and retry.'
				: '',
		];
	}
}
