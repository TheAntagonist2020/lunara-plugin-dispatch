<?php
/**
 * Source packets on later days, on the real plugin and the real post builder.
 *
 * 3.5.0 lets a passing model failure leave one source packet a day. Every
 * packet carries the same three fixed paragraphs, and the topic comparison
 * read them: once one packet existed, each later packet inside the 45-day
 * window scored 0.66 against it, was dropped as a "topic duplicate", and its
 * story was marked seen. The story could never be written.
 *
 * Now the comparison reads the story (headline and source excerpt), and a
 * packet that is not filed leaves its story eligible.
 *
 * Run: php tests/dispatch-packet-topic-runtime.php
 */

// The Journal table. Foundation's stand-in writes it; the real post builder
// and the daily count read it through get_posts().
function get_posts( $args = array() ) {
	$now      = (int) $GLOBALS['dispatch_test']['now'];
	$statuses = isset( $args['post_status'] ) ? (array) $args['post_status'] : array( 'publish' );
	$range    = isset( $args['date_query'][0] ) && is_array( $args['date_query'][0] ) ? $args['date_query'][0] : array();
	$found    = array();
	foreach ( $GLOBALS['dispatch_test']['posts'] as $post ) {
		$at = strtotime( $post->post_date . ' UTC' );
		if ( ( $args['post_type'] ?? 'post' ) !== $post->post_type || ! in_array( $post->post_status, $statuses, true ) ) {
			continue;
		}
		if ( ( isset( $range['after'] ) && $at < strtotime( $range['after'] . ' UTC', $now ) ) || ( isset( $range['before'] ) && $at > strtotime( $range['before'] . ' UTC', $now ) ) ) {
			continue;
		}
		foreach ( isset( $args['meta_query'] ) ? (array) $args['meta_query'] : array() as $clause ) {
			if ( is_array( $clause ) && isset( $clause['key'] ) && 'EXISTS' === ( $clause['compare'] ?? '' ) && ! isset( $GLOBALS['dispatch_test']['meta'][ $post->ID ][ $clause['key'] ] ) ) {
				continue 2;
			}
		}
		$found[] = 'ids' === ( $args['fields'] ?? '' ) ? $post->ID : $post;
	}
	return $found;
}
function post_type_exists( $type ) { return 'journal' === $type; }
function get_current_user_id() { return 1; }
function sanitize_title( $value ) { return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $value ) ), '-' ); }
function remove_accents( $value ) { return (string) $value; }
function wp_kses_post( $value ) { return (string) $value; }
function set_post_thumbnail() { return true; }

// The Hub's pitch list: the approved pitches, and every settlement a run makes.
final class Lunara_Dispatch_Pitches {
	public static $approved = array();
	public static $settled  = array();
	public static function has_approved() { return ! empty( self::$approved ); }
	public static function approved_items( $limit ) { return array_slice( self::$approved, 0, (int) $limit ); }
	public static function enabled() { return false; }
	public static function settle( array $items, $status ) {
		$pitch_ids = array_column( $items, 'pitch_id' );
		if ( ! empty( $pitch_ids ) ) {
			self::$settled[] = array( $status, $pitch_ids );
			self::$approved  = array();
		}
	}
}

require __DIR__ . DIRECTORY_SEPARATOR . 'dispatch-run-harness-fixture.php';
require_once $harness_root . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'class-journal-ingest-bridge.php';
require_once $harness_root . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'class-prompts.php';
require_once $harness_root . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'class-post-builder.php';

// Journal Foundation's ingest: one draft per idempotency key, dated by the run clock.
$GLOBALS['dispatch_test']['filters']['lunara_journal_foundation_ingest'] = static function ( $result, $payload ) {
	static $by_key = array();
	$key = (string) $payload['idempotency_key'];
	if ( isset( $by_key[ $key ] ) ) {
		return array( 'post_id' => $by_key[ $key ], 'created' => false, 'post_status' => 'draft', 'idempotency_key' => $key );
	}
	$id                                       = 100 + count( $GLOBALS['dispatch_test']['posts'] );
	$by_key[ $key ]                           = $id;
	$GLOBALS['dispatch_test']['posts'][ $id ] = (object) array(
		'ID'           => $id,
		'post_type'    => 'journal',
		'post_status'  => 'draft',
		'post_title'   => (string) $payload['title'],
		'post_content' => (string) $payload['content'],
		'post_date'    => gmdate( 'Y-m-d H:i:s', $GLOBALS['dispatch_test']['now'] ),
	);
	return array( 'post_id' => $id, 'created' => true, 'post_status' => 'draft', 'idempotency_key' => $key );
};

/** A plugin on the shared Journal with the real post builder and one story on top of the feed. */
function packet_plugin( array $story ) {
	$plugin                      = harness_plugin();
	$plugin->post_builder        = new Lunara_Dispatch_Post_Builder();
	$plugin->feed_fetcher->items = array( $story );
	return $plugin;
}
function packet_story( $n, $title, $description, $label = 'Variety' ) {
	return harness_story( $n, array(
		'title'        => $title,
		'description'  => $description,
		'source_label' => $label,
		'published_at' => gmdate( 'c', $GLOBALS['dispatch_test']['now'] - HOUR_IN_SECONDS ),
	) );
}
function journal_titles() {
	return array_values( array_map( static function ( $post ) { return $post->post_title; }, $GLOBALS['dispatch_test']['posts'] ) );
}
$passing = static function () { return new WP_Error( 'ai_overloaded', 'Claude error: Overloaded.' ); };

// Day 1. The model fails in passing: the day's packet is filed.
$mubi   = packet_story( 1, 'Mubi Restores Lost Senegal Road Film for Spring Rerelease', 'Mubi has restored a lost Senegal road film for a spring rerelease.' );
$plugin = packet_plugin( $mubi );
$plugin->ai_client->script = array( $passing() );
$day_one = $plugin->run( false );
harness_check( 'packet_filed' === ( $day_one['status'] ?? '' ) && array( $mubi['title'] ) === journal_titles(), 'day 1 did not file its source packet' );

// Day 2. An unrelated story, the model fails in passing again. The packet
// shares its fixed wording with the day-1 packet and nothing else.
$GLOBALS['dispatch_test']['now'] += DAY_IN_SECONDS;
$searchlight = packet_story( 2, 'Searchlight Dates Glasgow Shipyard Musical for August', 'Searchlight has dated its Glasgow shipyard musical for August.' );
$plugin      = packet_plugin( $searchlight );
$plugin->ai_client->script = array( $passing() );
$day_two = $plugin->run( false );
harness_check( array() === ( $day_two['topic_duplicate_skips'] ?? null ), 'an unrelated packet was called a topic duplicate of the first: ' . wp_json_encode( $day_two['topic_duplicate_skips'] ?? null ) );
harness_check( 'packet_filed' === ( $day_two['status'] ?? '' ) && 1 === (int) ( $day_two['created'] ?? 0 ), 'day 2 did not file its source packet' );
harness_check( array( $mubi['title'], $searchlight['title'] ) === journal_titles(), 'the Journal does not hold both packets' );
harness_check( array( $searchlight['url'] ) === $plugin->feed_fetcher->seen, 'the filed packet did not spend its story' );

// Days 3 and 4. Two stories whose feeds gave no description: the builder
// writes its stand-in sentence into both. Still two stories, two packets.
$GLOBALS['dispatch_test']['now'] += DAY_IN_SECONDS;
$plugin = packet_plugin( packet_story( 3, 'Neon Greenlights Sequel to Lisbon Heist Thriller', '' ) );
$plugin->ai_client->script = array( $passing() );
$plugin->run( false );
$GLOBALS['dispatch_test']['now'] += DAY_IN_SECONDS;
$plugin = packet_plugin( packet_story( 4, 'A24 Buys Oslo Ferry Drama Ahead of Berlin Premiere', '' ) );
$plugin->ai_client->script = array( $passing() );
$day_four = $plugin->run( false );
harness_check( 'packet_filed' === ( $day_four['status'] ?? '' ) && 4 === count( journal_titles() ), 'two packets with no source description were read as one topic' );

// Day 5. The day-1 story again, from another outlet, as a pitch the editor
// approved. That is the same topic, so no second packet. No model read it, so
// the story is not spent: it is not marked seen, the pitch stays approved, no
// follow-up run is queued, and the day's packet is still free.
$GLOBALS['dispatch_test']['now'] += DAY_IN_SECONDS;
$again  = packet_story( 5, 'Mubi Restores a Lost Senegal Road Film for Spring Rerelease', 'A lost Senegal road film returns: Mubi has restored it for a spring rerelease.', 'Deadline' ) + array( 'pitch_id' => 7 );
$plugin = packet_plugin( $again );
Lunara_Dispatch_Pitches::$approved = array( $again );
$plugin->ai_client->script = array( $passing() );
$day_five = $plugin->run( false );
harness_check( 4 === count( journal_titles() ), 'a second packet was filed for a story the Journal already holds' );
harness_check( 100 === (int) ( $day_five['topic_duplicate_skips'][0]['matched_id'] ?? 0 ), 'the repeated story was not matched to the day-1 packet' );
harness_check( array() === $plugin->feed_fetcher->seen, 'a story whose packet was not filed was marked seen' );
harness_check( array() === Lunara_Dispatch_Pitches::$settled && Lunara_Dispatch_Pitches::has_approved(), 'the pitch of a story whose packet was not filed was closed' );
harness_check( false === wp_next_scheduled( Lunara_Dispatch_Plugin::MANUAL_CRON_HOOK ), 'a run that filed nothing queued the next manual run for the waiting pitch' );
harness_check( empty( $day_five['success'] ) && ! empty( $day_five['retry_required'] ) && 'ai_failed' === ( $day_five['status'] ?? '' ) && 'ai_overloaded' === ( $day_five['ai_error_code'] ?? '' ), 'the run with an unfiled packet did not end as a failed, retryable model failure' );
harness_check( 0 === (int) ( $day_five['created'] ?? -1 ) && empty( $day_five['ai_fallback_used'] ), 'the run with an unfiled packet reported a fallback draft' );
harness_check( Lunara_Dispatch_Health::packet_allowed_today( $GLOBALS['dispatch_test']['now'] ), 'an unfiled packet used the day\'s packet' );

// Later that day the model works and writes the kept story. A model read it,
// the entry overlaps the day-1 packet, and that verdict does spend the story.
$GLOBALS['dispatch_test']['now'] += 4 * HOUR_IN_SECONDS;
$plugin->ai_client->script = array(
	'<h3>Mubi Opens the Cans on a Senegal Road Film Nobody Has Seen Since 1976</h3>'
	. '<p>Mubi said on Thursday that it has restored a lost 1974 Senegal road film and will put it back in cinemas this spring, which makes this the rare rerelease that is also, for almost everybody alive, a premiere.</p>'
	. '<p>The story of how it survived is better than most scripts. The film was last screened in public in 1976 and has never had a home video release, and the negative sat in a Dakar customs shed for forty years before anyone opened the cans.</p>'
	. '<p>The risk is that a rediscovery gets sold as homework. A run in 60 cinemas is small, and the audience for it has to be told this is a road film first and a piece of history second. Will anyone sell it as a good night out?</p>',
);
$written = $plugin->run( false );
harness_check( false !== strpos( (string) end( $plugin->ai_client->inputs ), $again['url'] ), 'the story kept by the unfiled packet was not offered to the model' );
harness_check( 'topic_duplicate' === ( $written['status'] ?? '' ) && 100 === (int) ( $written['topic_duplicate_skips'][0]['matched_id'] ?? 0 ), 'a model-written entry on the packet\'s story was not matched to the packet: ' . wp_json_encode( array( $written['status'] ?? '', $written['quality_gate_skips'] ?? array() ) ) );
harness_check( array( $again['url'] ) === $plugin->feed_fetcher->seen && 4 === count( journal_titles() ), 'a topic duplicate the model wrote was filed, or its story was kept' );
harness_check( array( array( 'skipped', array( 7 ) ) ) === Lunara_Dispatch_Pitches::$settled, 'the pitch the model wrote as a topic duplicate was not closed as skipped' );

// A packet the post builder turns away at its own packet check is the same
// case: nothing was filed and no model read the story, so it is kept.
$GLOBALS['dispatch_test']['now'] += DAY_IN_SECONDS;
$kept   = packet_story( 6, 'Janus Reissues Tokyo Jazz Documentary With New Subtitles', 'Janus has reissued a Tokyo jazz documentary with new subtitles.' );
$plugin = packet_plugin( $kept );
$plugin->post_builder = new class() extends Harness_Builder {
	public function split_into_individual_posts( $generated, $map, $type, $status, $context ) {
		parent::split_into_individual_posts( $generated, $map, $type, $status, $context );
		return array();
	}
	public function get_last_quality_gate_skips() { return array( array( 'title' => 'Janus Reissues Tokyo Jazz Documentary With New Subtitles', 'reason' => 'source packet marker missing' ) ); }
};
$plugin->ai_client->script = array( $passing() );
$turned_away = $plugin->run( false );
harness_check( ! empty( $plugin->post_builder->contexts[0]['source_packet_mode'] ) && 'ai_failed' === ( $turned_away['status'] ?? '' ) && ! empty( $turned_away['retry_required'] ), 'a packet that failed the packet check did not end the run as a failed, retryable model failure' );
harness_check( array() === $plugin->feed_fetcher->seen && Lunara_Dispatch_Health::packet_allowed_today( $GLOBALS['dispatch_test']['now'] ), 'a packet that failed the packet check spent its story or the day\'s packet' );

fwrite( STDOUT, "Dispatch packet topic runtime passed: {$GLOBALS['dispatch_test']['checks']} checks.\n" );
