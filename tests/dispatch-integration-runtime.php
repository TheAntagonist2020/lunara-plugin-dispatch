<?php
/**
 * Runtime contract checks for Dispatch -> Journal Foundation integration.
 * Run: php tests/dispatch-integration-runtime.php
 */

$root = dirname( __DIR__ );
$failures = array();

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', $root . DIRECTORY_SEPARATOR );
}
if ( ! defined( 'LUNARA_DISPATCH_VERSION' ) ) {
    define( 'LUNARA_DISPATCH_VERSION', '3.4.0' );
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
    define( 'HOUR_IN_SECONDS', 3600 );
}

class WP_Error {
    private $code;
    private $message;

    public function __construct( $code = '', $message = '' ) {
        $this->code = $code;
        $this->message = $message;
    }

    public function get_error_code() {
        return $this->code;
    }

    public function get_error_message() {
        return $this->message;
    }
}

function is_wp_error( $value ) {
    return $value instanceof WP_Error;
}

function sanitize_text_field( $value ) {
    return trim( strip_tags( (string) $value ) );
}

function sanitize_textarea_field( $value ) {
    return sanitize_text_field( $value );
}

function sanitize_key( $value ) {
    return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}

function esc_url_raw( $value ) {
    return filter_var( (string) $value, FILTER_SANITIZE_URL );
}

function absint( $value ) {
    return abs( (int) $value );
}

function wp_strip_all_tags( $value ) {
    return strip_tags( (string) $value );
}

function wp_kses_post( $value ) {
    return (string) $value;
}

function wp_trim_words( $text, $count = 55, $more = null ) {
    $words = preg_split( '/\s+/', trim( strip_tags( (string) $text ) ) );
    return count( $words ) > $count ? implode( ' ', array_slice( $words, 0, $count ) ) . (string) $more : implode( ' ', $words );
}

// Foundation sanitizer is a service boundary here; its real HTML behavior is
// covered in Foundation. This spy proves Dispatch delegates and stops on error.
class Lunara_Journal_Ingest_HTML {
    public static $calls = 0;
    public static $error = null;
    public static function sanitize( $html ) {
        self::$calls++;
        return self::$error ?: (string) $html;
    }
}
function post_type_exists( $type ) { return 'journal' === $type; }
function get_current_user_id() { return 1; }
function get_posts( $args ) { return array(); }
function sanitize_title( $value ) { return strtolower( str_replace( ' ', '-', $value ) ); }

function current_time( $type, $gmt = false ) {
    unset( $gmt );
    return 'mysql' === $type ? '2026-07-12 12:00:00' : 0;
}

function get_bloginfo( $field ) {
    return 'charset' === $field ? 'UTF-8' : '';
}

function remove_accents( $value ) {
    return (string) $value;
}

function wp_parse_url( $url, $component = -1 ) {
    return parse_url( (string) $url, $component );
}

function untrailingslashit( $value ) {
    return rtrim( (string) $value, "/\\" );
}

function wp_http_validate_url( $url ) {
    return false !== filter_var( (string) $url, FILTER_VALIDATE_URL );
}

$dispatch_test_transients = array();
function get_transient( $key ) {
    global $dispatch_test_transients;
    return array_key_exists( $key, $dispatch_test_transients ) ? $dispatch_test_transients[ $key ] : false;
}

function set_transient( $key, $value, $expiration ) {
    global $dispatch_test_transients;
    unset( $expiration );
    $dispatch_test_transients[ $key ] = $value;
    return true;
}

function wp_safe_remote_get( $url, $args = array() ) {
    unset( $args );
    if ( 'https://example.com/source-story' === $url ) {
        return array(
            'response' => array( 'code' => 200 ),
            'body' => '<html><head><meta property="og:image" content="http://cdn.example.com/source-lead.jpg?w=1200&amp;h=675"></head></html>',
        );
    }
    return new WP_Error( 'unexpected_url', 'Unexpected test URL.' );
}

function wp_remote_retrieve_response_code( $response ) {
    return (int) ( $response['response']['code'] ?? 0 );
}

function wp_remote_retrieve_body( $response ) {
    return (string) ( $response['body'] ?? '' );
}

function get_option( $key, $default = false ) {
    unset( $key );
    return $default;
}

function get_post_type( $post_id ) {
    return 91 === (int) $post_id ? 'journal' : 'post';
}

function get_post_status( $post_id ) {
    return 91 === (int) $post_id ? 'draft' : 'publish';
}

$dispatch_filter_handler = null;
$dispatch_filter_calls = array();
$http_args_callback = null;
// The Foundation ingest handler answers the ingest hook only. The run clock
// (3.5.0) is fixed one hour after the source story's publication time.
$dispatch_test_now = strtotime( '2026-08-14T18:11:23+00:00' );
$dispatch_feed_lifetime_callback = null;
$dispatch_feed_lifetime_at_fetch = null;
function apply_filters( $hook, $value, ...$args ) {
    global $dispatch_filter_handler, $dispatch_filter_calls, $dispatch_test_now;
    if ( 'lunara_dispatch_now' === $hook ) {
        return $dispatch_test_now;
    }
    if ( 'lunara_journal_foundation_ingest' !== $hook ) {
        return $value;
    }
    $dispatch_filter_calls[] = array( $hook, $value, $args );
    if ( is_callable( $dispatch_filter_handler ) ) {
        return $dispatch_filter_handler( $value, ...$args );
    }
    return $value;
}

function add_filter( $hook, $callback ) {
    global $http_args_callback, $dispatch_feed_lifetime_callback;
    if ( 'http_request_args' === $hook ) {
        $http_args_callback = $callback;
    }
    if ( 'wp_feed_cache_transient_lifetime' === $hook ) {
        $dispatch_feed_lifetime_callback = $callback;
    }
    return true;
}

function remove_filter( $hook, $callback ) {
    global $http_args_callback, $dispatch_feed_lifetime_callback;
    if ( 'http_request_args' === $hook && $http_args_callback === $callback ) {
        $http_args_callback = null;
    }
    if ( 'wp_feed_cache_transient_lifetime' === $hook && $dispatch_feed_lifetime_callback === $callback ) {
        $dispatch_feed_lifetime_callback = null;
    }
    return true;
}

// WordPress asks the lifetime filter how long to keep the feed while it
// fetches. 12 hours is its own default.
function fetch_feed( $url ) {
    global $http_args_callback, $dispatch_feed_lifetime_callback, $dispatch_feed_lifetime_at_fetch;
    $dispatch_feed_lifetime_at_fetch = is_callable( $dispatch_feed_lifetime_callback ) ? $dispatch_feed_lifetime_callback( 12 * HOUR_IN_SECONDS, $url ) : 12 * HOUR_IN_SECONDS;
    return is_callable( $http_args_callback ) ? $http_args_callback( array(), $url ) : array();
}

class Dispatch_Runtime_Feed_Author {
    private $name;

    public function __construct( $name ) {
        $this->name = $name;
    }

    public function get_name() {
        return $this->name;
    }
}

class Dispatch_Runtime_Feed_Item {
    public $requested_date_format = '';
    private $date;
    private $author;
    private $creator;

    public function __construct( $date = '', $author = null, $creator = '' ) {
        $this->date = $date;
        $this->author = $author;
        $this->creator = $creator;
    }

    public function get_date( $format ) {
        $this->requested_date_format = $format;
        return $this->date;
    }

    public function get_author() {
        return $this->author;
    }

    public function get_item_tags( $namespace, $tag ) {
        if ( 'http://purl.org/dc/elements/1.1/' === $namespace && 'creator' === $tag && '' !== $this->creator ) {
            return array( array( 'data' => $this->creator ) );
        }
        return array();
    }
}

class Lunara_Journal_Control_Plane {
    public static $runtime = array(
        'protocol_version' => '1.2.1',
        'enabled' => true,
    );

    public static function get_dispatch_runtime_config() {
        return self::$runtime;
    }
}

function dispatch_runtime_assert( $condition, $message, &$failures ) {
    if ( ! $condition ) {
        $failures[] = $message;
    }
}

// Post meta (the publish-gate verdict) and the remaining stand-ins.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'dispatch-wp-stubs-fixture.php';
require_once $root . DIRECTORY_SEPARATOR . 'includes/class-control-plane-client.php';
require_once $root . DIRECTORY_SEPARATOR . 'includes/class-journal-ingest-bridge.php';
require_once $root . DIRECTORY_SEPARATOR . 'includes/class-post-builder.php';
require_once $root . DIRECTORY_SEPARATOR . 'includes/class-prompts.php';
require_once $root . DIRECTORY_SEPARATOR . 'includes/class-source-packet-builder.php';
require_once $root . DIRECTORY_SEPARATOR . 'includes/class-image-handler.php';
require_once $root . DIRECTORY_SEPARATOR . 'includes/class-feed-fetcher.php';

$context = array(
    'run_id' => 'run-first',
    'provider' => 'openai',
    'model' => 'gpt-test',
    'config_version' => 'config-9',
    'prompt_version' => 'prompt-4',
    'section' => 'Industry',
    'topics' => array( 'Distribution', 'Festival' ),
    'item_type' => 'dispatch',
    'items' => array(
        array(
            'title' => 'A Film Finds Distribution',
            'description' => 'Festival acquisition and distribution news.',
            'url' => 'https://example.com/story',
            'fingerprint' => 'source-fingerprint-1',
            'source_label' => 'Example Trade',
            'published_at' => '2026-08-14T17:11:23+00:00',
            'source_author' => 'Garth Franklin',
        ),
    ),
);
$payload = Lunara_Dispatch_Journal_Ingest_Bridge::build_payload(
    'A Film Finds Distribution',
    '<p>A complete generated Journal draft.</p>',
    $context,
    0
);
$retry_context = $context;
$retry_context['run_id'] = 'run-retry';
$retry_payload = Lunara_Dispatch_Journal_Ingest_Bridge::build_payload(
    'A Film Finds Distribution',
    '<p>A complete generated Journal draft.</p>',
    $retry_context,
    0
);

dispatch_runtime_assert( ! empty( $payload['idempotency_key'] ), 'payload idempotency key is missing', $failures );
dispatch_runtime_assert( $payload['idempotency_key'] === $retry_payload['idempotency_key'], 'retry changed the source-stable idempotency key', $failures );
$next_section_payload = Lunara_Dispatch_Journal_Ingest_Bridge::build_payload(
    'A Second Angle on Distribution',
    '<p>A distinct generated section using the same canonical source.</p>',
    $context,
    1
);
dispatch_runtime_assert( $payload['idempotency_key'] !== $next_section_payload['idempotency_key'], 'different generated sections using the same source collapsed onto one idempotency key', $failures );
$source_packet_context = $context;
$source_packet_context['source_packet_mode'] = true;
$source_packet_first = Lunara_Dispatch_Journal_Ingest_Bridge::build_payload(
    'A Film Finds Distribution',
    '<p>A deterministic source packet.</p>',
    $source_packet_context,
    0
);
$source_packet_reordered = Lunara_Dispatch_Journal_Ingest_Bridge::build_payload(
    'A Film Finds Distribution',
    '<p>A deterministic source packet.</p>',
    $source_packet_context,
    7
);
dispatch_runtime_assert( $source_packet_first['idempotency_key'] === $source_packet_reordered['idempotency_key'], 'source-packet retry changed idempotency when batch order changed', $failures );
dispatch_runtime_assert( ! isset( $payload['status'] ) && ! isset( $payload['post_status'] ), 'payload attempts to choose a post status', $failures );
dispatch_runtime_assert( isset( $payload['featured_media'] ) && 0 === $payload['featured_media'], 'payload featured_media default is not explicit', $failures );
dispatch_runtime_assert( 'Industry' === $payload['classification']['section'], 'classification section was not preserved', $failures );
dispatch_runtime_assert( 'openai' === $payload['provenance']['provider'], 'provenance provider was not preserved', $failures );
dispatch_runtime_assert( 1 === count( $payload['source_items'] ), 'payload did not select one canonical source item', $failures );
dispatch_runtime_assert( '2026-08-14T17:11:23+00:00' === $payload['source_items'][0]['source_published_at'], 'feed publication date did not reach the Foundation source payload', $failures );
dispatch_runtime_assert( 'Garth Franklin' === $payload['source_items'][0]['source_author'], 'feed author did not reach the Foundation source payload', $failures );
$untraceable_payload = $payload;
$untraceable_payload['source_items'] = array();
$untraceable = Lunara_Dispatch_Journal_Ingest_Bridge::ingest_payload( $untraceable_payload );
dispatch_runtime_assert( is_wp_error( $untraceable ) && 'lunara_dispatch_source_required' === $untraceable->get_error_code(), 'Journal ingest accepted an untraceable draft without a canonical source', $failures );

$fallback_context = $context;
$fallback_context['items'][] = array(
    'title' => 'Unrelated Second Source',
    'description' => 'A different subject with no matching words.',
    'url' => 'https://example.com/second-story',
    'fingerprint' => 'source-fingerprint-2',
    'source_label' => 'Second Trade',
);
$fallback_first = Lunara_Dispatch_Journal_Ingest_Bridge::build_payload( 'Nebula Quartz', '<p>Obsidian cadence.</p>', $fallback_context, 0 );
$fallback_second = Lunara_Dispatch_Journal_Ingest_Bridge::build_payload( 'Velvet Cobalt', '<p>Saffron geometry.</p>', $fallback_context, 1 );
dispatch_runtime_assert( $fallback_first['idempotency_key'] !== $fallback_second['idempotency_key'], 'zero-overlap source matching collapsed separate sections onto one draft', $failures );

Lunara_Journal_Control_Plane::$runtime = array( 'protocol_version' => '2.0.0', 'enabled' => true );
$incompatible = Lunara_Dispatch_Control_Plane_Client::runtime_config();
dispatch_runtime_assert( empty( $incompatible['enabled'] ) && ! empty( $incompatible['protocol_error'] ), 'incompatible protocol did not fail closed', $failures );

Lunara_Journal_Control_Plane::$runtime = array( 'protocol_version' => '1.2.1', 'enabled' => true );
$dispatch_filter_handler = static function ( $initial, $incoming ) {
    if ( null !== $initial ) {
        return new WP_Error( 'bad_initial', 'Ingest initial filter value was not null.' );
    }
    return array(
        'post_id' => 91,
        'created' => true,
        'post_status' => 'draft',
        'idempotency_key' => $incoming['idempotency_key'],
    );
};
$result = Lunara_Dispatch_Control_Plane_Client::ingest_foundation_draft( $payload );
dispatch_runtime_assert( ! is_wp_error( $result ) && 91 === $result['post_id'], 'valid Foundation response was rejected', $failures );
dispatch_runtime_assert( 'draft' === $result['post_status'], 'verified Foundation result lost draft status', $failures );
dispatch_runtime_assert( 'lunara_journal_foundation_ingest' === $dispatch_filter_calls[0][0], 'wrong Foundation ingest filter was called', $failures );

$dispatch_filter_handler = static function () {
    return null;
};
$unhandled = Lunara_Dispatch_Control_Plane_Client::ingest_foundation_draft( $payload );
dispatch_runtime_assert( is_wp_error( $unhandled ) && 'lunara_dispatch_ingest_unhandled' === $unhandled->get_error_code(), 'missing Foundation handler did not stop ingestion', $failures );

$dispatch_filter_handler = static function () use ( $payload ) {
    return array(
        'post_id' => 91,
        'created' => true,
        'post_status' => 'draft',
        'idempotency_key' => $payload['idempotency_key'] . '-wrong',
    );
};
$unsafe = Lunara_Dispatch_Control_Plane_Client::ingest_foundation_draft( $payload );
dispatch_runtime_assert( is_wp_error( $unsafe ) && 'lunara_dispatch_ingest_unsafe' === $unsafe->get_error_code(), 'mismatched Foundation idempotency response was accepted', $failures );

$migration = ( new Lunara_Dispatch_Post_Builder() )->migrate_roundups( false, 100 );
dispatch_runtime_assert( ! empty( $migration['disabled'] ) && 0 === $migration['created'], 'legacy split migration is not quarantined', $failures );

$image_handler = new Lunara_Dispatch_Image_Handler();
$source_image_method = new ReflectionMethod( $image_handler, 'item_has_source_story_image' );
$source_image_item = array(
    'image_url' => 'https://example.com/image.jpg',
    'image_origin' => 'article_open_graph',
    'image_source_verified' => true,
    'url' => 'https://example.com/story',
    'source_label' => 'Example Trade',
    'image_blocked' => false,
);
dispatch_runtime_assert( true === $source_image_method->invoke( $image_handler, $source_image_item ), 'exact source-story image provenance was rejected', $failures );
unset( $source_image_item['url'] );
dispatch_runtime_assert( false === $source_image_method->invoke( $image_handler, $source_image_item ), 'image import was allowed without its source story URL', $failures );
dispatch_runtime_assert( 0 === $image_handler->sideload( 'https://example.com/image.jpg', 0, 'Image', '', 'Example Trade', '', '', '', 'article_open_graph' ), 'sideload continued without an exact source story URL', $failures );

$exact_match_method = new ReflectionMethod( $image_handler, 'find_exact_source_item_index' );
$exact_items = array(
    array( 'url' => 'https://example.com/other-story' ),
    array( 'url' => 'https://example.com/story/' ),
);
$exact_index = $exact_match_method->invoke(
    $image_handler,
    array( 'https://example.com/story' ),
    $exact_items,
    array( 0 => array( 'other' ), 1 => array( 'story' ) ),
    array()
);
dispatch_runtime_assert( 1 === $exact_index, 'canonical source URL did not win exact image matching before keyword fallback', $failures );

$feed_fetcher = new Lunara_Dispatch_Feed_Fetcher();
$has_date_extractor = method_exists( $feed_fetcher, 'extract_source_published_at' );
$has_author_extractor = method_exists( $feed_fetcher, 'extract_source_author' );
dispatch_runtime_assert( $has_date_extractor, 'RSS publication date extractor is missing', $failures );
dispatch_runtime_assert( $has_author_extractor, 'RSS source author extractor is missing', $failures );
if ( $has_date_extractor && $has_author_extractor ) {
    $date_method = new ReflectionMethod( $feed_fetcher, 'extract_source_published_at' );
    $author_method = new ReflectionMethod( $feed_fetcher, 'extract_source_author' );
    $feed_item = new Dispatch_Runtime_Feed_Item(
        '2026-08-14T17:11:23+00:00',
        new Dispatch_Runtime_Feed_Author( 'Garth Franklin' )
    );
    dispatch_runtime_assert( '2026-08-14T17:11:23+00:00' === $date_method->invoke( $feed_fetcher, $feed_item ), 'RSS publication date was not preserved as explicit-offset ISO-8601', $failures );
    dispatch_runtime_assert( DATE_ATOM === $feed_item->requested_date_format, 'RSS date extraction did not request SimplePie DATE_ATOM output', $failures );
    dispatch_runtime_assert( 'Garth Franklin' === $author_method->invoke( $feed_fetcher, $feed_item ), 'SimplePie source author was not preserved', $failures );
    $long_author = str_repeat( 'A', 400 );
    $bounded_author = $author_method->invoke( $feed_fetcher, new Dispatch_Runtime_Feed_Item( '', new Dispatch_Runtime_Feed_Author( $long_author ) ) );
    dispatch_runtime_assert( 250 === strlen( $bounded_author ), 'RSS source author was not capped at 250 characters', $failures );
    $creator_item = new Dispatch_Runtime_Feed_Item( '', null, '  Jane Doe  ' );
    dispatch_runtime_assert( 'Jane Doe' === $author_method->invoke( $feed_fetcher, $creator_item ), 'Dublin Core creator fallback was not preserved', $failures );
    dispatch_runtime_assert( '' === $date_method->invoke( $feed_fetcher, new stdClass() ), 'malformed feed item produced a publication date', $failures );
    dispatch_runtime_assert( '' === $author_method->invoke( $feed_fetcher, new stdClass() ), 'malformed feed item produced a source author', $failures );
}
$feed_method = new ReflectionMethod( $feed_fetcher, 'fetch_bounded_feed' );
$feed_args = $feed_method->invoke( $feed_fetcher, 'https://example.com/feed.xml' );
dispatch_runtime_assert( Lunara_Dispatch_Feed_Fetcher::MAX_FEED_BYTES === $feed_args['limit_response_size'], 'feed response byte budget was not applied', $failures );
dispatch_runtime_assert( true === $feed_args['reject_unsafe_urls'] && 2 === $feed_args['redirection'], 'feed HTTP safety arguments were not applied', $failures );
dispatch_runtime_assert( null === $http_args_callback, 'temporary feed HTTP filter leaked after fetch', $failures );
// 3.5.0: a Dispatch feed read keeps the feed for 30 minutes, and only for
// that read. Any other feed reader on the site keeps the WordPress default.
dispatch_runtime_assert( 30 * 60 === $dispatch_feed_lifetime_at_fetch, 'a Dispatch feed read did not ask for a 30-minute feed cache', $failures );
dispatch_runtime_assert( null === $dispatch_feed_lifetime_callback, 'the 30-minute feed cache leaked past the Dispatch feed read', $failures );
fetch_feed( 'https://example.com/another-plugin-feed.xml' );
dispatch_runtime_assert( 12 * HOUR_IN_SECONDS === $dispatch_feed_lifetime_at_fetch, 'a feed read outside Dispatch lost the WordPress default cache time', $failures );
$source_origin = '';
$source_image = $feed_fetcher->resolve_source_story_image( 'https://example.com/source-story', $source_origin );
dispatch_runtime_assert( 'https://cdn.example.com/source-lead.jpg' === $source_image, 'source-story Open Graph image was not normalized correctly', $failures );
dispatch_runtime_assert( 'article_open_graph' === $source_origin, 'source-story Open Graph origin was not retained', $failures );

dispatch_runtime_assert( Lunara_Journal_Ingest_HTML::$calls > 0, 'Dispatch bypassed the canonical Foundation sanitizer', $failures );
dispatch_runtime_assert( 'unchecked' === $payload['fields']['journal_validation_status'], 'HTML normalization incorrectly marked editorial validation complete', $failures );
// 3.5.0: the field map travels as "fields". "acf" is the same map for one
// release, so a Journal Foundation that still reads the old name loses nothing.
dispatch_runtime_assert( isset( $payload['fields'], $payload['acf'] ) && $payload['fields'] === $payload['acf'] && ! empty( $payload['fields']['journal_source_items'] ), 'the field map is not sent under "fields" with "acf" as the same map', $failures );
dispatch_runtime_assert( ! isset( $payload['meta_input']['dispatch_verified_at'] ) && ! isset( $payload['meta_input']['dispatch_ai_model'] ), 'Dispatch invented verification/model metadata', $failures );
Lunara_Journal_Ingest_HTML::$error = new WP_Error( 'lunara_ingest_executable_html', 'Unsafe source HTML.' );
$rejected_payload = Lunara_Dispatch_Journal_Ingest_Bridge::build_payload( 'Source story', '<script>bad</script>', $context );
dispatch_runtime_assert( is_wp_error( $rejected_payload ) && 'lunara_ingest_executable_html' === $rejected_payload->get_error_code(), 'Bridge swallowed the sanitizer rejection', $failures );
$before_rejected_write = count( $dispatch_filter_calls );
$rejecting_builder = new Lunara_Dispatch_Post_Builder();
$rejected = $rejecting_builder->split_into_individual_posts(
    '<h2>Source story</h2>' . Lunara_Dispatch_Source_Packet_Builder::MARKER . '<p>Reporting lead.</p><p>Reporting context.</p><p>Original report: <a href="https://example.com/story">Source</a></p>',
    array(), 'journal', 'draft', array_merge( $context, array( 'source_packet_mode' => true ) )
);
dispatch_runtime_assert( array() === $rejected && 1 === count( $rejecting_builder->get_last_insertion_failures() ), 'Post Builder did not surface the rejected input as an insertion failure', $failures );
dispatch_runtime_assert( $before_rejected_write === count( $dispatch_filter_calls ), 'Rejected content reached the Foundation write filter', $failures );
Lunara_Journal_Ingest_HTML::$error = null;

// 3.4.6: the exact answer shape the Control Plane asks for (one <h3> entry, no
// <hr>) goes through the real builder, its gates and the bridge, and becomes
// exactly one Foundation draft with the headline as its title.
$single_entry_writes = array();
$dispatch_filter_handler = static function ( $initial, $incoming ) use ( &$single_entry_writes ) {
    unset( $initial );
    $single_entry_writes[] = $incoming;
    return array(
        'post_id' => 91,
        'created' => true,
        'post_status' => 'draft',
        'idempotency_key' => $incoming['idempotency_key'],
    );
};
$single_entry_html = '<h3>A Film Finds Distribution, and the Terms Are the Story</h3>'
    . '<p>Example Trade reports that the festival drama closed its distribution deal this week, and the studio is taking the theatrical window seriously for once. That is the part worth your attention, because the director spent a year saying the movie needed a real release.</p>'
    . '<p>The acquisition covers a theatrical run before streaming, according to the report. The festival premiere drew the kind of reviews that give a small movie leverage, and the distributor is paying for that leverage instead of burying the film on a platform.</p>'
    . '<p>I think this is the right fight. A drama like this lives or dies on whether an audience can find it in a theater in its first month. Does a real release still change what a small film becomes, or has the audience already moved on?</p>';
$single_builder = new Lunara_Dispatch_Post_Builder();
$single_ids     = $single_builder->split_into_individual_posts( $single_entry_html, array(), 'journal', 'draft', $context );
dispatch_runtime_assert( array( 91 ) === $single_ids, 'one <h3> entry with no <hr> did not become one Foundation draft: ' . json_encode( array( $single_ids, $single_builder->get_last_quality_gate_skips(), $single_builder->get_last_insertion_failures() ) ), $failures );
dispatch_runtime_assert( 1 === count( $single_entry_writes ), 'the single entry did not reach the Foundation write filter exactly once', $failures );
if ( 1 === count( $single_entry_writes ) ) {
    $single_write = $single_entry_writes[0];
    dispatch_runtime_assert( 'A Film Finds Distribution, and the Terms Are the Story' === ( $single_write['title'] ?? '' ), 'the single entry headline did not become the draft title', $failures );
    dispatch_runtime_assert( false === stripos( (string) ( $single_write['content'] ?? '' ), '<h3' ), 'the single entry headline is repeated in the draft body', $failures );
    dispatch_runtime_assert( 'https://example.com/story' === ( $single_write['source_items'][0]['source_url'] ?? '' ), 'the single entry draft lost its source URL', $failures );

    // 3.5.0: the body ends with the linked source credit, in the body and in
    // the stored original copy. The excerpt and the deck are not the credit.
    $credit = '<p>Source: <a href="https://example.com/story" rel="noopener noreferrer">Example Trade</a></p>';
    $content = (string) ( $single_write['content'] ?? '' );
    dispatch_runtime_assert( strlen( $content ) - strlen( $credit ) === strrpos( $content, $credit ) && 1 === substr_count( $content, 'https://example.com/story' ), 'the draft body does not end with one linked source credit', $failures );
    dispatch_runtime_assert( $content === ( $single_write['fields']['journal_original_dispatch_copy'] ?? '' ), 'the stored original copy differs from the filed body', $failures );
    dispatch_runtime_assert( false === strpos( (string) ( $single_write['excerpt'] ?? '' ), 'Source:' ) && 0 === strpos( (string) $single_write['excerpt'], 'Example Trade reports' ), 'the excerpt is not the opening of the written copy', $failures );
}

// 3.5.0: the real builder stores a publish-gate verdict on the draft it filed
// and hands the same verdict to the run. This story's full text was never
// read, so the draft is held, and the verdict says which check held it.
$stored_gate = get_post_meta( 91, '_lunara_dispatch_publish_gate', true );
$run_gates   = $single_builder->get_last_publish_gates();
dispatch_runtime_assert( is_array( $stored_gate ) && array( 'passed', 'checks', 'checked_at', 'dispatch_version' ) === array_keys( $stored_gate ), 'the draft carries no publish-gate verdict in the contract shape', $failures );
dispatch_runtime_assert( isset( $run_gates[91] ) && $run_gates[91] === $stored_gate, 'the run did not receive the verdict stored on the draft', $failures );
dispatch_runtime_assert( false === ( $stored_gate['passed'] ?? null ) && false === ( $stored_gate['checks']['source_context']['ok'] ?? null ), 'a draft written without the full source story was not held', $failures );
dispatch_runtime_assert( true === ( $stored_gate['checks']['source_credit']['ok'] ?? null ) && true === ( $stored_gate['checks']['model_written']['ok'] ?? null ) && true === ( $stored_gate['checks']['source_fresh']['ok'] ?? null ), 'the credit, the model path or the fresh source was not recognised on a real draft', $failures );
dispatch_runtime_assert( gmdate( 'c', $dispatch_test_now ) === ( $stored_gate['checked_at'] ?? '' ) && LUNARA_DISPATCH_VERSION === ( $stored_gate['dispatch_version'] ?? '' ), 'the verdict does not carry its GMT time and the Dispatch version', $failures );

// A body that already links the source story gets no second credit.
$single_entry_writes = array();
$linked_html = str_replace( 'Example Trade reports', '<a href="https://example.com/story/">Example Trade</a> reports', $single_entry_html );
$linked_html = str_replace( 'A Film Finds Distribution, and the Terms Are the Story', 'The Rival Studio Buys a Different Festival Winner Outright', $linked_html );
$linked_builder = new Lunara_Dispatch_Post_Builder();
$linked_builder->split_into_individual_posts( $linked_html, array(), 'journal', 'draft', $context );
dispatch_runtime_assert( 1 === count( $single_entry_writes ) && false === strpos( (string) $single_entry_writes[0]['content'], 'Source:' ) && 1 === substr_count( (string) $single_entry_writes[0]['content'], 'https://example.com/story' ), 'a body that already links its source got a second credit', $failures );
$dispatch_filter_handler = null;

if ( $failures ) {
    fwrite( STDERR, "Dispatch integration runtime failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo "Dispatch integration runtime passed.\n";
