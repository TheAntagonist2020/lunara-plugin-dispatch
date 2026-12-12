<?php
/**
 * Lunara_Dispatch_Pitches
 *
 * Pitch mode: when it is on, a Dispatch run stops after collecting source
 * stories and files them here as pitches instead of writing drafts. Dalton
 * picks the ones worth writing (from the LUNARA Hub, over REST), optionally
 * adds his angle, and only those are written into Journal drafts on the next
 * worker run. Passed pitches are never written. Nothing here publishes.
 *
 * Storage is a single non-autoloaded option holding a bounded list of records:
 *   [
 *     'id'         => 'p_1a2b3c4d5e6f7a8b',  // stable per source story
 *     'status'     => 'pending' | 'approved' | 'written' | 'passed' | 'skipped',
 *     'item'       => array(...),            // the Dispatch source item
 *     'angle'      => '',                    // Dalton's note for the writer
 *     'created_at' => '2026-09-25 12:00:00', // GMT
 *     'decided_at' => '',
 *     'post_ids'   => array(),
 *     'note'       => '',                    // why Dispatch skipped, etc.
 *   ]
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Lunara_Dispatch_Pitches {

    const OPTION         = 'lunara_dispatch_pitches';
    const MODE_OPTION    = 'lunara_dispatch_pitch_mode';
    const LIMIT          = 150;
    const MAX_PER_RUN    = 12;
    const ANGLE_LIMIT    = 600;
    const REST_NAMESPACE = 'lunara/v1';

    public static function bootstrap() {
        add_action( 'rest_api_init', array( __CLASS__, 'register_rest_routes' ) );
    }

    public static function enabled() {
        return (bool) get_option( self::MODE_OPTION, 0 );
    }

    public static function set_enabled( $enabled ) {
        update_option( self::MODE_OPTION, $enabled ? 1 : 0, false );
    }

    public static function all() {
        $raw = get_option( self::OPTION, array() );
        return is_array( $raw ) ? array_values( array_filter( $raw, 'is_array' ) ) : array();
    }

    /**
     * The worker, Story Wire and editors share one non-autoloaded option. Only
     * save the exact snapshot we edited. A collision replays the in-memory
     * change, so side effects such as queueing must stay outside the callback.
     */
    private static function change( callable $apply ) {
        global $wpdb;

        for ( $attempt = 0; $attempt < 3; $attempt++ ) {
            $raw = $wpdb->get_var( $wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
                self::OPTION
            ) );
            $before = null === $raw ? array() : maybe_unserialize( $raw );
            if ( ! is_array( $before ) || ! empty( $wpdb->last_error ) ) {
                throw new RuntimeException( 'The Dispatch pitch inbox could not be read.' );
            }

            $pitches = array_values( array_filter( $before, 'is_array' ) );
            $result = $apply( $pitches );
            if ( is_wp_error( $result ) || $pitches === $before ) {
                return $result;
            }

            $value = maybe_serialize( self::trim_decided( $pitches, $before ) );
            if ( null === $raw ) {
                $saved = $wpdb->query( $wpdb->prepare(
                    "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                    self::OPTION, $value
                ) );
            } else {
                $saved = $wpdb->query( $wpdb->prepare(
                    "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND BINARY option_value = %s",
                    $value, self::OPTION, $raw
                ) );
            }
            if ( false === $saved ) {
                break;
            }
            wp_cache_delete( self::OPTION, 'options' );
            if ( null === $raw ) {
                wp_cache_delete( 'notoptions', 'options' );
            }
            if ( 1 === $saved ) {
                return $result;
            }
        }
        throw new RuntimeException( 'The Dispatch pitch inbox could not be saved. Refresh and try again.' );
    }

    private static function trim_decided( array $pitches, array $before ) {
        // Open pitches used to consume the history budget. Crossing from 150
        // open pitches to 149 could then discard the very decision just saved.
        $previous = array();
        foreach ( $before as $pitch ) {
            if ( is_array( $pitch ) && ! self::is_open( $pitch ) ) {
                $previous[ $pitch['id'] ] = true;
            }
        }
        $open = $history = $closed_now = array();
        foreach ( $pitches as $pitch ) {
            if ( self::is_open( $pitch ) ) {
                $open[] = $pitch;
            } elseif ( isset( $previous[ $pitch['id'] ] ) ) {
                $history[] = $pitch;
            } else {
                $closed_now[] = $pitch;
            }
        }
        // Roll larger legacy histories forward one decision at a time.
        $limit = max( self::LIMIT, count( $history ), count( $closed_now ) );
        return array_merge( $open, array_slice( array_merge( $history, $closed_now ), -$limit ) );
    }

    private static function is_open( $pitch ) {
        return in_array( $pitch['status'] ?? '', array( 'pending', 'approved' ), true );
    }

    public static function pitch_id( array $item ) {
        $key = ! empty( $item['fingerprint'] ) ? (string) $item['fingerprint'] : strtolower( trim( (string) ( $item['url'] ?? '' ) ) );
        return 'p_' . substr( hash( 'sha256', $key ), 0, 16 );
    }

    /**
     * File a batch of source items as pending pitches.
     *
     * @return int Number of new pitches.
     */
    public static function add_items( array $items, $now = '' ) {
        return self::change( static function ( &$pitches ) use ( $items, $now ) {
            return self::append_items( $pitches, $items, $now );
        } );
    }

    private static function append_items( array &$pitches, array $items, $now ) {
        $known   = array();
        foreach ( $pitches as $p ) {
            $known[ (string) $p['id'] ] = true;
        }
        $now   = '' !== $now ? $now : gmdate( 'Y-m-d H:i:s' );
        $added = 0;
        foreach ( array_slice( $items, 0, self::MAX_PER_RUN ) as $item ) {
            if ( ! is_array( $item ) || empty( $item['url'] ) || empty( $item['title'] ) ) {
                continue;
            }
            $id = self::pitch_id( $item );
            if ( isset( $known[ $id ] ) ) {
                continue;
            }
            $known[ $id ] = true;
            $pitches[]    = array(
                'id'         => $id,
                'status'     => 'pending',
                'item'       => $item,
                'angle'      => '',
                'created_at' => $now,
                'decided_at' => '',
                'post_ids'   => array(),
                'note'       => '',
            );
            $added++;
        }
        return $added;
    }

    /**
     * Record Dalton's calls. Write → approved (with optional angle), pass → passed.
     * Only open pitches can change.
     *
     * @return array|WP_Error { approved:int, passed:int }
     */
    public static function decide( array $write_ids, array $pass_ids, array $angles = array() ) {
        return self::record_decisions( $write_ids, $pass_ids, $angles, false );
    }

    /** Apply one explicitly chosen batch only if every pitch is still pending. */
    public static function decide_pending( array $write_ids, array $pass_ids, array $angles = array() ) {
        $size = count( $write_ids ) + count( $pass_ids );
        if ( $size < 1 || $size > 10 || array_values( $write_ids ) !== $write_ids || array_values( $pass_ids ) !== $pass_ids ) {
            return new WP_Error( 'lunara_pitch_batch_invalid', 'Choose 1 to 10 pitch IDs in write and pass lists.', array( 'status' => 400 ) );
        }
        $seen = array();
        foreach ( array_merge( $write_ids, $pass_ids ) as $id ) {
            if ( ! is_string( $id ) || ! preg_match( '/^p_[a-f0-9]{16}$/D', $id ) || isset( $seen[ $id ] ) ) {
                return new WP_Error( 'lunara_pitch_id_invalid', 'Each pitch ID must be valid and appear exactly once.', array( 'status' => 400 ) );
            }
            $seen[ $id ] = true;
        }
        foreach ( $angles as $id => $angle ) {
            if ( ! in_array( $id, $write_ids, true ) || ! is_string( $angle ) || ! preg_match( '/^.{0,' . self::ANGLE_LIMIT . '}$/suD', $angle ) ) {
                return new WP_Error( 'lunara_pitch_angle_invalid', 'Angles must be at most 600 characters and belong to a pitch selected for writing.', array( 'status' => 400 ) );
            }
        }
        return self::record_decisions( $write_ids, $pass_ids, $angles, true );
    }

    private static function record_decisions( $write_ids, $pass_ids, $angles, $pending_only ) {
        $write = array_fill_keys( array_map( 'strval', $write_ids ), true );
        $pass  = array_fill_keys( array_map( 'strval', $pass_ids ), true );
        try {
            $result = self::change( static function ( &$pitches ) use ( $write, $pass, $angles, $pending_only ) {
                return self::apply_decisions( $pitches, $write, $pass, $angles, $pending_only );
            } );
        } catch ( RuntimeException $error ) {
            return new WP_Error( 'lunara_pitch_store_unavailable', $error->getMessage(), array( 'status' => 503 ) );
        }
        if ( is_wp_error( $result ) ) {
            return $result;
        }
        // A passed Source Radar pitch closes its signal only after the batch is saved.
        if ( ! empty( $result['signals'] ) && is_callable( array( 'Lunara_Journal_Automation', 'record_dispatch_source_outcome' ) ) ) {
            Lunara_Journal_Automation::record_dispatch_source_outcome( $result['signals'], 'editorial_skip' );
        }
        return $result['counts'];
    }

    private static function apply_decisions( array &$pitches, $write, $pass, $angles, $pending_only ) {
        $counts  = array( 'approved' => 0, 'passed' => 0 );
        $now     = gmdate( 'Y-m-d H:i:s' );
        $passed_signals = array();
        foreach ( $pitches as &$p ) {
            $id = (string) $p['id'];
            if ( ! self::is_open( $p ) || ( $pending_only && 'pending' !== $p['status'] ) ) {
                continue;
            }
            if ( isset( $write[ $id ] ) ) {
                $p['status']     = 'approved';
                $p['decided_at'] = $now;
                if ( isset( $angles[ $id ] ) ) {
                    $p['angle'] = self::clean_angle( $angles[ $id ] );
                }
                $counts['approved']++;
            } elseif ( isset( $pass[ $id ] ) && 'pending' === $p['status'] ) {
                $p['status']     = 'passed';
                $p['decided_at'] = $now;
                $counts['passed']++;
                if ( ! empty( $p['item']['automation_signal_id'] ) ) {
                    $passed_signals[] = absint( $p['item']['automation_signal_id'] );
                }
            }
        }
        unset( $p );
        if ( $pending_only && ( $counts['approved'] !== count( $write ) || $counts['passed'] !== count( $pass ) ) ) {
            return new WP_Error( 'lunara_pitch_conflict', 'A pitch is missing or already decided. Refresh the inbox and review the batch.', array( 'status' => 409 ) );
        }
        return array( 'counts' => $counts, 'signals' => $passed_signals );
    }

    private static function clean_angle( $angle ) {
        $angle = sanitize_textarea_field( (string) $angle );
        preg_match( '/^.{0,' . self::ANGLE_LIMIT . '}/su', $angle, $match );
        return $match[0] ?? '';
    }

    public static function count_status( $status ) {
        $n = 0;
        foreach ( self::all() as $p ) {
            if ( $status === ( $p['status'] ?? '' ) ) {
                $n++;
            }
        }
        return $n;
    }

    public static function has_approved() {
        foreach ( self::all() as $p ) {
            if ( 'approved' === ( $p['status'] ?? '' ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * The next approved pitches as Dispatch source items, oldest decision first.
     * Each item carries its pitch id and Dalton's angle for the writer.
     */
    public static function approved_items( $limit ) {
        $approved = array_values( array_filter( self::all(), function ( $p ) {
            return 'approved' === ( $p['status'] ?? '' );
        } ) );
        usort( $approved, function ( $a, $b ) {
            return strcmp( (string) $a['decided_at'], (string) $b['decided_at'] );
        } );
        $items = array();
        foreach ( array_slice( $approved, 0, max( 1, (int) $limit ) ) as $p ) {
            $item                 = is_array( $p['item'] ) ? $p['item'] : array();
            $item['pitch_id']     = (string) $p['id'];
            $item['editor_angle'] = (string) ( $p['angle'] ?? '' );
            $items[]              = $item;
        }
        return $items;
    }

    /** Close out the pitches behind a finished run: written, or skipped with the reason. */
    public static function settle( array $items, $status, array $post_ids = array(), $note = '' ) {
        $ids = array();
        foreach ( $items as $item ) {
            if ( ! empty( $item['pitch_id'] ) ) {
                $ids[ (string) $item['pitch_id'] ] = true;
            }
        }
        if ( empty( $ids ) ) {
            return;
        }
        self::change( static function ( &$pitches ) use ( $ids, $status, $post_ids, $note ) {
            foreach ( $pitches as &$p ) {
                if ( isset( $ids[ (string) $p['id'] ] ) && 'approved' === ( $p['status'] ?? '' ) ) {
                    $p['status']   = in_array( $status, array( 'written', 'skipped' ), true ) ? $status : 'skipped';
                    $p['post_ids'] = array_values( array_map( 'absint', $post_ids ) );
                    $p['note']     = sanitize_text_field( (string) $note );
                }
            }
        } );
    }

    /** Public shape for the hub: the item's display fields, never the raw internals. */
    public static function present( array $p ) {
        $item = is_array( $p['item'] ?? null ) ? $p['item'] : array();
        return array(
            'id'           => (string) $p['id'],
            'status'       => (string) $p['status'],
            'title'        => (string) ( $item['title'] ?? '' ),
            'url'          => (string) ( $item['url'] ?? '' ),
            'source'       => (string) ( $item['source_label'] ?? '' ),
            'summary'      => (string) ( $item['description'] ?? '' ),
            'image_url'    => empty( $item['image_blocked'] ) ? (string) ( $item['image_url'] ?? '' ) : '',
            'published_at' => (string) ( $item['published_at'] ?? '' ),
            'angle'        => (string) ( $p['angle'] ?? '' ),
            'created_at'   => (string) $p['created_at'],
            'decided_at'   => (string) $p['decided_at'],
            'post_ids'     => array_values( (array) ( $p['post_ids'] ?? array() ) ),
            'note'         => (string) ( $p['note'] ?? '' ),
        );
    }

    // --- REST (the hub signs in with Dalton's Application Password) ----------

    public static function register_rest_routes() {
        register_rest_route( self::REST_NAMESPACE, '/dispatch/pitches', array(
            'methods'             => 'GET',
            'callback'            => array( __CLASS__, 'rest_list' ),
            'permission_callback' => array( __CLASS__, 'permissions_check' ),
        ) );
        register_rest_route( self::REST_NAMESPACE, '/dispatch/pitches/decide', array(
            'methods'             => 'POST',
            'callback'            => array( __CLASS__, 'rest_decide' ),
            'permission_callback' => array( __CLASS__, 'permissions_check' ),
        ) );
        register_rest_route( self::REST_NAMESPACE, '/dispatch/pitches/mode', array(
            'methods'             => 'GET, POST',
            'callback'            => array( __CLASS__, 'rest_mode' ),
            'permission_callback' => array( __CLASS__, 'permissions_check' ),
        ) );
    }

    public static function permissions_check() {
        return current_user_can( 'edit_others_posts' );
    }

    public static function rest_list() {
        $pitches = array_reverse( self::all() ); // newest first
        return rest_ensure_response( array(
            'pitch_mode' => self::enabled(),
            'pitches'    => array_map( array( __CLASS__, 'present' ), $pitches ),
            'counts'     => array_count_values( array_map( function ( $p ) { return (string) $p['status']; }, $pitches ) ),
        ) );
    }

    public static function rest_decide( $request ) {
        $write  = $request->get_param( 'write' ) ?? array();
        $pass   = $request->get_param( 'pass' ) ?? array();
        $angles = $request->get_param( 'angles' ) ?? array();
        $pending_only = $request->get_param( 'pending_only' ) ?? false;
        if ( ! is_bool( $pending_only ) || ( $pending_only && ( ! is_array( $write ) || ! is_array( $pass ) || ! is_array( $angles ) ) ) ) {
            return new WP_Error( 'lunara_pitch_request_invalid', 'Use a boolean pending_only, lists of pitch IDs and an angle map.', array( 'status' => 400 ) );
        }
        $counts = $pending_only
            ? self::decide_pending( $write, $pass, $angles )
            : self::decide( (array) $write, (array) $pass, (array) $angles );
        if ( is_wp_error( $counts ) ) {
            return $counts;
        }

        $queued = null;
        if ( $counts['approved'] > 0 && class_exists( 'Lunara_Dispatch_Plugin' ) ) {
            $queued = Lunara_Dispatch_Plugin::instance()->queue_manual_run();
            if ( is_wp_error( $queued ) ) {
                $queued = array( 'queued' => false, 'message' => $queued->get_error_message() );
            }
        }
        return rest_ensure_response( array(
            'success'  => true,
            'approved' => $counts['approved'],
            'passed'   => $counts['passed'],
            'writer'   => $queued,
        ) );
    }

    public static function rest_mode( $request ) {
        if ( 'POST' === $request->get_method() ) {
            self::set_enabled( (bool) $request->get_param( 'enabled' ) );
        }
        return rest_ensure_response( array( 'pitch_mode' => self::enabled() ) );
    }
}
