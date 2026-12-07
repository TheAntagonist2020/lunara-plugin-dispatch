<?php
/**
 * Loud failures (3.5.0).
 *
 * The Journal stopped on 2026-11-13 and nothing said so. One list of problems
 * now feeds the admin notice, the Site Health test and one email a day:
 *
 * - Journal Foundation is absent or incompatible;
 * - the AI provider rejected the key, has no credit, or no key is set;
 * - three runs in a row filed no draft;
 * - no run has reported for twice the schedule interval;
 * - a run started and never finished.
 *
 * Dispatch also gives Journal Foundation its part of the public pulse, as
 * codes only.
 *
 * Run: php tests/dispatch-health-runtime.php
 */

require __DIR__ . DIRECTORY_SEPARATOR . 'dispatch-run-harness-fixture.php';

$now = $GLOBALS['dispatch_test']['now'];

/** The codes of the open problems. */
function health_codes() {
	return array_column( Lunara_Dispatch_Health::problems(), 'code' );
}
/** What the admin notice prints for the current user. */
function health_notice() {
	ob_start();
	Lunara_Dispatch_Health::admin_notice();
	return (string) ob_get_clean();
}
/** A finished run report, one line of history. */
function health_run( $status, $created = 0, $success = true ) {
	return array( 'status' => $status, 'created' => $created, 'success' => $success, 'finished' => true );
}
/** Forget every recorded state between scenarios. */
function health_reset() {
	foreach ( array( Lunara_Dispatch_Health::STATE_OPTION, Lunara_Dispatch_Health::FAILURE_OPTION, Lunara_Dispatch_Health::ALERT_DAY_OPTION, Lunara_Dispatch_Health::SCHEDULE_SET_OPTION, Lunara_Dispatch_Plugin::REPORT_OPTION, Lunara_Dispatch_Plugin::HISTORY_OPTION ) as $option ) {
		delete_option( $option );
	}
	$GLOBALS['dispatch_test']['mail'] = array();
	Lunara_Dispatch_Control_Plane_Client::$present   = true;
	Lunara_Dispatch_Control_Plane_Client::$available = true;
	Lunara_Dispatch_Control_Plane_Client::$enabled   = true;
}

// 1. A healthy site: no problem, no notice, a good Site Health result.
$plugin = harness_plugin();
$plugin->feed_fetcher->items = array( harness_story( 1 ) );
$plugin->run( false );
harness_check( array() === health_codes() && '' === health_notice(), 'a site that just filed a draft shows a problem' );
$tests = Lunara_Dispatch_Health::site_status_tests( array( 'direct' => array( 'other' => array( 'label' => 'Other' ) ) ) );
harness_check( isset( $tests['direct']['other'], $tests['direct']['lunara_dispatch'] ) && is_callable( $tests['direct']['lunara_dispatch']['test'] ), 'the Site Health test is not registered next to the existing tests' );
$healthy = call_user_func( $tests['direct']['lunara_dispatch']['test'] );
harness_check( 'good' === $healthy['status'] && 'lunara_dispatch' === $healthy['test'] && array( 'label', 'status', 'badge', 'description', 'actions', 'test' ) === array_keys( $healthy ), 'a healthy site does not give a good Site Health result in the WordPress shape' );
harness_check( array() === $GLOBALS['dispatch_test']['mail'], 'a healthy run sent an alert email' );

// 2. Journal Foundation absent, then incompatible.
health_reset();
Lunara_Dispatch_Control_Plane_Client::$present = false;
harness_check( array( 'foundation_missing' ) === health_codes(), 'an absent Journal Foundation is not the one reported problem' );
$notice = health_notice();
harness_check( false !== strpos( $notice, 'notice notice-error' ) && false !== strpos( $notice, 'Journal Foundation is not active.' ) && false !== strpos( $notice, 'options-general.php?page=lunara-dispatch-settings' ), 'the notice does not say Foundation is missing and link to Dispatch' );
$critical = Lunara_Dispatch_Health::site_health_test();
harness_check( 'critical' === $critical['status'] && false !== strpos( $critical['description'], 'Journal Foundation is not active.' ), 'Site Health does not report the missing Foundation as critical' );
Lunara_Dispatch_Control_Plane_Client::$present   = true;
Lunara_Dispatch_Control_Plane_Client::$available = false;
harness_check( array( 'foundation_incompatible' ) === health_codes(), 'an incompatible Journal Foundation is not reported as such' );

// A run against a missing Foundation writes its report and sends the day's one email.
Lunara_Dispatch_Control_Plane_Client::$present = false;
$stopped = $plugin->run( false );
harness_check( empty( $stopped['success'] ) && 'foundation_missing' === Lunara_Dispatch_Health::state()['last_status'], 'a run without Foundation did not record why it stopped' );
harness_check( 1 === count( $GLOBALS['dispatch_test']['mail'] ) && 'editor@example.test' === $GLOBALS['dispatch_test']['mail'][0]['to'], 'the alert did not go to the admin address' );
harness_check( false !== strpos( $GLOBALS['dispatch_test']['mail'][0]['message'], 'Journal Foundation is not active.' ) && false !== strpos( $GLOBALS['dispatch_test']['mail'][0]['subject'], 'Lunara Film Dispatch needs attention' ), 'the alert does not carry the plain fact' );
$plugin->run( false );
Lunara_Dispatch_Health::scheduled_check();
harness_check( 1 === count( $GLOBALS['dispatch_test']['mail'] ), 'a second alert went out the same day' );
$GLOBALS['dispatch_test']['now'] = $now + DAY_IN_SECONDS;
Lunara_Dispatch_Health::scheduled_check();
harness_check( 2 === count( $GLOBALS['dispatch_test']['mail'] ), 'the next day did not get its one alert while the problem stayed open' );
$GLOBALS['dispatch_test']['now'] = $now + 2 * DAY_IN_SECONDS;
$GLOBALS['dispatch_test']['filters']['lunara_dispatch_alert_email'] = static function ( $send, $problems ) {
	harness_check( true === $send && 'foundation_missing' === $problems[0]['code'], 'the email filter does not get the default and the problems' );
	return false;
};
Lunara_Dispatch_Health::scheduled_check();
harness_check( 2 === count( $GLOBALS['dispatch_test']['mail'] ), 'the filter did not switch the email off' );
unset( $GLOBALS['dispatch_test']['filters']['lunara_dispatch_alert_email'] );
$GLOBALS['dispatch_test']['now'] = $now;

// 3. The AI provider refused: billing, auth, missing key.
foreach ( array( 'ai_billing_error' => 'has no credit', 'ai_auth_error' => 'rejected the API key', 'missing_api_key' => 'No API key is set' ) as $code => $fact ) {
	health_reset();
	$plugin = harness_plugin();
	$plugin->feed_fetcher->items = array( harness_story( 2 ) );
	$plugin->ai_client->script   = array( new WP_Error( $code, 'SECRET PROVIDER MESSAGE sk-ant-123' ) );
	$plugin->run( false );
	harness_check( array( $code ) === health_codes(), "{$code} is not the reported problem" );
	$notice = health_notice();
	harness_check( false !== strpos( $notice, $fact ) && false !== strpos( $notice, $code ), "the notice does not state the fact for {$code}" );
	harness_check( false === strpos( $notice, 'SECRET PROVIDER MESSAGE' ) && false === strpos( $GLOBALS['dispatch_test']['mail'][0]['message'], 'sk-ant-123' ), "the provider's own message reached the notice or the email for {$code}" );
	harness_check( 1 === count( $GLOBALS['dispatch_test']['mail'] ), "{$code} did not send the day's alert" );
}
// The failure stays on record through a quiet run, and goes when the model answers.
$plugin->feed_fetcher->items = array();
$plugin->run( false );
harness_check( array( 'missing_api_key' ) === health_codes(), 'a quiet run made the open key failure disappear' );
$plugin->feed_fetcher->items = array( harness_story( 3 ) );
$plugin->run( false );
harness_check( array() === health_codes(), 'a working model call did not close the failure' );

// 4. Three runs in a row with no draft.
health_reset();
$plugin = harness_plugin();
$plugin->run( false );
$plugin->run( false );
harness_check( array() === health_codes(), 'two quiet runs already raised the alarm' );
$plugin->run( false );
harness_check( array( 'quiet_runs' ) === health_codes() && false !== strpos( health_notice(), 'The last 3 runs filed no draft.' ), 'three quiet runs in a row did not raise the alarm' );
$plugin->feed_fetcher->items = array( harness_story( 4 ) );
$plugin->run( false );
harness_check( array() === health_codes(), 'a new draft did not clear the quiet-run alarm' );

// A run that was told not to write is not a missed draft.
harness_check( 0 === Lunara_Dispatch_Health::quiet_runs( array( health_run( 'daily_limit' ), health_run( 'daily_limit' ), health_run( 'pitches_filed' ), health_run( 'disabled', 0, false ), health_run( 'drafted', 1 ) ) ), 'runs stopped by the daily limit, pitch mode or the switch counted as missed drafts' );
harness_check( 2 === Lunara_Dispatch_Health::quiet_runs( array( health_run( 'daily_limit' ), health_run( 'no_new_items' ), health_run( 'started', 0, false ), health_run( 'quality_gate' ), health_run( 'drafted', 1 ), health_run( 'no_new_items' ) ) ), 'quiet runs were not counted back to the last draft' );
// A site upgraded in place holds history lines that Dispatch 3.4.8 wrote. Such
// a line has no status code, only the sentence. A switched-off run, a locked
// run and a pitch-mode run of 3.4.8 are not missed drafts either; every other
// 3.4.8 run that filed nothing still is.
$old_line = static function ( $success, $message, $created = 0 ) {
	return array( 'run_id' => 'old', 'timestamp_gmt' => '2026-12-06 10:00:00', 'success' => $success, 'message' => $message, 'created' => $created, 'imported' => 0, 'post_status' => 'draft', 'feed_errors' => array(), 'retry_required' => false, 'ai_error_code' => '' );
};
$old_told_not_to_write = array(
	$old_line( false, 'Automation is disabled. Enable it in settings or use Run Now.' ),
	$old_line( false, 'Another dispatch run is already in progress. Try again in a minute.' ),
	$old_line( true, 'Pitch mode: filed 3 new pitch(es); 5 waiting for the editor in the LUNARA FILM Hub. No drafts written.' ),
);
harness_check( 0 === Lunara_Dispatch_Health::quiet_runs( $old_told_not_to_write ), 'a 3.4.8 run that was switched off, locked or in pitch mode counted as a missed draft' );
$old_quiet = array(
	$old_line( false, 'Lunara Journal Foundation is not active. Dispatch cannot run without it.' ),
	$old_line( true, 'No new items to import across all enabled sources.' ),
	$old_line( false, 'The AI provider was unavailable.' ),
);
harness_check( 3 === Lunara_Dispatch_Health::quiet_runs( $old_quiet ), 'a 3.4.8 run that could write and filed nothing is no longer counted' );
harness_check( 2 === Lunara_Dispatch_Health::quiet_runs( array_merge( array( health_run( 'no_new_items' ), health_run( 'disabled', 0, false ) ), $old_told_not_to_write, array( $old_quiet[1], $old_line( true, 'Created 1 draft post(s).', 1 ), $old_quiet[2] ) ) ), 'the count over 3.5.0 lines on top of 3.4.8 lines is wrong' );
// The alarm after an upgrade: the first 3.5.0 run that files nothing, on top
// of 3.4.8 runs that were told not to write, is one quiet run and no alarm.
health_reset();
update_option( Lunara_Dispatch_Plugin::HISTORY_OPTION, $old_told_not_to_write );
$plugin = harness_plugin();
$plugin->run( false );
harness_check( 1 === Lunara_Dispatch_Health::state()['quiet_runs'] && array() === health_codes(), 'the first quiet run after the upgrade raised the alarm with 3.4.8 runs that were told not to write' );
// With real quiet runs of 3.4.8 below it, the same run is the third and the alarm is true.
health_reset();
update_option( Lunara_Dispatch_Plugin::HISTORY_OPTION, array( $old_quiet[1], $old_quiet[2] ) );
$plugin = harness_plugin();
$plugin->run( false );
harness_check( 3 === Lunara_Dispatch_Health::state()['quiet_runs'] && array( 'quiet_runs' ) === health_codes(), 'two quiet 3.4.8 runs and one quiet 3.5.0 run did not raise the alarm' );
health_reset();

// With automation switched off nobody expects a draft.
Lunara_Dispatch_Health::record_run( array( 'status' => 'no_new_items', 'success' => true, 'timestamp_gmt' => gmdate( 'Y-m-d H:i:s', $now ) ), array( health_run( 'no_new_items' ), health_run( 'no_new_items' ), health_run( 'no_new_items' ) ), $now );
harness_check( array( 'quiet_runs' ) === health_codes(), 'the recorded quiet runs are not reported' );
Lunara_Dispatch_Control_Plane_Client::$enabled = false;
harness_check( array() === health_codes() && '' === health_notice(), 'a switched-off Dispatch raised a quiet-run alarm' );

// 5. No run report for twice the schedule interval. Every four hours: eight hours.
health_reset();
$plugin = harness_plugin();
$plugin->feed_fetcher->items = array( harness_story( 5 ) );
$plugin->run( false );
$GLOBALS['dispatch_test']['now'] = $now + 8 * HOUR_IN_SECONDS;
harness_check( array() === health_codes(), 'a report exactly two intervals old already counts as stale' );
$GLOBALS['dispatch_test']['now'] = $now + 8 * HOUR_IN_SECONDS + 60;
harness_check( array( 'run_stale' ) === health_codes() && false !== strpos( health_notice(), 'No run has reported for 8 hours.' ), 'a report older than two intervals did not raise the alarm' );
Lunara_Dispatch_Control_Plane_Client::$schedule = 'daily';
harness_check( array() === health_codes(), 'a daily schedule was held to the four-hour limit' );
Lunara_Dispatch_Control_Plane_Client::$schedule = 'every_4_hours';
// A site with no report at all counts from the moment Dispatch created its schedule.
health_reset();
harness_check( array() === health_codes(), 'a site with no report and no schedule record raised an alarm' );
update_option( Lunara_Dispatch_Health::SCHEDULE_SET_OPTION, $now );
harness_check( array( 'run_stale' ) === health_codes(), 'a schedule created nine hours ago with no run since did not raise the alarm' );
$GLOBALS['dispatch_test']['now'] = $now;

// The site right after an upgrade in place. The run event was already there,
// so nothing recorded a schedule time, and no run of this version has
// reported. The last stored report is ten days old and WP-Cron is not
// firing. The stale-run alarm counts from that report.
health_reset();
$GLOBALS['dispatch_test']['events'][ Lunara_Dispatch_Plugin::CRON_HOOK ]   = $now - 9 * DAY_IN_SECONDS;
$GLOBALS['dispatch_test']['events'][ Lunara_Dispatch_Health::CHECK_HOOK ] = $now + HOUR_IN_SECONDS;
update_option( Lunara_Dispatch_Plugin::REPORT_OPTION, array( 'timestamp_gmt' => gmdate( 'Y-m-d H:i:s', $now - 10 * DAY_IN_SECONDS ), 'success' => true, 'created' => 1 ) );
Lunara_Dispatch_Plugin::ensure_schedule();
harness_check( array( 'run_stale' ) === health_codes() && false !== strpos( health_notice(), 'No run has reported for 240 hours.' ), 'a ten-day-old report on an upgraded site raised no stale-run alarm' );
harness_check( true === Lunara_Dispatch_Health::maybe_send_alert( $now ) && 1 === count( $GLOBALS['dispatch_test']['mail'] ), 'the stale run on an upgraded site sent no alert' );
// A report with a time that cannot be read is not trusted as a clock.
update_option( Lunara_Dispatch_Plugin::REPORT_OPTION, array( 'timestamp_gmt' => 'not a time', 'success' => true ) );
harness_check( array() === health_codes(), 'an unreadable report time was used as a clock' );
// The first run of this version reports, and the alarm is over.
$plugin = harness_plugin();
$plugin->feed_fetcher->items = array( harness_story( 6 ) );
$plugin->run( false );
harness_check( array() === health_codes(), 'the first run after the upgrade did not end the stale-run alarm' );
unset( $GLOBALS['dispatch_test']['events'][ Lunara_Dispatch_Plugin::CRON_HOOK ], $GLOBALS['dispatch_test']['events'][ Lunara_Dispatch_Health::CHECK_HOOK ] );

// 6. A run that started and never finished.
health_reset();
Lunara_Dispatch_Health::record_started( 'run-killed', gmdate( 'Y-m-d H:i:s', $now ) );
$GLOBALS['dispatch_test']['now'] = $now + 10 * MINUTE_IN_SECONDS;
harness_check( array() === health_codes(), 'a run ten minutes old was called unfinished' );
$GLOBALS['dispatch_test']['now'] = $now + 21 * MINUTE_IN_SECONDS;
harness_check( array( 'run_never_finished' ) === health_codes() && false !== strpos( health_notice(), 'never finished' ), 'a run that started 21 minutes ago and never finished raised no alarm' );
$GLOBALS['dispatch_test']['now'] = $now;

// 7. Only a user who can manage options sees the notice.
health_reset();
Lunara_Dispatch_Control_Plane_Client::$present = false;
$GLOBALS['dispatch_test']['caps'] = array( 'edit_posts' );
harness_check( '' === health_notice(), 'a user who cannot manage options saw the notice' );
$GLOBALS['dispatch_test']['caps'] = array( 'manage_options' );
harness_check( '' !== health_notice(), 'an administrator did not see the notice' );

// 8. The pulse: six keys, codes only.
health_reset();
$plugin = harness_plugin();
$plugin->feed_fetcher->items = array( harness_story( 6 ) );
$GLOBALS['dispatch_test']['today_posts'] = array( 21 );
$plugin->run( false );
$pulse = Lunara_Dispatch_Health::pulse( array( 'foundation' => array( 'kept' => true ) ) );
harness_check( array( 'kept' => true ) === $pulse['foundation'], 'the pulse filter dropped what Journal Foundation put in' );
harness_check( array( 'version', 'enabled', 'last_run_at', 'last_run_status', 'last_error_code', 'drafts_today' ) === array_keys( $pulse['dispatch'] ), 'the Dispatch pulse does not hold exactly the six contract keys' );
harness_check( 'fixture' === $pulse['dispatch']['version'] && true === $pulse['dispatch']['enabled'] && gmdate( 'c', $now ) === $pulse['dispatch']['last_run_at'], 'the pulse does not give the version, the switch and the GMT time of the last run' );
harness_check( 'drafted' === $pulse['dispatch']['last_run_status'] && '' === $pulse['dispatch']['last_error_code'] && 2 === $pulse['dispatch']['drafts_today'], 'the pulse does not give the status code and the day\'s draft count' );

// A billing failure with a provider message, a key and a URL in it: the pulse gets the code.
$GLOBALS['dispatch_test']['today_posts'] = array();
$plugin->feed_fetcher->items = array( harness_story( 7 ) );
$plugin->feed_fetcher->errors = array( 'SECRET FEED LABEL' => 'https://secret.example/feed failed' );
$plugin->ai_client->script   = array( new WP_Error( 'ai_billing_error', 'SECRET PROVIDER MESSAGE sk-ant-123 https://secret.example/key' ) );
$plugin->run( false );
$failed_pulse = Lunara_Dispatch_Health::pulse( array() );
harness_check( 'ai_billing_error' === $failed_pulse['dispatch']['last_run_status'] && 'ai_billing_error' === $failed_pulse['dispatch']['last_error_code'], 'the pulse does not show the billing failure as a code' );
$encoded = json_encode( $failed_pulse );
foreach ( array( 'SECRET', 'sk-ant', 'secret.example', 'Example Trade', 'story-7', 'credit' ) as $needle ) {
	harness_check( false === stripos( $encoded, $needle ), "the pulse leaked \"{$needle}\"" );
}
foreach ( $failed_pulse['dispatch'] as $key => $value ) {
	harness_check( is_bool( $value ) || is_int( $value ) || 1 === preg_match( '/^[A-Za-z0-9_.:+\-]*$/', (string) $value ), "pulse value {$key} is not a code, a number or a time" );
}
// The count is for the site-local day. Yesterday's count is not today's.
$GLOBALS['dispatch_test']['now'] = $now + DAY_IN_SECONDS;
harness_check( 0 === Lunara_Dispatch_Health::pulse( array() )['dispatch']['drafts_today'], 'yesterday\'s draft count was shown as today\'s' );
// Foundation gone: the pulse still answers, and says Dispatch is not enabled.
Lunara_Dispatch_Control_Plane_Client::$present = false;
harness_check( false === Lunara_Dispatch_Health::pulse( null )['dispatch']['enabled'], 'the pulse calls Dispatch enabled with no Journal Foundation' );

// 9. The plugin registers each surface once.
Lunara_Dispatch_Health::bootstrap();
$hooks = $GLOBALS['dispatch_test']['hooks'];
foreach ( array( 'admin_notices', 'site_status_tests', 'lunara_journal_pulse', Lunara_Dispatch_Health::CHECK_HOOK ) as $hook ) {
	harness_check( isset( $hooks[ $hook ] ) && 1 === count( $hooks[ $hook ] ) && is_callable( $hooks[ $hook ][0] ), "nothing is hooked to {$hook}" );
}

fwrite( STDOUT, "Dispatch health runtime passed: {$GLOBALS['dispatch_test']['checks']} checks.\n" );
