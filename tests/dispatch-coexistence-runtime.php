<?php
/**
 * Runtime contract for Lunara Film Dispatch coexistence with unified
 * LUNARA FILM Journal Foundation (alphabetical order, reverse order,
 * standalone operation, and guarded deactivation).
 *
 * Run: php tests/dispatch-coexistence-runtime.php
 */

$root = dirname( __DIR__ );
$checks = 0;

function dispatch_coexist_run( $label, $code, $root ) {
	global $checks;
	$checks++;
	$file = sys_get_temp_dir() . '/lunara-dispatch-coexist-' . getmypid() . '-' . $checks . '.php';
	file_put_contents( $file, $code );
	$cmd = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $file ) . ' ' . escapeshellarg( $root ) . ' 2>&1';
	$out = array();
	$rc  = 0;
	exec( $cmd, $out, $rc );
	@unlink( $file );
	$joined = trim( implode( "\n", $out ) );
	if ( 0 !== $rc || 'OK' !== $joined ) {
		fwrite( STDERR, "FAIL [{$label}]: rc={$rc} output={$joined}\n" );
		exit( 1 );
	}
}

$shared_stubs = <<<'PHP'
$root = $argv[1];
define( 'ABSPATH', $root . DIRECTORY_SEPARATOR );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );

$GLOBALS['d_actions']      = array();
$GLOBALS['d_filters']      = array();
$GLOBALS['d_activate_cb']  = null;
$GLOBALS['d_deactivate_cb'] = null;
$GLOBALS['d_options']      = array();
$GLOBALS['d_scheduled']    = array(
	'lunara_dispatch_scheduled'        => time() + 3600,
	'lunara_dispatch_manual_requested' => time() + 60,
);
$GLOBALS['d_cleared']      = array();
$GLOBALS['d_did_plugins']  = 0;
$GLOBALS['d_can_activate'] = true;

function plugin_dir_path( $f ) { return rtrim( dirname( $f ), '/\\' ) . DIRECTORY_SEPARATOR; }
function plugin_dir_url( $f ) { unset( $f ); return 'https://example.test/wp-content/plugins/lunara-plugin-dispatch/'; }
function is_admin() { return false; }
function did_action( $tag ) { return 'plugins_loaded' === $tag ? $GLOBALS['d_did_plugins'] : 0; }
function add_action( $tag, $cb, $prio = 10, $args = 1 ) { $GLOBALS['d_actions'][ $tag ][] = array( 'cb' => $cb, 'prio' => $prio, 'args' => $args ); }
function add_filter( $tag, $cb, $prio = 10, $args = 1 ) { $GLOBALS['d_filters'][ $tag ][] = array( 'cb' => $cb, 'prio' => $prio, 'args' => $args ); }
function do_action( $tag ) {
	if ( 'plugins_loaded' === $tag ) {
		$GLOBALS['d_did_plugins']++;
	}
	$list = isset( $GLOBALS['d_actions'][ $tag ] ) ? $GLOBALS['d_actions'][ $tag ] : array();
	usort( $list, static function ( $a, $b ) { return $a['prio'] - $b['prio']; } );
	foreach ( $list as $entry ) {
		call_user_func( $entry['cb'] );
	}
}
function register_activation_hook( $f, $cb ) { unset( $f ); $GLOBALS['d_activate_cb'] = $cb; }
function register_deactivation_hook( $f, $cb ) { unset( $f ); $GLOBALS['d_deactivate_cb'] = $cb; }
function current_user_can( $cap ) { return 'activate_plugins' === $cap ? (bool) $GLOBALS['d_can_activate'] : true; }
function wp_clear_scheduled_hook( $hook ) { $GLOBALS['d_cleared'][] = $hook; unset( $GLOBALS['d_scheduled'][ $hook ] ); return 1; }
function wp_next_scheduled( $hook ) { return isset( $GLOBALS['d_scheduled'][ $hook ] ) ? $GLOBALS['d_scheduled'][ $hook ] : false; }
function wp_schedule_event( $time, $rec, $hook ) { unset( $rec ); $GLOBALS['d_scheduled'][ $hook ] = $time; return true; }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['d_options'] ) ? $GLOBALS['d_options'][ $k ] : $d; }
function update_option( $k, $v, $a = false ) { unset( $a ); $GLOBALS['d_options'][ $k ] = $v; return true; }
function apply_filters( $tag, $value ) { unset( $tag ); return $value; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function esc_url_raw( $value, $protocols = null ) { unset( $protocols ); return trim( filter_var( (string) $value, FILTER_SANITIZE_URL ) ); }
function __( $t, $d = 'default' ) { unset( $d ); return $t; }
PHP;

// Scenario 1: Alphabetical order — Dispatch loads first, then Unified JF claims embedded before plugins_loaded prio 15.
dispatch_coexist_run(
	'alphabetical-order-yield',
	"<?php\n{$shared_stubs}\n" . <<<'PHP'
require $root . '/lunara-dispatch.php';

if ( class_exists( 'Lunara_Dispatch_Plugin', false ) ) {
	fwrite( STDERR, 'Deferred Dispatch loaded class before plugins_loaded.' );
	exit( 1 );
}
if ( defined( 'LUNARA_DISPATCH_FILE' ) ) {
	fwrite( STDERR, 'Deferred Dispatch defined LUNARA_DISPATCH_FILE before plugins_loaded.' );
	exit( 1 );
}
$found_prio_15 = false;
foreach ( $GLOBALS['d_actions']['plugins_loaded'] ?? array() as $entry ) {
	if ( 'lunara_dispatch_bootstrap_standalone' === $entry['cb'] && 15 === $entry['prio'] ) {
		$found_prio_15 = true;
	}
}
if ( ! $found_prio_15 ) {
	fwrite( STDERR, 'Standalone bootstrap was not deferred to plugins_loaded priority 15.' );
	exit( 1 );
}

// Simulate Unified Journal Foundation loading next (alphabetically after Dispatch).
define( 'LUNARA_JOURNAL_FOUNDATION_DISPATCH_EMBEDDED', true );

do_action( 'plugins_loaded' );

if ( class_exists( 'Lunara_Dispatch_Plugin', false ) || class_exists( 'Lunara_Dispatch_Pitches', false ) ) {
	fwrite( STDERR, 'Dispatch loaded standalone classes despite embedded JF being active.' );
	exit( 1 );
}

// Retirement notice must show for activate_plugins and stay hidden otherwise.
ob_start();
do_action( 'admin_notices' );
$notice_admin = (string) ob_get_clean();
if ( false === strpos( $notice_admin, 'Lunara Film Dispatch' ) || false === strpos( $notice_admin, 'LUNARA FILM Journal Foundation' ) ) {
	fwrite( STDERR, 'Retirement notice missing expected Lunara Film brand copy.' );
	exit( 1 );
}

$GLOBALS['d_can_activate'] = false;
ob_start();
do_action( 'admin_notices' );
$notice_non_admin = (string) ob_get_clean();
if ( '' !== trim( $notice_non_admin ) ) {
	fwrite( STDERR, 'Retirement notice leaked to user without activate_plugins.' );
	exit( 1 );
}

// Deactivating standalone Dispatch must preserve active embedded crons.
call_user_func( $GLOBALS['d_deactivate_cb'] );
if ( ! empty( $GLOBALS['d_cleared'] ) || ! isset( $GLOBALS['d_scheduled']['lunara_dispatch_scheduled'], $GLOBALS['d_scheduled']['lunara_dispatch_manual_requested'] ) ) {
	fwrite( STDERR, 'Deactivating yielded standalone Dispatch cleared active embedded crons.' );
	exit( 1 );
}

echo 'OK';
PHP,
	$root
);

// Scenario 2: Reverse order — embedded JF already defined constant before lunara-dispatch.php is included.
dispatch_coexist_run(
	'reverse-order-yield',
	"<?php\n{$shared_stubs}\n" . <<<'PHP'
define( 'LUNARA_JOURNAL_FOUNDATION_DISPATCH_EMBEDDED', true );
require $root . '/lunara-dispatch.php';

if ( class_exists( 'Lunara_Dispatch_Plugin', false ) ) {
	fwrite( STDERR, 'Reverse-order Dispatch loaded classes despite embedded guard.' );
	exit( 1 );
}
if ( ! empty( $GLOBALS['d_actions']['plugins_loaded'] ) ) {
	fwrite( STDERR, 'Reverse-order Dispatch registered unnecessary plugins_loaded hook.' );
	exit( 1 );
}

ob_start();
do_action( 'admin_notices' );
$notice = (string) ob_get_clean();
if ( false === strpos( $notice, 'Lunara Film Dispatch' ) ) {
	fwrite( STDERR, 'Reverse-order Dispatch failed to register retirement notice.' );
	exit( 1 );
}

call_user_func( $GLOBALS['d_deactivate_cb'] );
if ( ! empty( $GLOBALS['d_cleared'] ) ) {
	fwrite( STDERR, 'Reverse-order deactivation cleared embedded crons.' );
	exit( 1 );
}

echo 'OK';
PHP,
	$root
);

// Scenario 3: Standalone mode (no embedded JF) — normal load on plugins_loaded prio 15 + activate/deactivate.
dispatch_coexist_run(
	'standalone-normal-mode',
	"<?php\n{$shared_stubs}\n" . <<<'PHP'
$GLOBALS['d_scheduled'] = array();
require $root . '/lunara-dispatch.php';
do_action( 'plugins_loaded' );

if ( ! defined( 'LUNARA_DISPATCH_VERSION' ) || 1 !== preg_match( '/^\d+\.\d+\.\d+$/', LUNARA_DISPATCH_VERSION ) ) {
	fwrite( STDERR, 'Standalone Dispatch failed to define valid LUNARA_DISPATCH_VERSION.' );
	exit( 1 );
}
if ( ! class_exists( 'Lunara_Dispatch_Plugin', false ) || ! class_exists( 'Lunara_Dispatch_Pitches', false ) || ! class_exists( 'Lunara_Dispatch_Blocks', false ) ) {
	fwrite( STDERR, 'Standalone Dispatch failed to load core classes.' );
	exit( 1 );
}
if ( empty( $GLOBALS['d_actions']['rest_api_init'] ) || empty( $GLOBALS['d_actions']['init'] ) || empty( $GLOBALS['d_filters']['lunara_site_studio_surfaces'] ) ) {
	fwrite( STDERR, 'Standalone Dispatch failed to register REST, block, or Site Studio hooks.' );
	exit( 1 );
}

call_user_func( $GLOBALS['d_activate_cb'] );
if ( ! isset( $GLOBALS['d_scheduled']['lunara_dispatch_scheduled'] ) ) {
	fwrite( STDERR, 'Standalone activation failed to schedule lunara_dispatch_scheduled.' );
	exit( 1 );
}

$GLOBALS['d_scheduled']['lunara_dispatch_manual_requested'] = time() + 60;
call_user_func( $GLOBALS['d_deactivate_cb'] );
if ( ! in_array( 'lunara_dispatch_scheduled', $GLOBALS['d_cleared'], true ) || ! in_array( 'lunara_dispatch_manual_requested', $GLOBALS['d_cleared'], true ) ) {
	fwrite( STDERR, 'Standalone deactivation failed to clear Dispatch crons.' );
	exit( 1 );
}

echo 'OK';
PHP,
	$root
);

// Scenario 4: Standalone activation after plugins_loaded already fired (WordPress activate_plugin flow).
dispatch_coexist_run(
	'standalone-activate-after-plugins-loaded',
	"<?php\n{$shared_stubs}\n" . <<<'PHP'
$GLOBALS['d_did_plugins'] = 1;
$GLOBALS['d_scheduled']   = array();
require $root . '/lunara-dispatch.php';

if ( ! class_exists( 'Lunara_Dispatch_Plugin', false ) ) {
	fwrite( STDERR, 'Standalone Dispatch did not bootstrap immediately when included after plugins_loaded.' );
	exit( 1 );
}
call_user_func( $GLOBALS['d_activate_cb'] );
if ( ! isset( $GLOBALS['d_scheduled']['lunara_dispatch_scheduled'] ) ) {
	fwrite( STDERR, 'Activation after plugins_loaded skipped Lunara_Dispatch_Plugin::on_activate().' );
	exit( 1 );
}

echo 'OK';
PHP,
	$root
);

// Scenario 5: Defense-in-depth direct Lunara_Dispatch_Plugin::on_deactivate() guard when embedded is active.
dispatch_coexist_run(
	'direct-on-deactivate-guard',
	"<?php\n{$shared_stubs}\n" . <<<'PHP'
define( 'LUNARA_JOURNAL_FOUNDATION_DISPATCH_EMBEDDED', true );
require $root . '/includes/class-plugin.php';
Lunara_Dispatch_Plugin::on_deactivate();
if ( ! empty( $GLOBALS['d_cleared'] ) || ! isset( $GLOBALS['d_scheduled']['lunara_dispatch_scheduled'], $GLOBALS['d_scheduled']['lunara_dispatch_manual_requested'] ) ) {
	fwrite( STDERR, 'Direct Lunara_Dispatch_Plugin::on_deactivate() cleared crons while embedded JF was active.' );
	exit( 1 );
}

echo 'OK';
PHP,
	$root
);

fwrite( STDOUT, "Dispatch coexistence runtime passed: {$checks} scenarios.\n" );
