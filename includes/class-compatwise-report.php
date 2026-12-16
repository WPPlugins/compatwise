<?php
/**
 * Joins scan results, plugin health and recorded notices into one row per plugin or theme.
 *
 * @package Compatwise
 */

defined( 'ABSPATH' ) || exit;

/**
 * Report rows and verdicts.
 */
class Compatwise_Report {

	const DISMISSED = 'compatwise_dismissed';

	/**
	 * Dismissed finding keys.
	 *
	 * @return array
	 */
	public static function dismissed() {
		$d = get_option( self::DISMISSED, array() );
		return is_array( $d ) ? $d : array();
	}

	/**
	 * Key that identifies one finding.
	 *
	 * @param string $target Target id.
	 * @param array  $f      Finding.
	 * @return string
	 */
	public static function key( $target, $f ) {
		return md5( $target . '|' . $f['rule'] . '|' . $f['file'] . '|' . $f['line'] );
	}

	/**
	 * Mark a finding as not a problem, or undo that.
	 *
	 * @param string $key  Finding key.
	 * @param bool   $undo Remove the dismissal.
	 */
	public static function dismiss( $key, $undo = false ) {
		$d = self::dismissed();
		if ( $undo ) {
			unset( $d[ $key ] );
		} else {
			$d[ $key ] = time();
		}
		update_option( self::DISMISSED, $d, false );
	}

	/**
	 * Findings of one target that count when checking against a PHP version.
	 *
	 * @param string $id     Target id.
	 * @param array  $result Stored result.
	 * @param string $php    PHP version.
	 * @return array[] Findings with rule details and flags.
	 */
	public static function findings( $id, $result, $php ) {
		$out       = array();
		$dismissed = self::dismissed();
		$server    = Compatwise_Server::branch( PHP_VERSION );
		foreach ( (array) $result['findings'] as $f ) {
			$rule = Compatwise_Scanner::rule( $f['rule'] );
			if ( ! $rule || ! Compatwise_Scanner::applies( $rule, $php ) ) {
				continue;
			}
			$key   = self::key( $id, $f );
			$out[] = array(
				'key'        => $key,
				'rule'       => $rule['id'],
				'symbol'     => isset( $f['sym'] ) ? $f['sym'] : $rule['name'],
				'php'        => $rule['php'],
				'level'      => $rule['level'],
				'message'    => $rule['message'],
				'fix'        => $rule['fix'],
				'file'       => $f['file'],
				'line'       => (int) $f['line'],
				'guarded'    => ! empty( $f['guarded'] ),
				'suppressed' => ! empty( $f['suppressed'] ),
				// Removed in a PHP version the site already runs: this code cannot be running today.
				'already'    => 'removed' === $rule['level'] && version_compare( $rule['php'], $server, '<=' ),
				'dismissed'  => isset( $dismissed[ $key ] ),
				'confidence' => isset( $rule['confidence'] ) ? $rule['confidence'] : 'high',
			);
		}
		return $out;
	}

	/**
	 * Report rows for every installed plugin and theme.
	 *
	 * @param string $php  PHP version to check against.
	 * @param bool   $live Allow a fresh WordPress.org PHP lookup (only on the Compatwise screen and WP-CLI).
	 * @return array { rows, summary }
	 */
	public static function build( $php, $live = false ) {
		$results = Compatwise_Store::results();
		$health  = Compatwise_Store::health();
		$runtime = Compatwise_Runtime::by_target();
		$rows    = array();
		$summary = array(
			'ready'     => 0,
			'attention' => 0,
			'breaks'    => 0,
			'unknown'   => 0,
		);

		foreach ( Compatwise_Targets::all() as $id => $t ) {
			$row = array(
				'id'       => $id,
				'type'     => $t['type'],
				'slug'     => $t['slug'],
				'name'     => $t['name'],
				'version'  => $t['version'],
				'active'   => (bool) $t['active'],
				'self'     => (bool) $t['self'],
				'scanned'  => false,
				'stale'    => false,
				'breaks'   => 0,
				'warnings' => 0,
				'guarded'  => 0,
				'already'  => 0,
				'quiet'    => 0,
				'runtime'  => isset( $runtime[ $id ] ) ? count( $runtime[ $id ] ) : 0,
				'health'   => null,
				'reasons'  => array(),
				'status'   => 'unknown',
			);

			if ( isset( $results[ $id ] ) ) {
				$row['scanned'] = (int) $results[ $id ]['scanned'];
				$row['stale']   = (string) $results[ $id ]['version'] !== (string) $t['version'];
				foreach ( self::findings( $id, $results[ $id ], $php ) as $f ) {
					if ( $f['dismissed'] ) {
						continue;
					}
					if ( $f['guarded'] ) {
						++$row['guarded'];
					} elseif ( $f['suppressed'] ) {
						++$row['quiet'];
					} elseif ( $f['already'] ) {
						++$row['already'];
					} elseif ( 'removed' === $f['level'] ) {
						++$row['breaks'];
					} else {
						++$row['warnings'];
					}
				}
			}
			if ( 'plugin' === $t['type'] && isset( $health[ $t['slug'] ] ) ) {
				$row['health'] = $health[ $t['slug'] ];
			}

			$row['status']  = self::status( $row );
			$row['reasons'] = self::reasons( $row );
			++$summary[ $row['status'] ];
			$rows[] = $row;
		}

		$order = array(
			'breaks'    => 0,
			'attention' => 1,
			'unknown'   => 2,
			'ready'     => 3,
		);
		usort(
			$rows,
			static function ( $a, $b ) use ( $order ) {
				return array( $order[ $a['status'] ], $a['type'], ! $a['active'], strtolower( $a['name'] ) ) <=> array( $order[ $b['status'] ], $b['type'], ! $b['active'], strtolower( $b['name'] ) );
			}
		);
		return array(
			'rows'    => $rows,
			'summary' => $summary,
			'php'     => $php,
			'server'  => Compatwise_Server::info( $live ),
			'wp'      => get_bloginfo( 'version' ),
		);
	}

	/**
	 * One of three verdicts, or unknown when nothing is checked yet.
	 *
	 * @param array $row Row.
	 * @return string ready, attention, breaks or unknown.
	 */
	public static function status( $row ) {
		$flags = $row['health'] ? (array) $row['health']['flags'] : array();
		if ( $row['breaks'] > 0 || in_array( 'closed', $flags, true ) || in_array( 'php-too-old', $flags, true ) ) {
			return 'breaks';
		}
		if ( ! $row['scanned'] && ! $row['health'] ) {
			return 'unknown';
		}
		if ( $row['warnings'] > 0 || $row['already'] > 0 || $row['runtime'] > 0 || array_intersect( array( 'abandoned', 'untested', 'outdated' ), $flags ) ) {
			return 'attention';
		}
		return $row['scanned'] ? 'ready' : 'unknown';
	}

	/**
	 * Reason codes shown under the verdict.
	 *
	 * @param array $row Row.
	 * @return string[]
	 */
	public static function reasons( $row ) {
		$r = array();
		if ( $row['breaks'] ) {
			$r[] = 'breaks';
		}
		if ( $row['already'] ) {
			$r[] = 'already';
		}
		if ( $row['warnings'] ) {
			$r[] = 'warnings';
		}
		if ( $row['runtime'] ) {
			$r[] = 'runtime';
		}
		if ( $row['health'] ) {
			$r = array_merge( $r, (array) $row['health']['flags'] );
		}
		if ( ! $row['scanned'] ) {
			$r[] = 'not-scanned';
		} elseif ( $row['stale'] ) {
			$r[] = 'stale';
		}
		return array_values( array_unique( $r ) );
	}
}
