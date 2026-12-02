<?php
/**
 * Shared WordPress stand-ins for the Dispatch runtime tests. A helper, not a
 * test: CI skips *-fixture.php.
 *
 * A test defines the functions it wants to control first, then requires this
 * file. Every function here is defined only when the test has not defined it.
 *
 * State lives in $GLOBALS['dispatch_test']:
 *   now          Unix time the run clock returns (filter lunara_dispatch_now).
 *   filters      hook => callable( $value, ...$args ) for apply_filters().
 *   options      Option store, used only when the test has no store of its own.
 *   meta         post ID => key => value.
 *   posts        post ID => object with post_content.
 *   today_posts  IDs of the Dispatch drafts filed today, for the daily count.
 *   mail         Every wp_mail() call.
 */

if ( ! isset( $GLOBALS['dispatch_test'] ) || ! is_array( $GLOBALS['dispatch_test'] ) ) {
	$GLOBALS['dispatch_test'] = array();
}
$GLOBALS['dispatch_test'] += array(
	'now'         => 0,
	'filters'     => array(),
	'options'     => array(),
	'meta'        => array(),
	'posts'       => array(),
	'today_posts' => array(),
	'mail'        => array(),
);

if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value, ...$args ) {
		if ( 'lunara_dispatch_now' === $hook && $GLOBALS['dispatch_test']['now'] > 0 ) {
			return $GLOBALS['dispatch_test']['now'];
		}
		if ( isset( $GLOBALS['dispatch_test']['filters'][ $hook ] ) && is_callable( $GLOBALS['dispatch_test']['filters'][ $hook ] ) ) {
			return call_user_func( $GLOBALS['dispatch_test']['filters'][ $hook ], $value, ...$args );
		}
		return $value;
	}
}

if ( ! function_exists( 'get_option' ) ) {
	function get_option( $key, $default = false ) {
		return array_key_exists( $key, $GLOBALS['dispatch_test']['options'] ) ? $GLOBALS['dispatch_test']['options'][ $key ] : $default;
	}
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $key, $value, $autoload = null ) {
		unset( $autoload );
		$GLOBALS['dispatch_test']['options'][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $key ) {
		unset( $GLOBALS['dispatch_test']['options'][ $key ] );
		return true;
	}
}

if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $post_id, $key = '', $single = false ) {
		unset( $single );
		$meta = isset( $GLOBALS['dispatch_test']['meta'][ (int) $post_id ] ) ? $GLOBALS['dispatch_test']['meta'][ (int) $post_id ] : array();
		if ( '' === $key ) {
			return $meta;
		}
		return array_key_exists( $key, $meta ) ? $meta[ $key ] : '';
	}
}
if ( ! function_exists( 'update_post_meta' ) ) {
	function update_post_meta( $post_id, $key, $value ) {
		$GLOBALS['dispatch_test']['meta'][ (int) $post_id ][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'delete_post_meta' ) ) {
	function delete_post_meta( $post_id, $key ) {
		unset( $GLOBALS['dispatch_test']['meta'][ (int) $post_id ][ $key ] );
		return true;
	}
}
if ( ! function_exists( 'get_post' ) ) {
	function get_post( $post_id ) {
		return isset( $GLOBALS['dispatch_test']['posts'][ (int) $post_id ] ) ? $GLOBALS['dispatch_test']['posts'][ (int) $post_id ] : null;
	}
}
if ( ! function_exists( 'get_post_thumbnail_id' ) ) {
	function get_post_thumbnail_id( $post_id ) {
		return (int) get_post_meta( (int) $post_id, '_thumbnail_id', true );
	}
}
if ( ! function_exists( 'get_posts' ) ) {
	function get_posts( $args = array() ) {
		$keys = array();
		foreach ( isset( $args['meta_query'] ) && is_array( $args['meta_query'] ) ? $args['meta_query'] : array() as $clause ) {
			if ( is_array( $clause ) && isset( $clause['key'] ) ) {
				$keys[] = $clause['key'];
			}
		}
		// The daily count: the newest Journal posts with a Dispatch run ID, in
		// any status. Each stand-in post was filed on the day of the run clock.
		if ( in_array( '_lunara_dispatch_run_id', $keys, true ) && in_array( 'trash', (array) ( $args['post_status'] ?? array() ), true ) ) {
			$today = gmdate( 'Y-m-d H:i:s', $GLOBALS['dispatch_test']['now'] > 0 ? $GLOBALS['dispatch_test']['now'] : time() );
			return array_map( static function ( $id ) use ( $today ) {
				return (object) array( 'ID' => (int) $id, 'post_date' => $today );
			}, array_values( $GLOBALS['dispatch_test']['today_posts'] ) );
		}
		return array();
	}
}

if ( ! function_exists( 'wp_mail' ) ) {
	function wp_mail( $to, $subject, $message ) {
		$GLOBALS['dispatch_test']['mail'][] = array(
			'to'      => $to,
			'subject' => $subject,
			'message' => $message,
		);
		return true;
	}
}

if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( $format, $timestamp = null ) {
		return gmdate( $format, null === $timestamp ? time() : (int) $timestamp );
	}
}
if ( ! function_exists( 'current_time' ) ) {
	function current_time( $type, $gmt = false ) {
		unset( $gmt );
		$now = $GLOBALS['dispatch_test']['now'] > 0 ? $GLOBALS['dispatch_test']['now'] : time();
		return 'mysql' === $type ? gmdate( 'Y-m-d H:i:s', $now ) : $now;
	}
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( (string) $url, $component );
	}
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $value ) {
		return trim( strip_tags( (string) $value ) );
	}
}
if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $value ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
	}
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $value ) {
		return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) );
	}
}
if ( ! function_exists( 'sanitize_email' ) ) {
	function sanitize_email( $value ) {
		return false !== filter_var( (string) $value, FILTER_VALIDATE_EMAIL ) ? (string) $value : '';
	}
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $value ) {
		return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $value ) {
		return str_replace( array( '&', '"', "'", '<', '>' ), array( '&#038;', '%22', '%27', '%3C', '%3E' ), (string) $value );
	}
}
if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $value ) {
		return (string) $value;
	}
}
if ( ! function_exists( 'wp_specialchars_decode' ) ) {
	function wp_specialchars_decode( $value ) {
		return htmlspecialchars_decode( (string) $value, ENT_QUOTES );
	}
}
if ( ! function_exists( 'get_bloginfo' ) ) {
	function get_bloginfo( $field = '' ) {
		return 'charset' === $field ? 'UTF-8' : 'Lunara Film';
	}
}
if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) {
		return 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' );
	}
}
if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $capability ) {
		return isset( $GLOBALS['dispatch_test']['caps'] ) && in_array( $capability, (array) $GLOBALS['dispatch_test']['caps'], true );
	}
}
if ( ! function_exists( 'wp_trim_words' ) ) {
	function wp_trim_words( $text, $count = 55, $more = null ) {
		$words = preg_split( '/\s+/', trim( strip_tags( (string) $text ) ), -1, PREG_SPLIT_NO_EMPTY );
		return count( $words ) > $count ? implode( ' ', array_slice( $words, 0, $count ) ) . (string) $more : implode( ' ', $words );
	}
}
