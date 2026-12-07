<?php
/**
 * The feed reader drops old stories before it does any work on them (3.5.0).
 *
 * A story older than 36 hours is not news. The real fetcher is run against a
 * stand-in feed. An old story must not come back as an item, must not have
 * its article page scraped for an image, and must be counted. A story with
 * no date stays: the fetcher cannot call it old. The publish gate holds it.
 *
 * Run: php tests/dispatch-feed-freshness-runtime.php
 */

define( 'ABSPATH', dirname( __DIR__ ) . DIRECTORY_SEPARATOR );

$GLOBALS['dispatch_test'] = array( 'now' => strtotime( '2026-12-01T18:00:00+00:00' ), 'checks' => 0 );
$GLOBALS['feed_test']     = array( 'scraped' => array(), 'feeds' => array() );

class WP_Error {
	private $message;
	public function __construct( $code = '', $message = '' ) { unset( $code ); $this->message = $message; }
	public function get_error_message() { return $this->message; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function add_filter() { return true; }
function remove_filter() { return true; }
function do_action() {}
function wp_http_validate_url( $url ) { return $url; }
function get_transient() { return false; }
function set_transient() { return true; }
// Every article page the fetcher asks for is written down.
function wp_safe_remote_get( $url ) {
	$GLOBALS['feed_test']['scraped'][] = $url;
	return array( 'response' => array( 'code' => 200 ), 'body' => '<html><head><meta property="og:image" content="https://cdn.example.com/lead.jpg"></head></html>' );
}
function wp_remote_retrieve_response_code( $response ) { return (int) $response['response']['code']; }
function wp_remote_retrieve_body( $response ) { return (string) $response['body']; }
function wp_remote_retrieve_header() { return 'text/html'; }

final class Lunara_Dispatch_Sources {
	public static function enabled() {
		return array( array( 'id' => 'trade', 'label' => 'Example Trade', 'url' => 'https://example.com/feed', 'enabled' => true, 'max' => 10, 'priority' => 5 ) );
	}
}

// What the fetcher reads from one feed entry.
class Feed_Test_Item {
	private $slug;
	private $date;
	public function __construct( $slug, $date ) {
		$this->slug = $slug;
		$this->date = $date;
	}
	public function get_permalink() { return 'https://example.com/' . $this->slug; }
	public function get_title() { return 'Story ' . $this->slug; }
	public function get_description() { return 'What happened in ' . $this->slug . '.'; }
	public function get_date( $format ) { unset( $format ); return $this->date; }
	public function get_author() { return null; }
	public function get_item_tags() { return array(); }
	public function get_enclosure() { return null; }
	public function get_enclosures() { return array(); }
	public function get_content() { return ''; }
}
class Feed_Test_Feed {
	private $items;
	public function __construct( array $items ) { $this->items = $items; }
	public function get_items( $start, $count ) { return array_slice( $this->items, $start, $count ); }
}
function fetch_feed( $url ) {
	return isset( $GLOBALS['feed_test']['feeds'][ $url ] ) ? $GLOBALS['feed_test']['feeds'][ $url ] : new WP_Error( 'feed', 'No such feed.' );
}

function feed_check( $ok, $message ) {
	$GLOBALS['dispatch_test']['checks']++;
	if ( ! $ok ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

require __DIR__ . DIRECTORY_SEPARATOR . 'dispatch-wp-stubs-fixture.php';
require ABSPATH . 'includes' . DIRECTORY_SEPARATOR . 'class-feed-fetcher.php';

$GLOBALS['feed_test']['feeds']['https://example.com/feed'] = new Feed_Test_Feed( array(
	new Feed_Test_Item( 'one-hour-old', '2026-12-01T17:00:00+00:00' ),
	new Feed_Test_Item( 'two-days-old', '2026-11-29T18:00:00+00:00' ),
	new Feed_Test_Item( 'thirty-five-hours-old', '2026-11-30T07:00:00+00:00' ),
	new Feed_Test_Item( 'thirty-seven-hours-old', '2026-11-30T05:00:00+00:00' ),
	new Feed_Test_Item( 'no-date', '' ),
) );

$fetcher = new Lunara_Dispatch_Feed_Fetcher();
$fetched = $fetcher->fetch_all();
$urls    = array_column( $fetched['items'], 'url' );

feed_check( array( 'https://example.com/one-hour-old', 'https://example.com/thirty-five-hours-old', 'https://example.com/no-date' ) === $urls, 'the fetcher did not return exactly the fresh and the undated stories: ' . json_encode( $urls ) );
feed_check( 2 === $fetched['skipped_stale'], 'the two old stories were not counted' );
feed_check( 0 === $fetched['skipped_duplicates'] && array() === $fetched['errors'], 'an old story was counted as a duplicate or an error' );
foreach ( array( 'two-days-old', 'thirty-seven-hours-old' ) as $old ) {
	feed_check( ! in_array( 'https://example.com/' . $old, $GLOBALS['feed_test']['scraped'], true ), "the article page of {$old} was fetched for an image" );
}
feed_check( in_array( 'https://example.com/one-hour-old', $GLOBALS['feed_test']['scraped'], true ), 'the article page of a fresh story was not read for its image' );
feed_check( '2026-12-01T17:00:00+00:00' === $fetched['items'][0]['published_at'] && '' === $fetched['items'][2]['published_at'], 'the publication time did not stay on the item' );

// The same feed a day later: every dated story is now old, the undated one stays.
$GLOBALS['dispatch_test']['now'] += 36 * HOUR_IN_SECONDS;
$later = $fetcher->fetch_all();
feed_check( array( 'https://example.com/no-date' ) === array_column( $later['items'], 'url' ) && 4 === $later['skipped_stale'], 'a day and a half later the dated stories were still offered' );

fwrite( STDOUT, "Dispatch feed freshness runtime passed: {$GLOBALS['dispatch_test']['checks']} checks.\n" );
