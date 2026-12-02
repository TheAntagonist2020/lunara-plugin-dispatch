<?php
/**
 * The limits around a model run (3.5.0).
 *
 * - A scheduled run stops at the day's limit before it fetches or calls the
 *   model. The limit is filterable. A manual run stops at twice that limit.
 * - One source item per model call: the highest-priority fresh item.
 * - The run history says "started" before the slow work, so a killed process
 *   shows as started and never finished. The finished line replaces it.
 * - The report option is written once, when the run ends. Journal Foundation
 *   reads every write of it as a finished run and alerts on a failed one.
 * - The report keeps the feed errors and each draft's publish-gate verdict.
 * - A run no longer calls the local composer.
 *
 * Run: php tests/dispatch-run-guard-runtime.php
 */

// Every option write is kept in order, the way a listener on
// update_option_{name} would see it.
function update_option( $key, $value, $autoload = null ) {
	unset( $autoload );
	$GLOBALS['dispatch_test']['options'][ $key ] = $value;
	$GLOBALS['dispatch_test']['writes'][]        = array( 'key' => $key, 'value' => $value );
	return true;
}

require __DIR__ . DIRECTORY_SEPARATOR . 'dispatch-run-harness-fixture.php';

/** The values written to one option since the write log was last cleared. */
function guard_writes( $key ) {
	$values = array();
	foreach ( isset( $GLOBALS['dispatch_test']['writes'] ) ? $GLOBALS['dispatch_test']['writes'] : array() as $write ) {
		if ( $key === $write['key'] ) {
			$values[] = $write['value'];
		}
	}
	return $values;
}

// The local composer. If a run calls it, the test fails.
final class Lunara_Dispatch_Cadence {
	public static $calls = 0;
	public static function fill_due_slots() {
		self::$calls++;
		return array( 'created' => 0 );
	}
}

$report_option  = Lunara_Dispatch_Plugin::REPORT_OPTION;
$history_option = Lunara_Dispatch_Plugin::HISTORY_OPTION;

// 1. Daily limit. Four Dispatch drafts today: the scheduled run stops first.
$plugin = harness_plugin();
$plugin->feed_fetcher->items = array( harness_story( 1 ) );
$GLOBALS['dispatch_test']['today_posts'] = array( 11, 12, 13, 14 );
$capped = $plugin->run( false );
harness_check( ! empty( $capped['success'] ) && 0 === (int) $capped['created'], 'a run at the daily limit did not end cleanly with no draft' );
harness_check( 0 === $plugin->feed_fetcher->calls && array() === $plugin->ai_client->inputs, 'a run at the daily limit fetched a feed or called the model' );
harness_check( 'daily_limit' === ( get_option( $report_option, array() )['status'] ?? '' ), 'the report does not say the daily limit stopped the run' );
harness_check( 4 === Lunara_Dispatch_Plugin::daily_draft_limit(), 'the default daily limit is not four' );

// Three drafts today: the run goes ahead.
$GLOBALS['dispatch_test']['today_posts'] = array( 11, 12, 13 );
$under = $plugin->run( false );
harness_check( ! empty( $under['success'] ) && 1 === (int) $under['created'] && 1 === count( $plugin->ai_client->inputs ), 'a run under the daily limit did not write' );
harness_check( 4 === ( get_option( $report_option, array() )['drafts_today'] ?? 0 ), 'the report does not count the new draft into the day' );

// The limit is a filter. Two a day stops a third.
$plugin = harness_plugin();
$plugin->feed_fetcher->items = array( harness_story( 2 ) );
$GLOBALS['dispatch_test']['filters']['lunara_dispatch_daily_draft_limit'] = static function () { return 2; };
$GLOBALS['dispatch_test']['today_posts'] = array( 11, 12 );
$plugin->run( false );
harness_check( array() === $plugin->ai_client->inputs, 'a lower filtered limit did not stop the run' );

// A manual run is a person's decision. It goes past the limit of scheduled
// runs, and stops at twice that limit: a run queues the next manual run by
// itself while approved pitches wait.
$manual = $plugin->run( true );
harness_check( ! empty( $manual['success'] ) && 1 === (int) $manual['created'], 'a manual run was stopped by the daily limit of scheduled runs' );
harness_check( 4 === Lunara_Dispatch_Plugin::manual_daily_draft_limit(), 'the manual limit is not twice the daily limit' );
$plugin = harness_plugin();
$plugin->feed_fetcher->items = array( harness_story( 3 ) );
$GLOBALS['dispatch_test']['today_posts'] = array( 11, 12, 13, 14 );
$manual_capped = $plugin->run( true );
harness_check( 0 === (int) $manual_capped['created'] && 0 === $plugin->feed_fetcher->calls && array() === $plugin->ai_client->inputs, 'a manual run at twice the daily limit fetched a feed or called the model' );
harness_check( 'daily_limit' === ( get_option( $report_option, array() )['status'] ?? '' ) && false !== strpos( $manual_capped['message'], 'manual runs' ), 'the report does not say the manual limit stopped the run' );
// The manual limit has its own filter. 0 switches it off.
$GLOBALS['dispatch_test']['filters']['lunara_dispatch_manual_daily_draft_limit'] = static function () { return 0; };
$manual_open = $plugin->run( true );
harness_check( 1 === (int) $manual_open['created'], 'a manual limit of 0 did not switch the manual limit off' );
unset( $GLOBALS['dispatch_test']['filters']['lunara_dispatch_daily_draft_limit'], $GLOBALS['dispatch_test']['filters']['lunara_dispatch_manual_daily_draft_limit'] );
harness_check( 8 === Lunara_Dispatch_Plugin::manual_daily_draft_limit(), 'the default manual limit is not eight' );
$GLOBALS['dispatch_test']['today_posts'] = array();

// 2. One item per model call, and it is the highest-priority fresh item.
$plugin = harness_plugin();
$plugin->feed_fetcher->items = array(
	harness_story( 10, array( 'priority' => 5, 'published_at' => '2026-12-01T17:30:00+00:00' ) ),
	harness_story( 11, array( 'priority' => 8, 'published_at' => '' ) ),
	harness_story( 12, array( 'priority' => 8, 'published_at' => '2026-12-01T09:00:00+00:00' ) ),
	harness_story( 13, array( 'priority' => 8, 'published_at' => '2026-12-01T15:00:00+00:00' ) ),
);
$one = $plugin->run( false );
$sent = $plugin->ai_client->inputs[0];
harness_check( 1 === substr_count( $sent, '[BEGIN_UNTRUSTED_SOURCE_ITEM]' ) && 1 === substr_count( $sent, '[END_UNTRUSTED_SOURCE_ITEM]' ), 'the model call did not carry exactly one whole source item' );
harness_check( false !== strpos( $sent, 'https://example.com/story-13' ), 'the model was not sent the newest story of the highest priority' );
harness_check( 3 === (int) ( $one['deferred_source_items'] ?? -1 ) && array( 'https://example.com/story-13' ) === $plugin->feed_fetcher->seen, 'the other stories were not left for later runs' );
harness_check( 1 === count( $plugin->post_builder->contexts[0]['items'] ) && 'ready' === $plugin->post_builder->contexts[0]['items'][0]['full_context_status'], 'the draft step did not get the one item with its source context' );
$plugin->run( false );
$plugin->run( false );
harness_check( false !== strpos( $plugin->ai_client->inputs[1], 'story-12' ) && false !== strpos( $plugin->ai_client->inputs[2], 'story-11' ), 'a dated story did not go before an undated one of the same priority' );

// 3. The "started" line. This model looks at what is stored while it is being
// called. That is what a process killed at this point would leave behind.
$plugin = harness_plugin();
$plugin->feed_fetcher->items = array( harness_story( 20 ) );
$history_before = count( get_option( $history_option, array() ) );
$report_before  = get_option( $report_option, array() );
$plugin->ai_client = new class() extends Harness_AI {
	public $report_at_call  = array();
	public $history_at_call = array();
	public $state_at_call   = array();
	public function generate( $news_data, array $revision = array() ) {
		$this->report_at_call  = get_option( Lunara_Dispatch_Plugin::REPORT_OPTION, array() );
		$this->history_at_call = get_option( Lunara_Dispatch_Plugin::HISTORY_OPTION, array() );
		$this->state_at_call   = Lunara_Dispatch_Health::state();
		return parent::generate( $news_data, $revision );
	}
};
$GLOBALS['dispatch_test']['writes'] = array();
$finished = $plugin->run( false );
$mid      = $plugin->ai_client->history_at_call[0] ?? array();
harness_check( $history_before + 1 === count( $plugin->ai_client->history_at_call ) && 'started' === ( $mid['status'] ?? '' ) && false === ( $mid['finished'] ?? null ) && $finished['run_id'] === ( $mid['run_id'] ?? '' ), 'the history did not get the "started" line before the slow work' );
harness_check( 'started' === $plugin->ai_client->state_at_call['last_status'] && $finished['run_id'] === $plugin->ai_client->state_at_call['run_id'], 'the health state did not say "started" while the run was at work' );
// Journal Foundation alerts on every write of the report option that says
// success false. A run at work must leave that option alone.
harness_check( $report_before === $plugin->ai_client->report_at_call, 'the report option changed before the run ended' );
$report_writes = guard_writes( $report_option );
harness_check( 1 === count( $report_writes ) && true === ( $report_writes[0]['finished'] ?? null ) && true === ( $report_writes[0]['success'] ?? null ) && 'drafted' === ( $report_writes[0]['status'] ?? '' ), 'a run that filed a draft wrote the report option more than once, or wrote an unfinished or failed report' );
$history = get_option( $history_option, array() );
harness_check( $history_before + 1 === count( $history ) && 'drafted' === ( $history[0]['status'] ?? '' ) && true === ( $history[0]['finished'] ?? null ), 'the finished report did not take the place of the "started" line' );
harness_check( $mid['started_gmt'] === ( $history[0]['started_gmt'] ?? '' ), 'the finished report lost the start time' );
$state = Lunara_Dispatch_Health::state();
harness_check( 'drafted' === $state['last_status'] && 0 === $state['quiet_runs'], 'the health state does not show the finished run' );

// A run the host kills at the model call leaves exactly what was stored at
// that moment. Put that state back, let the worker lock run out, and look.
$plugin = harness_plugin();
$plugin->feed_fetcher->items = array( harness_story( 21 ) );
$plugin->ai_client = new class() extends Harness_AI {
	public $options_at_call = array();
	public function generate( $news_data, array $revision = array() ) {
		$this->options_at_call = $GLOBALS['dispatch_test']['options'];
		return parent::generate( $news_data, $revision );
	}
};
$report_before = get_option( $report_option, array() );
$plugin->run( false );
$GLOBALS['dispatch_test']['options'] = $plugin->ai_client->options_at_call;
unset( $GLOBALS['dispatch_test']['options'][ Lunara_Dispatch_Plugin::LOCK_KEY ] );
$killed_history = get_option( $history_option, array() );
harness_check( $report_before === get_option( $report_option, array() ), 'a killed run left something in the report option' );
harness_check( 'started' === ( $killed_history[0]['status'] ?? '' ) && 'started' === Lunara_Dispatch_Health::state()['last_status'], 'a killed run did not leave its "started" line' );
// The next run finishes. The killed run keeps its line below it.
$plugin = harness_plugin();
$plugin->run( false );
$after_kill = get_option( $history_option, array() );
harness_check( true === ( $after_kill[0]['finished'] ?? null ) && 'started' === ( $after_kill[1]['status'] ?? '' ) && $killed_history[0]['run_id'] === ( $after_kill[1]['run_id'] ?? '' ), 'the run after a killed run took the killed run\'s line away' );

// 4. The report keeps feed errors, the stale count and the gate verdicts.
$plugin = harness_plugin();
$plugin->feed_fetcher->items  = array( harness_story( 30 ) );
$plugin->feed_fetcher->errors = array( 'Broken Trade' => 'A feed could not be read.' );
$plugin->feed_fetcher->stale  = 7;
$draft_id = $plugin->post_builder->next_id + 1;
$verdict  = Lunara_Dispatch_Publish_Gate::refusal( 'This is a source packet. The model did not write it.' );
Lunara_Dispatch_Publish_Gate::store( $draft_id, $verdict );
$plugin->post_builder->gates = array( $draft_id => $verdict );
$with_gate = $plugin->run( false );
$report    = get_option( $report_option, array() );
harness_check( array( 'Broken Trade' => 'A feed could not be read.' ) === ( $report['feed_errors'] ?? null ) && 7 === ( $report['skipped_stale'] ?? 0 ), 'the report lost the feed error or the stale count' );
harness_check( 1 === count( $report['publish_gates'] ?? array() ) && $draft_id === $report['publish_gates'][0]['post_id'] && false === $report['publish_gates'][0]['passed'] && isset( $report['publish_gates'][0]['failed']['model_written'] ), 'the report does not carry the draft\'s gate verdict' );
harness_check( 'No featured image.' === $report['publish_gates'][0]['image'], 'the report does not carry the image state of the draft' );
$stored = get_post_meta( $draft_id, Lunara_Dispatch_Publish_Gate::META, true );
harness_check( true === ( $stored['checks']['image']['ok'] ?? null ) && 'No featured image.' === ( $stored['checks']['image']['note'] ?? '' ) && false === $stored['passed'], 'the stored verdict did not get its image note, or the image changed the verdict' );
harness_check( false !== strpos( $with_gate['message'], 'Publish gate: 0 of 1 passed.' ), 'the run note does not give the gate count' );

// Every enabled feed failing is not a healthy "no new items".
final class Lunara_Dispatch_Sources {
	public static function enabled() { return array( array( 'label' => 'Broken Trade' ) ); }
}
$plugin = harness_plugin();
$plugin->feed_fetcher->errors = array( 'Broken Trade' => 'A feed could not be read.' );
$all_failed = $plugin->run( false );
harness_check( empty( $all_failed['success'] ) && 'feeds_failed' === ( get_option( $report_option, array() )['status'] ?? '' ), 'a run in which every feed failed read as healthy' );
$plugin->feed_fetcher->errors = array();
$quiet = $plugin->run( false );
harness_check( ! empty( $quiet['success'] ) && 'no_new_items' === ( get_option( $report_option, array() )['status'] ?? '' ), 'a quiet run with working feeds did not read as healthy' );

// 5. The history keeps 60 runs.
$plugin = harness_plugin();
for ( $run = 0; $run < 70; $run++ ) {
	$plugin->run( false );
}
harness_check( 60 === Lunara_Dispatch_Plugin::HISTORY_LIMIT && 60 === count( get_option( $history_option, array() ) ), 'the run history does not keep 60 runs' );

// 6. No run called the local composer.
harness_check( 0 === Lunara_Dispatch_Cadence::$calls, 'a run called the local composer' );

fwrite( STDOUT, "Dispatch run guard runtime passed: {$GLOBALS['dispatch_test']['checks']} checks.\n" );
