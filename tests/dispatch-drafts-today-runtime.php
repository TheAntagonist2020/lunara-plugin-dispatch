<?php
/**
 * "Drafts filed today" counts the day a draft was filed, on the real plugin.
 *
 * The count read post_date. Journal Foundation sets post_date to the
 * publication time when it publishes, so a draft filed late yesterday and
 * published this morning used one of today's four filing slots, and the run
 * stopped one draft early with "4 Dispatch draft(s) were filed today".
 *
 * The count now reads the filing time Journal Foundation stamps at ingest
 * (_lunara_journal_generated_at_gmt, GMT) and turns it into the site-local
 * day. A post without a readable stamp is counted by its post_date.
 *
 * Run: php tests/dispatch-drafts-today-runtime.php
 */

// A site that is not on GMT: the filing day is a local day.
function wp_date( $format, $timestamp = null ) {
	return ( new DateTimeImmutable( '@' . (int) ( null === $timestamp ? time() : $timestamp ) ) )->setTimezone( new DateTimeZone( 'America/Chicago' ) )->format( $format );
}
// The Journal table: post type, status, a post_date range, "has this meta
// key", newest ID first.
function get_posts( $args = array() ) {
	$found = array();
	$range = isset( $args['date_query'][0] ) && is_array( $args['date_query'][0] ) ? $args['date_query'][0] : array();
	foreach ( $GLOBALS['dispatch_test']['posts'] as $post ) {
		if ( ( $args['post_type'] ?? 'post' ) !== $post->post_type || ! in_array( $post->post_status, (array) ( $args['post_status'] ?? 'publish' ), true ) ) {
			continue;
		}
		if ( ( isset( $range['after'] ) && $post->post_date < $range['after'] ) || ( isset( $range['before'] ) && $post->post_date > $range['before'] ) ) {
			continue;
		}
		foreach ( isset( $args['meta_query'] ) ? (array) $args['meta_query'] : array() as $clause ) {
			if ( is_array( $clause ) && isset( $clause['key'] ) && 'EXISTS' === ( $clause['compare'] ?? '' ) && ! isset( $GLOBALS['dispatch_test']['meta'][ $post->ID ][ $clause['key'] ] ) ) {
				continue 2;
			}
		}
		$found[ $post->ID ] = 'ids' === ( $args['fields'] ?? '' ) ? $post->ID : $post;
	}
	krsort( $found );
	return array_slice( array_values( $found ), 0, (int) ( $args['posts_per_page'] ?? 5 ) );
}

require __DIR__ . DIRECTORY_SEPARATOR . 'dispatch-run-harness-fixture.php';

/**
 * One Journal post. $filed_local is the site-local filing time Foundation
 * stamped (stored in GMT, as Foundation stores it), or null for no stamp.
 */
function journal_post( $id, $status, $post_date, $filed_local, $dispatch = true ) {
	$GLOBALS['dispatch_test']['posts'][ $id ] = (object) array( 'ID' => $id, 'post_type' => 'journal', 'post_status' => $status, 'post_date' => $post_date );
	$GLOBALS['dispatch_test']['meta'][ $id ]  = $dispatch ? array( '_lunara_dispatch_run_id' => 'run-' . $id ) : array();
	if ( null !== $filed_local ) {
		$at = new DateTimeImmutable( $filed_local, new DateTimeZone( 'America/Chicago' ) );
		$GLOBALS['dispatch_test']['meta'][ $id ]['_lunara_journal_generated_at_gmt'] = gmdate( 'Y-m-d H:i:s', $at->getTimestamp() );
	}
}

// 15:00 on 2 December in Chicago.
$now                             = strtotime( '2026-12-02T15:00:00-06:00' );
$GLOBALS['dispatch_test']['now'] = $now;
$plugin                          = harness_plugin();

// 1. A draft filed this morning counts.
journal_post( 201, 'draft', '2026-12-02 09:00:00', '2026-12-02 09:00:00' );
harness_check( 1 === $plugin->count_drafts_today( $now ), 'a draft filed today was not counted' );

// 2. Filed yesterday at 21:40, published today at 08:05: Foundation moved
// post_date to the publication time. It was not filed today. Its stamp is
// already 2 December in GMT, so the day must be the site's, not GMT's.
journal_post( 202, 'publish', '2026-12-02 08:05:00', '2026-12-01 21:40:00' );
harness_check( '2026-12-02 03:40:00' === $GLOBALS['dispatch_test']['meta'][202]['_lunara_journal_generated_at_gmt'], 'the test stamp is not the GMT time Foundation stores' );
harness_check( 1 === $plugin->count_drafts_today( $now ), 'a draft of yesterday that was published today was counted as filed today' );

// 3. Filed today and scheduled for tomorrow: post_date is tomorrow. It still
// used one of today's slots.
journal_post( 203, 'future', '2026-12-03 10:00:00', '2026-12-02 00:30:00' );
harness_check( 2 === $plugin->count_drafts_today( $now ), 'a draft filed today and scheduled for tomorrow was not counted' );

// 4. Filed today and trashed: the model call was made.
journal_post( 204, 'trash', '2026-12-02 11:00:00', '2026-12-02 11:00:00' );
harness_check( 3 === $plugin->count_drafts_today( $now ), 'a draft filed today and trashed was not counted' );

// 5. No stamp (a draft from before Foundation wrote one), or a stamp that is
// not a time: the post_date decides, as it did before.
journal_post( 205, 'draft', '2026-12-02 12:00:00', null );
journal_post( 206, 'draft', '2026-12-01 12:00:00', null );
journal_post( 207, 'draft', '2026-12-02 13:00:00', null );
$GLOBALS['dispatch_test']['meta'][207]['_lunara_journal_generated_at_gmt'] = 'not a time';
harness_check( 5 === $plugin->count_drafts_today( $now ), 'a draft with no readable filing stamp was not counted by its post_date' );

// 6. An entry a person wrote today carries no Dispatch run ID: never counted.
journal_post( 208, 'draft', '2026-12-02 14:00:00', '2026-12-02 14:00:00', false );
harness_check( 5 === $plugin->count_drafts_today( $now ), 'an entry with no Dispatch run ID was counted' );

// 7. The count is per day: yesterday afternoon saw only yesterday's draft
// (202 by its stamp, 206 by its post_date).
harness_check( 2 === $plugin->count_drafts_today( $now - DAY_IN_SECONDS ), 'the count for yesterday is not the drafts filed yesterday' );

// 8. What the limit does with it. Three drafts filed today, and yesterday's
// draft published today. The limit is four, so the scheduled run goes ahead,
// files the fourth, and reports four.
unset( $GLOBALS['dispatch_test']['posts'][204], $GLOBALS['dispatch_test']['posts'][207] );
harness_check( 3 === $plugin->count_drafts_today( $now ), 'the scene for the limit does not hold three drafts of today' );
$plugin->feed_fetcher->items = array( harness_story( 1, array( 'published_at' => gmdate( 'c', $now - HOUR_IN_SECONDS ) ) ) );
$run = $plugin->run( false );
harness_check( 'daily_limit' !== ( $run['status'] ?? '' ) && 1 === (int) ( $run['created'] ?? 0 ) && 1 === count( $plugin->ai_client->inputs ), 'a draft published today took a filing slot and the run stopped one draft early: ' . ( $run['message'] ?? '' ) );
$report = get_option( Lunara_Dispatch_Plugin::REPORT_OPTION, array() );
harness_check( 4 === ( $report['drafts_today'] ?? 0 ), 'the report does not count three drafts and the new one' );
harness_check( 4 === Lunara_Dispatch_Health::pulse( array() )['dispatch']['drafts_today'], 'the pulse does not carry the day\'s filing count' );

// The fourth draft of the day is now in the Journal: the next run stops.
journal_post( 209, 'draft', '2026-12-02 15:00:00', '2026-12-02 15:00:00' );
$plugin->feed_fetcher->items = array( harness_story( 2, array( 'published_at' => gmdate( 'c', $now - HOUR_IN_SECONDS ) ) ) );
$capped = $plugin->run( false );
harness_check( 'daily_limit' === ( $capped['status'] ?? '' ) && 1 === count( $plugin->ai_client->inputs ), 'four drafts filed today did not stop the scheduled run' );

fwrite( STDOUT, "Dispatch drafts-today runtime passed: {$GLOBALS['dispatch_test']['checks']} checks.\n" );
