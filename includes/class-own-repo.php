<?php
/**
 * LH_GHP_Own_Repo
 *
 * Helpers specific to Peter's own plugin repos, where disk is canonical:
 * create-if-missing, description sync, and live version lookup (used to
 * avoid pushing a version that's already on GitHub).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LH_GHP_Own_Repo {

	use LH_GHP_Identity;

	private static ?self $instance = null;

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Create a GitHub repo if it doesn't already exist; sync description if it does.
	 *
	 * @return true|WP_Error
	 */
	public function maybe_create_repo_public( string $slug, string $org, string $description = '' ) {
		$api   = LH_GHP_Github_Api::get_instance();
		$check = $api->request( 'GET', "repos/{$org}/{$slug}" );

		if ( $check['success'] ) {
			if ( '' !== $description ) {
				$api->request( 'PATCH', "repos/{$org}/{$slug}", [
					'body' => [ 'description' => wp_strip_all_tags( $description ) ],
				] );
			}
			return true;
		}

		$create = $api->request( 'POST', 'user/repos', [
			'body' => [
				'name'        => $slug,
				'description' => wp_strip_all_tags( $description ),
				'auto_init'   => false,
				'private'     => false,
			],
		] );

		if ( ! $create['success'] ) {
			return new WP_Error( 'github_api_error', $create['message'] );
		}

		return true;
	}

	/**
	 * Fetch the current version of a plugin from GitHub live (no cache).
	 * Returns empty string if the repo doesn't exist or version can't be parsed.
	 */
	public function fetch_github_version_live( string $slug, string $org ): string {
		$result = LH_GHP_Github_Api::get_instance()->request(
			'GET',
			"repos/{$org}/{$slug}/contents/{$slug}.php"
		);

		if ( ! $result['success'] ) {
			return '';
		}

		$content = LH_GHP_Github_Api::decode_contents( $result['body']['content'] ?? '' );

		if ( preg_match( '/^\s*\*?\s*Version:\s*(.+)$/im', $content, $matches ) ) {
			return trim( $matches[1] );
		}

		return '';
	}

	/**
	 * Fetch the version of a plugin from GitHub, with 1-hour transient cache.
	 */
	public function get_github_version( string $slug, string $org ): string {
		$transient_key = 'lh_ghp_ver_' . md5( $slug );
		$cached        = get_transient( $transient_key );

		if ( false !== $cached ) {
			return (string) $cached;
		}

		$version = $this->fetch_github_version_live( $slug, $org );
		set_transient( $transient_key, $version, HOUR_IN_SECONDS );
		return $version;
	}

	public function clear_github_version_cache( string $slug ): void {
		delete_transient( 'lh_ghp_ver_' . md5( $slug ) );
	}
}
