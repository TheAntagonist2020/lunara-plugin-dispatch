<?php
/**
 * A whole Dispatch run with every outside service replaced. A helper, not a
 * test: CI skips *-fixture.php.
 *
 * The real Lunara_Dispatch_Plugin, publish gate and health classes run. The
 * feeds, the source reader, the model, the post builder and the image step
 * are stand-ins a test scripts. Journal Foundation is present and compatible
 * unless the test changes Lunara_Dispatch_Control_Plane_Client.
 *
 * Requires nothing. A test sets $GLOBALS['dispatch_test']['now'] and calls
 * harness_plugin().
 */

$harness_root = dirname( __DIR__ );
define( 'ABSPATH', $harness_root . DIRECTORY_SEPARATOR );
define( 'LUNARA_DISPATCH_DIR', $harness_root . DIRECTORY_SEPARATOR );
define( 'LUNARA_DISPATCH_VERSION', 'fixture' );

$GLOBALS['dispatch_test'] = array(
	'now'     => strtotime( '2026-12-01T18:00:00+00:00' ),
	'options' => array( 'admin_email' => 'editor@example.test' ),
	'hooks'   => array(),
	'events'  => array(),
	'checks'  => 0,
	'caps'    => array( 'manage_options' ),
);

class WP_Error {
	private $code;
	private $message;
	public function __construct( $code = '', $message = '' ) {
		$this->code    = $code;
		$this->message = $message;
	}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
}

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function is_admin() { return false; }
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	unset( $priority, $args );
	$GLOBALS['dispatch_test']['hooks'][ $hook ][] = $callback;
	return true;
}
function add_action( $hook, $callback, $priority = 10, $args = 1 ) { return add_filter( $hook, $callback, $priority, $args ); }
function __( $value ) { return $value; }
function wp_generate_uuid4() { static $n = 0; return 'run-' . ( ++$n ); }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_cache_delete() { return true; }
function absint( $value ) { return abs( (int) $value ); }
function sanitize_textarea_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_http_validate_url( $url ) { return $url; }
function wp_next_scheduled( $hook ) { return isset( $GLOBALS['dispatch_test']['events'][ $hook ] ) ? $GLOBALS['dispatch_test']['events'][ $hook ] : false; }
function wp_schedule_single_event( $time, $hook ) { $GLOBALS['dispatch_test']['events'][ $hook ] = $time; return true; }
function wp_schedule_event( $time, $recurrence, $hook ) { unset( $recurrence ); $GLOBALS['dispatch_test']['events'][ $hook ] = $time; return true; }
function spawn_cron() { return true; }
function add_option( $key, $value ) {
	if ( array_key_exists( $key, $GLOBALS['dispatch_test']['options'] ) ) {
		return false;
	}
	$GLOBALS['dispatch_test']['options'][ $key ] = $value;
	return true;
}

// A cooperative options table: the worker lock is granted, heartbeats and
// release succeed, as they would for the only running worker.
class Harness_Wpdb {
	public $options = 'wp_options';
	public function prepare( $query, ...$args ) { return array( $query, $args ); }
	public function get_var( $prepared ) {
		return isset( $GLOBALS['dispatch_test']['options'][ $prepared[1][0] ] ) ? $GLOBALS['dispatch_test']['options'][ $prepared[1][0] ] : null;
	}
	public function query( $prepared ) {
		$options = &$GLOBALS['dispatch_test']['options'];
		list( $sql, $args ) = $prepared;
		if ( 0 === strpos( $sql, 'UPDATE' ) ) {
			if ( ( isset( $options[ $args[1] ] ) ? $options[ $args[1] ] : null ) !== $args[2] ) {
				return 0;
			}
			$changed            = $options[ $args[1] ] !== $args[0];
			$options[ $args[1] ] = $args[0];
			return $changed ? 1 : 0;
		}
		if ( 0 === strpos( $sql, 'DELETE' ) && ( isset( $options[ $args[0] ] ) ? $options[ $args[0] ] : null ) === $args[1] ) {
			unset( $options[ $args[0] ] );
			return 1;
		}
		return 0;
	}
}
$wpdb = new Harness_Wpdb();

class Lunara_Journal_Control_Plane {}

class Lunara_Dispatch_Control_Plane_Client {
	public static $present   = true;
	public static $available = true;
	public static $enabled   = true;
	public static $schedule  = 'every_4_hours';
	public static function foundation_present() { return self::$present; }
	public static function available() { return self::$present && self::$available; }
	public static function enabled() { return self::$enabled; }
	public static function schedule() { return self::$schedule; }
	public static function provider() { return 'claude'; }
	public static function model_for_provider() { return 'claude-opus-5'; }
	public static function post_status() { return 'draft'; }
	// For a test that runs the real post builder: the prompts it hashes, and
	// Foundation's ingest behind the same filter the real client calls.
	public static function system_prompt() { return 'system prompt'; }
	public static function user_directive_prompt() { return 'user directive'; }
	public static function ingest_foundation_draft( array $payload ) { return apply_filters( 'lunara_journal_foundation_ingest', null, $payload ); }
	public static function runtime_config() {
		return self::available()
			? array( 'protocol_version' => '1.2.2', 'enabled' => self::$enabled, 'config_version' => '9' )
			: array( 'protocol_version' => '2.0.0', 'enabled' => false, 'protocol_error' => 'Unsupported Journal Foundation protocol.' );
	}
}

/** One source story, published an hour before the default clock. */
function harness_story( $n, array $extra = array() ) {
	return array_merge( array(
		'title'        => "Story $n",
		'url'          => "https://example.com/story-$n",
		'description'  => "What the outlet reported about story $n.",
		'source_label' => 'Example Trade',
		'fingerprint'  => md5( "https://example.com/story-$n" ),
		'published_at' => '2026-12-01T17:00:00+00:00',
		'priority'     => 5,
	), $extra );
}

// A feed that behaves like the real one: a story marked seen is not offered again.
class Harness_Feed {
	public $calls  = 0;
	public $items  = array();
	public $seen   = array();
	public $errors = array();
	public $stale  = 0;
	public function fetch_all() {
		$this->calls++;
		$fresh = array();
		foreach ( $this->items as $item ) {
			if ( ! in_array( $item['url'], $this->seen, true ) ) {
				$fresh[] = $item;
			}
		}
		return array( 'items' => $fresh, 'skipped_duplicates' => 0, 'skipped_stale' => $this->stale, 'errors' => $this->errors );
	}
	public function mark_seen( array $items ) {
		foreach ( $items as $item ) {
			$this->seen[] = $item['url'];
		}
	}
	public function load_seen_sources() { return array(); }
}

class Harness_Reader {
	public function hydrate_items( array $items ) {
		foreach ( $items as $index => $item ) {
			$items[ $index ]['full_context_status'] = 'ready';
			$items[ $index ]['full_context']        = 'The full text of ' . $item['title'] . '.';
		}
		return array( 'items' => $items, 'ready' => count( $items ), 'fallback' => 0, 'cache_hits' => 0, 'errors' => array() );
	}
}

// The model: each call takes the next scripted answer, a string or a WP_Error.
class Harness_AI {
	public $script = array();
	public $inputs = array();
	public function generate( $news_data, array $revision = array() ) {
		unset( $revision );
		$this->inputs[] = (string) $news_data;
		return empty( $this->script ) ? '<h3>A Headline of Enough Words Here</h3><p>Body.</p>' : array_shift( $this->script );
	}
	public function get_last_usage() { return array( 'provider' => 'claude', 'effective_model' => 'claude-opus-5' ); }
}

// The builder files one draft per run and remembers what it was handed.
class Harness_Builder {
	public $next_id  = 500;
	public $html     = array();
	public $contexts = array();
	public $gates    = array();
	public function get_target_post_type() { return 'journal'; }
	public function split_into_individual_posts( $generated, $map, $type, $status, $context ) {
		unset( $map, $type, $status );
		$this->html[]     = $generated;
		$this->contexts[] = $context;
		return array( ++$this->next_id );
	}
	public function get_last_topic_duplicate_skips() { return array(); }
	public function get_last_quality_gate_skips() { return array(); }
	public function get_last_insertion_failures() { return array(); }
	public function get_last_publish_gates() { return $this->gates; }
}

class Harness_Images {
	public function assign_images_to_posts() { return array( 'sideloaded' => 0, 'matched' => 0 ); }
}

function harness_check( $ok, $message ) {
	$GLOBALS['dispatch_test']['checks']++;
	if ( ! $ok ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'dispatch-wp-stubs-fixture.php';
require_once $harness_root . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'class-source-packet-builder.php';
require_once $harness_root . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'class-plugin.php';

/** The real plugin with fresh stand-ins for every outside service. */
function harness_plugin() {
	$plugin                = Lunara_Dispatch_Plugin::instance();
	$plugin->feed_fetcher  = new Harness_Feed();
	$plugin->source_reader = new Harness_Reader();
	$plugin->ai_client     = new Harness_AI();
	$plugin->post_builder  = new Harness_Builder();
	$plugin->image_handler = new Harness_Images();
	return $plugin;
}
