<?php
/**
 * Source Radar signals and the 36-hour rule (3.5.0).
 *
 * - A signal's capture time is not the publication time of the page. The
 *   item goes to the model with no publication time, so the publish gate
 *   holds its draft for the Desk.
 * - A signal that waited longer than 36 hours is not sent to the model. It
 *   stays in the Automation Inbox and a fresh feed story is written instead.
 * - An approved pitch is the editor's choice and is written whatever its age.
 *
 * Run: php tests/dispatch-source-radar-freshness-runtime.php
 */

require __DIR__ . DIRECTORY_SEPARATOR . 'dispatch-run-harness-fixture.php';

// Journal Foundation's Source Radar, as Dispatch sees it in the same process.
final class Lunara_Journal_Automation {
	public static $signals  = array();
	public static $outcomes = array();
	public static function dispatch_source_items( $limit = 6 ) {
		unset( $limit );
		return self::$signals;
	}
	public static function record_dispatch_source_outcome( $ids, $outcome, $post_ids, $run_id ) {
		unset( $post_ids, $run_id );
		self::$outcomes[] = array( 'ids' => $ids, 'outcome' => $outcome );
	}
}

// The pitch store. Empty unless a test approves a pitch.
final class Lunara_Dispatch_Pitches {
	public static $approved = array();
	public static $settled  = array();
	public static function has_approved() { return ! empty( self::$approved ); }
	public static function approved_items( $limit ) { return array_splice( self::$approved, 0, (int) $limit ); }
	public static function enabled() { return false; }
	public static function settle( $items, $status ) { self::$settled[] = array( count( $items ), $status ); }
}

/** The title of the one item a model call carried. */
function radar_sent_title( $input ) {
	return preg_match( '/^TITLE: (.*)$/m', (string) $input, $match ) ? trim( $match[1] ) : '';
}

$now           = $GLOBALS['dispatch_test']['now'];
$report_option = Lunara_Dispatch_Plugin::REPORT_OPTION;

// 1. A signal captured five days ago, while Dispatch was down, and one fresh
// feed story of a lower priority. The feed story is written.
Lunara_Journal_Automation::$signals = array(
	array( 'signal_id' => 77, 'title' => 'Week-old radar capture', 'note' => 'An old note.', 'source_url' => 'https://example.org/week-old', 'received_at' => gmdate( 'Y-m-d H:i:s', $now - 5 * DAY_IN_SECONDS ) ),
);
$plugin = harness_plugin();
$plugin->feed_fetcher->items = array( harness_story( 1, array( 'priority' => 7 ) ) );
$run = $plugin->run( false );
harness_check( 1 === count( $plugin->ai_client->inputs ) && 'Story 1' === radar_sent_title( $plugin->ai_client->inputs[0] ), 'a stale Source Radar signal was sent to the model ahead of a fresh feed story' );
harness_check( false === strpos( $plugin->ai_client->inputs[0], 'week-old' ), 'the stale signal reached the model call' );
harness_check( array( 'https://example.com/story-1' ) === $plugin->feed_fetcher->seen && 1 === (int) $run['created'], 'the fresh feed story was not written' );
harness_check( array() === Lunara_Journal_Automation::$outcomes, 'the stale signal was closed out; it must stay in the Automation Inbox for the Desk' );
$report = get_option( $report_option, array() );
harness_check( 1 === ( $report['skipped_stale'] ?? 0 ) && 0 === ( $report['source_radar_items'] ?? -1 ), 'the report does not count the dropped signal as stale' );

// With no fresh feed story the run writes nothing. It does not fall back to the stale signal.
$plugin = harness_plugin();
$quiet  = $plugin->run( false );
harness_check( array() === $plugin->ai_client->inputs && 'no_new_items' === ( $quiet['status'] ?? '' ) && 1 === (int) ( $quiet['skipped_stale'] ?? 0 ), 'a run with only a stale signal called the model' );

// The edge of the rule: 36 hours is kept, one minute more is dropped.
$edge = array( 'title' => 'Edge', 'published_at' => '', 'received_at' => gmdate( 'Y-m-d H:i:s', $now - 36 * HOUR_IN_SECONDS ) );
harness_check( 'unknown' === Lunara_Dispatch_Plugin::run_age_state( $edge, $now ), 'a signal captured exactly 36 hours ago was dropped' );
$edge['received_at'] = gmdate( 'Y-m-d H:i:s', $now - 36 * HOUR_IN_SECONDS - 60 );
harness_check( 'stale' === Lunara_Dispatch_Plugin::run_age_state( $edge, $now ), 'a signal captured more than 36 hours ago was kept' );
harness_check( 'fresh' === Lunara_Dispatch_Plugin::run_age_state( harness_story( 2 ), $now ) && 'unknown' === Lunara_Dispatch_Plugin::run_age_state( array( 'title' => 'No dates' ), $now ), 'a feed story is not judged by its publication time' );

// 2. A signal captured two hours ago goes first: the owner sent it. The page
// may be years old, so the item carries no publication time.
Lunara_Journal_Automation::$signals = array(
	array( 'signal_id' => 78, 'title' => 'A 2021 interview captured today', 'note' => 'Worth a look.', 'source_url' => 'https://example.org/2021/old-interview', 'received_at' => gmdate( 'Y-m-d H:i:s', $now - 2 * HOUR_IN_SECONDS ) ),
);
$plugin = harness_plugin();
$plugin->feed_fetcher->items = array( harness_story( 3, array( 'priority' => 7 ) ) );
$run = $plugin->run( false );
harness_check( 'A 2021 interview captured today' === radar_sent_title( $plugin->ai_client->inputs[0] ), 'a signal captured two hours ago did not go ahead of a lower-priority feed story' );
$radar_item = $plugin->post_builder->contexts[0]['items'][0];
harness_check( 78 === ( $radar_item['automation_signal_id'] ?? 0 ) && '' === ( $radar_item['published_at'] ?? 'x' ) && '' !== ( $radar_item['received_at'] ?? '' ), 'the capture time was handed on as the publication time' );
harness_check( array( array( 'ids' => array( 78 ), 'outcome' => 'drafted' ) ) === Lunara_Journal_Automation::$outcomes, 'the written signal was not closed out as drafted' );

// The publish gate on a draft from that item: every other check passes, the
// source age does not. The draft stays for the Desk.
$sentence = 'The plan is simple enough to say and hard enough to do, which is the reason I care about it at all today. ';
$body     = '<p>' . str_repeat( $sentence, 3 ) . '</p><p>' . str_repeat( $sentence, 3 ) . '</p><p>' . str_repeat( $sentence, 3 ) . '</p>';
$body     = Lunara_Dispatch_Publish_Gate::append_source_credit( $body, $radar_item );
$verdict  = Lunara_Dispatch_Publish_Gate::evaluate( array( 'body' => $body, 'item' => $radar_item, 'context' => array( 'provider' => 'claude' ), 'now' => $now ) );
$failed   = array_keys( array_filter( $verdict['checks'], static function ( $check ) { return ! $check['ok']; } ) );
harness_check( false === $verdict['passed'] && array( 'source_fresh' ) === $failed, 'a Source Radar draft passed the 36-hour check on its capture time' );
harness_check( 'The source story has no usable publication time.' === $verdict['checks']['source_fresh']['note'], 'the gate does not say why the Source Radar draft is held' );

// 3. An approved pitch is written whatever its age.
Lunara_Journal_Automation::$signals  = array();
Lunara_Journal_Automation::$outcomes = array();
Lunara_Dispatch_Pitches::$approved   = array(
	harness_story( 4, array( 'title' => 'An approved older story', 'pitch_id' => 'p-4', 'published_at' => gmdate( 'c', $now - 4 * DAY_IN_SECONDS ) ) ),
);
$plugin = harness_plugin();
$run    = $plugin->run( true );
harness_check( 1 === count( $plugin->ai_client->inputs ) && 'An approved older story' === radar_sent_title( $plugin->ai_client->inputs[0] ) && 1 === (int) $run['created'], 'an approved pitch older than 36 hours was dropped' );
harness_check( 0 === (int) ( get_option( $report_option, array() )['skipped_stale'] ?? -1 ), 'an approved pitch was counted as a stale story' );

// 4. The order inside one priority: fresh, then no date, then stale.
$ordered = Lunara_Dispatch_Plugin::order_run_items( array(
	array( 'title' => 'stale', 'priority' => 8, 'published_at' => gmdate( 'c', $now - 3 * DAY_IN_SECONDS ) ),
	array( 'title' => 'old capture', 'priority' => 8, 'published_at' => '', 'received_at' => gmdate( 'Y-m-d H:i:s', $now - 3 * DAY_IN_SECONDS ) ),
	array( 'title' => 'no date', 'priority' => 8, 'published_at' => '' ),
	array( 'title' => 'fresh', 'priority' => 8, 'published_at' => gmdate( 'c', $now - HOUR_IN_SECONDS ) ),
), $now );
harness_check( array( 'fresh', 'no date', 'stale', 'old capture' ) === array_column( $ordered, 'title' ), 'a stale item is not ordered behind a fresh one and an undated one' );

fwrite( STDOUT, "Dispatch Source Radar freshness runtime passed: {$GLOBALS['dispatch_test']['checks']} checks.\n" );
