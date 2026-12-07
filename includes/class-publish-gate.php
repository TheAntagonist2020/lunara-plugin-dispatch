<?php
/**
 * Lunara_Dispatch_Publish_Gate
 *
 * A fixed set of checks on one filed draft. Dispatch stores the verdict on
 * the draft and in the run report. Dispatch never publishes. Journal
 * Foundation 1.6.0 does not read the verdict. The release after it does, in
 * its automatic publication lane, and decides. foundation_reader() says which
 * of the two is on the site.
 *
 * The same class holds the source credit paragraph and the 36-hour source
 * rule, because the gate checks both.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Lunara_Dispatch_Publish_Gate {

	const META              = '_lunara_dispatch_publish_gate';
	const MAX_SOURCE_AGE    = 129600; // 36 hours.
	const MAX_FUTURE_SKEW   = 3600;   // A feed clock may run one hour ahead.
	const MIN_WORDS         = 150;
	const MAX_WORDS         = 700;
	const MIN_PARAGRAPHS    = 3;
	const MIN_QUOTE_WORDS   = 5;
	const CREDIT_LABEL      = 'Source:';

	/**
	 * Viewing claims the model cannot make. An editor angle that carries the
	 * same phrase allows it, because then the claim is the editor's own.
	 *
	 * @return string[]
	 */
	public static function viewing_claims() {
		return array(
			'i watched',
			'i rewatched',
			"i've watched",
			'i have watched',
			'i saw',
			"i've seen",
			'i have seen',
			'i was there',
			'at the screening',
			'at my screening',
		);
	}

	/**
	 * Who reads this verdict on the site. Journal Foundation 1.6.0 has no
	 * reader. The release after it has the automatic publication lane, which
	 * reads the same meta key in two of its three modes.
	 *
	 * @return string 'none' (no reader, or the lane is switched off), 'dry-run'
	 *                (the lane decides and logs, and publishes nothing) or 'on'.
	 */
	public static function foundation_reader() {
		$lane = 'Lunara_Journal_Autopublish';
		if ( ! class_exists( $lane ) || ! defined( $lane . '::META_GATE' ) || self::META !== constant( $lane . '::META_GATE' ) ) {
			return 'none';
		}
		$mode = method_exists( $lane, 'mode' ) ? (string) call_user_func( array( $lane, 'mode' ) ) : 'on';
		if ( 'off' === $mode ) {
			return 'none';
		}
		return 'on' === $mode ? 'on' : 'dry-run';
	}

	/**
	 * The run clock. Tests and a replay set it through the filter.
	 *
	 * @return int Unix time.
	 */
	public static function now() {
		return (int) apply_filters( 'lunara_dispatch_now', time() );
	}

	/**
	 * The site-local calendar day for a moment.
	 *
	 * @param int $now Unix time.
	 * @return string Y-m-d.
	 */
	public static function local_day( $now ) {
		return function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d', (int) $now ) : gmdate( 'Y-m-d', (int) $now );
	}

	/**
	 * Age of a source story against the 36-hour rule.
	 *
	 * @param string $published_at Source publication time, any format strtotime reads.
	 * @param int    $now          Unix time.
	 * @return string fresh, stale, or unknown.
	 */
	public static function source_age_state( $published_at, $now ) {
		$time = self::source_time( $published_at );
		if ( $time <= 0 ) {
			return 'unknown';
		}
		$age = (int) $now - $time;
		if ( $age < -self::MAX_FUTURE_SKEW ) {
			return 'unknown';
		}
		return $age > self::MAX_SOURCE_AGE ? 'stale' : 'fresh';
	}

	/**
	 * A source publication time as Unix time. A time with no zone is read as
	 * GMT, the way the feed reader stores it.
	 *
	 * @param string $published_at Source publication time.
	 * @return int 0 when the time cannot be read.
	 */
	public static function source_time( $published_at ) {
		$published_at = is_scalar( $published_at ) ? trim( (string) $published_at ) : '';
		if ( '' === $published_at ) {
			return 0;
		}
		$time = strtotime( preg_match( '/(?:Z|[+-]\d{2}:?\d{2}|\b[A-Z]{2,5})$/', $published_at ) ? $published_at : $published_at . ' UTC' );
		return ( false === $time || $time <= 0 ) ? 0 : (int) $time;
	}

	/**
	 * The publication name a reader sees in the credit line.
	 *
	 * @param array $item Source item.
	 * @return string
	 */
	public static function credit_publication( array $item ) {
		$label = isset( $item['source_label'] ) && is_scalar( $item['source_label'] ) ? trim( wp_strip_all_tags( (string) $item['source_label'] ) ) : '';
		// A Source Radar label names the tool first. The reader needs the outlet.
		if ( ! empty( $item['automation_signal_id'] ) || 0 === stripos( $label, 'IFTTT Source Radar' ) ) {
			$label = '';
		}
		if ( '' === $label && ! empty( $item['url'] ) ) {
			$label = preg_replace( '/^www\./i', '', (string) wp_parse_url( (string) $item['url'], PHP_URL_HOST ) );
		}
		return trim( (string) $label );
	}

	/**
	 * The https source URL of an item, or an empty string.
	 *
	 * @param array $item Source item.
	 * @return string
	 */
	public static function credit_url( array $item ) {
		$url = isset( $item['url'] ) && is_scalar( $item['url'] ) ? trim( (string) $item['url'] ) : '';
		if ( '' === $url || 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ) {
			return '';
		}
		return '' !== (string) wp_parse_url( $url, PHP_URL_HOST ) ? $url : '';
	}

	/**
	 * One paragraph that credits and links the source story.
	 *
	 * @param array $item        Source item.
	 * @param bool  $block_markup Wrap the paragraph in block comments.
	 * @return string Empty when the item has no https URL or no publication.
	 */
	public static function credit_paragraph( array $item, $block_markup = false ) {
		$url         = self::credit_url( $item );
		$publication = self::credit_publication( $item );
		if ( '' === $url || '' === $publication ) {
			return '';
		}
		$paragraph = '<p>' . self::CREDIT_LABEL . ' <a href="' . esc_url( $url ) . '" rel="noopener noreferrer">' . esc_html( $publication ) . '</a></p>';
		return $block_markup ? "<!-- wp:paragraph -->\n" . $paragraph . "\n<!-- /wp:paragraph -->" : $paragraph;
	}

	/**
	 * Whether the body already links a URL. Scheme, host case, a trailing
	 * slash and entity encoding do not make two links different.
	 *
	 * @param string $body HTML.
	 * @param string $url  URL.
	 * @return bool
	 */
	public static function body_links_url( $body, $url ) {
		$want = self::comparable_url( $url );
		if ( '' === $want || ! preg_match_all( '/<a\b[^>]*\bhref\s*=\s*(["\'])(.*?)\1/is', (string) $body, $matches ) ) {
			return false;
		}
		foreach ( $matches[2] as $href ) {
			if ( self::comparable_url( html_entity_decode( (string) $href, ENT_QUOTES, 'UTF-8' ) ) === $want ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * End the body with the source credit, unless the body links the source
	 * already or the item cannot be credited.
	 *
	 * @param string $body HTML body.
	 * @param array  $item Selected source item.
	 * @return string
	 */
	public static function append_source_credit( $body, array $item ) {
		$body = (string) $body;
		$url  = self::credit_url( $item );
		if ( '' === $url || self::body_links_url( $body, $url ) ) {
			return $body;
		}
		$paragraph = self::credit_paragraph( $item, false !== strpos( $body, '<!-- wp:' ) );
		if ( '' === $paragraph ) {
			return $body;
		}
		return rtrim( $body ) . "\n\n" . $paragraph;
	}

	/**
	 * Run every check on one draft.
	 *
	 * @param array $input body (stored HTML), item (selected source item),
	 *                     context (run context), now (Unix time).
	 * @return array passed, checks, checked_at, dispatch_version.
	 */
	public static function evaluate( array $input ) {
		$body    = isset( $input['body'] ) && is_scalar( $input['body'] ) ? (string) $input['body'] : '';
		$item    = isset( $input['item'] ) && is_array( $input['item'] ) ? $input['item'] : array();
		$context = isset( $input['context'] ) && is_array( $input['context'] ) ? $input['context'] : array();
		$now     = isset( $input['now'] ) ? (int) $input['now'] : self::now();

		$written = self::strip_source_credit( $body, $item );
		$text    = self::visible_text( $written );

		$checks = array(
			'model_written'  => self::check_model_written( $context ),
			'source_context' => self::check_source_context( $item ),
			'source_link'    => self::check_source_link( $item ),
			'source_fresh'   => self::check_source_fresh( $item, $now ),
			'length'         => self::check_length( $written, $text ),
			'voice'          => self::check_voice( $context ),
			'quotes'         => self::check_quotes( $written, $item ),
			'first_person'   => self::check_first_person( $text, $item ),
			'source_credit'  => self::check_source_credit( $body, $item ),
			// Reported, never failed here. Journal Foundation applies the image rule.
			'image'          => self::check( true, 'The featured image is assigned after this check.' ),
		);

		return self::verdict( $checks, $now );
	}

	/**
	 * A failing verdict for a draft that never went through the model path.
	 *
	 * @param string $note Why the draft is not a publish candidate.
	 * @param int    $now  Unix time; 0 uses the run clock.
	 * @return array
	 */
	public static function refusal( $note, $now = 0 ) {
		return self::verdict(
			array( 'model_written' => self::check( false, $note ) ),
			$now > 0 ? (int) $now : self::now()
		);
	}

	/**
	 * Store a verdict on its draft.
	 *
	 * @param int   $post_id Draft ID.
	 * @param array $verdict Verdict from evaluate() or refusal().
	 * @return void
	 */
	public static function store( $post_id, array $verdict ) {
		$post_id = (int) $post_id;
		if ( $post_id > 0 ) {
			update_post_meta( $post_id, self::META, $verdict );
		}
	}

	/**
	 * Write the image state into a stored verdict after image work.
	 *
	 * @param int $post_id Draft ID.
	 * @return array The stored verdict, or an empty array when none exists.
	 */
	public static function note_image( $post_id ) {
		$post_id = (int) $post_id;
		$verdict = $post_id > 0 ? get_post_meta( $post_id, self::META, true ) : array();
		if ( ! is_array( $verdict ) || ! isset( $verdict['checks'] ) || ! is_array( $verdict['checks'] ) ) {
			return array();
		}
		$verdict['checks']['image'] = self::check( true, self::image_note( $post_id ) );
		update_post_meta( $post_id, self::META, $verdict );
		return $verdict;
	}

	/**
	 * The short form of a verdict for the run report.
	 *
	 * @param int   $post_id Draft ID.
	 * @param array $verdict Verdict.
	 * @return array post_id, passed, failed (check name => note), image.
	 */
	public static function summarize( $post_id, array $verdict ) {
		$failed = array();
		$checks = isset( $verdict['checks'] ) && is_array( $verdict['checks'] ) ? $verdict['checks'] : array();
		foreach ( $checks as $name => $check ) {
			if ( is_array( $check ) && empty( $check['ok'] ) ) {
				$failed[ sanitize_key( (string) $name ) ] = sanitize_text_field( (string) ( $check['note'] ?? '' ) );
			}
		}
		return array(
			'post_id' => (int) $post_id,
			'passed'  => ! empty( $verdict['passed'] ),
			'failed'  => $failed,
			'image'   => sanitize_text_field( (string) ( $checks['image']['note'] ?? '' ) ),
		);
	}

	private static function verdict( array $checks, $now ) {
		$passed = ! empty( $checks );
		foreach ( $checks as $check ) {
			if ( empty( $check['ok'] ) ) {
				$passed = false;
			}
		}
		return array(
			'passed'           => $passed,
			'checks'           => $checks,
			'checked_at'       => gmdate( 'c', (int) $now ),
			'dispatch_version' => defined( 'LUNARA_DISPATCH_VERSION' ) ? (string) LUNARA_DISPATCH_VERSION : '',
		);
	}

	private static function check( $ok, $note ) {
		return array(
			'ok'   => (bool) $ok,
			'note' => (string) $note,
		);
	}

	private static function check_model_written( array $context ) {
		$provider = sanitize_key( (string) ( $context['provider'] ?? '' ) );
		if ( ! empty( $context['source_packet_mode'] ) || 'source_packet' === $provider ) {
			return self::check( false, 'This is a source packet. The model did not write it.' );
		}
		if ( ! in_array( $provider, array( 'openai', 'claude', 'gemini', 'grok' ), true ) ) {
			return self::check( false, 'No model provider wrote this draft.' );
		}
		return self::check( true, 'Written by the model.' );
	}

	private static function check_source_context( array $item ) {
		$status = sanitize_key( (string) ( $item['full_context_status'] ?? '' ) );
		return 'ready' === $status
			? self::check( true, 'The model read the full source story.' )
			: self::check( false, 'The full source story could not be read.' );
	}

	private static function check_source_link( array $item ) {
		if ( '' === self::credit_url( $item ) ) {
			return self::check( false, 'The source URL is missing or is not https.' );
		}
		if ( '' === self::credit_publication( $item ) ) {
			return self::check( false, 'The source has no publication name.' );
		}
		return self::check( true, 'The source has an https URL and a publication name.' );
	}

	private static function check_source_fresh( array $item, $now ) {
		$state = self::source_age_state( $item['published_at'] ?? '', $now );
		if ( 'fresh' === $state ) {
			return self::check( true, 'The source story is within 36 hours.' );
		}
		return self::check( false, 'stale' === $state ? 'The source story is older than 36 hours.' : 'The source story has no usable publication time.' );
	}

	private static function check_length( $written, $text ) {
		$words      = '' === $text ? 0 : count( preg_split( '/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY ) );
		$paragraphs = 0;
		if ( preg_match_all( '/<p\b[^>]*>(.*?)<\/p>/is', (string) $written, $matches ) ) {
			foreach ( $matches[1] as $paragraph ) {
				if ( '' !== trim( wp_strip_all_tags( (string) $paragraph ) ) ) {
					$paragraphs++;
				}
			}
		}
		$note = sprintf( '%d words in %d paragraphs.', $words, $paragraphs );
		if ( $words < self::MIN_WORDS || $words > self::MAX_WORDS ) {
			return self::check( false, $note . sprintf( ' The body needs %d to %d words.', self::MIN_WORDS, self::MAX_WORDS ) );
		}
		if ( $paragraphs < self::MIN_PARAGRAPHS ) {
			return self::check( false, $note . sprintf( ' The body needs at least %d paragraphs.', self::MIN_PARAGRAPHS ) );
		}
		return self::check( true, $note );
	}

	private static function check_voice( array $context ) {
		$revision  = isset( $context['voice_revision'] ) && is_array( $context['voice_revision'] ) ? $context['voice_revision'] : array();
		$remaining = isset( $revision['tells_remaining'] ) && is_array( $revision['tells_remaining'] ) ? array_values( array_filter( array_map( 'strval', $revision['tells_remaining'] ) ) ) : array();
		if ( ! empty( $remaining ) ) {
			return self::check( false, sprintf( 'The voice revision left %d banned phrase(s): %s.', count( $remaining ), implode( ', ', array_slice( $remaining, 0, 5 ) ) ) );
		}
		return self::check( true, empty( $revision ) ? 'No banned phrase was found.' : 'The voice revision removed every banned phrase.' );
	}

	/**
	 * Every quoted passage of five or more words must be in the source.
	 *
	 * The passages are found paragraph by paragraph, before any mark is
	 * changed, so an opening mark and a closing mark stay different. A quote
	 * that opens and does not close in its paragraph runs to the end of that
	 * paragraph. A stray mark cannot shift which text is read as quoted.
	 */
	private static function check_quotes( $written, array $item ) {
		$source = self::quote_form( implode( ' ', array(
			(string) ( $item['title'] ?? '' ),
			(string) ( $item['description'] ?? '' ),
			(string) ( $item['full_context'] ?? '' ),
			(string) ( $item['editor_angle'] ?? '' ),
		) ) );
		$checked = array();
		foreach ( self::quoted_passages( $written ) as $passage ) {
			$quote = trim( self::quote_form( $passage ), " \t\n\r\0\x0B.,;:!?-" );
			if ( isset( $checked[ $quote ] ) || self::word_count( $quote ) < self::MIN_QUOTE_WORDS ) {
				continue;
			}
			$checked[ $quote ] = true;
			if ( false === strpos( $source, $quote ) ) {
				$shown = trim( (string) preg_replace( '/\s+/u', ' ', $passage ) );
				$shown = function_exists( 'mb_substr' ) ? mb_substr( $shown, 0, 80 ) : substr( $shown, 0, 80 );
				return self::check( false, 'A quoted passage is not in the source: "' . $shown . '".' );
			}
		}
		if ( empty( $checked ) ) {
			return self::check( true, sprintf( 'The body has no quoted passage of %d or more words.', self::MIN_QUOTE_WORDS ) );
		}
		return self::check( true, sprintf( '%d quoted passage(s) of %d or more words match the source.', count( $checked ), self::MIN_QUOTE_WORDS ) );
	}

	/**
	 * Every passage the body presents as quoted, as plain text.
	 *
	 * @param string $html Body HTML without the credit paragraph.
	 * @return string[]
	 */
	public static function quoted_passages( $html ) {
		$html     = (string) preg_replace( '/<!--.*?-->/s', ' ', (string) $html );
		$passages = array();

		// A block quote and an inline quote element are quotes with no marks.
		if ( preg_match_all( '/<(blockquote|q)\b[^>]*>(.*?)<\/\1\s*>/is', $html, $elements ) ) {
			foreach ( $elements[2] as $inner ) {
				$inner = (string) preg_replace( '/<cite\b[^>]*>.*?<\/cite\s*>/is', ' ', (string) $inner );
				foreach ( self::text_blocks( $inner ) as $block ) {
					$passages[] = $block;
				}
			}
		}

		foreach ( self::text_blocks( $html ) as $block ) {
			$passages = array_merge( $passages, self::double_quoted( $block ), self::single_quoted( $block ) );
		}
		return $passages;
	}

	/**
	 * The body as one plain-text string per paragraph, with the quote marks
	 * as written.
	 *
	 * @param string $html HTML.
	 * @return string[]
	 */
	private static function text_blocks( $html ) {
		$blocks = array();
		$parts  = preg_split( '/<\/?(?:p|div|h[1-6]|li|ul|ol|dl|dt|dd|blockquote|figure|figcaption|table|tr|td|th|section|article|pre|hr)\b[^>]*>/i', (string) $html );
		foreach ( is_array( $parts ) ? $parts : array() as $part ) {
			// A blank line in plain text is a paragraph break as well.
			$lines = preg_split( '/\R\s*\R/u', (string) $part );
			foreach ( is_array( $lines ) ? $lines : array( (string) $part ) as $line ) {
				$text = html_entity_decode( wp_strip_all_tags( (string) preg_replace( '/<[^>]*>/', ' ', (string) $line ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$text = trim( (string) preg_replace( '/[\s\x{00A0}\x{2009}\x{200B}]+/u', ' ', $text ) );
				if ( '' !== $text ) {
					$blocks[] = $text;
				}
			}
		}
		return $blocks;
	}

	/**
	 * Passages inside double quote marks in one paragraph.
	 *
	 * A typeset mark says whether it opens or closes. A straight mark is read
	 * from the characters around it. A quote that is open at the end of the
	 * paragraph runs to the end. A closing mark with no opening mark claims
	 * the text before it, as in a quote carried over from the paragraph
	 * above.
	 *
	 * @param string $text One paragraph of plain text.
	 * @return string[]
	 */
	private static function double_quoted( $text ) {
		if ( ! preg_match_all( '/["\x{201C}\x{201D}\x{201E}\x{201F}\x{00AB}\x{00BB}]/u', $text, $marks, PREG_OFFSET_CAPTURE ) ) {
			return array();
		}
		$passages = array();
		$open     = '';
		$start    = 0;
		$previous = 0;
		foreach ( $marks[0] as $mark ) {
			$char = $mark[0];
			$at   = (int) $mark[1];
			$end  = $at + strlen( $char );
			$role = self::double_mark_role( $char, $open, substr( $text, 0, $at ), substr( $text, $end ) );
			if ( '' === $open ) {
				if ( 'close' === $role ) {
					$passages[] = substr( $text, $previous, $at - $previous );
				} else {
					$open  = $char;
					$start = $end;
				}
			} else {
				$passages[] = substr( $text, $start, $at - $start );
				if ( 'open' === $role ) {
					// A new quote begins before the last one closed.
					$open  = $char;
					$start = $end;
				} else {
					$open = '';
				}
			}
			$previous = $end;
		}
		if ( '' !== $open ) {
			$passages[] = substr( $text, $start );
		}
		return $passages;
	}

	/**
	 * Whether a double quote mark opens or closes.
	 *
	 * @param string $char   The mark.
	 * @param string $open   The mark that opened the current quote, or ''.
	 * @param string $before Paragraph text before the mark.
	 * @param string $after  Paragraph text after the mark.
	 * @return string open, close, or either.
	 */
	private static function double_mark_role( $char, $open, $before, $after ) {
		switch ( $char ) {
			case "\xE2\x80\x9D": // Right double mark.
				return 'close';
			case "\xE2\x80\x9C": // Left double mark. It closes a quote opened by a low mark.
				return "\xE2\x80\x9E" === $open ? 'close' : 'open';
			case "\xE2\x80\x9E":
			case "\xE2\x80\x9F":
				return 'open';
			case "\xC2\xAB":
				return "\xC2\xBB" === $open ? 'close' : 'open';
			case "\xC2\xBB":
				return "\xC2\xAB" === $open ? 'close' : 'open';
		}
		// A straight mark. Read it from its neighbours.
		$opens  = ( '' === $before || preg_match( '/[\s(\[{\x{2014}\x{2013}\-\/]$/u', $before ) ) && 1 === preg_match( '/^\S/u', $after );
		$closes = 1 === preg_match( '/\S$/u', $before ) && ( '' === $after || preg_match( '/^[\s.,;:!?)\]}\x{2014}\x{2013}\-\x{2026}\']/u', $after ) );
		if ( $opens && ! $closes ) {
			return 'open';
		}
		if ( $closes && ! $opens ) {
			return 'close';
		}
		return '' === $open ? 'open' : 'close';
	}

	/**
	 * Passages of five or more words inside single quote marks in one
	 * paragraph. An apostrophe inside a word never opens or closes one.
	 *
	 * @param string $text One paragraph of plain text.
	 * @return string[]
	 */
	private static function single_quoted( $text ) {
		$passages = array();

		// Typeset marks. A decade such as '90s set with a left mark is not a quote.
		if ( preg_match_all( '/[\x{2018}\x{201B}](?!\d\ds?\b)/u', $text, $marks, PREG_OFFSET_CAPTURE ) ) {
			$cursor = 0;
			foreach ( $marks[0] as $mark ) {
				$start = (int) $mark[1] + strlen( $mark[0] );
				if ( $start <= $cursor ) {
					continue;
				}
				$rest = substr( $text, $start );
				if ( ! preg_match_all( '/\x{2019}(?![\p{L}\p{N}])/u', $rest, $closers, PREG_OFFSET_CAPTURE ) ) {
					// Never closed in this paragraph.
					$passages[] = $rest;
					break;
				}
				list( $length, $resume ) = self::single_passage( $rest, $closers[0] );
				if ( $length > 0 ) {
					$passages[] = substr( $rest, 0, $length );
				}
				$cursor = $start + $resume;
			}
		}

		// Straight marks. A word that starts with an apostrophe is not a quote.
		$opener = '/(?<![^\s(\[{\x{2014}\x{2013}"\x{201C}\-])\'(?=[\p{L}\p{N}])(?!\d\ds?\b|em\b|til\b|cause\b|n\'|twas\b|tis\b)/iu';
		if ( preg_match_all( $opener, $text, $marks, PREG_OFFSET_CAPTURE ) ) {
			$cursor = 0;
			foreach ( $marks[0] as $mark ) {
				$start = (int) $mark[1] + 1;
				if ( $start <= $cursor ) {
					continue;
				}
				$rest = substr( $text, $start );
				if ( ! preg_match_all( '/(?<=\S)\'(?![\p{L}\p{N}])/u', $rest, $closers, PREG_OFFSET_CAPTURE ) ) {
					continue;
				}
				list( $length, $resume ) = self::single_passage( $rest, $closers[0] );
				if ( $length > 0 ) {
					$passages[] = substr( $rest, 0, $length );
				}
				$cursor = $start + $resume;
			}
		}
		return $passages;
	}

	/**
	 * Read one single-quoted passage from the text after its opening mark.
	 *
	 * The first closing mark ends the passage. A short passage, such as a
	 * film title, is not checked. A mark after a plural, as in "the actors'
	 * union", may be a possessive and not the end, so a short passage that
	 * ends there is read on to the next closing mark.
	 *
	 * @param string $rest    Text after the opening mark.
	 * @param array  $closers Closing marks from preg_match_all, with offsets.
	 * @return int[] Length of a passage of five or more words (0 for none),
	 *               and the offset after the mark that ended the reading.
	 */
	private static function single_passage( $rest, array $closers ) {
		$resume = 0;
		foreach ( $closers as $closer ) {
			$length = (int) $closer[1];
			$resume = $length + strlen( $closer[0] );
			if ( self::word_count( substr( $rest, 0, $length ) ) >= self::MIN_QUOTE_WORDS ) {
				return array( $length, $resume );
			}
			$possessive = 1 === preg_match( '/[sxz]$/i', substr( $rest, 0, $length ) ) && 1 === preg_match( '/^\s+\p{L}/u', substr( $rest, $resume ) );
			if ( ! $possessive ) {
				break;
			}
		}
		return array( 0, $resume );
	}

	private static function word_count( $text ) {
		$words = preg_split( '/\s+/u', trim( (string) $text ), -1, PREG_SPLIT_NO_EMPTY );
		return is_array( $words ) ? count( $words ) : 0;
	}

	/**
	 * The form two texts are compared in: normalised, with no quote marks.
	 * A quote inside a quote changes its marks from one outlet to the next.
	 */
	private static function quote_form( $text ) {
		$text = str_replace( array( '"', "'" ), '', self::normalize_for_match( $text ) );
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	private static function check_first_person( $text, array $item ) {
		$body  = self::normalize_for_match( $text );
		$angle = self::normalize_for_match( (string) ( $item['editor_angle'] ?? '' ) );
		foreach ( self::viewing_claims() as $claim ) {
			$pattern = '/(?<![a-z0-9])' . preg_quote( $claim, '/' ) . '(?![a-z0-9])/u';
			if ( preg_match( $pattern, $body ) && ! preg_match( $pattern, $angle ) ) {
				return self::check( false, 'The body makes a viewing claim the editor did not supply: "' . $claim . '".' );
			}
		}
		return self::check( true, 'No viewing claim without the editor.' );
	}

	private static function check_source_credit( $body, array $item ) {
		$url = self::credit_url( $item );
		if ( '' !== $url && self::body_links_url( $body, $url ) ) {
			return self::check( true, 'The body links the source story.' );
		}
		return self::check( false, 'The body does not link the source story.' );
	}

	private static function image_note( $post_id ) {
		$attachment_id = (int) get_post_thumbnail_id( $post_id );
		if ( $attachment_id <= 0 ) {
			return 'No featured image.';
		}
		$note = get_post_meta( $attachment_id, '_lunara_dispatch_image_rights_verified', true )
			? 'Featured image attached. Reuse rights are verified.'
			: 'Featured image attached. Reuse rights are not verified.';
		// Theme 3.2.165 names the reason its publish guard would send the post back to draft.
		if ( function_exists( 'lunara_featured_image_guard_reason' ) ) {
			$reason = sanitize_text_field( (string) lunara_featured_image_guard_reason( $post_id ) );
			if ( '' !== $reason ) {
				$note .= ' The theme publish guard would block it: ' . $reason;
			}
		}
		return $note;
	}

	/**
	 * The body without its credit paragraph, so the credit never counts as
	 * written copy.
	 */
	private static function strip_source_credit( $body, array $item ) {
		$body = (string) $body;
		$url  = self::credit_url( $item );
		if ( '' === $url ) {
			return $body;
		}
		$pattern = '/(?:<!--\s*wp:paragraph\s*-->\s*)?<p\b[^>]*>\s*' . preg_quote( self::CREDIT_LABEL, '/' ) . '\s*<a\b[^>]*>.*?<\/a>\s*<\/p>(?:\s*<!--\s*\/wp:paragraph\s*-->)?\s*$/is';
		if ( preg_match( $pattern, $body, $match ) && self::body_links_url( $match[0], $url ) ) {
			return rtrim( substr( $body, 0, strlen( $body ) - strlen( $match[0] ) ) );
		}
		return $body;
	}

	private static function visible_text( $html ) {
		$html = preg_replace( '/<!--.*?-->/s', ' ', (string) $html );
		// Tags become spaces, so two paragraphs never fuse into one word.
		$text = html_entity_decode( wp_strip_all_tags( preg_replace( '/<[^>]*>/', ' ', (string) $html ) ), ENT_QUOTES, 'UTF-8' );
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * Lower case, straight quotes, one dash form, single spaces.
	 */
	private static function normalize_for_match( $text ) {
		$text = html_entity_decode( (string) $text, ENT_QUOTES, 'UTF-8' );
		$text = strtr( $text, array(
			"\xE2\x80\x98" => "'",
			"\xE2\x80\x99" => "'",
			"\xE2\x80\x9A" => "'",
			"\xE2\x80\xB2" => "'",
			"\xE2\x80\x9C" => '"',
			"\xE2\x80\x9D" => '"',
			"\xE2\x80\x9E" => '"',
			"\xE2\x80\xB3" => '"',
			"\xC2\xAB"     => '"',
			"\xC2\xBB"     => '"',
			"\xE2\x80\x94" => '-',
			"\xE2\x80\x95" => '-',
			"\xE2\x80\x93" => '-',
			"\xE2\x80\xA6" => '...',
			"\xC2\xA0"     => ' ',
			"\xE2\x80\x89" => ' ',
			"\xE2\x80\x8B" => '',
		) );
		$text = preg_replace( '/-{2,}/', '-', $text );
		$text = preg_replace( '/\s+/u', ' ', (string) $text );
		return trim( function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $text, 'UTF-8' ) : strtolower( (string) $text ) );
	}

	private static function comparable_url( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return '';
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( '' === $host ) {
			return '';
		}
		$path  = rtrim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		return preg_replace( '/^www\./', '', $host ) . $path . ( '' !== $query ? '?' . $query : '' );
	}
}
