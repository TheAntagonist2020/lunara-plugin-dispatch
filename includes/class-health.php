<?php
/**
 * Lunara_Dispatch_Health
 *
 * Makes a stopped or quiet Dispatch loud. One list of problems feeds the
 * admin notice, the Site Health test and the daily email. The same state
 * gives Journal Foundation its part of the public pulse, as codes only.
 *
 * The state is small and autoloaded, so the notice costs no query.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Lunara_Dispatch_Health {

	const STATE_OPTION        = 'lunara_dispatch_health_state';
	const FAILURE_OPTION      = 'lunara_dispatch_ai_failure';
	const PACKET_DAY_OPTION   = 'lunara_dispatch_packet_day';
	const ALERT_DAY_OPTION    = 'lunara_dispatch_alert_day';
	const SCHEDULE_SET_OPTION = 'lunara_dispatch_schedule_set_at';
	const CHECK_HOOK          = 'lunara_dispatch_health_check';
	const QUIET_RUNS          = 3;
	// A run holds its lock for 20 minutes at most. A start older than that never finished.
	const UNFINISHED_AFTER    = 1200;
	// How Dispatch 3.4.8 and older wrote a run that was told not to write. Those lines carry no status code.
	const OLD_NEUTRAL_SENTENCES = array(
		'disabled'      => 'Automation is disabled.',
		'locked'        => 'Another dispatch run is already in progress.',
		'pitches_filed' => 'Pitch mode: filed ',
	);

	/**
	 * Run states that are not a missed draft: the run was told not to write.
	 *
	 * @return string[]
	 */
	public static function neutral_statuses() {
		return array( 'started', 'daily_limit', 'disabled', 'locked', 'pitches_filed' );
	}

	/**
	 * The status code of one history line. A line that Dispatch 3.4.8 or an
	 * older release wrote has no code, only the sentence. Three of those
	 * sentences mean that the run was told not to write: automation was
	 * switched off, another run held the lock, or pitch mode filed pitches.
	 * Every other old line has no code and counts as a run that could write.
	 *
	 * @param array $report One line of the run history.
	 * @return string
	 */
	public static function report_status( $report ) {
		if ( ! is_array( $report ) ) {
			return '';
		}
		if ( isset( $report['status'] ) ) {
			return self::code( $report['status'] );
		}
		$message = is_scalar( $report['message'] ?? null ) ? (string) $report['message'] : '';
		foreach ( self::OLD_NEUTRAL_SENTENCES as $status => $start ) {
			if ( 0 === strpos( $message, $start ) ) {
				return $status;
			}
		}
		return '';
	}

	public static function bootstrap() {
		add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
		add_filter( 'site_status_tests', array( __CLASS__, 'site_status_tests' ) );
		add_filter( 'lunara_journal_pulse', array( __CLASS__, 'pulse' ) );
		add_action( self::CHECK_HOOK, array( __CLASS__, 'scheduled_check' ) );
	}

	/* ───────────────────────── AI failure record ───────────────────────── */

	/**
	 * Failures that a retry cannot fix. The owner has to act on the key or
	 * the account, so Dispatch files nothing and keeps the story.
	 *
	 * @param string $code AI error code.
	 * @return bool
	 */
	public static function is_hard_ai_error( $code ) {
		return in_array( sanitize_key( (string) $code ), array( 'ai_auth_error', 'ai_billing_error', 'missing_api_key' ), true );
	}

	/**
	 * Keep the failure until a model call works again.
	 *
	 * @param string $code AI error code.
	 * @param int    $now  Unix time.
	 * @return array The stored record.
	 */
	public static function record_ai_failure( $code, $now ) {
		$previous = self::ai_failure();
		$code     = sanitize_key( (string) $code );
		$record   = array(
			'code'     => $code,
			'at'       => gmdate( 'c', (int) $now ),
			'first_at' => ( ! empty( $previous ) && $previous['code'] === $code ) ? $previous['first_at'] : gmdate( 'c', (int) $now ),
			'count'    => ( ! empty( $previous ) && $previous['code'] === $code ) ? (int) $previous['count'] + 1 : 1,
		);
		update_option( self::FAILURE_OPTION, $record, true );
		return $record;
	}

	public static function clear_ai_failure() {
		if ( ! empty( self::ai_failure() ) ) {
			delete_option( self::FAILURE_OPTION );
		}
	}

	/**
	 * @return array code, at, first_at, count; empty when no failure is open.
	 */
	public static function ai_failure() {
		$record = get_option( self::FAILURE_OPTION, array() );
		if ( ! is_array( $record ) || empty( $record['code'] ) ) {
			return array();
		}
		return array(
			'code'     => sanitize_key( (string) $record['code'] ),
			'at'       => sanitize_text_field( (string) ( $record['at'] ?? '' ) ),
			'first_at' => sanitize_text_field( (string) ( $record['first_at'] ?? ( $record['at'] ?? '' ) ) ),
			'count'    => max( 1, (int) ( $record['count'] ?? 1 ) ),
		);
	}

	/* ───────────────────── Source packet, once a day ───────────────────── */

	public static function packet_allowed_today( $now ) {
		return Lunara_Dispatch_Publish_Gate::local_day( $now ) !== (string) get_option( self::PACKET_DAY_OPTION, '' );
	}

	public static function mark_packet_day( $now ) {
		update_option( self::PACKET_DAY_OPTION, Lunara_Dispatch_Publish_Gate::local_day( $now ), false );
	}

	/* ───────────────────────────── Run state ───────────────────────────── */

	/**
	 * @return array run_id, last_run_at, last_status, last_error_code, quiet_runs, day, drafts_today.
	 */
	public static function state() {
		$state = get_option( self::STATE_OPTION, array() );
		$state = is_array( $state ) ? $state : array();
		return array(
			'run_id'          => sanitize_text_field( (string) ( $state['run_id'] ?? '' ) ),
			'last_run_at'     => sanitize_text_field( (string) ( $state['last_run_at'] ?? '' ) ),
			'last_status'     => self::code( $state['last_status'] ?? '' ),
			'last_error_code' => self::code( $state['last_error_code'] ?? '' ),
			'quiet_runs'      => max( 0, (int) ( $state['quiet_runs'] ?? 0 ) ),
			'day'             => sanitize_text_field( (string) ( $state['day'] ?? '' ) ),
			'drafts_today'    => max( 0, (int) ( $state['drafts_today'] ?? 0 ) ),
		);
	}

	/**
	 * Note that a run began. A process the host kills leaves this state.
	 *
	 * @param string $run_id      Run ID.
	 * @param string $started_gmt GMT time, Y-m-d H:i:s.
	 * @return void
	 */
	public static function record_started( $run_id, $started_gmt ) {
		$state                    = self::state();
		$state['run_id']          = sanitize_text_field( (string) $run_id );
		$state['last_run_at']     = sanitize_text_field( (string) $started_gmt );
		$state['last_status']     = 'started';
		$state['last_error_code'] = '';
		update_option( self::STATE_OPTION, $state, true );
	}

	/**
	 * Store the outcome of a finished run, then send the daily alert when it
	 * is due.
	 *
	 * @param array    $report       The run report.
	 * @param array    $history      Run history, newest first, this run included.
	 * @param int      $now          Unix time.
	 * @param int|null $drafts_today Drafts filed today after this run; null keeps the last count for the day.
	 * @return array The stored state.
	 */
	public static function record_run( array $report, array $history, $now, $drafts_today = null ) {
		$previous = self::state();
		$day      = Lunara_Dispatch_Publish_Gate::local_day( $now );
		$status   = self::code( $report['status'] ?? '' );
		$ai_error = self::code( $report['ai_error_code'] ?? '' );
		if ( null === $drafts_today ) {
			$drafts_today = $previous['day'] === $day ? $previous['drafts_today'] : 0;
		}
		$state = array(
			'run_id'          => sanitize_text_field( (string) ( $report['run_id'] ?? '' ) ),
			'last_run_at'     => sanitize_text_field( (string) ( $report['timestamp_gmt'] ?? '' ) ),
			'last_status'     => $status,
			'last_error_code' => '' !== $ai_error ? $ai_error : ( empty( $report['success'] ) ? $status : '' ),
			'quiet_runs'      => self::quiet_runs( $history ),
			'day'             => $day,
			'drafts_today'    => max( 0, (int) $drafts_today ),
		);
		update_option( self::STATE_OPTION, $state, true );
		self::maybe_send_alert( $now );
		return $state;
	}

	/**
	 * How many of the newest runs in a row filed no draft. A run that was told
	 * not to write (daily limit, switched off, locked, pitch mode) is passed
	 * over, also when Dispatch 3.4.8 wrote its line.
	 *
	 * @param array $history Reports, newest first.
	 * @return int
	 */
	public static function quiet_runs( $history ) {
		$count = 0;
		foreach ( is_array( $history ) ? $history : array() as $report ) {
			if ( ! is_array( $report ) ) {
				continue;
			}
			if ( ! empty( $report['created'] ) ) {
				break;
			}
			if ( in_array( self::report_status( $report ), self::neutral_statuses(), true ) ) {
				continue;
			}
			$count++;
		}
		return $count;
	}

	/* ───────────────────────────── Problems ────────────────────────────── */

	/**
	 * Every open problem, as a code and one plain sentence.
	 *
	 * @param int $now Unix time; 0 uses the run clock.
	 * @return array[] Rows with code and message.
	 */
	public static function problems( $now = 0 ) {
		$now      = $now > 0 ? (int) $now : Lunara_Dispatch_Publish_Gate::now();
		$problems = array();

		$foundation = self::foundation_state();
		if ( 'ready' !== $foundation ) {
			$problems[] = array(
				'code'    => 'missing' === $foundation ? 'foundation_missing' : 'foundation_incompatible',
				'message' => 'missing' === $foundation
					? 'Journal Foundation is not active. Dispatch cannot file a draft without it.'
					: 'Journal Foundation is active, but Dispatch does not support its protocol. Dispatch cannot file a draft.',
			);
			// Every other check would only repeat this one.
			return $problems;
		}

		$failure = self::ai_failure();
		if ( ! empty( $failure ) && self::is_hard_ai_error( $failure['code'] ) ) {
			$problems[] = array(
				'code'    => $failure['code'],
				'message' => self::ai_failure_sentence( $failure ),
			);
		}

		if ( ! self::automation_enabled() ) {
			return $problems;
		}

		$state = self::state();
		if ( $state['quiet_runs'] >= self::QUIET_RUNS ) {
			$problems[] = array(
				'code'    => 'quiet_runs',
				'message' => sprintf( 'The last %d runs filed no draft.', $state['quiet_runs'] ),
			);
		}

		$last_run = '' !== $state['last_run_at'] ? (int) strtotime( $state['last_run_at'] . ' UTC' ) : 0;
		if ( 'started' === $state['last_status'] && $last_run > 0 && $now - $last_run > self::UNFINISHED_AFTER ) {
			$problems[] = array(
				'code'    => 'run_never_finished',
				'message' => sprintf( 'The run that started at %s GMT never finished.', $state['last_run_at'] ),
			);
		}

		$interval = self::schedule_interval();
		$last     = max( $last_run, (int) get_option( self::SCHEDULE_SET_OPTION, 0 ) );
		if ( $last <= 0 ) {
			// A site that came up from an older version has no health state
			// yet. Its last stored run report still says when a run last ended.
			$last = self::last_report_time();
		}
		if ( $interval > 0 && $last > 0 && $now - $last > 2 * $interval ) {
			$problems[] = array(
				'code'    => 'run_stale',
				'message' => sprintf(
					'No run has reported for %d hours. The schedule is one run every %d hours.',
					(int) floor( ( $now - $last ) / HOUR_IN_SECONDS ),
					(int) round( $interval / HOUR_IN_SECONDS )
				),
			);
		}

		return $problems;
	}

	/**
	 * When the stored run report was written, as Unix time. 0 when there is
	 * no report or its time cannot be read.
	 *
	 * @return int
	 */
	private static function last_report_time() {
		$report = get_option( 'lunara_dispatch_last_run_report', array() );
		$stamp  = ( is_array( $report ) && isset( $report['timestamp_gmt'] ) && is_scalar( $report['timestamp_gmt'] ) ) ? trim( (string) $report['timestamp_gmt'] ) : '';
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $stamp ) ) {
			return 0;
		}
		$time = strtotime( $stamp . ' UTC' );
		return ( false === $time || $time <= 0 ) ? 0 : (int) $time;
	}

	/**
	 * Start the clock of the stale-run check on a site that has none: no
	 * health state, no schedule record and no stored run report. Called on an
	 * admin or cron load, never for a visitor.
	 *
	 * @return void
	 */
	public static function start_clock() {
		if ( (int) get_option( self::SCHEDULE_SET_OPTION, 0 ) > 0 || '' !== self::state()['last_run_at'] || self::last_report_time() > 0 ) {
			return;
		}
		update_option( self::SCHEDULE_SET_OPTION, time(), true );
	}

	private static function ai_failure_sentence( array $failure ) {
		$sentences = array(
			'ai_auth_error'    => 'The AI provider rejected the API key.',
			'ai_billing_error' => 'The AI provider account has no credit.',
			'missing_api_key'  => 'No API key is set for the active AI provider.',
		);
		$sentence = isset( $sentences[ $failure['code'] ] ) ? $sentences[ $failure['code'] ] : 'The AI provider refused the request.';
		return sprintf(
			'%s Dispatch files no draft until this is fixed. Code %s, last seen %s GMT, %d run(s) in a row.',
			$sentence,
			$failure['code'],
			str_replace( array( 'T', '+00:00' ), array( ' ', '' ), $failure['at'] ),
			$failure['count']
		);
	}

	/**
	 * @return string ready, missing, or incompatible.
	 */
	public static function foundation_state() {
		if ( ! class_exists( 'Lunara_Journal_Control_Plane' ) || ! class_exists( 'Lunara_Dispatch_Control_Plane_Client' ) ) {
			return 'missing';
		}
		if ( method_exists( 'Lunara_Dispatch_Control_Plane_Client', 'foundation_present' ) && ! Lunara_Dispatch_Control_Plane_Client::foundation_present() ) {
			return 'missing';
		}
		return Lunara_Dispatch_Control_Plane_Client::available() ? 'ready' : 'incompatible';
	}

	public static function automation_enabled() {
		return 'ready' === self::foundation_state()
			&& method_exists( 'Lunara_Dispatch_Control_Plane_Client', 'enabled' )
			&& Lunara_Dispatch_Control_Plane_Client::enabled();
	}

	/**
	 * Seconds between two scheduled runs under the active schedule.
	 *
	 * @return int
	 */
	public static function schedule_interval() {
		$setting = class_exists( 'Lunara_Dispatch_Control_Plane_Client' ) && method_exists( 'Lunara_Dispatch_Control_Plane_Client', 'schedule' )
			? Lunara_Dispatch_Control_Plane_Client::schedule()
			: 'daily';
		$hours = array(
			'every_2_hours' => 2,
			'every_4_hours' => 4,
			'twice_daily'   => 12,
			'daily'         => 24,
		);
		return ( isset( $hours[ $setting ] ) ? $hours[ $setting ] : 24 ) * HOUR_IN_SECONDS;
	}

	/* ─────────────────────────── Admin notice ──────────────────────────── */

	public static function admin_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$problems = self::problems();
		if ( empty( $problems ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p><strong>' . esc_html( 'Lunara Film Dispatch needs attention.' ) . '</strong></p><ul>';
		foreach ( $problems as $problem ) {
			echo '<li>' . esc_html( $problem['message'] ) . '</li>';
		}
		echo '</ul><p><a href="' . esc_url( admin_url( 'options-general.php?page=lunara-dispatch-settings' ) ) . '">' . esc_html( 'Open Lunara Film Dispatch' ) . '</a></p></div>';
	}

	/* ──────────────────────────── Site Health ──────────────────────────── */

	public static function site_status_tests( $tests ) {
		$tests = is_array( $tests ) ? $tests : array();
		if ( ! isset( $tests['direct'] ) || ! is_array( $tests['direct'] ) ) {
			$tests['direct'] = array();
		}
		$tests['direct']['lunara_dispatch'] = array(
			'label' => 'Lunara Film Dispatch',
			'test'  => array( __CLASS__, 'site_health_test' ),
		);
		return $tests;
	}

	public static function site_health_test() {
		$problems = self::problems();
		$result   = array(
			'label'       => 'Lunara Film Dispatch is filing Journal drafts',
			'status'      => 'good',
			'badge'       => array(
				'label' => 'Lunara Film Journal',
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html(
				self::automation_enabled()
					? 'Journal Foundation is active, the AI provider answers, and recent runs filed drafts.'
					: 'Journal Foundation is active. Dispatch automation is switched off in the Journal Control Plane, so no run is expected.'
			) . '</p>',
			'actions'     => '<p><a href="' . esc_url( admin_url( 'options-general.php?page=lunara-dispatch-settings' ) ) . '">' . esc_html( 'Open Lunara Film Dispatch' ) . '</a></p>',
			'test'        => 'lunara_dispatch',
		);
		if ( empty( $problems ) ) {
			return $result;
		}
		$items = '';
		foreach ( $problems as $problem ) {
			$items .= '<li>' . esc_html( $problem['message'] ) . '</li>';
		}
		$result['label']        = 'Lunara Film Dispatch is not filing Journal drafts';
		$result['status']       = 'critical';
		$result['badge']['color'] = 'red';
		$result['description']  = '<ul>' . $items . '</ul>';
		return $result;
	}

	/* ─────────────────────────────── Email ─────────────────────────────── */

	public static function scheduled_check() {
		self::maybe_send_alert( Lunara_Dispatch_Publish_Gate::now() );
	}

	/**
	 * One email per site-local day, to the admin address, with the same facts
	 * as the notice.
	 *
	 * @param int $now Unix time.
	 * @return bool Whether an email was sent.
	 */
	public static function maybe_send_alert( $now ) {
		$problems = self::problems( $now );
		if ( empty( $problems ) ) {
			return false;
		}
		$day = Lunara_Dispatch_Publish_Gate::local_day( $now );
		if ( $day === (string) get_option( self::ALERT_DAY_OPTION, '' ) ) {
			return false;
		}
		if ( false === apply_filters( 'lunara_dispatch_alert_email', true, $problems ) ) {
			return false;
		}
		$to = sanitize_email( (string) get_option( 'admin_email', '' ) );
		if ( '' === $to ) {
			return false;
		}
		// Claim the day first, so a slow mail call cannot send twice.
		update_option( self::ALERT_DAY_OPTION, $day, false );

		$lines = array( 'Lunara Film Dispatch needs attention.', '' );
		foreach ( $problems as $problem ) {
			$lines[] = '- ' . $problem['message'];
		}
		$lines[] = '';
		$lines[] = 'Open Dispatch: ' . admin_url( 'options-general.php?page=lunara-dispatch-settings' );
		$lines[] = 'This message is sent once a day at most while a problem is open.';

		return (bool) wp_mail(
			$to,
			sprintf( '[%s] Lunara Film Dispatch needs attention', wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) ),
			implode( "\n", $lines )
		);
	}

	/* ─────────────────────────────── Pulse ─────────────────────────────── */

	/**
	 * Dispatch's part of Journal Foundation's public pulse. Codes, counts and
	 * times only. No message, key, URL or name ever goes here.
	 *
	 * @param mixed $pulse Pulse so far.
	 * @return array
	 */
	public static function pulse( $pulse ) {
		$pulse = is_array( $pulse ) ? $pulse : array();
		$state = self::state();
		$today = Lunara_Dispatch_Publish_Gate::local_day( Lunara_Dispatch_Publish_Gate::now() );
		$last  = '' !== $state['last_run_at'] ? strtotime( $state['last_run_at'] . ' UTC' ) : false;
		$failure = self::ai_failure();

		$pulse['dispatch'] = array(
			'version'         => defined( 'LUNARA_DISPATCH_VERSION' ) ? preg_replace( '/[^0-9A-Za-z.\-]/', '', (string) LUNARA_DISPATCH_VERSION ) : '',
			'enabled'         => self::automation_enabled(),
			'last_run_at'     => $last ? gmdate( 'c', $last ) : '',
			'last_run_status' => $state['last_status'],
			'last_error_code' => ! empty( $failure ) ? self::code( $failure['code'] ) : $state['last_error_code'],
			'drafts_today'    => $state['day'] === $today ? $state['drafts_today'] : 0,
		);
		return $pulse;
	}

	/**
	 * A short machine code: lower-case letters, digits and underscores.
	 */
	private static function code( $value ) {
		$value = is_scalar( $value ) ? strtolower( (string) $value ) : '';
		return substr( (string) preg_replace( '/[^a-z0-9_]/', '', $value ), 0, 40 );
	}
}
