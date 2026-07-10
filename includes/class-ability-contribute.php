<?php
/**
 * LH_GHP_Ability_Contribute
 *
 * MCP abilities for proposing and landing fixes on repos Peter does not own.
 * Mirrors the lh-mcp-code-changes propose/apply shape, but targets a branch
 * on Peter's fork via the GitHub API instead of local disk:
 *
 *   - {namespace}/propose-upstream-change  Read target file(s) from the fork
 *                                           branch, accept proposed contents,
 *                                           generate a diff for review.
 *   - {namespace}/apply-upstream-change    Commit the approved change to the
 *                                           fork branch. Requires explicit
 *                                           confirmation every time.
 *   - {namespace}/create-pull-request      Open a PR from the fork branch
 *                                           against the upstream repo/branch.
 *                                           Also requires explicit confirmation.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LH_GHP_Ability_Contribute {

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

		wp_register_ability( "{$ns}/propose-upstream-change", [
			'category'    => $ns,
			'label'       => __( 'Propose an Upstream Change', $td ),
			'description' => __( 'Ensures a fork exists, creates (or reuses) a branch on it, reads the current contents of the target file(s), and stores a diff against the proposed contents for review. Nothing is committed yet — call apply-upstream-change with the returned proposal_id to commit.', $td ),
			'input_schema' => [
				'type'       => 'object',
				'properties' => [
					'owner'         => [ 'type' => 'string', 'description' => 'GitHub user or organisation that owns the upstream repository.' ],
					'repo'          => [ 'type' => 'string', 'description' => 'Repository name.' ],
					'base_branch'   => [ 'type' => 'string', 'description' => 'Branch to base the new branch on. Defaults to the repo\'s default branch.' ],
					'branch_name'   => [ 'type' => 'string', 'description' => 'Name for the new/existing branch on the fork, e.g. "fix/182-static-trait-deprecation". Auto-generated from the instruction if omitted.' ],
					'fork_into_org' => [ 'type' => 'string', 'description' => 'Optional org to fork into. Defaults to the authenticated user\'s own account.' ],
					'files' => [
						'type'        => 'array',
						'description' => 'Target files with their full proposed new contents.',
						'items'       => [
							'type'       => 'object',
							'properties' => [
								'path'    => [ 'type' => 'string', 'description' => 'File path within the repo.' ],
								'content' => [ 'type' => 'string', 'description' => 'Full proposed new file contents (not a patch).' ],
							],
							'required' => [ 'path', 'content' ],
						],
					],
					'instruction'     => [ 'type' => 'string', 'description' => 'Required. What this change does and why — used as context and to derive defaults.' ],
					'commit_message'  => [ 'type' => 'string', 'description' => 'Optional. Defaults to a message derived from the instruction.' ],
				],
				'required' => [ 'owner', 'repo', 'files', 'instruction' ],
			],
			'permission_callback' => fn() => current_user_can( 'install_plugins' ),
			'execute_callback'    => [ $this, 'propose_upstream_change' ],
			'meta'                => [ 'mcp' => [ 'public' => true ] ],
		] );

		wp_register_ability( "{$ns}/apply-upstream-change", [
			'category'    => $ns,
			'label'       => __( 'Apply an Upstream Change', $td ),
			'description' => __( 'Commits an approved proposal to its fork branch. Requires explicit confirmation every time — always show the diff and get Peter\'s go-ahead before calling this with confirmed:true.', $td ),
			'input_schema' => [
				'type'       => 'object',
				'properties' => [
					'proposal_id' => [ 'type' => 'string', 'description' => 'Proposal ID returned by propose-upstream-change.' ],
					'confirmed'   => [ 'type' => 'boolean', 'description' => 'Must be true. Confirms Peter has reviewed the diff and approves committing it.' ],
				],
				'required' => [ 'proposal_id', 'confirmed' ],
			],
			'permission_callback' => fn() => current_user_can( 'install_plugins' ),
			'execute_callback'    => [ $this, 'apply_upstream_change' ],
			'meta'                => [ 'mcp' => [ 'public' => true ] ],
		] );

		wp_register_ability( "{$ns}/create-pull-request", [
			'category'    => $ns,
			'label'       => __( 'Open a Pull Request', $td ),
			'description' => __( 'Opens a PR from an applied proposal\'s fork branch against the upstream repo. Requires the proposal to be applied first, and requires explicit confirmation every time.', $td ),
			'input_schema' => [
				'type'       => 'object',
				'properties' => [
					'proposal_id' => [ 'type' => 'string', 'description' => 'Proposal ID, already applied via apply-upstream-change.' ],
					'title'       => [ 'type' => 'string', 'description' => 'Pull request title.' ],
					'body'        => [ 'type' => 'string', 'description' => 'Pull request description (Markdown supported). Should reference any related issue, e.g. "Fixes #182".' ],
					'confirmed'   => [ 'type' => 'boolean', 'description' => 'Must be true. Confirms Peter approves opening this PR publicly against upstream.' ],
				],
				'required' => [ 'proposal_id', 'title', 'confirmed' ],
			],
			'permission_callback' => fn() => current_user_can( 'install_plugins' ),
			'execute_callback'    => [ $this, 'create_pull_request' ],
			'meta'                => [ 'mcp' => [ 'public' => true ] ],
		] );
	}

	// -------------------------------------------------------------------------
	// Ability: propose-upstream-change
	// -------------------------------------------------------------------------

	public function propose_upstream_change( array $params ): array {
		$owner       = sanitize_text_field( $params['owner'] ?? '' );
		$repo        = sanitize_text_field( $params['repo']  ?? '' );
		$instruction = (string) ( $params['instruction'] ?? '' );
		$files       = is_array( $params['files'] ?? null ) ? $params['files'] : [];
		$fork_into   = sanitize_text_field( $params['fork_into_org'] ?? '' );

		if ( ! $owner || ! $repo || '' === trim( $instruction ) || empty( $files ) ) {
			return [ 'success' => false, 'message' => 'Missing required parameter(s): owner, repo, files, instruction.' ];
		}

		foreach ( $files as $file ) {
			if ( empty( $file['path'] ) || ! isset( $file['content'] ) ) {
				return [ 'success' => false, 'message' => 'Every entry in files needs a path and content.' ];
			}
		}

		$api = LH_GHP_Github_Api::get_instance();

		// 1. Ensure the fork exists (idempotent).
		$fork = LH_GHP_Ability_Fork::get_instance()->fork_repo( [
			'owner'         => $owner,
			'repo'          => $repo,
			'fork_into_org' => $fork_into,
		] );

		if ( ! $fork['success'] ) {
			return [ 'success' => false, 'message' => 'Fork step failed: ' . $fork['message'] ];
		}

		$fork_owner = $fork['fork_owner'];

		// 2. Resolve base branch.
		$base_branch = sanitize_text_field( $params['base_branch'] ?? '' ) ?: ( $fork['default_branch'] ?? 'main' );

		$base_ref = $api->request( 'GET', "repos/{$fork_owner}/{$repo}/git/ref/heads/{$base_branch}" );
		if ( ! $base_ref['success'] ) {
			$hint = ! empty( $fork['pending'] )
				? ' The fork was just created and may still be initialising — wait a few seconds and retry.'
				: '';
			return [ 'success' => false, 'message' => "Could not resolve base branch '{$base_branch}' on {$fork_owner}/{$repo}: {$base_ref['message']}.{$hint}" ];
		}
		$base_sha = $base_ref['body']['object']['sha'] ?? '';

		// 3. Resolve/create the working branch.
		$branch_name = sanitize_text_field( $params['branch_name'] ?? '' ) ?: $this->generate_branch_name( $instruction );
		$branch_name = $this->sanitize_ref( $branch_name );

		$existing_branch = $api->request( 'GET', "repos/{$fork_owner}/{$repo}/git/ref/heads/{$branch_name}" );
		if ( ! $existing_branch['success'] ) {
			$create_ref = $api->request( 'POST', "repos/{$fork_owner}/{$repo}/git/refs", [
				'body' => [ 'ref' => "refs/heads/{$branch_name}", 'sha' => $base_sha ],
			] );
			if ( ! $create_ref['success'] ) {
				return [ 'success' => false, 'message' => "Could not create branch '{$branch_name}': {$create_ref['message']}." ];
			}
		}

		// 4. Read current contents of each target file on the branch, build diffs.
		$file_records = [];
		$diffs        = [];

		foreach ( $files as $file ) {
			$path         = sanitize_text_field( $file['path'] );
			$new_content  = (string) $file['content'];

			$current = $api->request( 'GET', "repos/{$fork_owner}/{$repo}/contents/{$path}", [
				'query' => [ 'ref' => $branch_name ],
			] );

			$old_content = '';
			$old_sha     = '';
			if ( $current['success'] && isset( $current['body']['content'] ) ) {
				$old_content = LH_GHP_Github_Api::decode_contents( $current['body']['content'] );
				$old_sha     = $current['body']['sha'] ?? '';
			} elseif ( $current['success'] === false && 404 !== $current['code'] ) {
				return [ 'success' => false, 'message' => "Could not read current contents of {$path}: {$current['message']}." ];
			}
			// 404 is fine — it just means this is a new file.

			$diff = LH_GHP_Diff::unified( $old_content, $new_content, $path );

			$file_records[] = [
				'path'         => $path,
				'old_content'  => $old_content,
				'new_content'  => $new_content,
				'old_sha'      => $old_sha,
				'is_new_file'  => ( '' === $old_sha ),
			];
			$diffs[ $path ] = $diff;
		}

		$commit_message = (string) ( $params['commit_message'] ?? '' ) ?: wp_trim_words( $instruction, 12, '' );

		$proposal = [
			'owner'          => $owner,
			'repo'           => $repo,
			'fork_owner'     => $fork_owner,
			'base_branch'    => $base_branch,
			'branch_name'    => $branch_name,
			'files'          => $file_records,
			'instruction'    => $instruction,
			'commit_message' => $commit_message,
			'status'         => 'pending',
			'created_at'     => current_time( 'mysql', true ),
		];

		$proposal_id = LH_GHP_Proposal_Store::get_instance()->save( $proposal );

		return [
			'success'      => true,
			'proposal_id'  => $proposal_id,
			'fork_owner'   => $fork_owner,
			'branch_name'  => $branch_name,
			'base_branch'  => $base_branch,
			'branch_url'   => "https://github.com/{$fork_owner}/{$repo}/tree/{$branch_name}",
			'diffs'        => $diffs,
			'message'      => 'Proposal stored. Review the diff with Peter, then call apply-upstream-change with confirmed:true to commit.',
		];
	}

	// -------------------------------------------------------------------------
	// Ability: apply-upstream-change
	// -------------------------------------------------------------------------

	public function apply_upstream_change( array $params ): array {
		$proposal_id = sanitize_text_field( $params['proposal_id'] ?? '' );
		$confirmed   = true === ( $params['confirmed'] ?? false );

		if ( ! $proposal_id ) {
			return [ 'success' => false, 'message' => 'Missing required parameter: proposal_id.' ];
		}
		if ( ! $confirmed ) {
			return [ 'success' => false, 'message' => 'Not applied — confirmed must be true. Show the diff to Peter and get explicit approval before retrying with confirmed:true.' ];
		}

		$store    = LH_GHP_Proposal_Store::get_instance();
		$proposal = $store->get( $proposal_id );

		if ( ! $proposal ) {
			return [ 'success' => false, 'message' => "No proposal found with id {$proposal_id}." ];
		}
		if ( 'pending' !== ( $proposal['status'] ?? '' ) ) {
			return [ 'success' => false, 'message' => "Proposal {$proposal_id} is not pending (status: {$proposal['status']}). Create a new proposal instead of reapplying." ];
		}

		$api    = LH_GHP_Github_Api::get_instance();
		$owner  = $proposal['fork_owner'];
		$repo   = $proposal['repo'];
		$branch = $proposal['branch_name'];

		$results = [];
		$all_ok  = true;

		foreach ( $proposal['files'] as $file ) {
			$body = [
				'message' => $proposal['commit_message'],
				'content' => base64_encode( $file['new_content'] ),
				'branch'  => $branch,
			];
			if ( ! $file['is_new_file'] && $file['old_sha'] ) {
				$body['sha'] = $file['old_sha'];
			}

			$commit = $api->request( 'PUT', "repos/{$owner}/{$repo}/contents/{$file['path']}", [ 'body' => $body ] );

			if ( $commit['success'] ) {
				$results[] = [
					'path'    => $file['path'],
					'success' => true,
					'sha'     => $commit['body']['commit']['sha'] ?? '',
					'url'     => $commit['body']['commit']['html_url'] ?? '',
				];
			} else {
				$all_ok    = false;
				$results[] = [ 'path' => $file['path'], 'success' => false, 'message' => $commit['message'] ];
			}
		}

		$store->update( $proposal_id, [
			'status'     => $all_ok ? 'applied' : 'apply_failed',
			'applied_at' => current_time( 'mysql', true ),
			'results'    => $results,
		] );

		return [
			'success'     => $all_ok,
			'proposal_id' => $proposal_id,
			'branch_url'  => "https://github.com/{$owner}/{$repo}/tree/{$branch}",
			'results'     => $results,
			'message'     => $all_ok
				? 'Committed to the fork branch. Nothing has merged — open a PR when ready via create-pull-request.'
				: 'One or more files failed to commit — see results for details.',
		];
	}

	// -------------------------------------------------------------------------
	// Ability: create-pull-request
	// -------------------------------------------------------------------------

	public function create_pull_request( array $params ): array {
		$proposal_id = sanitize_text_field( $params['proposal_id'] ?? '' );
		$title       = sanitize_text_field( $params['title'] ?? '' );
		$body        = (string) ( $params['body'] ?? '' );
		$confirmed   = true === ( $params['confirmed'] ?? false );

		if ( ! $proposal_id || '' === trim( $title ) ) {
			return [ 'success' => false, 'message' => 'Missing required parameter(s): proposal_id, title.' ];
		}
		if ( ! $confirmed ) {
			return [ 'success' => false, 'message' => 'Not opened — confirmed must be true. This opens a publicly visible PR against upstream; confirm with Peter first.' ];
		}

		$store    = LH_GHP_Proposal_Store::get_instance();
		$proposal = $store->get( $proposal_id );

		if ( ! $proposal ) {
			return [ 'success' => false, 'message' => "No proposal found with id {$proposal_id}." ];
		}
		if ( 'applied' !== ( $proposal['status'] ?? '' ) ) {
			return [ 'success' => false, 'message' => "Proposal {$proposal_id} has not been applied yet (status: {$proposal['status']}). Call apply-upstream-change first." ];
		}

		$result = LH_GHP_Github_Api::get_instance()->request(
			'POST',
			"repos/{$proposal['owner']}/{$proposal['repo']}/pulls",
			[
				'body' => [
					'title' => $title,
					'body'  => $body,
					'head'  => "{$proposal['fork_owner']}:{$proposal['branch_name']}",
					'base'  => $proposal['base_branch'],
				],
			]
		);

		if ( ! $result['success'] ) {
			return [ 'success' => false, 'message' => $result['message'] ];
		}

		$store->update( $proposal_id, [
			'status'    => 'pr_opened',
			'pr_number' => $result['body']['number']   ?? 0,
			'pr_url'    => $result['body']['html_url'] ?? '',
		] );

		return [
			'success'   => true,
			'pr_number' => $result['body']['number']   ?? 0,
			'url'       => $result['body']['html_url'] ?? '',
		];
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	private function generate_branch_name( string $instruction ): string {
		$slug = sanitize_title( wp_trim_words( $instruction, 6, '' ) );
		$slug = $slug ?: 'change';
		return 'lh-ghp/' . $slug . '-' . substr( wp_generate_uuid4(), 0, 6 );
	}

	/**
	 * Keep only characters valid in a git ref, collapse repeats.
	 */
	private function sanitize_ref( string $ref ): string {
		$ref = preg_replace( '/[^A-Za-z0-9\-_\/\.]+/', '-', $ref );
		$ref = preg_replace( '/-{2,}/', '-', $ref );
		return trim( $ref, '-/' ) ?: 'lh-ghp/change';
	}
}
