<?php
/**
 * Lunara_Dispatch_Admin
 *
 * Renders the settings screen and wires AJAX endpoints. Handles:
 *   - Provider + per-provider API key/model fields (Claude/OpenAI/Gemini/Grok)
 *   - Multi-source RSS manager (add/remove/enable feeds)
 *   - Manual Run Now, Reset Seen Sources, Roundup Migration
 */

if (!defined('ABSPATH')) {
    exit;
}

// The screen prints what the health checks and the publish gate recorded.
require_once __DIR__ . '/class-publish-gate.php';
require_once __DIR__ . '/class-health.php';

class Lunara_Dispatch_Admin {

    /** @var Lunara_Dispatch_Plugin */
    private $plugin;

    public function __construct(Lunara_Dispatch_Plugin $plugin) {
        $this->plugin = $plugin;

        add_action('admin_menu',  array($this, 'add_admin_menu'));
        add_action('admin_init',  array($this, 'register_settings'));
        add_action('admin_init',  array($this, 'handle_sources_post'));

        add_action('wp_ajax_lunara_dispatch_run_now',    array($this, 'ajax_run_dispatch'));
        add_action('wp_ajax_lunara_dispatch_reset_seen', array($this, 'ajax_reset_seen_sources'));
    }

    public function add_admin_menu() {
        add_options_page(
            'Lunara Film Dispatch Settings',
            'Lunara Film Dispatch',
            'manage_options',
            'lunara-dispatch-settings',
            array($this, 'settings_page')
        );
    }

    public function register_settings() {
        register_setting('lunara_dispatch_options', 'lunara_dispatch_enabled', array(
            'type' => 'boolean',
            'sanitize_callback' => array($this, 'sanitize_enabled'),
        ));
        // 3.4.5: pitch mode is Dispatch's own switch (not a Control Plane setting), so it is saved here.
        register_setting('lunara_dispatch_options', 'lunara_dispatch_pitch_mode', array(
            'type' => 'boolean',
            'sanitize_callback' => array($this, 'sanitize_pitch_mode'),
        ));
        register_setting('lunara_dispatch_options', 'lunara_journal_cadence_hold', array(
            'type' => 'string',
            'sanitize_callback' => array($this, 'sanitize_cadence_hold'),
            'default' => '1',
        ));
        register_setting('lunara_dispatch_options', 'lunara_dispatch_schedule', array(
            'type' => 'string',
            'sanitize_callback' => array($this, 'sanitize_schedule'),
        ));
        register_setting('lunara_dispatch_options', 'lunara_dispatch_provider', array(
            'type' => 'string',
            'sanitize_callback' => array($this, 'sanitize_provider'),
        ));
        register_setting('lunara_dispatch_options', 'lunara_dispatch_max_tokens', array(
            'type' => 'integer',
            'sanitize_callback' => array($this, 'sanitize_max_tokens'),
        ));

        foreach (array('claude', 'openai', 'gemini', 'grok') as $provider) {
            $key_option = 'lunara_dispatch_' . $provider . '_key';
            register_setting('lunara_dispatch_options', $key_option, array(
                'type' => 'string',
                'sanitize_callback' => function ($value) use ($key_option) {
                    $value = trim(wp_unslash((string) $value));
                    return '' === $value ? (string) get_option($key_option, '') : sanitize_text_field($value);
                },
            ));
            $model_option = 'lunara_dispatch_' . $provider . '_model';
            register_setting('lunara_dispatch_options', $model_option, array(
                'type' => 'string',
                'sanitize_callback' => function ($value) use ($model_option) {
                    return $this->sanitize_model($model_option, $value);
                },
            ));
        }

        register_setting('lunara_dispatch_options', 'lunara_dispatch_voice_refinement', array(
            'type'              => 'string',
            'sanitize_callback' => array($this, 'sanitize_voice_refinement'),
            'default'           => '',
        ));

        register_setting('lunara_dispatch_options', 'lunara_dispatch_system_prompt_override', array(
            'type'              => 'string',
            'sanitize_callback' => array($this, 'sanitize_prompt_override'),
            'default'           => '',
        ));
    }

    public function sanitize_enabled($value) {
        return $this->sanitize_foundation_owned_option(
            'lunara_dispatch_enabled',
            $value,
            static function ($candidate) { return empty($candidate) ? 0 : 1; },
            0
        );
    }

    /** Runs in a row without a new draft before the Automation Health line turns into a warning. */
    const QUIET_RUNS_WARNING = 3;

    /**
     * The stored run reports as display rows, newest first.
     *
     * @param array $history Reports from Lunara_Dispatch_Plugin::get_run_history().
     * @return array[] Rows with when, ok, created and message.
     */
    public static function summarize_run_history($history) {
        $rows = array();
        foreach (is_array($history) ? $history : array() as $report) {
            if (!is_array($report)) {
                continue;
            }
            $timestamp = isset($report['timestamp_gmt']) ? (string) $report['timestamp_gmt'] : '';
            // 3.5.0: a run that wrote "started" and nothing after it was killed or is still running.
            $started_only = isset($report['status']) && 'started' === $report['status'];
            $rows[] = array(
                'when'    => '' !== $timestamp ? get_date_from_gmt($timestamp, 'M j, g:i a') : 'time not recorded',
                'ok'      => !empty($report['success']),
                'label'   => $started_only ? 'Started, no finish recorded' : (!empty($report['success']) ? 'Completed' : 'Needs attention'),
                'created' => isset($report['created']) ? (int) $report['created'] : 0,
                'message' => isset($report['message']) && '' !== (string) $report['message'] ? (string) $report['message'] : 'No run message recorded.',
            );
        }
        return $rows;
    }

    /**
     * How many of the newest runs in a row wrote no draft. A "Completed" run
     * that writes nothing is not a fault by itself; several in a row is the
     * sign that the Journal has gone quiet. 3.5.0: the count is the one the
     * admin notice and the Site Health test use, so the three always agree.
     * A run that was told not to write (daily limit, switched off, pitch
     * mode) is passed over.
     *
     * @param array $history Reports, newest first.
     * @return int
     */
    public static function runs_since_last_draft($history) {
        return Lunara_Dispatch_Health::quiet_runs($history);
    }

    /**
     * The run that started and has no finish on record: at work now, or
     * killed by the host. It is the newest history line while that line still
     * says "started". The last run report never carries it.
     *
     * @param array $history Run history, newest first.
     * @return array The "started" line, or an empty array.
     */
    public static function open_run($history) {
        $newest = (is_array($history) && isset($history[0]) && is_array($history[0])) ? $history[0] : array();
        return (isset($newest['status']) && 'started' === $newest['status']) ? $newest : array();
    }

    /**
     * The state line of the Automation Health box.
     *
     * @param array $report   Newest finished run report.
     * @param int   $now      Unix time.
     * @param array $open_run The unfinished run from open_run(), if any.
     * @return string
     */
    public static function run_state_label($report, $now, $open_run = array()) {
        if (is_array($open_run) && !empty($open_run)) {
            $started = isset($open_run['timestamp_gmt']) ? (int) strtotime((string) $open_run['timestamp_gmt'] . ' UTC') : 0;
            return ($started > 0 && (int) $now - $started > Lunara_Dispatch_Health::UNFINISHED_AFTER)
                ? 'Started, never finished'
                : 'Running';
        }
        if (!is_array($report) || !isset($report['success'])) {
            return 'Unknown';
        }
        return !empty($report['success']) ? 'Healthy' : 'Needs attention';
    }

    /**
     * Pitch mode on (1): a run files what it finds as pitches in the Hub and writes only approved pitches.
     * Off (0): a run writes Journal drafts from the feeds directly. Never publishes either way.
     */
    public function sanitize_pitch_mode($value) {
        return empty($value) ? 0 : 1;
    }

    /**
     * "1" keeps cadence drafts unpublished. "0" lifts the hold so the Journal
     * Desk approval path may deliver them. The cadence still never publishes.
     */
    public function sanitize_cadence_hold($value) {
        return in_array((string) $value, array('0', 'off', 'false'), true) ? '0' : '1';
    }

    public function sanitize_schedule($value) {
        return $this->sanitize_foundation_owned_option(
            'lunara_dispatch_schedule',
            $value,
            static function ($candidate) {
                $candidate = sanitize_key((string) $candidate);
                return in_array($candidate, array('daily', 'twice_daily', 'every_4_hours', 'every_2_hours'), true) ? $candidate : 'daily';
            },
            'daily'
        );
    }

    public function sanitize_provider($value) {
        return $this->sanitize_foundation_owned_option(
            'lunara_dispatch_provider',
            $value,
            static function ($candidate) {
                $candidate = sanitize_key((string) $candidate);
                return in_array($candidate, array('openai', 'claude', 'gemini', 'grok'), true) ? $candidate : 'openai';
            },
            'openai'
        );
    }

    public function sanitize_max_tokens($value) {
        return $this->sanitize_foundation_owned_option(
            'lunara_dispatch_max_tokens',
            $value,
            static function ($candidate) { return max(512, min(2200, (int) $candidate)); },
            2200
        );
    }

    public function sanitize_model($option, $value) {
        return $this->sanitize_foundation_owned_option(
            $option,
            $value,
            'sanitize_text_field',
            ''
        );
    }

    public function sanitize_voice_refinement($value) {
        if ($this->foundation_ready()) {
            return (string) get_option('lunara_dispatch_voice_refinement', '');
        }
        $value = wp_unslash((string) $value);
        $value = wp_strip_all_tags($value);
        $value = preg_replace('/[ \t]+/', ' ', $value);
        $value = preg_replace('/\R{3,}/', "\n\n", $value);

        return trim((string) $value);
    }

    public function sanitize_prompt_override($value) {
        if ($this->foundation_ready()) {
            return (string) get_option('lunara_dispatch_system_prompt_override', '');
        }
        $value = wp_unslash((string) $value);
        $value = wp_strip_all_tags($value);
        $value = preg_replace('/[ \t]+/', ' ', $value);
        $value = preg_replace('/\R{3,}/', "\n\n", $value);

        return trim((string) $value);
    }

    private function sanitize_foundation_owned_option($option, $value, $sanitizer, $default) {
        if ($this->foundation_ready()) {
            return get_option($option, $default);
        }
        return call_user_func($sanitizer, $value);
    }

    private function foundation_ready() {
        return class_exists('Lunara_Dispatch_Control_Plane_Client')
            && method_exists('Lunara_Dispatch_Control_Plane_Client', 'available')
            && Lunara_Dispatch_Control_Plane_Client::available();
    }

    /**
     * Custom POST handler for the sources table (separate form so we can
     * accept array-of-rows without fighting register_setting).
     */
    public function handle_sources_post() {
        if (!isset($_POST['lunara_dispatch_sources_nonce'])) {
            return;
        }
        if (!current_user_can('manage_options')) {
            return;
        }
        if (!wp_verify_nonce($_POST['lunara_dispatch_sources_nonce'], 'lunara_dispatch_sources_save')) {
            return;
        }

        if ( $this->foundation_ready() ) {
            wp_safe_redirect( add_query_arg( 'control-plane-managed', '1', admin_url( 'options-general.php?page=lunara-dispatch-settings' ) ) );
            exit;
        }

        $rows = isset($_POST['lds_sources']) && is_array($_POST['lds_sources']) ? $_POST['lds_sources'] : array();
        $clean = array();
        foreach ($rows as $row) {
            if (!is_array($row) || empty($row['url'])) {
                continue;
            }
            $clean[] = array(
                'id'      => isset($row['id'])    ? sanitize_key($row['id'])           : '',
                'label'   => isset($row['label']) ? sanitize_text_field($row['label']) : '',
                'url'     => esc_url_raw($row['url']),
                'enabled' => !empty($row['enabled']),
                'max'     => isset($row['max']) ? (int) $row['max'] : 10,
            );
        }
        Lunara_Dispatch_Sources::save_all($clean);

        add_action('admin_notices', function () {
            echo '<div class="notice notice-success is-dismissible"><p>Lunara Film Dispatch sources saved.</p></div>';
        });
    }

    /* ───────────────────────────── AJAX ─────────────────────────────── */

    public function ajax_run_dispatch() {
        check_ajax_referer('lunara_dispatch_run_now', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Unauthorized'), 403);
        }
        $result = $this->plugin->queue_manual_run();
        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()), 500);
        }
        if (!empty($result['success'])) {
            wp_send_json_success($result, 202);
        }
        wp_send_json_error($result, 500);
    }

    public function ajax_reset_seen_sources() {
        check_ajax_referer('lunara_dispatch_reset_seen', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Unauthorized'), 403);
        }
        $this->plugin->ensure_services();
        $count = $this->plugin->feed_fetcher->clear_seen_sources();
        wp_send_json_success(array(
            'message'        => 'Seen-sources tracker cleared. Run Now will treat all RSS items as fresh.',
            'previous_count' => $count,
        ));
    }

    /**
     * What the screen may say about publication. Journal Foundation 1.6.0
     * does not read the publish gate, so the screen must not say that it does.
     *
     * @param string $reader Lunara_Dispatch_Publish_Gate::foundation_reader().
     * @return array gate (who reads the verdict), destination (who publishes).
     */
    public static function publication_notes($reader) {
        if ('on' === $reader) {
            return array(
                'gate'        => 'Dispatch never publishes. Journal Foundation reads the publish gate on each draft and decides.',
                'destination' => 'Journal Foundation decides publication.',
            );
        }
        if ('dry-run' === $reader) {
            return array(
                'gate'        => 'Dispatch never publishes. Journal Foundation reads the publish gate on each draft and logs its decision. Its automatic publication is in dry-run mode and publishes nothing, so publication stays a person\'s decision.',
                'destination' => 'Publication remains a person\'s editorial decision.',
            );
        }
        return array(
            'gate'        => 'Dispatch never publishes. It records the publish-gate verdict on each draft and prints it under Automation Health. The Journal Foundation on this site does not read the verdict: a draft the gate held looks like every other draft in the Journal Desk. Publication stays a person\'s decision, so read the verdict before you approve a draft.',
            'destination' => 'Publication remains a person\'s editorial decision.',
        );
    }

    /* ──────────────────────────── RENDER ─────────────────────────────── */

    public function settings_page() {
        $this->plugin->ensure_services();
        $pitch_mode_on = class_exists('Lunara_Dispatch_Pitches') && method_exists('Lunara_Dispatch_Pitches', 'enabled') && Lunara_Dispatch_Pitches::enabled();
        $foundation_ready = $this->foundation_ready();
        $runtime        = class_exists('Lunara_Dispatch_Control_Plane_Client')
            ? ($foundation_ready ? Lunara_Dispatch_Control_Plane_Client::runtime_config() : Lunara_Dispatch_Control_Plane_Client::legacy_runtime_config())
            : array();
        $provider       = isset($runtime['provider']) ? sanitize_key((string) $runtime['provider']) : sanitize_key(get_option('lunara_dispatch_provider', 'openai'));
        $schedule_value = isset($runtime['schedule']) ? sanitize_key((string) $runtime['schedule']) : get_option('lunara_dispatch_schedule', 'daily');
        $post_status    = 'draft';
        $sources        = Lunara_Dispatch_Sources::all();
        if (!$foundation_ready && empty($sources)) {
            $sources = Lunara_Dispatch_Sources::defaults();
        }
        $enabled_sources = array_values(array_filter($sources, function ($src) {
            return !empty($src['enabled']);
        }));
        $last_report  = method_exists($this->plugin, 'get_last_run_report') ? $this->plugin->get_last_run_report() : array();
        $next_run_ts  = wp_next_scheduled(Lunara_Dispatch_Plugin::CRON_HOOK);
        $next_run     = $next_run_ts ? wp_date('F j, Y g:i a', $next_run_ts) : 'Not scheduled';
        $last_run     = !empty($last_report['timestamp_gmt']) ? get_date_from_gmt($last_report['timestamp_gmt'], 'F j, Y g:i a') : 'No completed runs recorded yet';
        $health_now   = Lunara_Dispatch_Publish_Gate::now();
        // 3.4.6: the stored run history, so a quiet Journal can be explained from this screen.
        $run_history_raw = method_exists($this->plugin, 'get_run_history') ? $this->plugin->get_run_history() : array();
        // 3.5.0: an unfinished run is the newest history line, never the report.
        $last_state   = self::run_state_label($last_report, $health_now, self::open_run($run_history_raw));
        $last_message = !empty($last_report['message']) ? $last_report['message'] : 'No run message recorded yet.';
        // 3.5.0: what the run report and the health checks recorded.
        $health_problems  = Lunara_Dispatch_Health::problems($health_now);
        $ai_failure       = Lunara_Dispatch_Health::ai_failure();
        $last_feed_errors = isset($last_report['feed_errors']) && is_array($last_report['feed_errors']) ? $last_report['feed_errors'] : array();
        $last_gates       = isset($last_report['publish_gates']) && is_array($last_report['publish_gates']) ? $last_report['publish_gates'] : array();
        $last_stale       = isset($last_report['skipped_stale']) ? (int) $last_report['skipped_stale'] : 0;
        $daily_limit      = Lunara_Dispatch_Plugin::daily_draft_limit();
        $drafts_today     = method_exists($this->plugin, 'count_drafts_today') ? (int) $this->plugin->count_drafts_today($health_now) : 0;
        $run_event        = function_exists('wp_get_scheduled_event') ? wp_get_scheduled_event(Lunara_Dispatch_Plugin::CRON_HOOK) : false;
        $run_recurrence   = ($run_event && !empty($run_event->schedule)) ? (string) $run_event->schedule : 'none';
        $check_event_ts   = wp_next_scheduled(Lunara_Dispatch_Health::CHECK_HOOK);
        $schedule_set_at  = (int) get_option(Lunara_Dispatch_Health::SCHEDULE_SET_OPTION, 0);
        $run_history     = self::summarize_run_history($run_history_raw);
        $runs_without_draft = self::runs_since_last_draft($run_history_raw);
        $runs_without_draft_label = empty($run_history_raw)
            ? 'no runs recorded yet'
            : ($runs_without_draft >= count($run_history_raw)
                ? sprintf('%d or more (no run in the stored history wrote a draft)', $runs_without_draft)
                : (string) $runs_without_draft);
        $last_topic_skips = isset($last_report['skipped_topic_duplicates']) ? (int) $last_report['skipped_topic_duplicates'] : 0;
        $last_quality_skips = isset($last_report['skipped_quality_gate']) ? (int) $last_report['skipped_quality_gate'] : 0;
        $last_quality_skip_rows = isset($last_report['quality_gate_skips']) && is_array($last_report['quality_gate_skips']) ? $last_report['quality_gate_skips'] : array();
        $last_image_blocked_sources = isset($last_report['image_blocked_sources']) ? (int) $last_report['image_blocked_sources'] : 0;
        $last_source_items_with_image = isset($last_report['source_items_with_image']) ? (int) $last_report['source_items_with_image'] : 0;
        $last_item_images_sideloaded = isset($last_report['item_images_sideloaded']) ? (int) $last_report['item_images_sideloaded'] : 0;
        $last_section_images_matched = isset($last_report['section_images_matched']) ? (int) $last_report['section_images_matched'] : 0;
        $last_created_with_featured_image = isset($last_report['created_with_featured_image']) ? (int) $last_report['created_with_featured_image'] : 0;
        $last_ai_fallback = !empty($last_report['ai_fallback_used']);
        $last_ai_usage = isset($last_report['ai_usage']) && is_array($last_report['ai_usage']) ? $last_report['ai_usage'] : array();
        $last_ai_model = !empty($last_ai_usage['effective_model']) ? (string) $last_ai_usage['effective_model'] : 'not recorded';
        $last_ai_cost = isset($last_ai_usage['estimated_cost_usd']) && null !== $last_ai_usage['estimated_cost_usd']
            ? '$' . number_format((float) $last_ai_usage['estimated_cost_usd'], 4)
            : 'not recorded';
        $status_label = method_exists($this->plugin, 'get_status_label') ? $this->plugin->get_status_label($post_status) : $post_status;
        // 3.5.0: what the screen says about publication follows the Journal Foundation on the site.
        $publication_notes = self::publication_notes(Lunara_Dispatch_Publish_Gate::foundation_reader());
        $system_prompt = !$foundation_ready && class_exists('Lunara_Dispatch_Prompts') ? Lunara_Dispatch_Prompts::system_prompt() : '';
        $prompt_override = $foundation_ready ? '' : get_option('lunara_dispatch_system_prompt_override', '');
        $prompt_mode = $foundation_ready
            ? 'Journal Control Plane config ' . sanitize_text_field((string) ($runtime['config_version'] ?? 'active'))
            : 'Legacy recovery settings';

        $providers = array(
            'claude' => 'Anthropic Claude',
            'openai' => 'OpenAI (ChatGPT)',
            'gemini' => 'Google Gemini',
            'grok'   => 'xAI Grok',
        );
        ?>
        <div style="background-color: #0a1520; color: #ffffff; padding: 20px; font-family: Georgia, serif; line-height: 1.7;">
            <h1 style="color: #c9a961; font-family: 'Trebuchet MS', sans-serif; text-transform: uppercase;">Lunara Film Dispatch Automation</h1>
            <p style="color:#cccccc;">Multi-source film-news aggregation, written in the Lunara Film Journal voice. Each Journal story becomes its own <?php echo esc_html($status_label); ?> post with that exact source story's lead image set as featured when the page exposes one.</p>
            <p style="color:#cccccc;">The automatic Journal is news written by the model from fresh sources. Each scheduled run takes one source story no older than 36 hours and files one draft with a linked source credit. <?php echo esc_html($publication_notes['gate']); ?></p>
            <?php if ($foundation_ready) : ?>
                <div style="margin:16px 0 22px; padding:14px 18px; border:1px solid rgba(201,169,97,.35); background:rgba(201,169,97,.08); color:#ffffff;">
                    <strong>Managed by Journal Control Plane.</strong> Workflow settings have one authoritative home. Dispatch keeps provider keys, diagnostics, manual runs, and the visual queue here. <a style="color:#c9a961;" href="<?php echo esc_url(admin_url('edit.php?post_type=journal&page=lunara-journal-control-plane')); ?>">Open Journal Control Plane</a>.
                </div>
            <?php else : ?>
                <div style="margin:16px 0 22px; padding:14px 18px; border:1px solid rgba(255,180,168,.45); background:rgba(255,180,168,.08); color:#ffffff;">
                    <strong>Legacy recovery mode.</strong> Journal Foundation is absent or protocol-incompatible, so Dispatch runs are stopped. These preserved settings remain editable for recovery; provider keys and diagnostics stay here.
                </div>
            <?php endif; ?>
            <?php if ( isset($_GET['control-plane-managed']) ) : ?>
                <div style="margin:0 0 22px; padding:12px 18px; border-left:4px solid #c9a961; background:#111f2d; color:#fff;">Source edits are now made in Journal → Control Plane so Dispatch and ChatGPT read the same source list.</div>
            <?php endif; ?>

            <div style="margin:20px 0 28px; padding:18px 20px; border:1px solid rgba(201,169,97,.22); background:linear-gradient(180deg, rgba(255,255,255,.03), rgba(255,255,255,.01));">
                <h2 style="color:#c9a961; font-family:'Trebuchet MS',sans-serif; text-transform:uppercase; margin:0 0 10px;">Automation Health</h2>
                <p style="margin:0 0 8px; color:#ffffff;"><strong>Status:</strong> <?php echo esc_html($last_state); ?></p>
                <?php if (!empty($health_problems)) : ?>
                    <ul style="margin:0 0 10px 18px; color:#ffb4a8;">
                        <?php foreach ($health_problems as $health_problem) : ?>
                            <li><?php echo esc_html((string) $health_problem['message']); ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <p style="margin:0 0 8px; color:#cccccc;"><strong>Next scheduled run:</strong> <?php echo esc_html($next_run); ?></p>
                <p style="margin:0 0 8px; color:#cccccc;"><strong>Schedule:</strong> hook <code style="color:#c9a961;"><?php echo esc_html(Lunara_Dispatch_Plugin::CRON_HOOK); ?></code>, interval <code style="color:#c9a961;"><?php echo esc_html($run_recurrence); ?></code>; health check <code style="color:#c9a961;"><?php echo esc_html(Lunara_Dispatch_Health::CHECK_HOOK); ?></code> <?php echo esc_html($check_event_ts ? 'twice a day' : 'not scheduled'); ?>.<?php if ($schedule_set_at > 0) : ?> Dispatch last created or first checked its run schedule on <?php echo esc_html(wp_date('F j, Y g:i a', $schedule_set_at)); ?>.<?php endif; ?></p>
                <p style="margin:0 0 8px; color:#cccccc;"><strong>Last finished run:</strong> <?php echo esc_html($last_run); ?></p>
                <p style="margin:0 0 8px; color:<?php echo ($daily_limit > 0 && $drafts_today >= $daily_limit) ? '#ffb4a8' : '#cccccc'; ?>;"><strong>Drafts filed today:</strong> <?php echo esc_html((string) $drafts_today); ?><?php echo esc_html($daily_limit > 0 ? ' of ' . $daily_limit . '. A scheduled run stops at the limit before it calls the model. A manual run stops at ' . Lunara_Dispatch_Plugin::manual_daily_draft_limit() . '.' : '. No daily limit is set.'); ?></p>
                <p style="margin:0 0 8px; color:<?php echo empty($ai_failure) ? '#cccccc' : '#ffb4a8'; ?>;"><strong>AI provider failure on record:</strong> <?php echo esc_html(empty($ai_failure) ? 'None.' : sprintf('%s, last seen %s GMT, %d run(s) in a row. No draft and no source packet is filed until a model call works.', $ai_failure['code'], str_replace(array('T', '+00:00'), array(' ', ''), $ai_failure['at']), $ai_failure['count'])); ?></p>
                <p style="margin:0 0 8px; color:#cccccc;"><strong>Active sources:</strong> <?php echo esc_html((string) count($enabled_sources)); ?> enabled sources<?php if (!$foundation_ready && !empty($enabled_sources)) : ?> — <?php echo esc_html(implode(', ', array_map(function ($src) { return (string) ($src['label'] ?? 'Source'); }, $enabled_sources))); ?><?php endif; ?>.</p>
                <p style="margin:0 0 8px; color:<?php echo $foundation_ready ? '#cccccc' : '#ffb4a8'; ?>;"><strong>Journal Foundation dependency:</strong> <?php echo esc_html($foundation_ready ? 'Ready' : 'Required plugin missing or protocol-incompatible; draft creation is stopped'); ?></p>
                <p style="margin:0 0 8px; color:#cccccc;"><strong>Live post behavior:</strong> New Journal entries are forcibly created as <code style="color:#c9a961;">draft</code> through the Control Plane.</p>
                <p style="margin:0 0 8px; color:<?php echo empty($last_feed_errors) ? '#cccccc' : '#ffb4a8'; ?>;"><strong>Last feed errors:</strong> <?php echo esc_html(empty($last_feed_errors) ? 'None.' : (string) count($last_feed_errors)); ?></p>
                <?php if (!empty($last_feed_errors)) : ?>
                    <ul style="margin:0 0 10px 18px; color:#cccccc;">
                        <?php foreach (array_slice($last_feed_errors, 0, 12, true) as $feed_label => $feed_error) : ?>
                            <li><strong><?php echo esc_html((string) $feed_label); ?>:</strong> <?php echo esc_html(is_scalar($feed_error) ? (string) $feed_error : 'error'); ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <p style="margin:0 0 8px; color:#cccccc;"><strong>Stories older than 36 hours dropped in the last run:</strong> <?php echo esc_html((string) $last_stale); ?></p>
                <p style="margin:0 0 8px; color:#cccccc;"><strong>Last publish gate:</strong> <?php echo esc_html(empty($last_gates) ? 'No draft was checked in the last run.' : sprintf('%d draft(s) checked.', count($last_gates))); ?></p>
                <?php if (!empty($last_gates)) : ?>
                    <ul style="margin:0 0 10px 18px; color:#cccccc;">
                        <?php foreach (array_slice($last_gates, 0, 6) as $gate_row) : ?>
                            <?php if (!is_array($gate_row)) { continue; } ?>
                            <li>
                                <strong>Draft <?php echo esc_html((string) (int) ($gate_row['post_id'] ?? 0)); ?>:</strong>
                                <?php echo esc_html(!empty($gate_row['passed']) ? 'passed.' : 'held.'); ?>
                                <?php if (!empty($gate_row['failed']) && is_array($gate_row['failed'])) : ?>
                                    <?php foreach ($gate_row['failed'] as $gate_check => $gate_note) : ?>
                                        <?php echo esc_html((string) $gate_check . ': ' . (string) $gate_note); ?>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                                <?php echo esc_html((string) ($gate_row['image'] ?? '')); ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <p style="margin:0 0 8px; color:#cccccc;"><strong>Pitch mode:</strong> <?php echo $pitch_mode_on ? 'On. Runs file pitches in the Hub and write only approved pitches.' : 'Off. Runs write Journal drafts from the feeds directly.'; ?></p>
                <p style="margin:0 0 8px; color:#cccccc;"><strong>Local composer:</strong> <?php echo esc_html(class_exists('Lunara_Dispatch_Cadence') ? Lunara_Dispatch_Cadence::status_line() : 'Not loaded.'); ?></p>
                <p style="margin:0 0 8px; color:#cccccc;"><strong>Last topic-overlap skips:</strong> <?php echo esc_html((string) $last_topic_skips); ?></p>
                <p style="margin:0 0 8px; color:#cccccc;"><strong>Last quality-gate skips:</strong> <?php echo esc_html((string) $last_quality_skips); ?></p>
                <?php if (!empty($last_quality_skip_rows)) : ?>
                    <ul style="margin:0 0 10px 18px; color:#cccccc;">
                        <?php foreach (array_slice($last_quality_skip_rows, 0, 4) as $skip_row) : ?>
                            <li><strong><?php echo esc_html((string) ($skip_row['title'] ?? 'Untitled')); ?>:</strong> <?php echo esc_html((string) ($skip_row['reason'] ?? 'quality gate')); ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <p style="margin:0 0 8px; color:#cccccc;"><strong>Source-image opt-outs:</strong> <?php echo esc_html((string) $last_image_blocked_sources); ?></p>
                <p style="margin:0 0 8px; color:#cccccc;"><strong>Last source-story image path:</strong> <?php echo esc_html((string) $last_source_items_with_image); ?> discovered / <?php echo esc_html((string) $last_item_images_sideloaded); ?> imported / <?php echo esc_html((string) $last_section_images_matched); ?> matched / <?php echo esc_html((string) $last_created_with_featured_image); ?> attached.</p>
                <p style="margin:0 0 8px; color:#cccccc;"><strong>Last AI path:</strong> <?php echo esc_html($last_ai_fallback ? 'Source packet (the one a passing provider failure may leave per day; no AI charge)' : $last_ai_model); ?>; estimated request cost <?php echo esc_html($last_ai_fallback ? '$0.0000' : $last_ai_cost); ?>.</p>
                <p style="margin:0 0 8px; color:#cccccc;"><strong>Last run note:</strong> <?php echo esc_html($last_message); ?></p>
                <p style="margin:0; color:<?php echo $runs_without_draft >= self::QUIET_RUNS_WARNING ? '#ffb4a8' : '#cccccc'; ?>;"><strong>Runs since the last new draft:</strong> <?php echo esc_html($runs_without_draft_label); ?></p>
                <?php if (!empty($run_history)) : ?>
                    <details style="margin:14px 0 0;">
                        <summary style="cursor:pointer; color:#c9a961; font-family:'Trebuchet MS',sans-serif; text-transform:uppercase; font-size:13px;">Recent runs (<?php echo esc_html((string) count($run_history)); ?>)</summary>
                        <table style="width:100%; margin-top:10px; border-collapse:collapse; font-size:13px; color:#cccccc;">
                            <thead>
                                <tr>
                                    <th scope="col" style="text-align:left; padding:6px 10px 6px 0; border-bottom:1px solid rgba(201,169,97,.35); white-space:nowrap;">Run</th>
                                    <th scope="col" style="text-align:left; padding:6px 10px; border-bottom:1px solid rgba(201,169,97,.35);">Result</th>
                                    <th scope="col" style="text-align:right; padding:6px 10px; border-bottom:1px solid rgba(201,169,97,.35);">Drafts</th>
                                    <th scope="col" style="text-align:left; padding:6px 0 6px 10px; border-bottom:1px solid rgba(201,169,97,.35);">Note</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($run_history as $history_row) : ?>
                                    <tr>
                                        <td style="padding:6px 10px 6px 0; border-bottom:1px solid rgba(255,255,255,.08); white-space:nowrap; vertical-align:top;"><?php echo esc_html($history_row['when']); ?></td>
                                        <td style="padding:6px 10px; border-bottom:1px solid rgba(255,255,255,.08); white-space:nowrap; vertical-align:top; color:<?php echo $history_row['ok'] ? '#cccccc' : '#ffb4a8'; ?>;"><?php echo esc_html($history_row['label']); ?></td>
                                        <td style="padding:6px 10px; border-bottom:1px solid rgba(255,255,255,.08); text-align:right; vertical-align:top;"><?php echo esc_html((string) $history_row['created']); ?></td>
                                        <td style="padding:6px 0 6px 10px; border-bottom:1px solid rgba(255,255,255,.08); vertical-align:top;"><?php echo esc_html($history_row['message']); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </details>
                <?php endif; ?>
            </div>

            <?php $this->render_visual_assignment_queue(); ?>

            <?php
            // 3.4.5: the one Dispatch-owned workflow switch. Saved by this form in both branches.
            $pitch_mode_field = '<input type="checkbox" name="lunara_dispatch_pitch_mode" value="1" ' . checked(1, $pitch_mode_on ? 1 : 0, false) . ' />'
                . '<p style="color:#cccccc;font-size:13px;margin:6px 0 0;">On: each run files the stories it finds as pitches in the Hub and writes only the pitches you approve. Off: each run writes Journal drafts from the feeds directly. Drafts only, either way.</p>';
            $cadence_hold_on = class_exists('Lunara_Dispatch_Cadence') ? Lunara_Dispatch_Cadence::hold_is_on() : true;
            $cadence_hold_note = class_exists('Lunara_Dispatch_Voice') ? Lunara_Dispatch_Voice::release_note() : '';
            $cadence_hold_field = '<input type="hidden" name="lunara_journal_cadence_hold" value="0" />'
                . '<label><input type="checkbox" name="lunara_journal_cadence_hold" value="1" ' . checked(1, $cadence_hold_on ? 1 : 0, false) . ' /> Keep the daily drafts unpublished</label>'
                . '<p style="color:#cccccc;font-size:13px;margin:6px 0 0;">' . esc_html($cadence_hold_note) . '</p>';
            ?>
            <form method="post" action="options.php">
                <?php settings_fields('lunara_dispatch_options'); ?>

                <?php if ($foundation_ready) : ?>
                    <?php
                    $schedule_labels = array(
                        'daily'         => 'Daily',
                        'twice_daily'   => 'Twice Daily',
                        'every_4_hours' => 'Every 4 Hours',
                        'every_2_hours' => 'Every 2 Hours',
                    );
                    $active_model = isset($runtime['models'][$provider]) && is_scalar($runtime['models'][$provider])
                        ? (string) $runtime['models'][$provider]
                        : 'Not configured';
                    $schedule_label = isset($schedule_labels[$schedule_value]) ? $schedule_labels[$schedule_value] : 'Daily';
                    ?>
                    <h2 style="color:#c9a961; font-family:'Trebuchet MS',sans-serif; text-transform:uppercase; border-bottom:1px solid #c9a961; padding-bottom:6px;">Foundation-owned runtime</h2>
                    <p style="color:#cccccc;">These live workflow choices are summarized here without duplicate controls. Change them in their authoritative tool.</p>
                    <table style="width:100%;">
                        <?php $this->row('Automation', !empty($runtime['enabled']) ? 'Enabled' : 'Paused'); ?>
                        <?php $this->row('Run Frequency', esc_html($schedule_label)); ?>
                        <?php $this->row('Active Provider', esc_html($providers[$provider] ?? ucfirst($provider))); ?>
                        <?php $this->row('Active Model', '<code style="color:#c9a961;">' . esc_html($active_model) . '</code>'); ?>
                        <?php $this->row('Max Output Tokens', esc_html((string) ((int) ($runtime['max_tokens'] ?? 2200)))); ?>
                        <?php $this->row('Pitch Mode', $pitch_mode_field); ?>
                        <?php $this->row('Publication hold', $cadence_hold_field); ?>
                        <?php $this->row('Editorial Voice', 'Managed in Journal Control Plane'); ?>
                        <?php $this->row('Prompt', 'Managed in Journal Control Plane'); ?>
                        <?php $this->row('Sources', esc_html((string) count($enabled_sources)) . ' enabled sources'); ?>
                    </table>
                    <p><a href="<?php echo esc_url(admin_url('edit.php?post_type=journal&page=lunara-journal-control-plane')); ?>" style="display:inline-block;background-color:#c9a961;color:#0a1520;padding:8px 14px;text-decoration:none;font-family:'Trebuchet MS',sans-serif;text-transform:uppercase;">Open Journal Control Plane</a></p>
                <?php else : ?>
                <h2 style="color:#c9a961; font-family:'Trebuchet MS',sans-serif; text-transform:uppercase; border-bottom:1px solid #c9a961; padding-bottom:6px;">General</h2>
                <table style="width:100%;">
                    <?php $this->row('Enable Automation', '<input type="checkbox" name="lunara_dispatch_enabled" value="1" ' . checked(1, get_option('lunara_dispatch_enabled'), false) . ' />'); ?>
                    <?php $this->row('Pitch Mode', $pitch_mode_field); ?>
                    <?php $this->row('Publication hold', $cadence_hold_field); ?>
                    <?php
                    $this->row('Editorial Destination', '<strong style="color:#fff;">Journal drafts only</strong><p style="color:#cccccc;font-size:13px;margin:6px 0 0;">Dispatch cannot publish or target another post type. ' . esc_html($publication_notes['destination']) . '</p>');

                    $opts = '';
                    foreach (array('daily' => 'Daily', 'twice_daily' => 'Twice Daily (every 12h)', 'every_4_hours' => 'Every 4 Hours', 'every_2_hours' => 'Every 2 Hours') as $val => $label) {
                        $opts .= '<option value="' . esc_attr($val) . '" ' . selected($schedule_value, $val, false) . '>' . esc_html($label) . '</option>';
                    }
                    $this->row('Run Frequency', '<select name="lunara_dispatch_schedule" style="' . $this->input_style(300) . '">' . $opts . '</select>');
                    ?>
                </table>

                <h2 style="color:#c9a961; font-family:'Trebuchet MS',sans-serif; text-transform:uppercase; border-bottom:1px solid #c9a961; padding-bottom:6px; margin-top:30px;">Voice / Prompt Refinement</h2>
                <p style="color:#cccccc;">Use this as Dalton's current editorial direction for the next Dispatch runs. It is added after the permanent Lunara Film prompt, so it can steer tone, taste, selection, and anti-patterns without editing plugin code.</p>
                <textarea name="lunara_dispatch_voice_refinement" rows="10" style="<?php echo esc_attr($this->input_style()); ?> min-height:220px; font-family:Consolas, Monaco, monospace;" placeholder="Example: The current Journal voice is too flat and summary-like. Push harder toward reader pull, sharper openings, more specific film taste, and less generic trade recap language."><?php echo esc_textarea(get_option('lunara_dispatch_voice_refinement', '')); ?></textarea>
                <p style="color:#cccccc;font-size:13px;margin:8px 0 0;">Tip: write this like a standing note to the writer. Be blunt. Name what sounded wrong and what the next run should do instead.</p>

                <h2 style="color:#c9a961; font-family:'Trebuchet MS',sans-serif; text-transform:uppercase; border-bottom:1px solid #c9a961; padding-bottom:6px; margin-top:30px;">Prompt Access</h2>
                <p style="color:#cccccc;">This is the actual assembled system prompt Dispatch will send to the active AI provider on the next run, including the current refinement note.</p>
                <p style="margin:0 0 8px; color:#ffffff;"><strong>Mode:</strong> <?php echo esc_html($prompt_mode); ?></p>
                <textarea readonly rows="18" style="<?php echo esc_attr($this->input_style()); ?> min-height:360px; font-family:Consolas, Monaco, monospace; white-space:pre-wrap;"><?php echo esc_textarea($system_prompt); ?></textarea>
                <p style="color:#cccccc;font-size:13px;margin:8px 0 18px;">Use this box to read or copy the live prompt. It is read-only so a stray selection cannot rewrite the automation.</p>

                <h3 style="color:#c9a961; font-family:'Trebuchet MS',sans-serif; text-transform:uppercase; margin:18px 0 8px;">Full Prompt Override</h3>
                <p style="color:#cccccc;">Optional. Leave this blank to use the permanent Lunara Film prompt above. Add text here only when you want to replace the base prompt itself; the Voice / Prompt Refinement note will still be appended after it.</p>
                <textarea name="lunara_dispatch_system_prompt_override" rows="14" style="<?php echo esc_attr($this->input_style()); ?> min-height:300px; font-family:Consolas, Monaco, monospace;" placeholder="Blank = use the permanent Lunara Film Dispatch system prompt. Fill this only when you want to replace the base prompt directly."><?php echo esc_textarea($prompt_override); ?></textarea>
                <p style="color:#cccccc;font-size:13px;margin:8px 0 0;">Recommended workflow: copy the assembled prompt above, revise it here, save, run Dispatch in draft mode, then grade the output before trusting it.</p>

                <h2 style="color:#c9a961; font-family:'Trebuchet MS',sans-serif; text-transform:uppercase; border-bottom:1px solid #c9a961; padding-bottom:6px; margin-top:30px;">AI Provider</h2>
                <p style="color:#cccccc;">Pick which AI writes the Journal. The same Lunara Film editorial system prompt is sent to every provider, so the voice stays identical — only the brain changes. Paste any keys you have; only the active provider's key is required.</p>
                <table style="width:100%;">
                    <?php
                    $opts = '';
                    foreach ($providers as $val => $label) {
                        $opts .= '<option value="' . esc_attr($val) . '" ' . selected($provider, $val, false) . '>' . esc_html($label) . '</option>';
                    }
                    $this->row('Active Provider', '<select name="lunara_dispatch_provider" style="' . $this->input_style(300) . '">' . $opts . '</select>');

                    $this->row('Max Output Tokens', '<input type="number" min="512" max="2200" name="lunara_dispatch_max_tokens" value="' . esc_attr(get_option('lunara_dispatch_max_tokens', 2200)) . '" style="' . $this->input_style(120) . '" /><p style="color:#cccccc;font-size:13px;margin:6px 0 0;">OpenAI is hard-capped at 2,200 output tokens per run. A rejected key, an empty account or a missing key files nothing and raises an alert. A passing provider failure may leave one source packet a day.</p>');
                    ?>
                </table>
                <?php endif; ?>

                <?php if ($foundation_ready) : ?>
                    <h2 style="color:#c9a961; font-family:'Trebuchet MS',sans-serif; text-transform:uppercase; border-bottom:1px solid #c9a961; padding-bottom:6px; margin-top:30px;">Provider Credentials</h2>
                    <p style="color:#cccccc;">Credentials remain owned by Dispatch. Secret values are never rendered back into this page.</p>
                <?php endif; ?>
                <?php
                $include_models = !$foundation_ready;
                $this->provider_block('Claude (Anthropic)', 'claude', 'claude-opus-5', 'sk-ant-api03-...', $include_models);
                $this->provider_block('OpenAI (ChatGPT)',    'openai', 'gpt-5.4-mini',    'sk-proj-...', $include_models);
                $this->provider_block('Google Gemini',       'gemini', 'gemini-2.5-pro',  'AIza...', $include_models);
                $this->provider_block('xAI Grok',            'grok',   'grok-4',          'xai-...', $include_models);
                ?>

                <?php submit_button('Save Settings', 'primary', 'submit', false, array('style' => 'background-color: #c9a961; color: #0a1520; font-family:\'Trebuchet MS\',sans-serif; text-transform:uppercase; border:none; padding:10px 20px; margin-top:20px;')); ?>
            </form>

            <h2 style="color:#c9a961; font-family:'Trebuchet MS',sans-serif; text-transform:uppercase; border-bottom:1px solid #c9a961; padding-bottom:6px; margin-top:40px;">RSS Sources</h2>
            <?php if ($foundation_ready) : ?>
                <p style="color:#cccccc;"><?php echo esc_html((string) count($enabled_sources)); ?> enabled sources are managed in Journal Control Plane. Labels, URLs, priorities, and per-run limits are edited only there.</p>
                <p><a href="<?php echo esc_url(admin_url('edit.php?post_type=journal&page=lunara-journal-control-plane')); ?>" style="color:#c9a961;">Open Journal Control Plane</a></p>
            <?php else : ?>
            <p style="color:#cccccc;">Each enabled feed contributes up to its own max-items per run. Items deduped across all sources by URL fingerprint.</p>
            <form method="post">
                <?php wp_nonce_field('lunara_dispatch_sources_save', 'lunara_dispatch_sources_nonce'); ?>
                <table style="width:100%; color:#ffffff; border-collapse:collapse;" id="lds-sources-table">
                    <thead>
                        <tr style="text-align:left; color:#c9a961; font-family:'Trebuchet MS',sans-serif; text-transform:uppercase; font-size:12px;">
                            <th style="padding:6px 4px;">On</th>
                            <th style="padding:6px 4px;">Label</th>
                            <th style="padding:6px 4px;">RSS URL</th>
                            <th style="padding:6px 4px;">Max</th>
                            <th style="padding:6px 4px;"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($sources as $idx => $src) : $this->source_row($idx, $src); endforeach; ?>
                    </tbody>
                </table>
                <p>
                    <button type="button" id="lds-add-source" style="background-color:transparent; color:#c9a961; border:1px solid #c9a961; padding:6px 14px; font-family:'Trebuchet MS',sans-serif; text-transform:uppercase; cursor:pointer;">+ Add Source</button>
                </p>
                <?php submit_button('Save Sources', 'primary', 'lds_save_sources', false, array('style' => 'background-color: #c9a961; color: #0a1520; font-family:\'Trebuchet MS\',sans-serif; text-transform:uppercase; border:none; padding:10px 20px;')); ?>
            </form>
            <?php endif; ?>

            <h2 style="color:#c9a961; font-family:'Trebuchet MS',sans-serif; text-transform:uppercase; border-bottom:1px solid #c9a961; padding-bottom:6px; margin-top:40px;">Manual Run</h2>
            <p style="color:#cccccc;">Queues a bounded background run immediately. A manual run may go past the daily limit of scheduled runs and stops at twice that limit. Dispatch creates Journal drafts only. <?php echo esc_html($publication_notes['destination']); ?></p>
            <div style="display:flex; gap:12px; flex-wrap:wrap; align-items:center;">
                <button id="lunara-dispatch-run-now" type="button" <?php disabled(!$foundation_ready); ?> style="background-color:#c9a961; color:#0a1520; font-family:'Trebuchet MS',sans-serif; text-transform:uppercase; border:none; padding:10px 20px; cursor:pointer;"><?php echo esc_html($foundation_ready ? 'Queue Run' : 'Foundation Required'); ?></button>
                <button id="lunara-dispatch-reset-seen" type="button" style="background-color:transparent; color:#c9a961; font-family:'Trebuchet MS',sans-serif; text-transform:uppercase; border:1px solid #c9a961; padding:10px 20px; cursor:pointer;">Reset Seen Sources</button>
            </div>
            <div id="lunara-dispatch-message" style="margin-top:10px; color:#ffffff;"></div>

        </div>

        <?php if (!$foundation_ready) { $this->print_template_row(); } ?>
        <?php $this->print_admin_js(); ?>
        <?php
    }

    private function row($label, $field) {
        echo '<tr><td style="padding:8px 10px; width:240px; vertical-align:top; color:#c9a961; font-family:\'Trebuchet MS\',sans-serif; text-transform:uppercase;">'
            . esc_html($label)
            . '</td><td style="padding:8px 10px;">' . $field . '</td></tr>';
    }

    private function input_style($width = null) {
        $w = $width ? 'width:' . (int) $width . 'px;' : 'width:100%;';
        return $w . ' background-color:#1a2938; color:#fff; border:1px solid #c9a961; padding:6px;';
    }

    private function provider_block($title, $key, $default_model, $placeholder, $include_model = true) {
        $stored_model = $include_model ? (string) get_option('lunara_dispatch_' . $key . '_model', $default_model) : '';
        $configured   = class_exists('Lunara_Dispatch_AI_Client') && Lunara_Dispatch_AI_Client::secret_is_configured($key);
        ?>
        <h3 style="color:#c9a961; font-family:'Trebuchet MS',sans-serif; text-transform:uppercase; margin-top:24px;"><?php echo esc_html($title); ?></h3>
        <table style="width:100%;">
            <?php
            $key_field = '';
            $key_field .= '<p style="color:#cccccc; font-size:13px; margin:0 0 6px;">Status: <strong style="color:#c9a961;">' . ($configured ? 'configured' : 'not configured') . '</strong></p>';
            $key_field .= '<input type="password" name="lunara_dispatch_' . esc_attr($key) . '_key" value="" autocomplete="new-password" placeholder="' . esc_attr($configured ? 'Leave blank to keep current secret' : $placeholder) . '" style="' . $this->input_style() . '" />';
            $key_field .= '<p style="color:#cccccc; font-size:13px; margin:6px 0 0;">Server constant/environment credentials take precedence. Secret values are never rendered back into this page.</p>';

            $this->row('API Key', $key_field);
            if ($include_model) {
                $this->row('Model',
                    '<input type="text" name="lunara_dispatch_' . esc_attr($key) . '_model" value="' . esc_attr($stored_model) . '" style="' . $this->input_style() . '" />'
                    . '<p style="color:#cccccc; font-size:13px; margin:6px 0 0;">Default: <code style="color:#c9a961;">' . esc_html($default_model) . '</code></p>'
                );
            }
            ?>
        </table>
        <?php
    }

    private function source_row($idx, $src) {
        ?>
        <tr style="border-bottom:1px solid #1a2938;">
            <td style="padding:6px 4px;"><input type="checkbox" name="lds_sources[<?php echo (int)$idx; ?>][enabled]" value="1" <?php checked(!empty($src['enabled'])); ?> /></td>
            <td style="padding:6px 4px;"><input type="text" name="lds_sources[<?php echo (int)$idx; ?>][label]" value="<?php echo esc_attr($src['label'] ?? ''); ?>" style="<?php echo esc_attr($this->input_style(180)); ?>" /></td>
            <td style="padding:6px 4px;">
                <input type="hidden" name="lds_sources[<?php echo (int)$idx; ?>][id]" value="<?php echo esc_attr($src['id'] ?? ''); ?>" />
                <input type="url" name="lds_sources[<?php echo (int)$idx; ?>][url]" value="<?php echo esc_attr($src['url'] ?? ''); ?>" style="<?php echo esc_attr($this->input_style()); ?>" />
            </td>
            <td style="padding:6px 4px;"><input type="number" min="1" max="50" name="lds_sources[<?php echo (int)$idx; ?>][max]" value="<?php echo esc_attr($src['max'] ?? 10); ?>" style="<?php echo esc_attr($this->input_style(70)); ?>" /></td>
            <td style="padding:6px 4px;"><button type="button" class="lds-remove-source" style="background:transparent; color:#c9a961; border:none; cursor:pointer;">✕</button></td>
        </tr>
        <?php
    }

    private function print_template_row() {
        ?>
        <script type="text/html" id="lds-source-template">
            <tr style="border-bottom:1px solid #1a2938;">
                <td style="padding:6px 4px;"><input type="checkbox" name="lds_sources[__I__][enabled]" value="1" checked /></td>
                <td style="padding:6px 4px;"><input type="text" name="lds_sources[__I__][label]" value="" placeholder="Label" style="<?php echo esc_attr($this->input_style(180)); ?>" /></td>
                <td style="padding:6px 4px;">
                    <input type="hidden" name="lds_sources[__I__][id]" value="" />
                    <input type="url" name="lds_sources[__I__][url]" value="" placeholder="https://example.com/feed/" style="<?php echo esc_attr($this->input_style()); ?>" />
                </td>
                <td style="padding:6px 4px;"><input type="number" min="1" max="50" name="lds_sources[__I__][max]" value="10" style="<?php echo esc_attr($this->input_style(70)); ?>" /></td>
                <td style="padding:6px 4px;"><button type="button" class="lds-remove-source" style="background:transparent; color:#c9a961; border:none; cursor:pointer;">✕</button></td>
            </tr>
        </script>
        <?php
    }

    private function print_admin_js() {
        $run_nonce      = wp_create_nonce('lunara_dispatch_run_now');
        $reset_nonce    = wp_create_nonce('lunara_dispatch_reset_seen');
        ?>
        <script>
        jQuery(function($){
            // Add / remove RSS source rows
            $('#lds-add-source').on('click', function(){
                var idx = $('#lds-sources-table tbody tr').length;
                var html = $('#lds-source-template').html().replace(/__I__/g, idx);
                $('#lds-sources-table tbody').append(html);
            });
            $(document).on('click', '.lds-remove-source', function(){
                $(this).closest('tr').remove();
            });

            // Run Now
            $('#lunara-dispatch-run-now').on('click', function(){
                var $btn = $(this).prop('disabled', true).text('Queueing...');
                $('#lunara-dispatch-message').text('Queueing a background Dispatch run...').css('color','#c9a961');
                $.ajax({
                    url: ajaxurl, type:'POST', dataType:'json', timeout: 30000,
                    data: { action:'lunara_dispatch_run_now', nonce: '<?php echo esc_js($run_nonce); ?>' },
                    success: function(r){
                        if (r.success && r.data) {
                            var d = r.data, msg = d.message;
                            if (Array.isArray(d.post_ids) && d.post_ids.length) {
                                var statusLabel = d.post_status_label || d.post_status || 'posts';
                                msg += ' [' + statusLabel + ': ' + d.post_ids.join(', ') + ']';
                            }
                            if (typeof d.imported !== 'undefined') {
                                msg += ' (Imported ' + d.imported + ', URL skipped ' + (d.skipped_duplicates || 0) + ', Topic skipped ' + (d.skipped_topic_duplicates || 0) + ', Quality skipped ' + (d.skipped_quality_gate || 0) + ', Source images blocked ' + (d.image_blocked_sources || 0) + ')';
                            }
                            if (typeof d.item_images_sideloaded !== 'undefined') {
                                msg += ' Images: ' + (d.source_items_with_image || 0) + ' available / ' + (d.item_images_sideloaded || 0) + ' sideloaded / ' + (d.section_images_matched || 0) + ' matched / ' + (d.created_with_featured_image || 0) + ' attached.';
                            }
                            if (d.feed_errors && Object.keys(d.feed_errors).length) {
                                msg += '  Feed errors: ' + Object.keys(d.feed_errors).join(', ');
                            }
                            $('#lunara-dispatch-message').text(msg).css('color','#c9a961');
                        } else {
                            $('#lunara-dispatch-message').text('Run completed with unexpected response.').css('color','#ff9900');
                        }
                    },
                    error: function(xhr){
                        var t = 'Error: Could not run dispatch.';
                        if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
                            t = 'Error: ' + xhr.responseJSON.data.message;
                        }
                        $('#lunara-dispatch-message').text(t).css('color','#ff0000');
                    },
                    complete: function(){ $btn.prop('disabled', false).text('Queue Run'); }
                });
            });

            // Reset seen
            $('#lunara-dispatch-reset-seen').on('click', function(){
                if (!confirm('Clear the seen-sources tracker? Next run will reprocess every RSS item.')) return;
                var $btn = $(this).prop('disabled', true).text('Resetting...');
                $.ajax({
                    url: ajaxurl, type:'POST', dataType:'json',
                    data: { action:'lunara_dispatch_reset_seen', nonce:'<?php echo esc_js($reset_nonce); ?>' },
                    success: function(r){
                        if (r.success && r.data) {
                            var msg = r.data.message + ' (' + (r.data.previous_count || 0) + ' fingerprints cleared)';
                            $('#lunara-dispatch-message').text(msg).css('color','#c9a961');
                        }
                    },
                    error: function(){ $('#lunara-dispatch-message').text('Error: could not reset tracker.').css('color','#ff0000'); },
                    complete: function(){ $btn.prop('disabled', false).text('Reset Seen Sources'); }
                });
            });

        });
        </script>
        <?php
    }

    private function render_visual_assignment_queue() {
        $post_type = 'journal';
        if (!post_type_exists($post_type)) {
            return;
        }

        $query = new WP_Query(array(
            'post_type'      => $post_type,
            'post_status'    => array('draft', 'pending'),
            'posts_per_page' => 20,
            'orderby'        => 'date',
            'order'          => 'DESC',
            'no_found_rows'  => true,
        ));

        $items = array();
        foreach ($query->posts as $post) {
            if ((int) get_post_thumbnail_id($post->ID) > 0) {
                continue;
            }

            $query_text = trim((string) get_post_meta($post->ID, '_lunara_dispatch_visual_search_query', true));
            if ('' === $query_text) {
                $query_text = $this->build_visual_queue_search_query($post);
            }

            $brief = trim((string) get_post_meta($post->ID, '_lunara_dispatch_visual_brief', true));
            if ('' === $brief) {
                $brief = 'Find a safe, exact visual tied to the real subject of this draft. Prefer official stills, trailer frames, distributor/press assets, or correctly credited outlet images.';
            }

            $items[] = array(
                'id'     => (int) $post->ID,
                'title'  => get_the_title($post),
                'edit'   => get_edit_post_link($post->ID, ''),
                'query'  => $query_text,
                'brief'  => $brief,
                'google' => 'https://www.google.com/search?tbm=isch&q=' . rawurlencode($query_text),
                'tmdb'   => 'https://www.themoviedb.org/search?query=' . rawurlencode($query_text),
            );

            if (count($items) >= 6) {
                break;
            }
        }

        wp_reset_postdata();
        ?>
        <div style="margin:20px 0 28px; padding:18px 20px; border:1px solid rgba(201,169,97,.22); background:linear-gradient(180deg, rgba(255,255,255,.03), rgba(255,255,255,.01));">
            <h2 style="color:#c9a961; font-family:'Trebuchet MS',sans-serif; text-transform:uppercase; margin:0 0 10px;">Visual Assignment Assistant</h2>
            <p style="margin:0 0 12px; color:#cccccc;">Dispatch first pulls the lead image from the exact source story. Drafts remain here only when the source page exposes no usable image or the protected download fails.</p>
            <?php if (empty($items)) : ?>
                <p style="margin:0; color:#cccccc;">No draft Journal entries are currently missing featured images.</p>
            <?php else : ?>
                <div style="display:grid; gap:12px;">
                    <?php foreach ($items as $item) : ?>
                        <div style="padding:14px; border:1px solid rgba(201,169,97,.16); background:rgba(6,14,23,.72);">
                            <h3 style="margin:0 0 8px; color:#ffffff; font-size:16px;"><?php echo esc_html('#' . $item['id'] . ' ' . $item['title']); ?></h3>
                            <p style="margin:0 0 8px; color:#cccccc;"><?php echo esc_html($item['brief']); ?></p>
                            <p style="margin:0 0 10px; color:#c9a961;"><strong>Search:</strong> <?php echo esc_html($item['query']); ?></p>
                            <p style="margin:0;">
                                <a href="<?php echo esc_url($item['edit']); ?>" style="color:#c9a961; margin-right:14px;">Edit draft</a>
                                <a href="<?php echo esc_url($item['google']); ?>" target="_blank" rel="noopener noreferrer" style="color:#c9a961; margin-right:14px;">Image search</a>
                                <a href="<?php echo esc_url($item['tmdb']); ?>" target="_blank" rel="noopener noreferrer" style="color:#c9a961;">TMDB search</a>
                            </p>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }

    private function build_visual_queue_search_query($post) {
        $title = $post instanceof WP_Post ? get_the_title($post) : '';
        $title = html_entity_decode(wp_strip_all_tags((string) $title), ENT_QUOTES, get_bloginfo('charset'));
        $title = trim(preg_replace('/[^\p{L}\p{N}\s\'".:&-]+/u', ' ', $title));
        $title = trim(preg_replace('/\s+/u', ' ', (string) $title));

        if ('' === $title && $post instanceof WP_Post) {
            $title = wp_trim_words(wp_strip_all_tags((string) $post->post_content), 10, '');
        }

        return trim($title . ' film official still press image trailer');
    }
}
