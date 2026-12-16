<?php
/**
 * Static PHP compatibility scanner. Reads files only, never runs them.
 *
 * @package Compatwise
 */

defined( 'ABSPATH' ) || exit;

/**
 * Token based scanner for functions, constants, classes and syntax that break
 * or are deprecated on newer PHP versions.
 */
class Compatwise_Scanner {

	const NEWEST_PHP = '8.6';

	/**
	 * Largest file read, in bytes. Bigger files are listed as skipped.
	 */
	const MAX_FILE = 2097152;

	/**
	 * Folders never scanned.
	 *
	 * @var string[]
	 */
	private static $skip_dirs = array( '.git', '.svn', 'node_modules', '.github', 'bower_components' );

	/**
	 * Rules grouped by type and lowercase name.
	 *
	 * @var array|null
	 */
	private static $index = null;

	/**
	 * PHP versions a site owner can check against.
	 *
	 * @return string[]
	 */
	public static function php_versions() {
		return array( '8.0', '8.1', '8.2', '8.3', '8.4', '8.5', '8.6' );
	}

	/**
	 * All rules.
	 *
	 * @return array[]
	 */
	public static function rules() {
		static $rules = null;
		if ( null === $rules ) {
			$rules = require COMPATWISE_DIR . 'includes/rules.php';
		}
		return $rules;
	}

	/**
	 * Rules indexed for fast lookup.
	 *
	 * @return array
	 */
	private static function index() {
		if ( null === self::$index ) {
			$idx = array(
				'function'        => array(),
				'function_prefix' => array(),
				'constant'        => array(),
				'constant_prefix' => array(),
				'class'           => array(),
				'ini'             => array(),
				'check'           => array(),
				'calls'           => array(),
			);
			foreach ( self::rules() as $rule ) {
				$prefix = isset( $rule['match'] ) && 'prefix' === $rule['match'];
				switch ( $rule['type'] ) {
					case 'function':
						$idx[ $prefix ? 'function_prefix' : 'function' ][ strtolower( $rule['name'] ) ][] = $rule;
						break;
					case 'constant':
						$idx[ $prefix ? 'constant_prefix' : 'constant' ][ $rule['name'] ][] = $rule;
						break;
					case 'class':
						$idx['class'][ strtolower( ltrim( $rule['name'], '\\' ) ) ][] = $rule;
						break;
					case 'ini':
						$idx['ini'][ strtolower( $rule['name'] ) ][] = $rule;
						break;
					case 'syntax':
						$idx['check'][ $rule['check'] ][] = $rule;
						if ( 'argcount' === $rule['check'] ) {
							foreach ( array_keys( $rule['fns'] ) as $fn ) {
								$idx['calls'][ $fn ][] = $rule;
							}
						}
						break;
				}
			}
			self::$index = $idx;
		}
		return self::$index;
	}

	/**
	 * PHP files under a folder, relative paths, sorted.
	 *
	 * @param string $dir Folder (or a single file for single-file plugins).
	 * @return string[]
	 */
	public static function list_files( $dir ) {
		if ( is_file( $dir ) ) {
			return array( basename( $dir ) );
		}
		$files = array();
		if ( ! is_dir( $dir ) ) {
			return $files;
		}
		$base = trailingslashit( wp_normalize_path( $dir ) );
		$it   = new RecursiveIteratorIterator(
			new RecursiveCallbackFilterIterator(
				new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
				static function ( $file ) {
					if ( $file->isDir() ) {
						return ! in_array( $file->getFilename(), self::$skip_dirs, true ) && ! $file->isLink();
					}
					return 'php' === strtolower( $file->getExtension() );
				}
			)
		);
		foreach ( $it as $file ) {
			$files[] = substr( wp_normalize_path( $file->getPathname() ), strlen( $base ) );
		}
		sort( $files );
		return $files;
	}

	/**
	 * Scan one file.
	 *
	 * @param string $path Absolute path.
	 * @param string $rel  Path shown to the user.
	 * @return array { findings: array[], declared: string[], skipped: string }
	 */
	public static function scan_file( $path, $rel ) {
		$out = array(
			'findings' => array(),
			'declared' => array(),
			'skipped'  => '',
		);
		$size = @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unreadable files are reported, not fatal.
		if ( false === $size ) {
			$out['skipped'] = 'unreadable';
			return $out;
		}
		if ( $size > self::MAX_FILE ) {
			$out['skipped'] = 'too-large';
			return $out;
		}
		$code = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file read.
		if ( false === $code ) {
			$out['skipped'] = 'unreadable';
			return $out;
		}
		return self::scan_code( $code, $rel );
	}

	/**
	 * Scan PHP source.
	 *
	 * @param string $code Source.
	 * @param string $rel  File label.
	 * @return array { findings, declared, guards, skipped }
	 */
	public static function scan_code( $code, $rel ) {
		$out = array(
			'findings' => array(),
			'declared' => array(),
			'guards'   => array(),
			'skipped'  => '',
		);
		try {
			$tokens = token_get_all( $code );
		} catch ( \Throwable $e ) {
			$out['skipped'] = 'parse';
			return $out;
		}
		$idx   = self::index();
		$chk   = $idx['check'];
		$seen  = array();
		$quiet = self::suppressed_lines( $tokens );

		$add = static function ( $rule, $line, $sym = '' ) use ( &$out, &$seen, $rel, $quiet ) {
			$key = $rule['id'] . ':' . $line . ':' . $sym;
			if ( isset( $seen[ $key ] ) ) {
				return;
			}
			$seen[ $key ] = true;
			$finding      = array(
				'rule' => $rule['id'],
				'file' => $rel,
				'line' => (int) $line,
			);
			if ( '' !== $sym ) {
				$finding['sym'] = $sym;
			}
			if ( self::is_quiet( $quiet, (int) $line ) ) {
				$finding['suppressed'] = true;
			}
			$out['findings'][] = $finding;
		};
		$hit = static function ( $check, $line ) use ( $chk, $add ) {
			if ( isset( $chk[ $check ] ) ) {
				foreach ( $chk[ $check ] as $rule ) {
					$add( $rule, $line );
				}
			}
		};

		// Only meaningful tokens, so neighbours are easy to read.
		$m = array();
		foreach ( $tokens as $i => $tk ) {
			if ( is_array( $tk ) && in_array( $tk[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG ), true ) ) {
				continue;
			}
			$m[] = $tk;
		}
		$n         = count( $m );
		$ns        = false;
		$depth     = 0;
		$classes   = array(); // Stack of array( name, depth ).
		$pending   = null;
		$in_string = false;
		$backtick  = false;
		$line      = 1;

		for ( $k = 0; $k < $n; $k++ ) {
			$t  = $m[ $k ];
			$tx = self::text( $t );
			if ( is_array( $t ) ) {
				$line = $t[2];
			}
			$id    = is_array( $t ) ? $t[0] : null;
			$ch    = is_array( $t ) ? null : $t; // A bare character, never part of string text.
			$prev  = $k > 0 ? $m[ $k - 1 ] : null;
			$ptext = null === $prev ? '' : strtolower( self::text( $prev ) );
			$next  = $k + 1 < $n ? $m[ $k + 1 ] : null;
			$ntext = null === $next ? '' : self::text( $next );

			// Strings, braces and classes.
			if ( '"' === $ch ) {
				$in_string = ! $in_string;
				continue;
			}
			if ( T_START_HEREDOC === $id ) {
				$in_string = true;
				continue;
			}
			if ( T_END_HEREDOC === $id ) {
				$in_string = false;
				continue;
			}
			if ( '`' === $ch ) {
				if ( ! $backtick ) {
					$hit( 'backtick', $line );
				}
				$backtick = ! $backtick;
				continue;
			}
			if ( '{' === $ch || T_CURLY_OPEN === $id || T_DOLLAR_OPEN_CURLY_BRACES === $id ) {
				if ( T_DOLLAR_OPEN_CURLY_BRACES === $id ) {
					$hit( 'dollar-brace-interpolation', $line );
				}
				++$depth;
				if ( null !== $pending && '{' === $ch ) {
					$classes[] = array( $pending, $depth );
					$pending   = null;
				}
				continue;
			}
			if ( '}' === $ch ) {
				if ( $classes && end( $classes )[1] === $depth ) {
					array_pop( $classes );
				}
				$depth = max( 0, $depth - 1 );
				continue;
			}
			if ( $in_string || $backtick ) {
				if ( T_VARIABLE === $id && isset( $chk['variable'] ) ) {
					self::variable_rules( $chk['variable'], $tx, $line, $add );
				}
				continue;
			}

			if ( T_NAMESPACE === $id ) {
				$ns = ( null !== $next && ! in_array( $ntext, array( '{', ';', '\\' ), true ) && T_NS_SEPARATOR !== ( is_array( $next ) ? $next[0] : null ) );
				continue;
			}

			if ( in_array( $id, self::class_tokens(), true ) && '::' !== $ptext && null !== $next && is_array( $next ) && T_STRING === $next[0] ) {
				$pending = $next[1];
				if ( isset( $chk['class-name'] ) ) {
					foreach ( $chk['class-name'] as $rule ) {
						if ( $next[1] === $rule['cls'] ) {
							$add( $rule, $line );
						}
					}
				}
				continue;
			}

			if ( T_VARIABLE === $id ) {
				if ( isset( $chk['variable'] ) ) {
					self::variable_rules( $chk['variable'], $tx, $line, $add );
				}
				if ( '{' === $ntext ) {
					$hit( 'curly-offset', $line );
				}
				continue;
			}

			if ( in_array( $id, array( T_INT_CAST, T_BOOL_CAST, T_DOUBLE_CAST, T_STRING_CAST ), true ) && isset( $chk['cast'] ) ) {
				$cast = strtolower( preg_replace( '/\s+/', '', $tx ) );
				foreach ( $chk['cast'] as $rule ) {
					if ( in_array( $cast, $rule['casts'], true ) ) {
						$add( $rule, $line );
					}
				}
				continue;
			}
			if ( defined( 'T_UNSET_CAST' ) && constant( 'T_UNSET_CAST' ) === $id ) {
				$hit( 'unset-cast', $line );
				continue;
			}

			if ( '=' === $tx && '&' === $ntext && $k + 2 < $n && is_array( $m[ $k + 2 ] ) && T_NEW === $m[ $k + 2 ][0] ) {
				$hit( 'assign-new-ref', $line );
				continue;
			}

			if ( ( T_OBJECT_OPERATOR === $id || ( defined( 'T_NULLSAFE_OBJECT_OPERATOR' ) && constant( 'T_NULLSAFE_OBJECT_OPERATOR' ) === $id ) ) && isset( $chk['method'] ) && is_array( $next ) && T_STRING === $next[0] && $k + 2 < $n && '(' === self::text( $m[ $k + 2 ] ) ) {
				foreach ( $chk['method'] as $rule ) {
					if ( in_array( strtolower( $next[1] ), $rule['methods'], true ) ) {
						$add( $rule, $line );
					}
				}
				continue;
			}

			if ( T_FUNCTION === $id || T_FN === $id ) {
				if ( isset( $chk['implicit-nullable-param'] ) ) {
					self::check_params( $m, $k, $chk['implicit-nullable-param'][0], $add );
				}
				if ( T_FUNCTION === $id ) {
					$j = $k + 1;
					if ( $j < $n && '&' === self::text( $m[ $j ] ) ) {
						++$j;
					}
					if ( $j < $n && is_array( $m[ $j ] ) && '(' !== self::text( $m[ $j ] ) ) {
						$fname    = strtolower( $m[ $j ][1] );
						$in_class = $classes && end( $classes )[1] === $depth;
						if ( isset( $chk['decl-name'] ) ) {
							foreach ( $chk['decl-name'] as $rule ) {
								if ( $fname === $rule['decl'] && ( 'any' === $rule['where'] || ! $in_class ) ) {
									$add( $rule, $line );
								}
							}
						}
						if ( $in_class && ! $ns && strtolower( end( $classes )[0] ) === $fname ) {
							$hit( 'php4-constructor', $line );
						}
						if ( ! $in_class && ! $classes && ! $ns ) {
							$out['declared'][] = $fname;
						}
					}
				}
				continue;
			}

			$name = self::symbol( $t );
			if ( null === $name ) {
				continue;
			}
			$plain = ltrim( $name, '\\' );
			$lower = strtolower( $plain );

			// Class constants such as PDO::MYSQL_ATTR_INIT_COMMAND.
			if ( '::' === $ptext ) {
				if ( $k >= 2 && $idx['constant_prefix'] && '(' !== $ntext ) {
					$full = ltrim( self::text( $m[ $k - 2 ] ), '\\' ) . '::' . $plain;
					self::constant_rules( $idx, $full, $line, $add );
				}
				continue;
			}
			if ( in_array( $ptext, array( '->', '?->', 'function', 'const', 'use', 'namespace', 'goto', 'insteadof', 'as' ), true ) ) {
				continue;
			}
			// Qualified names like Foo\bar() are not the global function (PHP 8 gives one token, PHP 7 gives several).
			if ( false !== strpos( $plain, '\\' ) ) {
				continue;
			}
			if ( '\\' === $ptext && $k >= 2 && is_array( $m[ $k - 2 ] ) && in_array( $m[ $k - 2 ][0], array( T_STRING, T_NAMESPACE ), true ) ) {
				continue;
			}

			if ( '(' === $ntext && 'new' !== $ptext ) {
				$args = self::call_args( $m, $k + 1 );

				// function_exists( 'name' ) style guards: calls to that name in this file are guarded.
				if ( in_array( $lower, array( 'function_exists', 'is_callable', 'defined', 'class_exists', 'extension_loaded' ), true ) && $args['list'] ) {
					$first = $args['list'][0];
					if ( 1 === count( $first ) && is_array( $first[0] ) && T_CONSTANT_ENCAPSED_STRING === $first[0][0] ) {
						$guard = ltrim( trim( $first[0][1], '\'"' ), '\\' );
						$out['guards'][] = 'extension_loaded' === $lower ? 'ext:' . strtolower( $guard ) : $guard;
					}
				}

				if ( isset( $idx['function'][ $lower ] ) ) {
					foreach ( $idx['function'][ $lower ] as $rule ) {
						$add( $rule, $line );
					}
				}
				foreach ( $idx['function_prefix'] as $pre => $rules ) {
					if ( 0 === strpos( $lower, $pre ) && ! self::is_core_function( $lower ) ) {
						foreach ( $rules as $rule ) {
							$add( $rule, $line, $lower );
						}
					}
				}
				self::call_rules( $idx, $chk, $lower, $args, $line, $add );
				continue;
			}

			if ( isset( $idx['class'][ $lower ] ) && ( 'new' === $ptext || '::' === $ntext || in_array( $ptext, array( 'instanceof', 'extends', 'implements' ), true ) ) ) {
				foreach ( $idx['class'][ $lower ] as $rule ) {
					$add( $rule, $line );
				}
				continue;
			}
			if ( '(' !== $ntext && '::' !== $ntext ) {
				self::constant_rules( $idx, $plain, $line, $add );
			}
		}
		return $out;
	}

	/**
	 * Class-like declaration tokens on this PHP version.
	 *
	 * @return int[]
	 */
	private static function class_tokens() {
		$ids = array( T_CLASS, T_INTERFACE, T_TRAIT );
		if ( defined( 'T_ENUM' ) ) {
			$ids[] = constant( 'T_ENUM' );
		}
		return $ids;
	}

	/**
	 * Variables that were removed or deprecated.
	 *
	 * @param array    $rules Rules.
	 * @param string   $var   Variable text.
	 * @param int      $line  Line.
	 * @param callable $add   Collector.
	 */
	private static function variable_rules( $rules, $var, $line, $add ) {
		foreach ( $rules as $rule ) {
			if ( $var === $rule['var'] ) {
				$add( $rule, $line );
			}
		}
	}

	/**
	 * Exact and prefix constant rules.
	 *
	 * @param array    $idx  Index.
	 * @param string   $name Constant name, or Class::NAME.
	 * @param int      $line Line.
	 * @param callable $add  Collector.
	 */
	private static function constant_rules( $idx, $name, $line, $add ) {
		if ( isset( $idx['constant'][ $name ] ) ) {
			foreach ( $idx['constant'][ $name ] as $rule ) {
				$add( $rule, $line );
			}
		}
		foreach ( $idx['constant_prefix'] as $pre => $rules ) {
			if ( 0 === strpos( $name, $pre ) ) {
				foreach ( $rules as $rule ) {
					$add( $rule, $line, $name );
				}
			}
		}
	}

	/**
	 * Arguments of a call, split at top-level commas.
	 *
	 * @param array $m    Meaningful tokens.
	 * @param int   $open Index of the opening parenthesis.
	 * @return array { list: array[], spread: bool, named: bool }
	 */
	private static function call_args( $m, $open ) {
		$n     = count( $m );
		$depth = 0;
		$list  = array();
		$cur   = array();
		$res   = array(
			'list'   => array(),
			'spread' => false,
			'named'  => false,
		);
		for ( $j = $open + 1; $j < $n; $j++ ) {
			$tx = ( is_array( $m[ $j ] ) && T_ENCAPSED_AND_WHITESPACE === $m[ $j ][0] ) ? '' : self::text( $m[ $j ] );
			if ( in_array( $tx, array( '(', '[', '{' ), true ) || ( is_array( $m[ $j ] ) && in_array( $m[ $j ][0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
				++$depth;
			} elseif ( in_array( $tx, array( ')', ']', '}' ), true ) ) {
				if ( 0 === $depth ) {
					break;
				}
				--$depth;
			} elseif ( 0 === $depth && ',' === $tx ) {
				$list[] = $cur;
				$cur    = array();
				continue;
			} elseif ( 0 === $depth && '...' === $tx ) {
				$res['spread'] = true;
			} elseif ( 0 === $depth && ':' === $tx && 1 === count( $cur ) && is_array( $cur[0] ) && T_STRING === $cur[0][0] ) {
				$res['named'] = true;
			}
			$cur[] = $m[ $j ];
		}
		if ( $cur ) {
			$list[] = $cur;
		}
		$res['list'] = $list;
		return $res;
	}

	/**
	 * Rules that look at a call's arguments.
	 *
	 * @param array    $idx   Index.
	 * @param array    $chk   Syntax checks.
	 * @param string   $fn    Lowercase function name.
	 * @param array    $args  Parsed arguments.
	 * @param int      $line  Line.
	 * @param callable $add   Collector.
	 */
	private static function call_rules( $idx, $chk, $fn, $args, $line, $add ) {
		$list  = $args['list'];
		$count = count( $list );
		$str   = static function ( $arg ) {
			return ( 1 === count( $arg ) && is_array( $arg[0] ) && T_CONSTANT_ENCAPSED_STRING === $arg[0][0] ) ? substr( $arg[0][1], 1, -1 ) : null;
		};

		if ( isset( $idx['calls'][ $fn ] ) && ! $args['spread'] && ! $args['named'] ) {
			foreach ( $idx['calls'][ $fn ] as $rule ) {
				list( $op, $num ) = $rule['fns'][ $fn ];
				if ( ( '<' === $op && $count < $num ) || ( '==' === $op && $count === $num ) || ( '>' === $op && $count > $num ) ) {
					$add( $rule, $line );
				}
			}
		}
		if ( 'ini_set' === $fn && $count && null !== $str( $list[0] ) && isset( $idx['ini'][ strtolower( $str( $list[0] ) ) ] ) ) {
			foreach ( $idx['ini'][ strtolower( $str( $list[0] ) ) ] as $rule ) {
				$add( $rule, $line );
			}
		}
		if ( 'define' === $fn && 3 === $count && isset( $chk['define-true'] ) && 1 === count( $list[2] ) && 'true' === strtolower( self::text( $list[2][0] ) ) ) {
			foreach ( $chk['define-true'] as $rule ) {
				$add( $rule, $line );
			}
		}
		if ( 'assert' === $fn && $count && null !== $str( $list[0] ) && isset( $chk['assert-string'] ) ) {
			foreach ( $chk['assert-string'] as $rule ) {
				$add( $rule, $line );
			}
		}
		if ( in_array( $fn, array( 'trigger_error', 'user_error' ), true ) && $count >= 2 && isset( $chk['trigger-user-error'] ) ) {
			foreach ( $list[1] as $tk ) {
				if ( is_array( $tk ) && 'E_USER_ERROR' === ltrim( $tk[1], '\\' ) ) {
					foreach ( $chk['trigger-user-error'] as $rule ) {
						$add( $rule, $line );
					}
					break;
				}
			}
		}
		if ( 0 === strpos( $fn, 'mb_' ) && isset( $chk['mb-pseudo-encoding'] ) ) {
			foreach ( $list as $arg ) {
				$v = $str( $arg );
				foreach ( $chk['mb-pseudo-encoding'] as $rule ) {
					if ( null !== $v && in_array( strtolower( $v ), $rule['values'], true ) ) {
						$add( $rule, $line );
					}
				}
			}
		}
		if ( isset( $chk['relative-callable'] ) ) {
			foreach ( $list as $arg ) {
				$v = $str( $arg );
				if ( null !== $v && preg_match( '/^(self|parent|static)::[A-Za-z_]\w*$/i', $v ) ) {
					foreach ( $chk['relative-callable'] as $rule ) {
						$add( $rule, $line );
					}
				}
			}
		}
	}

	/**
	 * Flag typed parameters with a null default and no explicit nullable type (deprecated in PHP 8.4).
	 *
	 * @param array    $tokens Meaningful tokens.
	 * @param int      $i      Index of the function or fn keyword.
	 * @param array    $rule   Rule.
	 * @param callable $add    Finding collector.
	 */
	private static function check_params( $tokens, $i, $rule, $add ) {
		$n = count( $tokens );
		for ( $j = $i + 1; $j < $n && '(' !== self::text( $tokens[ $j ] ); $j++ ) {
			if ( '{' === self::text( $tokens[ $j ] ) || ';' === self::text( $tokens[ $j ] ) ) {
				return;
			}
		}
		$depth  = 0;
		$params = array();
		$cur    = array();
		for ( $j++; $j < $n; $j++ ) {
			$tx = ( is_array( $tokens[ $j ] ) && T_ENCAPSED_AND_WHITESPACE === $tokens[ $j ][0] ) ? '' : self::text( $tokens[ $j ] );
			if ( in_array( $tx, array( '(', '[', '{' ), true ) || ( is_array( $tokens[ $j ] ) && in_array( $tokens[ $j ][0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
				++$depth;
			} elseif ( in_array( $tx, array( ')', ']', '}' ), true ) ) {
				if ( 0 === $depth ) {
					break;
				}
				--$depth;
			} elseif ( ',' === $tx && 0 === $depth ) {
				$params[] = $cur;
				$cur      = array();
				continue;
			}
			$cur[] = $tokens[ $j ];
		}
		$params[] = $cur;

		foreach ( $params as $p ) {
			$type    = array();
			$var     = false;
			$default = array();
			$line    = 0;
			foreach ( $p as $tk ) {
				if ( is_array( $tk ) && in_array( $tk[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
					continue;
				}
				$tx = self::text( $tk );
				if ( is_array( $tk ) && ! $line ) {
					$line = $tk[2];
				}
				if ( ! $var ) {
					if ( is_array( $tk ) && T_VARIABLE === $tk[0] ) {
						$var = true;
						continue;
					}
					if ( in_array( strtolower( $tx ), array( 'public', 'private', 'protected', 'readonly', '&', '...' ), true ) || ( is_array( $tk ) && defined( 'T_ATTRIBUTE' ) && constant( 'T_ATTRIBUTE' ) === $tk[0] ) ) {
						continue;
					}
					$type[] = strtolower( $tx );
				} elseif ( '=' !== $tx ) {
					$default[] = strtolower( $tx );
				}
			}
			if ( ! $var || empty( $type ) || array( 'null' ) !== $default ) {
				continue;
			}
			$joined = implode( '', $type );
			// Attributes like #[Foo] leave brackets in the type; skip anything that is not a plain type.
			if ( false !== strpos( $joined, '#' ) || false !== strpos( $joined, ']' ) ) {
				continue;
			}
			if ( '?' === $joined[0] || preg_match( '/(^|[|(])(null|mixed)($|[|)])/', $joined ) ) {
				continue;
			}
			$add( $rule, $line );
		}
	}

	/**
	 * Name text of a token that can be a function, class or constant name.
	 *
	 * @param array $t Token.
	 * @return string|null
	 */
	private static function symbol( $t ) {
		if ( T_STRING === $t[0] ) {
			return $t[1];
		}
		if ( defined( 'T_NAME_FULLY_QUALIFIED' ) && T_NAME_FULLY_QUALIFIED === $t[0] ) {
			return $t[1];
		}
		if ( defined( 'T_NAME_QUALIFIED' ) && T_NAME_QUALIFIED === $t[0] ) {
			return $t[1];
		}
		return null;
	}

	/**
	 * Token text.
	 *
	 * @param array|string $t Token.
	 * @return string
	 */
	private static function text( $t ) {
		return is_array( $t ) ? $t[1] : $t;
	}

	/**
	 * Rule by id.
	 *
	 * @param string $id Rule id.
	 * @return array|null
	 */
	public static function rule( $id ) {
		static $by_id = null;
		if ( null === $by_id ) {
			$by_id = array();
			foreach ( self::rules() as $r ) {
				$by_id[ $r['id'] ] = $r;
			}
		}
		return isset( $by_id[ $id ] ) ? $by_id[ $id ] : null;
	}

	/**
	 * Whether a rule matters when checking against a PHP version.
	 *
	 * @param array  $rule   Rule.
	 * @param string $target PHP version like 8.4.
	 * @return bool
	 */
	public static function applies( $rule, $target ) {
		return version_compare( $rule['php'], $target, '<=' );
	}

	/**
	 * Whether a function belongs to WordPress itself, such as mysql_to_rfc3339(),
	 * so a removed-extension prefix like mysql_ does not flag it.
	 *
	 * @param string $name Lowercase function name.
	 * @return bool
	 */
	private static function is_core_function( $name ) {
		static $known = array( 'mysql_to_rfc3339' => true );
		if ( isset( $known[ $name ] ) ) {
			return true;
		}
		if ( ! defined( 'ABSPATH' ) || ! function_exists( $name ) ) {
			return false;
		}
		try {
			$ref = new ReflectionFunction( $name );
		} catch ( ReflectionException $e ) {
			return false;
		}
		if ( $ref->isInternal() ) {
			return false;
		}
		$file = wp_normalize_path( (string) $ref->getFileName() );
		$root = wp_normalize_path( ABSPATH );
		return 0 === strpos( $file, $root . WPINC . '/' ) || 0 === strpos( $file, $root . 'wp-admin/' );
	}

	/**
	 * Lines the plugin's own authors marked as intentional for PHPCompatibility checks:
	 * "phpcs:ignore" on the line or the line above, and "phpcs:disable" to "phpcs:enable" blocks.
	 * A marker that names other sniffs only (not PHPCompatibility) does not count.
	 *
	 * @param array $tokens Raw tokens.
	 * @return array { lines: int[] as keys, ranges: array( from, to )[] }
	 */
	private static function suppressed_lines( $tokens ) {
		$lines  = array();
		$ranges = array();
		$open   = 0;
		foreach ( $tokens as $i => $tk ) {
			if ( ! is_array( $tk ) || ! in_array( $tk[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$text = $tk[1];
			// A comment after code on the same line covers only that line; one on its own line covers the next.
			$prev     = $i > 0 ? $tokens[ $i - 1 ] : null;
			$trailing = null !== $prev && ! ( is_array( $prev ) && ( T_OPEN_TAG === $prev[0] || ( in_array( $prev[0], array( T_WHITESPACE, T_COMMENT ), true ) && "\n" === substr( rtrim( $prev[1], " \t" ), -1 ) ) ) );
			if ( ! preg_match( '/(phpcs:(ignore|disable|enable)|@codingStandardsIgnoreLine)([^\r\n]*)/i', $text, $mt ) ) {
				continue;
			}
			$list    = isset( $mt[3] ) ? $mt[3] : '';
			$applies = ! preg_match( '/^\s+[A-Za-z]/', $list ) || false !== stripos( $list, 'PHPCompatibility' );
			if ( ! $applies ) {
				continue;
			}
			$kind = strtolower( isset( $mt[2] ) && '' !== $mt[2] ? $mt[2] : 'ignore' );
			$line = (int) $tk[2];
			if ( 'ignore' === $kind ) {
				$lines[ $trailing ? $line : $line + 1 ] = true;
			} elseif ( 'disable' === $kind && ! $open ) {
				$open = $line;
			} elseif ( 'enable' === $kind && $open ) {
				$ranges[] = array( $open, $line );
				$open     = 0;
			}
		}
		if ( $open ) {
			$ranges[] = array( $open, PHP_INT_MAX );
		}
		return array(
			'lines'  => $lines,
			'ranges' => $ranges,
		);
	}

	/**
	 * Whether a line is marked as intentional.
	 *
	 * @param array $quiet From suppressed_lines().
	 * @param int   $line  Line.
	 * @return bool
	 */
	private static function is_quiet( $quiet, $line ) {
		if ( isset( $quiet['lines'][ $line ] ) ) {
			return true;
		}
		foreach ( $quiet['ranges'] as $r ) {
			if ( $line >= $r[0] && $line <= $r[1] ) {
				return true;
			}
		}
		return false;
	}
}
