<?php
/**
 * LH_GHP_Identity
 *
 * Shared identity methods, `use`d by every singleton class in this plugin.
 * Per LH plugin conventions: no class constants for identifiers, everything
 * goes through filterable static methods so behaviour can be overridden.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait LH_GHP_Identity {

	/**
	 * @return string Namespace used to derive all hook/filter names and the
	 *                MCP ability category slug.
	 */
	public static function return_plugin_namespace(): string {
		return apply_filters( 'lh-github-publisher_return_plugin_namespace', 'lh-github-publisher' );
	}

	/**
	 * @return string Text domain for all i18n calls.
	 */
	public static function return_plugin_text_domain(): string {
		return apply_filters( 'lh-github-publisher_return_plugin_text_domain', 'lh-github-publisher' );
	}

	/**
	 * @return string Human-readable plugin name.
	 */
	public static function plugin_name(): string {
		return apply_filters( 'lh-github-publisher_plugin_name', 'LH GitHub Publisher' );
	}

	/**
	 * @return string Current plugin version.
	 */
	public static function plugin_version(): string {
		return apply_filters( 'lh-github-publisher_plugin_version', LH_GHP_VERSION );
	}
}
