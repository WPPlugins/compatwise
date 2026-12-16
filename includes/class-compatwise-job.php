<?php
/**
 * Runs a scan of one plugin or theme in small batches, so big plugins never time out.
 *
 * @package Compatwise
 */

defined( 'ABSPATH' ) || exit;

/**
 * Batched scan job stored in a transient between requests.
 */
class Compatwise_Job {

	/**
	 * Seconds of work per request.
	 */
	const BUDGET = 2.5;

	/**
	 * Start or restart a scan.
	 *
	 * @param string $id Target id.
	 * @return array|WP_Error Progress.
	 */
	public static function start( $id ) {
		$target = Compatwise_Targets::get( $id );
		if ( ! $target ) {
			return new WP_Error( 'compatwise_unknown_target', __( 'That plugin or theme is not installed.', 'compatwise' ), array( 'status' => 404 ) );
		}
		$files = Compatwise_Scanner::list_files( $target['dir'] );
		$job   = array(
			'id'       => $id,
			'files'    => $files,
			'cursor'   => 0,
			'findings' => array(),
			'declared' => array(),
			'skipped'  => array(),
			'started'  => microtime( true ),
		);
		set_transient( Compatwise_Store::JOB . md5( $id ), $job, HOUR_IN_SECONDS );
		return self::progress( $job );
	}

	/**
	 * Do one batch of work.
	 *
	 * @param string $id Target id.
	 * @return array|WP_Error Progress, with the final result when done.
	 */
	public static function step( $id ) {
		$job = get_transient( Compatwise_Store::JOB . md5( $id ) );
		if ( ! is_array( $job ) ) {
			return self::start( $id );
		}
		$target = Compatwise_Targets::get( $id );
		if ( ! $target ) {
			return new WP_Error( 'compatwise_unknown_target', __( 'That plugin or theme is not installed.', 'compatwise' ), array( 'status' => 404 ) );
		}
		$base  = is_file( $target['dir'] ) ? dirname( $target['dir'] ) : $target['dir'];
		$until = microtime( true ) + self::BUDGET;
		$total = count( $job['files'] );

		while ( $job['cursor'] < $total && microtime( true ) < $until ) {
			$rel = $job['files'][ $job['cursor'] ];
			$res = Compatwise_Scanner::scan_file( trailingslashit( $base ) . $rel, $rel );
			++$job['cursor'];
			if ( $res['skipped'] ) {
				$job['skipped'][] = array(
					'file'   => $rel,
					'reason' => $res['skipped'],
				);
				continue;
			}
			$guards = array_map( 'strtolower', $res['guards'] );
			foreach ( $res['findings'] as $f ) {
				$rule = Compatwise_Scanner::rule( $f['rule'] );
				if ( $rule && self::is_guarded( $rule, $f, $guards ) ) {
					$f['guarded'] = true;
				}
				$job['findings'][] = $f;
			}
			$job['declared'] = array_merge( $job['declared'], $res['declared'] );
		}

		if ( $job['cursor'] < $total ) {
			set_transient( Compatwise_Store::JOB . md5( $id ), $job, HOUR_IN_SECONDS );
			return self::progress( $job );
		}

		delete_transient( Compatwise_Store::JOB . md5( $id ) );
		$result = self::finish( $job, $target );
		Compatwise_Store::put_result( $id, $result );
		$progress           = self::progress( $job );
		$progress['done']   = true;
		$progress['result'] = $result;
		return $progress;
	}

	/**
	 * Whether the file checks that a symbol exists before using it.
	 *
	 * @param array    $rule   Rule.
	 * @param array    $f      Finding.
	 * @param string[] $guards Lowercase guards found in the file.
	 * @return bool
	 */
	private static function is_guarded( $rule, $f, $guards ) {
		if ( ! $guards || ! in_array( $rule['type'], array( 'function', 'constant', 'class' ), true ) ) {
			return false;
		}
		$name = strtolower( isset( $f['sym'] ) ? $f['sym'] : $rule['name'] );
		if ( in_array( $name, $guards, true ) ) {
			return true;
		}
		// extension_loaded( 'imap' ) guards every imap_ call.
		return isset( $rule['match'] ) && 'prefix' === $rule['match'] && in_array( 'ext:' . rtrim( strtolower( $rule['name'] ), '_' ), $guards, true );
	}

	/**
	 * Run a whole scan in one go (WP-CLI and Site Health background use).
	 *
	 * @param string $id Target id.
	 * @return array|WP_Error Result.
	 */
	public static function run( $id ) {
		$p = self::start( $id );
		while ( ! is_wp_error( $p ) && empty( $p['done'] ) ) {
			$p = self::step( $id );
		}
		return is_wp_error( $p ) ? $p : $p['result'];
	}

	/**
	 * Progress numbers.
	 *
	 * @param array $job Job.
	 * @return array
	 */
	private static function progress( $job ) {
		return array(
			'id'      => $job['id'],
			'scanned' => (int) $job['cursor'],
			'total'   => count( $job['files'] ),
			'file'    => $job['cursor'] > 0 && isset( $job['files'][ $job['cursor'] - 1 ] ) ? (string) $job['files'][ $job['cursor'] - 1 ] : '',
			'done'    => false,
		);
	}

	/**
	 * Build the stored result.
	 *
	 * @param array $job    Job.
	 * @param array $target Target.
	 * @return array
	 */
	private static function finish( $job, $target ) {
		$declared = array_unique( $job['declared'] );
		$findings = array();
		foreach ( $job['findings'] as $f ) {
			$rule = Compatwise_Scanner::rule( $f['rule'] );
			if ( ! $rule ) {
				continue;
			}
			// The plugin ships its own function with this name (a polyfill), so the call keeps working.
			if ( 'function' === $rule['type'] && in_array( strtolower( isset( $f['sym'] ) ? $f['sym'] : $rule['name'] ), $declared, true ) ) {
				$f['guarded'] = true;
			}
			$findings[] = $f;
		}
		usort(
			$findings,
			static function ( $a, $b ) {
				return array( ! empty( $a['guarded'] ) || ! empty( $a['suppressed'] ), $a['file'], $a['line'] ) <=> array( ! empty( $b['guarded'] ) || ! empty( $b['suppressed'] ), $b['file'], $b['line'] );
			}
		);
		$truncated = count( $findings ) > Compatwise_Store::MAX_FINDINGS;
		return array(
			'id'        => $target['id'],
			'version'   => $target['version'],
			'scanned'   => time(),
			'files'     => count( $job['files'] ),
			'skipped'   => array_slice( $job['skipped'], 0, 50 ),
			'findings'  => array_slice( $findings, 0, Compatwise_Store::MAX_FINDINGS ),
			'truncated' => $truncated,
			'total'     => count( $findings ),
			'seconds'   => round( microtime( true ) - $job['started'], 1 ),
			'engine'    => COMPATWISE_VERSION,
		);
	}
}
