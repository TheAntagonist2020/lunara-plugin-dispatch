<?php
/**
 * Source attribution for the image repair works with both Journal metadata shapes.
 */

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );

function get_field() {
    throw new RuntimeException( 'Source attribution called the field plugin.' );
}
function get_post_meta( $post_id, $key ) {
    return $GLOBALS['dispatch_source_meta'][ $post_id ][ $key ] ?? '';
}
function esc_url_raw( $value, $protocols ) {
    return in_array( parse_url( $value, PHP_URL_SCHEME ), $protocols, true ) ? $value : '';
}
function sanitize_text_field( $value ) {
    return trim( strip_tags( $value ) );
}
function wp_parse_url( $value, $component ) {
    return parse_url( $value, $component );
}
function expect_source( $result, $url, $label ) {
    if ( array( 'url' => $url, 'label' => $label ) !== $result ) {
        throw new RuntimeException( 'Unexpected source attribution: ' . json_encode( $result ) );
    }
}

require ABSPATH . 'includes/class-journal-ingest-bridge.php';
require ABSPATH . 'includes/class-plugin.php';

$GLOBALS['dispatch_source_meta'] = array(
    41 => array(
        'journal_source_items'                      => '2',
        'journal_source_items_0_source_url'         => '',
        'journal_source_items_1_source_url'         => 'https://example.com/stored-story',
        'journal_source_items_1_source_publication' => 'Stored Trade',
    ),
    42 => array(
        'journal_source_items' => array(
            'malformed row',
            array( 'source_url' => 'https://example.com/native-story', 'source_publication' => 'Native Trade' ),
        ),
    ),
    43 => array(
        'journal_source_items'        => array( array( 'source_url' => 'http://example.net/invalid', 'source_publication' => 'Wrong Trade' ) ),
        '_lunara_dispatch_source_urls' => array( 'https://www.example.com/dispatch-story' ),
    ),
    44 => array( 'journal_source_items' => '5000' ),
);

$class  = new ReflectionClass( 'Lunara_Dispatch_Plugin' );
$plugin = $class->newInstanceWithoutConstructor();
$method = $class->getMethod( 'source_context_for_post' );
$method->setAccessible( true );

expect_source( $method->invoke( $plugin, 41 ), 'https://example.com/stored-story', 'Stored Trade' );
expect_source( $method->invoke( $plugin, 42 ), 'https://example.com/native-story', 'Native Trade' );
expect_source( $method->invoke( $plugin, 43 ), 'https://www.example.com/dispatch-story', 'example.com' );
if ( 50 !== count( Lunara_Dispatch_Journal_Ingest_Bridge::read_source_items( 44 ) ) ) {
    throw new RuntimeException( 'Legacy source lookup failed to bound an invalid row count.' );
}

if ( ! class_exists( 'Lunara_Journal_Fields' ) ) {
    final class Lunara_Journal_Fields {
        public static $call;

        public static function get( $post_id, $key ) {
            self::$call = array( $post_id, $key );
            return array( array( 'source_url' => 'https://example.com/journal-story', 'source_publication' => 'Journal Trade' ) );
        }
    }
}

expect_source( $method->invoke( $plugin, 41 ), 'https://example.com/journal-story', 'Journal Trade' );
if ( array( 41, 'journal_source_items' ) !== Lunara_Journal_Fields::$call ) {
    throw new RuntimeException( 'The Journal native reader received an unexpected request.' );
}

fwrite( STDOUT, "Dispatch source attribution regression checks passed.\n" );
