<?php
/**
 * Behavior contract for the Dispatch schedule (3.4.4).
 *
 * On 2026-10-31 the active copy moved from `lunara-plugin-dispatch-main`
 * (3.4.2) to the deployed folder (3.4.3). Deactivating the old copy cleared
 * the every-4-hours run, as designed, but activating the new copy scheduled
 * nothing: activation runs after plugins_loaded, so the plugin's custom
 * intervals were not registered yet, and WordPress rejects an event with an
 * unknown interval. The checks:
 *
 * - activation schedules the run with the Control Plane's interval, before
 *   the plugin instance exists;
 * - a normal load puts a missing schedule back, once;
 * - deactivation clears it;
 * - 3.5.0: the health check has its own twice-daily event, Dispatch records
 *   when it created the run schedule, and a run event that kept the wrong
 *   interval is corrected in admin or cron context only.
 *
 * The stubs follow WordPress: wp_schedule_event() returns false for an
 * interval that the cron_schedules filter has not registered.
 *
 * Run: php tests/dispatch-schedule-runtime.php
 */

$root = dirname( __DIR__ );
define( 'ABSPATH', $root . DIRECTORY_SEPARATOR );
define( 'LUNARA_DISPATCH_DIR', $root . DIRECTORY_SEPARATOR );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

$checks = 0;
function dispatch_schedule_assert( $condition, $message ) {
	global $checks;
	++$checks;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

$GLOBALS['t'] = array( 'filters' => array(), 'events' => array(), 'schedule' => 'every_4_hours', 'admin' => false );

function add_filter( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['t']['filters'][ $hook ][] = $callback; return true; }
function add_action( $hook, $callback, $priority = 10, $args = 1 ) { return add_filter( $hook, $callback, $priority, $args ); }
function apply_filters( $hook, $value ) {
	foreach ( $GLOBALS['t']['filters'][ $hook ] ?? array() as $callback ) {
		$value = call_user_func( $callback, $value );
	}
	return $value;
}
function do_action( $hook ) {
	foreach ( $GLOBALS['t']['filters'][ $hook ] ?? array() as $callback ) {
		call_user_func( $callback );
	}
}
function __( $text ) { return $text; }
function is_admin() { return ! empty( $GLOBALS['t']['admin'] ); }
function wp_get_scheduled_event( $hook ) {
	foreach ( $GLOBALS['t']['events'] as $event ) {
		if ( $hook === $event['hook'] ) {
			return (object) array( 'hook' => $hook, 'timestamp' => $event['time'], 'schedule' => $event['recurrence'] );
		}
	}
	return false;
}
/** The events of one hook. */
function dispatch_schedule_events( $hook ) {
	return array_values( array_filter( $GLOBALS['t']['events'], static function ( $event ) use ( $hook ) { return $hook === $event['hook']; } ) );
}

/** WordPress: core intervals plus those the cron_schedules filter adds. */
function wp_get_schedules() {
	$core = array(
		'hourly'     => array( 'interval' => HOUR_IN_SECONDS ),
		'twicedaily' => array( 'interval' => 12 * HOUR_IN_SECONDS ),
		'daily'      => array( 'interval' => DAY_IN_SECONDS ),
		'weekly'     => array( 'interval' => 7 * DAY_IN_SECONDS ),
	);
	return array_merge( apply_filters( 'cron_schedules', array() ), $core );
}
/** WordPress: an event with an unknown interval is rejected. */
function wp_schedule_event( $timestamp, $recurrence, $hook ) {
	if ( ! isset( wp_get_schedules()[ $recurrence ] ) ) {
		return false;
	}
	$GLOBALS['t']['events'][] = array( 'hook' => $hook, 'time' => $timestamp, 'recurrence' => $recurrence );
	return true;
}
function wp_next_scheduled( $hook ) {
	foreach ( $GLOBALS['t']['events'] as $event ) {
		if ( $hook === $event['hook'] ) {
			return $event['time'];
		}
	}
	return false;
}
function wp_clear_scheduled_hook( $hook ) {
	$GLOBALS['t']['events'] = array_values( array_filter( $GLOBALS['t']['events'], static function ( $event ) use ( $hook ) { return $hook !== $event['hook']; } ) );
	return true;
}

// Journal Foundation owns the Control Plane; Dispatch reads its schedule.
final class Lunara_Dispatch_Control_Plane_Client {
	public static function schedule() { return $GLOBALS['t']['schedule']; }
	public static function enabled() { return true; }
}
final class Lunara_Dispatch_Sources {
	public static function install_defaults_if_empty() {}
}

// Options (the record of when the schedule was created) use the shared store.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'dispatch-wp-stubs-fixture.php';
require_once $root . DIRECTORY_SEPARATOR . 'includes/class-plugin.php';

$hook       = Lunara_Dispatch_Plugin::CRON_HOOK;
$check_hook = Lunara_Dispatch_Health::CHECK_HOOK;

// The fixture rejects an unregistered interval, as WordPress does: this is
// what 3.4.3's activation ran into.
dispatch_schedule_assert( false === wp_schedule_event( time(), 'lunara_every_4_hours', $hook ) && array() === $GLOBALS['t']['events'], 'an interval nobody registered is rejected' );

// Activation, in a request where plugins_loaded has already run: no plugin
// instance, so only activation itself can register the intervals.
$before = time();
Lunara_Dispatch_Plugin::on_activate();
$events = dispatch_schedule_events( $hook );
dispatch_schedule_assert( 1 === count( $events ) && 'lunara_every_4_hours' === $events[0]['recurrence'], 'activation schedules the run every 4 hours, as the Control Plane says' );
dispatch_schedule_assert( $events[0]['time'] >= $before + HOUR_IN_SECONDS && $events[0]['time'] <= time() + HOUR_IN_SECONDS, 'the first run is an hour out' );
$checks_scheduled = dispatch_schedule_events( $check_hook );
dispatch_schedule_assert( 1 === count( $checks_scheduled ) && 'twicedaily' === $checks_scheduled[0]['recurrence'], 'activation schedules the health check twice a day' );
$set_at = (int) get_option( Lunara_Dispatch_Health::SCHEDULE_SET_OPTION, 0 );
dispatch_schedule_assert( $set_at >= $before && $set_at <= time(), 'Dispatch records when it created the run schedule' );
Lunara_Dispatch_Plugin::on_activate();
dispatch_schedule_assert( 1 === count( dispatch_schedule_events( $hook ) ) && 1 === count( dispatch_schedule_events( $check_hook ) ), 'activating again does not add a second run or a second health check' );

// Deactivation clears both.
Lunara_Dispatch_Plugin::on_deactivate();
dispatch_schedule_assert( false === wp_next_scheduled( $hook ), 'deactivation clears the run' );
dispatch_schedule_assert( false === wp_next_scheduled( $check_hook ), 'deactivation clears the health check' );

// A normal load with the schedule missing (the live state after 3.4.3's
// activation): the next load puts it back, once.
$GLOBALS['t']['filters'] = array();
update_option( Lunara_Dispatch_Health::SCHEDULE_SET_OPTION, 0 );
Lunara_Dispatch_Plugin::instance();
do_action( 'wp_loaded' );
dispatch_schedule_assert( 1 === count( dispatch_schedule_events( $hook ) ) && 'lunara_every_4_hours' === dispatch_schedule_events( $hook )[0]['recurrence'], 'a missing run comes back on the next load' );
dispatch_schedule_assert( 1 === count( dispatch_schedule_events( $check_hook ) ), 'a missing health check comes back on the next load' );
dispatch_schedule_assert( (int) get_option( Lunara_Dispatch_Health::SCHEDULE_SET_OPTION, 0 ) > 0, 'a healed schedule is recorded with its time' );
do_action( 'wp_loaded' );
dispatch_schedule_assert( 1 === count( dispatch_schedule_events( $hook ) ) && 1 === count( dispatch_schedule_events( $check_hook ) ), 'a later load leaves existing events alone' );

// The interval follows the Control Plane.
wp_clear_scheduled_hook( $hook );
$GLOBALS['t']['schedule'] = 'every_2_hours';
do_action( 'wp_loaded' );
dispatch_schedule_assert( 'lunara_every_2_hours' === dispatch_schedule_events( $hook )[0]['recurrence'], 'the run follows the Control Plane interval' );
wp_clear_scheduled_hook( $hook );
$GLOBALS['t']['schedule'] = 'daily';
do_action( 'wp_loaded' );
dispatch_schedule_assert( 'daily' === dispatch_schedule_events( $hook )[0]['recurrence'], 'a daily Control Plane setting gives a daily run' );

// 3.5.0: an event that kept another interval (the schedule changed while
// Dispatch was off). A visitor request leaves it; an admin request corrects it.
$GLOBALS['t']['schedule'] = 'every_4_hours';
do_action( 'wp_loaded' );
dispatch_schedule_assert( 'daily' === dispatch_schedule_events( $hook )[0]['recurrence'], 'a front-end load does not touch an existing run event' );
$GLOBALS['t']['admin'] = true;
do_action( 'wp_loaded' );
dispatch_schedule_assert( 1 === count( dispatch_schedule_events( $hook ) ) && 'lunara_every_4_hours' === dispatch_schedule_events( $hook )[0]['recurrence'], 'an admin load corrects a run event with the wrong interval' );
do_action( 'wp_loaded' );
dispatch_schedule_assert( 1 === count( dispatch_schedule_events( $hook ) ), 'a matching run event is left alone in admin' );

// 3.5.0: an upgrade in place. The run event is already there, so nothing
// records when it was created, and no run of this version has reported yet.
// The first admin or cron load starts the clock of the stale-run check. A
// visitor request writes nothing.
foreach ( array( Lunara_Dispatch_Health::SCHEDULE_SET_OPTION, Lunara_Dispatch_Health::STATE_OPTION, Lunara_Dispatch_Plugin::REPORT_OPTION ) as $option ) {
	delete_option( $option );
}
$GLOBALS['t']['admin'] = false;
do_action( 'wp_loaded' );
dispatch_schedule_assert( 0 === (int) get_option( Lunara_Dispatch_Health::SCHEDULE_SET_OPTION, 0 ), 'a visitor request started the stale-run clock' );
$GLOBALS['t']['admin'] = true;
$before = time();
do_action( 'wp_loaded' );
$clock = (int) get_option( Lunara_Dispatch_Health::SCHEDULE_SET_OPTION, 0 );
dispatch_schedule_assert( $clock >= $before && $clock <= time(), 'the first admin load after an upgrade did not start the stale-run clock' );
update_option( Lunara_Dispatch_Health::SCHEDULE_SET_OPTION, 12345 );
do_action( 'wp_loaded' );
dispatch_schedule_assert( 12345 === (int) get_option( Lunara_Dispatch_Health::SCHEDULE_SET_OPTION, 0 ), 'a later load moved the clock' );
// A site whose stored run report gives the time needs no new clock.
delete_option( Lunara_Dispatch_Health::SCHEDULE_SET_OPTION );
update_option( Lunara_Dispatch_Plugin::REPORT_OPTION, array( 'timestamp_gmt' => '2026-11-13 04:00:00', 'success' => false ) );
do_action( 'wp_loaded' );
dispatch_schedule_assert( 0 === (int) get_option( Lunara_Dispatch_Health::SCHEDULE_SET_OPTION, 0 ), 'a site with a stored run report got a second clock' );

fwrite( STDOUT, "Dispatch schedule runtime passed: {$checks} checks.\n" );
