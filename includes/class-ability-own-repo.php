<?php
/**
 * LH_GHP_Ability_Own_Repo
 *
 * MCP abilities for Peter's own plugin repos, where disk is canonical:
 *   - {namespace}/push-plugin        Push an installed plugin to GitHub.
 *   - {namespace}/get-file-contents  Fetch raw file contents from any GitHub repo.
 *
 * Ported from lh-github v2.0 (now lh-github-publisher) — behaviour unchanged.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LH_GHP_Ability_Own_Repo {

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

		wp_register_ability( "{$ns}/push-plugin", [
			'category'    => $ns,
			'label'       => __( 'Push Plugin to GitHub', $td ),
			'description' => __( 'Pushes an installed plugin to GitHub. Creates the repo if it does not exist. Disk is canonical — always force-pushes. Plugin must have a README.md.', $td ),
			'input_schema' => [
				'type'       => 'object',
				'properties' => [
					'slug' => [
						'type'        => 'string',
						'description' => 'The plugin folder slug, e.g. "lh-github-publisher". Must have a README.md.',
					],
				],
				'required' => [ 'slug' ],
			],
			'permission_callback' => fn() => current_user_can( 'install_plugins' ),
			'execute_callback'    => [ $this, 'push_plugin' ],
			'meta'                => [ 'mcp' => [ 'public' => true ] ],
		] );

		wp_register_ability( "{$ns}/get-file-contents", [
			'category'    => $ns,
			'label'       => __( 'Get File Contents from GitHub', $td ),
			'description' => __( 'Fetches the raw contents of a file from any GitHub repository using the stored PAT. Returns the decoded file as a string.', $td ),
			'input_schema' => [
				'type'       => 'object',
				'properties' => [
					'owner'  => [ 'type' => 'string', 'description' => 'GitHub user or organisation that owns the repository, e.g. "WordPress".' ],
					'repo'   => [ 'type' => 'string', 'description' => 'Repository name, e.g. "mcp-adapter".' ],
					'path'   => [ 'type' => 'string', 'description' => 'Path to the file within the repository, e.g. "includes/RequestRouter.php".' ],
					'branch' => [ 'type' => 'string', 'description' => 'Branch, tag, or commit SHA to read from. Defaults to the repo\'s default branch resolution of "main".' ],
				],
				'required' => [ 'owner', 'repo', 'path' ],
			],
			'permission_callback' => fn() => current_user_can( 'install_plugins' ),
			'execute_callback'    => [ $this, 'get_file_contents' ],
			'meta'                => [ 'mcp' => [ 'public' => true ] ],
		] );
	}

	// -------------------------------------------------------------------------
	// Ability: push-plugin
	// -------------------------------------------------------------------------

	/**
	 * @param  array $params { slug: string }
	 * @return array{ success: bool, message: string, repo_url?: string }
	 */
	public function push_plugin( array $params ): array {
		$slug = sanitize_text_field( $params['slug'] ?? '' );

		if ( ! $slug ) {
			return [ 'success' => false, 'message' => 'Missing slug parameter.' ];
		}

		$plugin_dir = WP_PLUGIN_DIR . '/' . $slug;
		if ( ! is_dir( $plugin_dir ) ) {
			return [ 'success' => false, 'message' => "Plugin directory not found: {$slug}" ];
		}

		if ( ! file_exists( $plugin_dir . '/README.md' ) && ! file_exists( $plugin_dir . '/readme.md' ) ) {
			return [ 'success' => false, 'message' => "Plugin {$slug} has no README.md — add one before pushing." ];
		}

		$settings = LH_GHP_Settings::get_instance();
		$own_repo = LH_GHP_Own_Repo::get_instance();
		$pat      = $settings->get_pat();
		$org      = $settings->get_org();

		if ( ! $pat || ! $org ) {
			return [ 'success' => false, 'message' => 'GitHub credentials not configured. Visit Network Admin → Settings → GitHub Publisher to set them up.' ];
		}

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$description   = '';
		$local_version = '';
		foreach ( get_plugins() as $file => $data ) {
			if ( dirname( $file ) === $slug ) {
				$description   = $data['Description'];
				$local_version = $data['Version'];
				break;
			}
		}

		$github_version = $own_repo->fetch_github_version_live( $slug, $org );
		if ( $github_version && $local_version && $github_version === $local_version ) {
			return [
				'success' => false,
				'message' => "v{$local_version} is already on GitHub — nothing to push. Increment the version before pushing.",
			];
		}

		$create_result = $own_repo->maybe_create_repo_public( $slug, $org, $description );
		if ( is_wp_error( $create_result ) ) {
			return [ 'success' => false, 'message' => 'Failed to create repo: ' . $create_result->get_error_message() ];
		}

		$git    = new LH_GHP_Git( $slug, $pat, $org );
		$result = $git->push( 'Push via ' . self::plugin_name() . ' MCP ability' );

		$own_repo->clear_github_version_cache( $slug );

		if ( ! $result['success'] ) {
			return [ 'success' => false, 'message' => $result['output'] ];
		}

		return [
			'success'  => true,
			'message'  => $result['output'],
			'repo_url' => "https://github.com/{$org}/{$slug}",
		];
	}

	// -------------------------------------------------------------------------
	// Ability: get-file-contents
	// -------------------------------------------------------------------------

	/**
	 * @param  array $params { owner: string, repo: string, path: string, branch?: string }
	 * @return array{ success: bool, contents?: string, sha?: string, size?: int, path?: string, message?: string }
	 */
	public function get_file_contents( array $params ): array {
		$owner  = sanitize_text_field( $params['owner']  ?? '' );
		$repo   = sanitize_text_field( $params['repo']   ?? '' );
		$path   = sanitize_text_field( $params['path']   ?? '' );
		$branch = sanitize_text_field( $params['branch'] ?? 'main' );

		if ( ! $owner || ! $repo || ! $path ) {
			return [ 'success' => false, 'message' => 'Missing required parameter(s): owner, repo, path.' ];
		}

		$result = LH_GHP_Github_Api::get_instance()->request(
			'GET',
			"repos/{$owner}/{$repo}/contents/{$path}",
			[ 'query' => [ 'ref' => $branch ] ]
		);

		if ( ! $result['success'] ) {
			if ( 404 === $result['code'] ) {
				return [ 'success' => false, 'message' => "File not found: {$owner}/{$repo}/{$path} on branch {$branch}." ];
			}
			return [ 'success' => false, 'message' => $result['message'] ];
		}

		if ( ! isset( $result['body']['content'] ) ) {
			return [ 'success' => false, 'message' => 'Unexpected response: no content field. The path may point to a directory rather than a file.' ];
		}

		$decoded = LH_GHP_Github_Api::decode_contents( $result['body']['content'] );

		return [
			'success'  => true,
			'contents' => $decoded,
			'sha'      => $result['body']['sha']  ?? '',
			'size'     => $result['body']['size'] ?? 0,
			'path'     => $result['body']['path'] ?? $path,
		];
	}
}
