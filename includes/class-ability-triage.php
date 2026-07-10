<?php
/**
 * LH_GHP_Ability_Triage
 *
 * MCP abilities for triaging issues on repos Peter does not own — GitHub is
 * canonical for these, not disk:
 *   - {namespace}/list-issues           Search/list issues (check for duplicates before filing).
 *   - {namespace}/create-issue-comment  Comment on an existing issue or PR.
 *   - {namespace}/create-issue          File a new issue.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LH_GHP_Ability_Triage {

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

		wp_register_ability( "{$ns}/list-issues", [
			'category'    => $ns,
			'label'       => __( 'List/Search GitHub Issues', $td ),
			'description' => __( 'Lists or searches issues on a repository. Use the query parameter to search title/body — always check for duplicates before filing a new issue.', $td ),
			'input_schema' => [
				'type'       => 'object',
				'properties' => [
					'owner'    => [ 'type' => 'string', 'description' => 'GitHub user or organisation that owns the repository.' ],
					'repo'     => [ 'type' => 'string', 'description' => 'Repository name.' ],
					'query'    => [ 'type' => 'string', 'description' => 'Optional free-text search against title/body. Omit to just list recent issues.' ],
					'state'    => [ 'type' => 'string', 'enum' => [ 'open', 'closed', 'all' ], 'description' => 'Defaults to "open".' ],
					'per_page' => [ 'type' => 'integer', 'description' => 'Max results, 1-50. Defaults to 20.' ],
				],
				'required' => [ 'owner', 'repo' ],
			],
			'permission_callback' => fn() => current_user_can( 'install_plugins' ),
			'execute_callback'    => [ $this, 'list_issues' ],
			'meta'                => [ 'mcp' => [ 'public' => true ] ],
		] );

		wp_register_ability( "{$ns}/create-issue-comment", [
			'category'    => $ns,
			'label'       => __( 'Comment on a GitHub Issue or PR', $td ),
			'description' => __( 'Posts a comment on an existing issue or pull request.', $td ),
			'input_schema' => [
				'type'       => 'object',
				'properties' => [
					'owner'  => [ 'type' => 'string', 'description' => 'GitHub user or organisation that owns the repository.' ],
					'repo'   => [ 'type' => 'string', 'description' => 'Repository name.' ],
					'number' => [ 'type' => 'integer', 'description' => 'Issue or pull request number.' ],
					'body'   => [ 'type' => 'string', 'description' => 'Comment body (Markdown supported).' ],
				],
				'required' => [ 'owner', 'repo', 'number', 'body' ],
			],
			'permission_callback' => fn() => current_user_can( 'install_plugins' ),
			'execute_callback'    => [ $this, 'create_issue_comment' ],
			'meta'                => [ 'mcp' => [ 'public' => true ] ],
		] );

		wp_register_ability( "{$ns}/create-issue", [
			'category'    => $ns,
			'label'       => __( 'File a New GitHub Issue', $td ),
			'description' => __( 'Files a new issue on a repository. Check list-issues for duplicates first.', $td ),
			'input_schema' => [
				'type'       => 'object',
				'properties' => [
					'owner'  => [ 'type' => 'string', 'description' => 'GitHub user or organisation that owns the repository.' ],
					'repo'   => [ 'type' => 'string', 'description' => 'Repository name.' ],
					'title'  => [ 'type' => 'string', 'description' => 'Issue title.' ],
					'body'   => [ 'type' => 'string', 'description' => 'Issue body (Markdown supported).' ],
					'labels' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'description' => 'Optional label names. Only applied if the labels already exist on the repo.' ],
				],
				'required' => [ 'owner', 'repo', 'title', 'body' ],
			],
			'permission_callback' => fn() => current_user_can( 'install_plugins' ),
			'execute_callback'    => [ $this, 'create_issue' ],
			'meta'                => [ 'mcp' => [ 'public' => true ] ],
		] );
	}

	// -------------------------------------------------------------------------
	// Ability: list-issues
	// -------------------------------------------------------------------------

	public function list_issues( array $params ): array {
		$owner    = sanitize_text_field( $params['owner'] ?? '' );
		$repo     = sanitize_text_field( $params['repo']  ?? '' );
		$query    = sanitize_text_field( $params['query'] ?? '' );
		$state    = in_array( $params['state'] ?? 'open', [ 'open', 'closed', 'all' ], true ) ? $params['state'] : 'open';
		$per_page = max( 1, min( 50, (int) ( $params['per_page'] ?? 20 ) ) );

		if ( ! $owner || ! $repo ) {
			return [ 'success' => false, 'message' => 'Missing required parameter(s): owner, repo.' ];
		}

		$api = LH_GHP_Github_Api::get_instance();

		if ( '' !== $query ) {
			$q     = "repo:{$owner}/{$repo} is:issue {$query}" . ( 'all' !== $state ? " state:{$state}" : '' );
			$result = $api->request( 'GET', 'search/issues', [
				'query' => [ 'q' => $q, 'per_page' => $per_page ],
			] );
			$items = $result['success'] ? ( $result['body']['items'] ?? [] ) : [];
		} else {
			$result = $api->request( 'GET', "repos/{$owner}/{$repo}/issues", [
				'query' => [ 'state' => $state, 'per_page' => $per_page ],
			] );
			$items = $result['success'] ? ( $result['body'] ?? [] ) : [];
		}

		if ( ! $result['success'] ) {
			return [ 'success' => false, 'message' => $result['message'] ];
		}

		$issues = [];
		foreach ( $items as $item ) {
			if ( isset( $item['pull_request'] ) && '' === $query ) {
				continue; // the plain issues endpoint also returns PRs; skip them unless explicitly searched
			}
			$issues[] = [
				'number'     => $item['number']      ?? 0,
				'title'      => $item['title']       ?? '',
				'state'      => $item['state']       ?? '',
				'url'        => $item['html_url']    ?? '',
				'comments'   => $item['comments']    ?? 0,
				'created_at' => $item['created_at']  ?? '',
				'updated_at' => $item['updated_at']  ?? '',
				'is_pr'      => isset( $item['pull_request'] ),
			];
		}

		return [ 'success' => true, 'count' => count( $issues ), 'issues' => $issues ];
	}

	// -------------------------------------------------------------------------
	// Ability: create-issue-comment
	// -------------------------------------------------------------------------

	public function create_issue_comment( array $params ): array {
		$owner  = sanitize_text_field( $params['owner'] ?? '' );
		$repo   = sanitize_text_field( $params['repo']  ?? '' );
		$number = (int) ( $params['number'] ?? 0 );
		$body   = (string) ( $params['body'] ?? '' );

		if ( ! $owner || ! $repo || ! $number || '' === trim( $body ) ) {
			return [ 'success' => false, 'message' => 'Missing required parameter(s): owner, repo, number, body.' ];
		}

		$result = LH_GHP_Github_Api::get_instance()->request(
			'POST',
			"repos/{$owner}/{$repo}/issues/{$number}/comments",
			[ 'body' => [ 'body' => $body ] ]
		);

		if ( ! $result['success'] ) {
			return [ 'success' => false, 'message' => $result['message'] ];
		}

		return [
			'success'    => true,
			'comment_id' => $result['body']['id']       ?? 0,
			'url'        => $result['body']['html_url'] ?? '',
		];
	}

	// -------------------------------------------------------------------------
	// Ability: create-issue
	// -------------------------------------------------------------------------

	public function create_issue( array $params ): array {
		$owner  = sanitize_text_field( $params['owner'] ?? '' );
		$repo   = sanitize_text_field( $params['repo']  ?? '' );
		$title  = sanitize_text_field( $params['title'] ?? '' );
		$body   = (string) ( $params['body'] ?? '' );
		$labels = is_array( $params['labels'] ?? null ) ? array_map( 'sanitize_text_field', $params['labels'] ) : [];

		if ( ! $owner || ! $repo || '' === trim( $title ) || '' === trim( $body ) ) {
			return [ 'success' => false, 'message' => 'Missing required parameter(s): owner, repo, title, body.' ];
		}

		$payload = [ 'title' => $title, 'body' => $body ];
		if ( ! empty( $labels ) ) {
			$payload['labels'] = $labels;
		}

		$result = LH_GHP_Github_Api::get_instance()->request(
			'POST',
			"repos/{$owner}/{$repo}/issues",
			[ 'body' => $payload ]
		);

		if ( ! $result['success'] ) {
			return [ 'success' => false, 'message' => $result['message'] ];
		}

		return [
			'success' => true,
			'number'  => $result['body']['number']   ?? 0,
			'url'     => $result['body']['html_url'] ?? '',
		];
	}
}
