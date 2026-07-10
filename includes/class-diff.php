<?php
/**
 * LH_GHP_Diff
 *
 * Minimal LCS-based unified diff generator. No shelling out, no PECL xdiff
 * dependency — just enough to produce a reviewable unified diff for a
 * proposed file change.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LH_GHP_Diff {

	/**
	 * Produce a unified diff string between two blocks of text.
	 */
	public static function unified( string $old, string $new, string $path, int $context = 3 ): string {
		$old_lines = ( '' === $old ) ? [] : explode( "\n", $old );
		$new_lines = ( '' === $new ) ? [] : explode( "\n", $new );

		// The LCS table is O(m*n) memory — guard against pathologically large files.
		if ( count( $old_lines ) * count( $new_lines ) > 4000000 ) {
			return "{$path} is too large to diff inline (" . count( $old_lines ) . ' lines → ' . count( $new_lines ) . ' lines). Review full old/new contents directly rather than relying on the diff.';
		}

		$ops = self::diff_ops( $old_lines, $new_lines );

		if ( empty( array_filter( $ops, fn( $op ) => 'equal' !== $op[0] ) ) ) {
			return "No changes for {$path}.";
		}

		$hunks = self::build_hunks( $ops, $context );

		$out   = [];
		$out[] = "--- a/{$path}";
		$out[] = "+++ b/{$path}";

		foreach ( $hunks as $hunk ) {
			$out[] = sprintf(
				'@@ -%d,%d +%d,%d @@',
				$hunk['old_start'], $hunk['old_count'],
				$hunk['new_start'], $hunk['new_count']
			);
			foreach ( $hunk['lines'] as $line ) {
				$out[] = $line;
			}
		}

		return implode( "\n", $out );
	}

	/**
	 * Backtrack an LCS table into a flat list of [ 'equal'|'delete'|'insert', line ] ops.
	 */
	private static function diff_ops( array $a, array $b ): array {
		$m = count( $a );
		$n = count( $b );

		// LCS length table.
		$lcs = array_fill( 0, $m + 1, array_fill( 0, $n + 1, 0 ) );
		for ( $i = $m - 1; $i >= 0; $i-- ) {
			for ( $j = $n - 1; $j >= 0; $j-- ) {
				$lcs[ $i ][ $j ] = ( $a[ $i ] === $b[ $j ] )
					? $lcs[ $i + 1 ][ $j + 1 ] + 1
					: max( $lcs[ $i + 1 ][ $j ], $lcs[ $i ][ $j + 1 ] );
			}
		}

		$ops = [];
		$i   = 0;
		$j   = 0;
		while ( $i < $m && $j < $n ) {
			if ( $a[ $i ] === $b[ $j ] ) {
				$ops[] = [ 'equal', $a[ $i ] ];
				$i++;
				$j++;
			} elseif ( $lcs[ $i + 1 ][ $j ] >= $lcs[ $i ][ $j + 1 ] ) {
				$ops[] = [ 'delete', $a[ $i ] ];
				$i++;
			} else {
				$ops[] = [ 'insert', $b[ $j ] ];
				$j++;
			}
		}
		while ( $i < $m ) {
			$ops[] = [ 'delete', $a[ $i ] ];
			$i++;
		}
		while ( $j < $n ) {
			$ops[] = [ 'insert', $b[ $j ] ];
			$j++;
		}

		return $ops;
	}

	/**
	 * Group ops into unified-diff hunks with N lines of context.
	 */
	private static function build_hunks( array $ops, int $context ): array {
		// Find indices of changed ops.
		$changed_idx = [];
		foreach ( $ops as $idx => $op ) {
			if ( 'equal' !== $op[0] ) {
				$changed_idx[] = $idx;
			}
		}

		if ( empty( $changed_idx ) ) {
			return [];
		}

		// Merge nearby changes into contiguous ranges (within 2x context of each other).
		$ranges = [];
		$start  = max( 0, $changed_idx[0] - $context );
		$end    = min( count( $ops ) - 1, $changed_idx[0] + $context );

		for ( $k = 1; $k < count( $changed_idx ); $k++ ) {
			$next_start = max( 0, $changed_idx[ $k ] - $context );
			if ( $next_start <= $end + 1 ) {
				$end = min( count( $ops ) - 1, $changed_idx[ $k ] + $context );
			} else {
				$ranges[] = [ $start, $end ];
				$start    = $next_start;
				$end      = min( count( $ops ) - 1, $changed_idx[ $k ] + $context );
			}
		}
		$ranges[] = [ $start, $end ];

		$hunks    = [];
		$old_line = 1;
		$new_line = 1;
		$op_old   = 0; // running old line counter across all ops
		$op_new   = 0; // running new line counter across all ops

		// Precompute old/new line numbers for each op index.
		$old_nums = [];
		$new_nums = [];
		$ol       = 1;
		$nl       = 1;
		foreach ( $ops as $op ) {
			$old_nums[] = $ol;
			$new_nums[] = $nl;
			if ( 'equal' === $op[0] ) {
				$ol++; $nl++;
			} elseif ( 'delete' === $op[0] ) {
				$ol++;
			} else {
				$nl++;
			}
		}

		foreach ( $ranges as [ $rs, $re ] ) {
			$lines     = [];
			$old_start = $old_nums[ $rs ];
			$new_start = $new_nums[ $rs ];
			$old_count = 0;
			$new_count = 0;

			for ( $idx = $rs; $idx <= $re; $idx++ ) {
				[ $type, $text ] = $ops[ $idx ];
				if ( 'equal' === $type ) {
					$lines[] = ' ' . $text;
					$old_count++;
					$new_count++;
				} elseif ( 'delete' === $type ) {
					$lines[] = '-' . $text;
					$old_count++;
				} else {
					$lines[] = '+' . $text;
					$new_count++;
				}
			}

			$hunks[] = [
				'old_start' => $old_start,
				'old_count' => $old_count,
				'new_start' => $new_start,
				'new_count' => $new_count,
				'lines'     => $lines,
			];
		}

		return $hunks;
	}
}
