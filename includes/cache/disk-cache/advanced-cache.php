<?php
/**
 * RL Cache Performance Disk Cache — advanced-cache drop-in.
 *
 * This file is generated into wp-content/advanced-cache.php when the
 * administrator enables Disk Cache. It runs before WordPress loads and does
 * not query the database. Configuration lives in wp-content/rlcp-config.php.
 *
 * Marker: RL Cache Performance Disk Cache
 *
 * @package RLCP
 */

// phpcs:disable WordPress.Security.ValidatedSanitizedInput, WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- The disk-cache drop-in runs before WordPress loads, so WordPress helpers are unavailable; request values are validated with strict allowlists and direct filesystem operations are required for serving cached HTML.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'RLCP_DISK_CACHE_VERSION' ) ) {
	define( 'RLCP_DISK_CACHE_VERSION', '__RLCP_VERSION__' );
}

if ( ! function_exists( 'rlcp_disk_cache_read_config' ) ) {
	/**
	 * Read the generated configuration file.
	 *
	 * @return array|null
	 */
	function rlcp_disk_cache_read_config() {
		$config_path = defined( 'WP_CONTENT_DIR' )
			? rtrim( (string) WP_CONTENT_DIR, '/\\' ) . '/rlcp-config.php'
			: dirname( __DIR__ ) . '/rlcp-config.php';

		if ( ! is_readable( $config_path ) ) {
			return null;
		}

		$config = include $config_path;

		if ( ! is_array( $config ) || empty( $config['enabled'] ) || empty( $config['cache_dir'] ) ) {
			return null;
		}

		return $config;
	}
}

if ( ! function_exists( 'rlcp_disk_cache_json_encode' ) ) {
	/**
	 * JSON encode without requiring WordPress.
	 *
	 * @param mixed $value Value.
	 * @return string|false
	 */
	function rlcp_disk_cache_json_encode( $value ) {
		return json_encode( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The drop-in runs before WordPress loads.
	}
}

if ( ! function_exists( 'rlcp_disk_cache_send_status' ) ) {
	/**
	 * Send the cache status header when possible.
	 *
	 * @param string $status HIT|MISS|BYPASS.
	 * @return void
	 */
	function rlcp_disk_cache_send_status( $status ) {
		if ( ! headers_sent() ) {
			header( 'X-RL-Cache: ' . $status );
		}
	}
}

$rlcp_disk_config = rlcp_disk_cache_read_config();

if ( ! is_array( $rlcp_disk_config ) ) {
	return;
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	return;
}

$rlcp_disk_method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';

if ( ! in_array( $rlcp_disk_method, array( 'GET', 'HEAD' ), true ) ) {
	rlcp_disk_cache_send_status( 'BYPASS' );

	return;
}

$rlcp_disk_uri    = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '/';
$rlcp_disk_path   = parse_url( $rlcp_disk_uri, PHP_URL_PATH );
$rlcp_disk_path   = is_string( $rlcp_disk_path ) && '' !== $rlcp_disk_path ? $rlcp_disk_path : '/';
$rlcp_disk_query  = parse_url( $rlcp_disk_uri, PHP_URL_QUERY );
$rlcp_disk_query  = is_string( $rlcp_disk_query ) ? $rlcp_disk_query : '';
$rlcp_disk_bypass = false;

if ( '' !== $rlcp_disk_query ) {
	$rlcp_disk_allowed_query = array(
		'utm_source',
		'utm_medium',
		'utm_campaign',
		'utm_term',
		'utm_content',
		'utm_id',
		'fbclid',
		'gclid',
		'msclkid',
		'ref',
		'_ga',
	);
	$rlcp_disk_qargs         = array();

	parse_str( $rlcp_disk_query, $rlcp_disk_qargs );

	foreach ( array_keys( $rlcp_disk_qargs ) as $rlcp_disk_qkey ) {
		if ( ! in_array( strtolower( (string) $rlcp_disk_qkey ), $rlcp_disk_allowed_query, true ) ) {
			$rlcp_disk_bypass = true;
			break;
		}
	}
}

if ( ! $rlcp_disk_bypass && preg_match( '#^/(?:wp-admin|wp-login\.php|wp-json|wp-content|wp-includes|xmlrpc\.php|wp-cron\.php)(?:/|$)#i', $rlcp_disk_path ) ) {
	$rlcp_disk_bypass = true;
}

if ( ! $rlcp_disk_bypass && preg_match( '#/(?:feed|comments/feed)/?$#i', $rlcp_disk_path ) ) {
	$rlcp_disk_bypass = true;
}

if ( ! $rlcp_disk_bypass && ! empty( $rlcp_disk_config['excluded_paths'] ) && is_array( $rlcp_disk_config['excluded_paths'] ) ) {
	foreach ( $rlcp_disk_config['excluded_paths'] as $rlcp_disk_pattern ) {
		if ( is_string( $rlcp_disk_pattern ) && '' !== $rlcp_disk_pattern && @preg_match( $rlcp_disk_pattern, $rlcp_disk_path ) ) {
			$rlcp_disk_bypass = true;
			break;
		}
	}
}

if ( ! $rlcp_disk_bypass && ! empty( $_COOKIE ) && is_array( $_COOKIE ) ) {
	$rlcp_disk_cookie_prefixes = isset( $rlcp_disk_config['excluded_cookies'] ) && is_array( $rlcp_disk_config['excluded_cookies'] ) ? $rlcp_disk_config['excluded_cookies'] : array();

	foreach ( array_keys( $_COOKIE ) as $rlcp_disk_cookie_name ) {
		$rlcp_disk_cookie_name = strtolower( (string) $rlcp_disk_cookie_name );

		foreach ( $rlcp_disk_cookie_prefixes as $rlcp_disk_cookie_prefix ) {
			$rlcp_disk_cookie_prefix = strtolower( (string) $rlcp_disk_cookie_prefix );

			if ( '' !== $rlcp_disk_cookie_prefix && 0 === strpos( $rlcp_disk_cookie_name, $rlcp_disk_cookie_prefix ) ) {
				$rlcp_disk_bypass = true;
				break 2;
			}
		}
	}
}

$rlcp_disk_user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? strtolower( (string) $_SERVER['HTTP_USER_AGENT'] ) : '';

if ( ! $rlcp_disk_bypass && '' !== $rlcp_disk_user_agent && ! empty( $rlcp_disk_config['excluded_user_agents'] ) && is_array( $rlcp_disk_config['excluded_user_agents'] ) ) {
	foreach ( $rlcp_disk_config['excluded_user_agents'] as $rlcp_disk_agent ) {
		$rlcp_disk_agent = strtolower( (string) $rlcp_disk_agent );

		if ( '' !== $rlcp_disk_agent && false !== strpos( $rlcp_disk_user_agent, $rlcp_disk_agent ) ) {
			$rlcp_disk_bypass = true;
			break;
		}
	}
}

if ( $rlcp_disk_bypass ) {
	rlcp_disk_cache_send_status( 'BYPASS' );

	return;
}

$rlcp_disk_host = isset( $_SERVER['HTTP_HOST'] ) ? strtolower( (string) $_SERVER['HTTP_HOST'] ) : '';
$rlcp_disk_host = preg_replace( '/:\d+$/', '', $rlcp_disk_host );
$rlcp_disk_host = preg_replace( '/[^a-z0-9.-]/', '', (string) $rlcp_disk_host );

if ( '' === $rlcp_disk_host && ! empty( $rlcp_disk_config['site_url'] ) ) {
	$rlcp_disk_host = strtolower( (string) parse_url( (string) $rlcp_disk_config['site_url'], PHP_URL_HOST ) );
}

if ( '' === $rlcp_disk_host ) {
	rlcp_disk_cache_send_status( 'BYPASS' );

	return;
}

$rlcp_disk_mobile = false;

if ( ! empty( $rlcp_disk_config['mobile_cache'] ) && '' !== $rlcp_disk_user_agent && preg_match( '/(?:mobile|android|iphone|ipad|ipod|blackberry|iemobile|opera mini|windows phone|webos)/i', $rlcp_disk_user_agent ) ) {
	$rlcp_disk_mobile = true;
}

$rlcp_disk_segments = array();
$rlcp_disk_decoded  = rawurldecode( $rlcp_disk_path );

foreach ( explode( '/', trim( $rlcp_disk_decoded, '/' ) ) as $rlcp_disk_segment ) {
	if ( '' === $rlcp_disk_segment || '.' === $rlcp_disk_segment || '..' === $rlcp_disk_segment ) {
		continue;
	}

	$rlcp_disk_segment = preg_replace( '/[^A-Za-z0-9._~-]/', '_', $rlcp_disk_segment );

	if ( '' !== $rlcp_disk_segment ) {
		$rlcp_disk_segments[] = $rlcp_disk_segment;
	}
}

$rlcp_disk_root = rtrim( (string) $rlcp_disk_config['cache_dir'], '/\\' );
$rlcp_disk_dir  = $rlcp_disk_root . DIRECTORY_SEPARATOR . $rlcp_disk_host;

if ( ! empty( $rlcp_disk_segments ) ) {
	$rlcp_disk_dir .= DIRECTORY_SEPARATOR . implode( DIRECTORY_SEPARATOR, $rlcp_disk_segments );
}

if ( $rlcp_disk_mobile ) {
	$rlcp_disk_dir .= DIRECTORY_SEPARATOR . 'mobile';
}

$rlcp_disk_file        = $rlcp_disk_dir . DIRECTORY_SEPARATOR . 'index.html';
$rlcp_disk_gz_file     = $rlcp_disk_file . '.gz';
$rlcp_disk_lifespan    = isset( $rlcp_disk_config['lifespan'] ) ? max( 1, (int) $rlcp_disk_config['lifespan'] ) : 36000;
$rlcp_disk_mobile_mode = ! empty( $rlcp_disk_config['mobile_cache'] );

if ( $rlcp_disk_mobile_mode && ! headers_sent() ) {
	header( 'Vary: User-Agent', false );
}

if ( is_file( $rlcp_disk_file ) ) {
	$rlcp_disk_age = time() - (int) @filemtime( $rlcp_disk_file );

	if ( $rlcp_disk_age >= 0 && $rlcp_disk_age <= $rlcp_disk_lifespan && filesize( $rlcp_disk_file ) > 0 ) {
		$rlcp_disk_accept = isset( $_SERVER['HTTP_ACCEPT_ENCODING'] ) ? strtolower( (string) $_SERVER['HTTP_ACCEPT_ENCODING'] ) : '';

		rlcp_disk_cache_send_status( 'HIT' );

		if ( ! headers_sent() ) {
			header( 'Content-Type: text/html; charset=UTF-8' );
		}

		if ( is_file( $rlcp_disk_gz_file ) && false !== strpos( $rlcp_disk_accept, 'gzip' ) ) {
			if ( ! headers_sent() ) {
				header( 'Content-Encoding: gzip' );
				header( 'Content-Length: ' . (string) filesize( $rlcp_disk_gz_file ) );
			}

			if ( 'HEAD' !== $rlcp_disk_method ) {
				readfile( $rlcp_disk_gz_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Serving a static cache file.
			}
		} else {
			if ( ! headers_sent() ) {
				header( 'Content-Length: ' . (string) filesize( $rlcp_disk_file ) );
			}

			if ( 'HEAD' !== $rlcp_disk_method ) {
				readfile( $rlcp_disk_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Serving a static cache file.
			}
		}

		exit;
	}

	@unlink( $rlcp_disk_file );
	@unlink( $rlcp_disk_gz_file );
}

rlcp_disk_cache_send_status( 'MISS' );

if ( ! function_exists( 'rlcp_disk_cache_store' ) ) {
	/**
	 * Store a generated HTML response when it is cacheable.
	 *
	 * @param string $buffer  Response body.
	 * @param string $file    Target HTML file.
	 * @param string $gz_file Target gzip file.
	 * @param array  $config  Configuration.
	 * @return string
	 */
	function rlcp_disk_cache_store( $buffer, $file, $gz_file, $config ) {
		if ( ! is_string( $buffer ) || '' === $buffer ) {
			return $buffer;
		}

		if ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) {
			return $buffer;
		}

		$code = function_exists( 'http_response_code' ) ? (int) http_response_code() : 200;

		if ( 200 !== $code ) {
			return $buffer;
		}

		if ( false === stripos( $buffer, '<html' ) && false === stripos( $buffer, '<!doctype html' ) ) {
			return $buffer;
		}

		$content_type_ok = false;
		$no_cache        = false;

		foreach ( (array) headers_list() as $header ) {
			$header_lower = strtolower( (string) $header );

			if ( 0 === strpos( $header_lower, 'content-type:' ) && ( false !== strpos( $header_lower, 'text/html' ) || false !== strpos( $header_lower, 'application/xhtml+xml' ) ) ) {
				$content_type_ok = true;
			}

			if ( 0 === strpos( $header_lower, 'cache-control:' ) && preg_match( '/no-store|private|no-cache/i', $header_lower ) ) {
				$no_cache = true;
			}

			if ( 0 === strpos( $header_lower, 'pragma:' ) && false !== strpos( $header_lower, 'no-cache' ) ) {
				$no_cache = true;
			}
		}

		if ( ! $content_type_ok || $no_cache ) {
			return $buffer;
		}

		if ( function_exists( 'apply_filters' ) && ! apply_filters( 'rlcp_disk_cache_should_cache', true, $buffer, $file ) ) {
			return $buffer;
		}

		$root       = rtrim( (string) $config['cache_dir'], '/\\' );
		$state_file = $root . DIRECTORY_SEPARATOR . '.rlcp-state.json';
		$limit_file = $root . DIRECTORY_SEPARATOR . '.rlcp-limit.json';
		$max_files  = isset( $config['max_files'] ) ? (int) $config['max_files'] : 0;
		$max_bytes  = isset( $config['max_size_bytes'] ) ? (int) $config['max_size_bytes'] : 0;
		$gz_body    = '';

		if ( function_exists( 'gzencode' ) && strlen( $buffer ) > 1024 ) {
			$gz_body = gzencode( $buffer, 6 );
		}

		$write_ok = false;

		if ( ! is_dir( $root ) ) {
			@mkdir( $root, 0755, true );
		}

		$lock = @fopen( $state_file, 'c+' );

		if ( $lock ) {
			if ( flock( $lock, LOCK_EX ) ) {
				$raw   = stream_get_contents( $lock );
				$state = json_decode( (string) $raw, true );
				$state = is_array( $state ) ? $state : array();

				$files     = isset( $state['files'] ) ? (int) $state['files'] : 0;
				$bytes     = isset( $state['bytes'] ) ? (int) $state['bytes'] : 0;
				$add_files = 1 + ( '' !== $gz_body ? 1 : 0 );
				$add_bytes = strlen( $buffer ) + strlen( $gz_body );

				if ( ( $max_files > 0 && ( $files + $add_files ) > $max_files ) || ( $max_bytes > 0 && ( $bytes + $add_bytes ) > $max_bytes ) ) {
					ftruncate( $lock, 0 );
					rewind( $lock );
					fwrite( $lock, (string) rlcp_disk_cache_json_encode( $state ) );
					fflush( $lock );
					flock( $lock, LOCK_UN );
					fclose( $lock );
					@file_put_contents(
						$limit_file,
						(string) rlcp_disk_cache_json_encode(
							array(
								'reason'    => 'limit',
								'files'     => $files,
								'bytes'     => $bytes,
								'max_files' => $max_files,
								'max_bytes' => $max_bytes,
								'time'      => time(),
							)
						),
						LOCK_EX
					);

					return $buffer;
				}

				if ( ! is_dir( dirname( $file ) ) ) {
					@mkdir( dirname( $file ), 0755, true );
				}

				$tmp = $file . '.tmp-' . getmypid();

				if ( false !== @file_put_contents( $tmp, $buffer, LOCK_EX ) ) {
					$write_ok = @rename( $tmp, $file );

					if ( $write_ok && '' !== $gz_body ) {
						$tmp_gz = $gz_file . '.tmp-' . getmypid();

						if ( false !== @file_put_contents( $tmp_gz, $gz_body, LOCK_EX ) ) {
							@rename( $tmp_gz, $gz_file );
						} else {
							@unlink( $tmp_gz );
						}
					} elseif ( $write_ok ) {
						@unlink( $gz_file );
					} else {
						@unlink( $tmp );
					}
				}

				if ( $write_ok ) {
					$state['files']   = $files + $add_files;
					$state['bytes']   = $bytes + $add_bytes;
					$state['updated'] = time();
					ftruncate( $lock, 0 );
					rewind( $lock );
					fwrite( $lock, (string) rlcp_disk_cache_json_encode( $state ) );
					fflush( $lock );
				}

				flock( $lock, LOCK_UN );
				fclose( $lock );
			} else {
				fclose( $lock );
			}
		}

		if ( ! $lock ) {
			if ( ! is_dir( dirname( $file ) ) ) {
				@mkdir( dirname( $file ), 0755, true );
			}

			$tmp = $file . '.tmp-' . getmypid();

			if ( false !== @file_put_contents( $tmp, $buffer, LOCK_EX ) ) {
				@rename( $tmp, $file );
				if ( '' !== $gz_body ) {
					$tmp_gz = $gz_file . '.tmp-' . getmypid();
					if ( false !== @file_put_contents( $tmp_gz, $gz_body, LOCK_EX ) ) {
						@rename( $tmp_gz, $gz_file );
					}
				}
			}
		}

		return $buffer;
	}
}

ob_start(
	function ( $buffer ) use ( $rlcp_disk_file, $rlcp_disk_gz_file, $rlcp_disk_config ) {
		return rlcp_disk_cache_store( $buffer, $rlcp_disk_file, $rlcp_disk_gz_file, $rlcp_disk_config );
	}
);
