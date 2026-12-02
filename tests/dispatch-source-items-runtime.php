<?php
/**
 * Stored source rows are read from post meta, never through a field plugin
 * (3.5.0).
 *
 * Journal entries carry their sources in one of two shapes. Entries filed
 * while a field plugin was active hold a row count in journal_source_items
 * and one meta key per cell (journal_source_items_0_source_url). Entries
 * filed without it hold a plain list. Dispatch reads both and migrates
 * nothing. When Journal Foundation offers Lunara_Journal_Fields, Dispatch
 * asks it instead.
 *
 * The field plugin's functions are defined here on purpose. Any call to one
 * fails the test.
 *
 * Run: php tests/dispatch-source-items-runtime.php
 */

require __DIR__ . DIRECTORY_SEPARATOR . 'dispatch-run-harness-fixture.php';
require ABSPATH . 'includes' . DIRECTORY_SEPARATOR . 'class-journal-ingest-bridge.php';

foreach ( array( 'get_field', 'update_field', 'have_rows', 'get_sub_field', 'the_row', 'acf_add_local_field_group' ) as $field_plugin_function ) {
	eval( 'function ' . $field_plugin_function . '() { harness_check( false, "Dispatch called ' . $field_plugin_function . '()" ); }' );
}

function get_the_title( $post_id ) { return 'Draft ' . (int) $post_id; }

// 41: the row-count shape, as live draft 103939 holds it, with the reference
// rows the field plugin wrote next to the values.
$row_shape = array(
	'journal_source_items'                        => '2',
	'_journal_source_items'                       => 'field_lunara_journal_source_items',
	'journal_source_items_0_source_headline'      => 'Pixar Shows the First Full Trailer',
	'journal_source_items_0_source_publication'   => 'Dark Horizons',
	'journal_source_items_0_source_author'        => 'Garth Franklin',
	'journal_source_items_0_source_url'           => 'https://www.darkhorizons.com/pixar-trailer/',
	'_journal_source_items_0_source_url'          => 'field_lunara_journal_source_url',
	'journal_source_items_0_source_published_at'  => '2026-11-12T20:42:03+00:00',
	'journal_source_items_0_source_reliability'   => 'unknown',
	'journal_source_items_0_source_excerpt'       => 'The studio released the trailer.',
	'journal_source_items_1_source_headline'      => 'A Second Report',
	'journal_source_items_1_source_publication'   => 'Example Trade',
	'journal_source_items_1_source_url'           => 'https://example.com/second',
);
foreach ( $row_shape as $key => $value ) {
	update_post_meta( 41, $key, $value );
}
// 42: the plain list.
update_post_meta( 42, 'journal_source_items', array(
	array( 'source_headline' => 'Director Sets Lisbon Shoot', 'source_publication' => 'Deadline', 'source_url' => 'https://deadline.com/lisbon', 'source_published_at' => '2026-12-01T09:00:00+00:00', 'extra' => 'dropped' ),
	'not a row',
) );
// 43: no stored sources, only the URL list Dispatch keeps itself.
update_post_meta( 43, '_lunara_dispatch_source_urls', array( 'https://www.indiewire.com/festival-sale/' ) );

$keys = Lunara_Dispatch_Journal_Ingest_Bridge::SOURCE_ROW_KEYS;
harness_check( array( 'source_headline', 'source_publication', 'source_author', 'source_url', 'source_published_at', 'source_reliability', 'source_excerpt' ) === $keys, 'the source row does not have the seven contract keys' );

$rows = Lunara_Dispatch_Journal_Ingest_Bridge::read_source_items( 41 );
harness_check( 2 === count( $rows ) && $keys === array_keys( $rows[0] ) && $keys === array_keys( $rows[1] ), 'the row-count shape was not read as two whole rows' );
harness_check( 'https://www.darkhorizons.com/pixar-trailer/' === $rows[0]['source_url'] && 'Dark Horizons' === $rows[0]['source_publication'] && 'Garth Franklin' === $rows[0]['source_author'] && '2026-11-12T20:42:03+00:00' === $rows[0]['source_published_at'], 'the first stored row lost a value' );
harness_check( 'https://example.com/second' === $rows[1]['source_url'] && '' === $rows[1]['source_author'], 'a missing cell of the second row is not an empty string' );
harness_check( false === strpos( json_encode( $rows ), 'field_lunara' ), 'a field reference row was read as a value' );

$list = Lunara_Dispatch_Journal_Ingest_Bridge::read_source_items( 42 );
harness_check( 1 === count( $list ) && $keys === array_keys( $list[0] ) && 'https://deadline.com/lisbon' === $list[0]['source_url'] && 'Deadline' === $list[0]['source_publication'], 'the plain list was not read as one clean row' );
harness_check( array() === Lunara_Dispatch_Journal_Ingest_Bridge::read_source_items( 43 ) && array() === Lunara_Dispatch_Journal_Ingest_Bridge::read_source_items( 0 ), 'an entry with no stored sources did not read as empty' );
update_post_meta( 44, 'journal_source_items', '5000' );
harness_check( 20 === count( Lunara_Dispatch_Journal_Ingest_Bridge::read_source_items( 44 ) ), 'a damaged row count is not bounded' );

// The one caller: the source-image repair. A dry run over three drafts finds
// the source of each, in every shape, and writes nothing.
class Source_Items_Feed extends Harness_Feed {
	public $asked = array();
	public function resolve_source_story_image( $url, &$origin = '' ) {
		$this->asked[] = $url;
		$origin        = 'article_open_graph';
		return 'https://cdn.example.com/lead.jpg';
	}
}
function source_items_backfill() {
	$plugin               = harness_plugin();
	$plugin->feed_fetcher = new Source_Items_Feed();
	return array( $plugin->backfill_source_story_images( false, 25 ), $plugin->feed_fetcher );
}
$GLOBALS['dispatch_test']['filters'] = array();
function get_posts( $args = array() ) {
	return isset( $args['post_status'] ) && 'draft' === $args['post_status'] ? array( 41, 42, 43 ) : array();
}
$meta_before         = $GLOBALS['dispatch_test']['meta'];
list( $report, $feed ) = source_items_backfill();
harness_check( 'dry-run' === $report['mode'] && 3 === $report['scanned'] && 3 === $report['eligible'] && 0 === $report['attached'], 'the dry run did not find a source for all three drafts' );
harness_check( array( 'https://www.darkhorizons.com/pixar-trailer/', 'https://deadline.com/lisbon', 'https://www.indiewire.com/festival-sale/' ) === $feed->asked, 'the repair did not use the stored source URL of each shape' );
harness_check( 'Dark Horizons' === $report['items'][0]['source_label'] && 'Deadline' === $report['items'][1]['source_label'] && 'indiewire.com' === $report['items'][2]['source_label'], 'the repair lost the publication name, or did not fall back to the host' );
harness_check( $meta_before === $GLOBALS['dispatch_test']['meta'], 'reading the sources wrote to post meta' );

// Journal Foundation 1.6.0 offers its own reader. Dispatch asks it and reads
// no meta itself. The class is declared inside a condition so it exists from
// this line on, not from the top of the file.
if ( ! class_exists( 'Lunara_Journal_Fields' ) ) {
	final class Lunara_Journal_Fields {
		public static $calls = array();
		public static function get( $post_id, $name ) {
			self::$calls[] = array( (int) $post_id, $name );
			return array( array( 'source_headline' => 'From Foundation', 'source_publication' => 'Foundation Trade', 'source_author' => '', 'source_url' => 'https://foundation.example/story', 'source_published_at' => '', 'source_reliability' => 'unknown', 'source_excerpt' => '' ) );
		}
	}
}
$from_foundation = Lunara_Dispatch_Journal_Ingest_Bridge::read_source_items( 41 );
harness_check( array( array( 41, 'journal_source_items' ) ) === Lunara_Journal_Fields::$calls && 'https://foundation.example/story' === $from_foundation[0]['source_url'], 'Dispatch did not ask Journal Foundation for the stored sources' );
list( $foundation_report ) = source_items_backfill();
harness_check( 'https://foundation.example/story' === $foundation_report['items'][0]['source_url'] && 'Foundation Trade' === $foundation_report['items'][0]['source_label'], 'the repair did not use the sources Journal Foundation returned' );

fwrite( STDOUT, "Dispatch source items runtime passed: {$GLOBALS['dispatch_test']['checks']} checks.\n" );
