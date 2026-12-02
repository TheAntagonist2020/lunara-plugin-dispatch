<?php
/**
 * What a run does when the model call fails (3.5.0).
 *
 * Before 3.5.0 every failure filed source packets and marked the stories
 * seen. On 2026-11-13 the live account ran out of credit, and the run spent
 * its stories on packets that say "not publishable copy". Now:
 *
 * - a rejected key, an empty account or a missing key files nothing, keeps
 *   the story for the run after the fix, and leaves a failure on record;
 * - a passing failure (rate limit, timeout) may leave one source packet per
 *   site-local day, for one story; after that it files nothing;
 * - the first model call that works clears the failure record.
 *
 * Run: php tests/dispatch-ai-fallback-runtime.php
 */

require __DIR__ . DIRECTORY_SEPARATOR . 'dispatch-run-harness-fixture.php';

$failure_option = Lunara_Dispatch_Health::FAILURE_OPTION;
$stories        = array( harness_story( 1 ), harness_story( 2 ), harness_story( 3 ) );

// 1. Billing error: no packet, no draft, the story is not marked seen.
$plugin = harness_plugin();
$plugin->feed_fetcher->items = $stories;
$plugin->ai_client->script   = array( new WP_Error( 'ai_billing_error', 'Claude error: Your credit balance is too low.' ) );
$billing = $plugin->run( false );
harness_check( empty( $billing['success'] ) && ! empty( $billing['retry_required'] ), 'a billing failure did not end the run as failed and retryable' );
harness_check( array() === $plugin->post_builder->html, 'a billing failure filed a draft or a source packet' );
harness_check( array() === $plugin->feed_fetcher->seen, 'a billing failure marked the story seen' );
harness_check( empty( $billing['ai_fallback_used'] ) && 0 === (int) ( $billing['created'] ?? -1 ), 'a billing failure reported a fallback draft' );
$report = get_option( Lunara_Dispatch_Plugin::REPORT_OPTION, array() );
harness_check( 'ai_billing_error' === ( $report['status'] ?? '' ) && 'ai_billing_error' === ( $report['ai_error_code'] ?? '' ) && false === ( $report['ai_fallback_used'] ?? null ), 'the run report does not carry the billing failure as its status' );
$record = get_option( $failure_option, array() );
harness_check( 'ai_billing_error' === ( $record['code'] ?? '' ) && gmdate( 'c', $GLOBALS['dispatch_test']['now'] ) === ( $record['at'] ?? '' ) && 1 === ( $record['count'] ?? 0 ), 'the failure was not recorded with its code and time' );

// 2. The same failure on the next run: still nothing spent, and the record counts it.
$GLOBALS['dispatch_test']['now'] += 4 * HOUR_IN_SECONDS;
$plugin->ai_client->script = array( new WP_Error( 'ai_billing_error', 'Claude error: Your credit balance is too low.' ) );
$plugin->run( false );
$record = get_option( $failure_option, array() );
harness_check( 2 === ( $record['count'] ?? 0 ) && gmdate( 'c', $GLOBALS['dispatch_test']['now'] - 4 * HOUR_IN_SECONDS ) === ( $record['first_at'] ?? '' ), 'a repeated failure did not keep its first time and count' );
harness_check( array() === $plugin->feed_fetcher->seen && array() === $plugin->post_builder->html, 'a repeated billing failure spent a story' );
harness_check( false !== strpos( $plugin->ai_client->inputs[1], 'https://example.com/story-1' ), 'the story kept by the first failure was not offered again' );

// 3. An auth error and a missing key behave the same way.
foreach ( array( 'ai_auth_error', 'missing_api_key' ) as $hard_code ) {
	$plugin->ai_client->script = array( new WP_Error( $hard_code, 'provider said no' ) );
	$hard = $plugin->run( false );
	harness_check( empty( $hard['success'] ) && array() === $plugin->post_builder->html && array() === $plugin->feed_fetcher->seen, $hard_code . ' filed something or spent a story' );
	harness_check( $hard_code === ( get_option( $failure_option, array() )['code'] ?? '' ), $hard_code . ' was not put on record' );
}

// 4. The first model call that works writes the kept story and clears the record.
$plugin->ai_client->script = array( '<h3>The Story the Billing Failure Kept</h3><p>Written at last.</p>' );
$recovered = $plugin->run( false );
harness_check( ! empty( $recovered['success'] ) && 1 === (int) $recovered['created'], 'the run after the fix did not write the kept story' );
harness_check( array( 'https://example.com/story-1' ) === $plugin->feed_fetcher->seen, 'the written story was not marked seen, or another story was' );
harness_check( array() === get_option( $failure_option, array() ), 'a working model call did not clear the failure record' );

// 5. A passing failure: one source packet, for one story, never a publish candidate.
$GLOBALS['dispatch_test']['now'] = strtotime( '2026-12-02T03:00:00+00:00' );
$plugin = harness_plugin();
$plugin->feed_fetcher->items = array( harness_story( 4, array( 'published_at' => '2026-12-02T02:00:00+00:00' ) ), harness_story( 5, array( 'published_at' => '2026-12-02T01:00:00+00:00' ) ) );
$plugin->ai_client->script   = array( new WP_Error( 'ai_rate_limit', 'Claude error: slow down.' ) );
$packet = $plugin->run( false );
harness_check( ! empty( $packet['success'] ) && ! empty( $packet['ai_fallback_used'] ) && 1 === (int) $packet['created'], 'a rate-limit failure did not leave one source packet' );
harness_check( 1 === count( $plugin->post_builder->html ) && 1 === substr_count( $plugin->post_builder->html[0], Lunara_Dispatch_Source_Packet_Builder::MARKER ), 'the packet does not hold exactly one story' );
harness_check( false !== strpos( $plugin->post_builder->html[0], 'https://example.com/story-4' ) && false === strpos( $plugin->post_builder->html[0], 'https://example.com/story-5' ), 'the packet is not for the one story of the run' );
harness_check( 'source_packet' === ( $plugin->post_builder->contexts[0]['provider'] ?? '' ) && ! empty( $plugin->post_builder->contexts[0]['source_packet_mode'] ), 'the packet does not say that no model wrote it' );
harness_check( array( 'https://example.com/story-4' ) === $plugin->feed_fetcher->seen, 'the packet story was not marked seen, or another story was' );
$report = get_option( Lunara_Dispatch_Plugin::REPORT_OPTION, array() );
harness_check( 'packet_filed' === ( $report['status'] ?? '' ) && 'ai_rate_limit' === ( $report['ai_error_code'] ?? '' ) && true === ( $report['ai_fallback_used'] ?? null ), 'the run report does not show the packet and its cause' );
harness_check( array() === get_option( $failure_option, array() ), 'a passing failure was put on record as a key or billing failure' );

// 6. A second passing failure the same day: nothing filed, the story waits.
$GLOBALS['dispatch_test']['now'] += 4 * HOUR_IN_SECONDS;
$plugin->ai_client->script = array( new WP_Error( 'ai_rate_limit', 'Claude error: slow down.' ) );
$second = $plugin->run( false );
harness_check( empty( $second['success'] ) && ! empty( $second['retry_required'] ) && 0 === (int) ( $second['created'] ?? -1 ), 'a second passing failure the same day did not end as failed with nothing filed' );
harness_check( 1 === count( $plugin->post_builder->html ) && array( 'https://example.com/story-4' ) === $plugin->feed_fetcher->seen, 'a second packet was filed the same day, or the waiting story was spent' );
harness_check( 'ai_failed' === ( get_option( Lunara_Dispatch_Plugin::REPORT_OPTION, array() )['status'] ?? '' ), 'the second failure of the day has no status of its own' );

// 7. The next site-local day may leave one packet again.
$GLOBALS['dispatch_test']['now'] += 24 * HOUR_IN_SECONDS;
$plugin->feed_fetcher->items = array( harness_story( 6, array( 'published_at' => gmdate( 'c', $GLOBALS['dispatch_test']['now'] - HOUR_IN_SECONDS ) ) ) );
$plugin->ai_client->script   = array( new WP_Error( 'http_request_failed', 'cURL error 28: timed out' ) );
$next_day = $plugin->run( false );
harness_check( ! empty( $next_day['ai_fallback_used'] ) && 2 === count( $plugin->post_builder->html ), 'the next day did not get its one source packet' );

// 8. The day's packet is used the moment it is filed. Here the image step
// fails after the packet draft exists: the run ends as an internal error and
// the story is not marked seen. A second passing failure the same day, with a
// newer story on top of the feed, must not file a second packet.
$GLOBALS['dispatch_test']['now'] += 24 * HOUR_IN_SECONDS;
$day_start = $GLOBALS['dispatch_test']['now'];
$plugin    = harness_plugin();
$plugin->image_handler = new class() {
	public function assign_images_to_posts() {
		throw new RuntimeException( 'the image host timed out' );
	}
};
$plugin->feed_fetcher->items = array( harness_story( 7, array( 'published_at' => gmdate( 'c', $day_start - HOUR_IN_SECONDS ) ) ) );
$plugin->ai_client->script   = array( new WP_Error( 'ai_rate_limit', 'Claude error: slow down.' ) );
$broken = $plugin->run( false );
harness_check( empty( $broken['success'] ) && 'internal_error' === ( $broken['status'] ?? '' ) && 1 === count( $plugin->post_builder->html ), 'the run with a failing image step did not file its packet and then stop on the error' );
harness_check( ! Lunara_Dispatch_Health::packet_allowed_today( $day_start ), 'a filed packet did not use the day\'s packet when a later step failed' );
$GLOBALS['dispatch_test']['now'] += 4 * HOUR_IN_SECONDS;
$plugin->image_handler       = new Harness_Images();
$plugin->feed_fetcher->items = array( harness_story( 8, array( 'published_at' => gmdate( 'c', $GLOBALS['dispatch_test']['now'] - HOUR_IN_SECONDS ) ) ), harness_story( 7, array( 'published_at' => gmdate( 'c', $day_start - HOUR_IN_SECONDS ) ) ) );
$plugin->ai_client->script   = array( new WP_Error( 'ai_rate_limit', 'Claude error: slow down.' ) );
$again = $plugin->run( false );
harness_check( 1 === count( $plugin->post_builder->html ) && 'ai_failed' === ( $again['status'] ?? '' ) && array() === $plugin->feed_fetcher->seen, 'a second source packet was filed on the day a packet run broke after its draft' );

fwrite( STDOUT, "Dispatch AI fallback runtime passed: {$GLOBALS['dispatch_test']['checks']} checks.\n" );
