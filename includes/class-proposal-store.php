<?php
/**
 * LH_GHP_Proposal_Store
 *
 * Persists upstream-change proposals created by propose-upstream-change so
 * apply-upstream-change and create-pull-request can act on them later.
 * Stored as a single JSON option, capped at MAX_PROPOSALS (oldest dropped
 * first) since this is a lightweight staging area, not an audit log.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LH_GHP_Proposal_Store {

	use LH_GHP_Identity;

	const OPTION_KEY    = 'lh_ghp_upstream_proposals';
	const MAX_PROPOSALS = 20;

	private static ?self $instance = null;

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function all(): array {
		$raw = is_multisite() ? get_site_option( self::OPTION_KEY, [] ) : get_option( self::OPTION_KEY, [] );
		return is_array( $raw ) ? $raw : [];
	}

	private function persist( array $proposals ): void {
		if ( is_multisite() ) {
			update_site_option( self::OPTION_KEY, $proposals );
		} else {
			update_option( self::OPTION_KEY, $proposals, false );
		}
	}

	public function get( string $id ): ?array {
		$all = $this->all();
		return $all[ $id ] ?? null;
	}

	public function save( array $proposal ): string {
		$id               = $proposal['id'] ?? wp_generate_uuid4();
		$proposal['id']   = $id;
		$all              = $this->all();
		$all[ $id ]       = $proposal;

		// FIFO prune, oldest created_at first.
		if ( count( $all ) > self::MAX_PROPOSALS ) {
			uasort( $all, fn( $a, $b ) => strcmp( $a['created_at'] ?? '', $b['created_at'] ?? '' ) );
			$all = array_slice( $all, count( $all ) - self::MAX_PROPOSALS, null, true );
		}

		$this->persist( $all );
		return $id;
	}

	public function update( string $id, array $fields ): ?array {
		$all = $this->all();
		if ( ! isset( $all[ $id ] ) ) {
			return null;
		}
		$all[ $id ] = array_merge( $all[ $id ], $fields );
		$this->persist( $all );
		return $all[ $id ];
	}

	public function list( string $status = '' ): array {
		$all = $this->all();
		if ( '' === $status ) {
			return array_values( $all );
		}
		return array_values( array_filter( $all, fn( $p ) => ( $p['status'] ?? '' ) === $status ) );
	}
}
