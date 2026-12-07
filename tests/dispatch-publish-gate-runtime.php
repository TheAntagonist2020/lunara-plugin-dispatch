<?php
/**
 * The publish gate and the source credit (3.5.0).
 *
 * Dispatch stores a verdict on each draft it files. Journal Foundation 1.6.0
 * does not read it; the release after it does, and decides. This test gives
 * the gate one good draft, then breaks one thing at a time and expects that
 * check, and only that check, to fail.
 *
 * Run: php tests/dispatch-publish-gate-runtime.php
 */

define( 'ABSPATH', dirname( __DIR__ ) . DIRECTORY_SEPARATOR );
define( 'LUNARA_DISPATCH_VERSION', 'fixture' );

$GLOBALS['dispatch_test'] = array( 'now' => strtotime( '2026-12-01T18:00:00+00:00' ), 'checks' => 0 );
require __DIR__ . DIRECTORY_SEPARATOR . 'dispatch-wp-stubs-fixture.php';
require ABSPATH . 'includes' . DIRECTORY_SEPARATOR . 'class-publish-gate.php';

function gate_check( $ok, $message ) {
	$GLOBALS['dispatch_test']['checks']++;
	if ( ! $ok ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

/** Names of the checks a verdict failed. */
function gate_failed( array $verdict ) {
	$failed = array();
	foreach ( $verdict['checks'] as $name => $check ) {
		if ( ! $check['ok'] ) {
			$failed[] = $name;
		}
	}
	return $failed;
}

$source_text = 'Example Trade has learned that the director will shoot the sequel in Lisbon next spring. '
	. '"We wanted a city that had not been filmed to death," the director said. '
	. 'The studio confirmed a budget near forty million dollars and a release in late 2028.';

$item = array(
	'title'               => 'Director Sets Lisbon Shoot for the Sequel',
	'url'                 => 'https://example.com/lisbon-sequel',
	'description'         => 'The sequel shoots in Lisbon next spring.',
	'source_label'        => 'Example Trade',
	'published_at'        => '2026-12-01T09:00:00+00:00',
	'full_context_status' => 'ready',
	'full_context'        => $source_text,
);
$context = array( 'provider' => 'claude', 'model' => 'claude-opus-5' );

// Four paragraphs, about 190 words, one quote that is in the source.
$sentence   = 'The plan is simple enough to say and hard enough to do, which is the reason I care about it at all today. ';
$paragraphs = array(
	'The sequel is going to Lisbon, and for once the location is the news. ' . str_repeat( $sentence, 2 ),
	'The director put it plainly: "We wanted a city that had not been filmed to death," and I believe that. ' . $sentence,
	'Forty million dollars is not a lot of money for a film this size. ' . str_repeat( $sentence, 2 ),
	'A release in late 2028 gives them time to get it right. ' . $sentence . 'Would you rather wait for it?',
);
$written = '<p>' . implode( "</p>\n<p>", $paragraphs ) . '</p>';

// --- The source credit ---------------------------------------------------

$credit = '<p>Source: <a href="https://example.com/lisbon-sequel" rel="noopener noreferrer">Example Trade</a></p>';
gate_check( $credit === Lunara_Dispatch_Publish_Gate::credit_paragraph( $item ), 'the credit is not one paragraph that names and links the publication' );
$body = Lunara_Dispatch_Publish_Gate::append_source_credit( $written, $item );
gate_check( $written . "\n\n" . $credit === $body, 'the credit is not the last paragraph of the body' );
gate_check( $body === Lunara_Dispatch_Publish_Gate::append_source_credit( $body, $item ), 'a body that has the credit got it twice' );

$already_linked = str_replace( 'The director put it plainly', '<a href="http://www.example.com/lisbon-sequel/">Example Trade</a> has the director putting it plainly', $written );
gate_check( $already_linked === Lunara_Dispatch_Publish_Gate::append_source_credit( $already_linked, $item ), 'a body that links the source story got a second credit' );

$block_body = "<!-- wp:paragraph -->\n<p>One.</p>\n<!-- /wp:paragraph -->";
$block_out  = Lunara_Dispatch_Publish_Gate::append_source_credit( $block_body, $item );
gate_check( $block_body . "\n\n<!-- wp:paragraph -->\n" . $credit . "\n<!-- /wp:paragraph -->" === $block_out, 'a block body did not get the credit as a paragraph block' );

$hostile = array_merge( $item, array( 'source_label' => 'Trade <script>alert(1)</script> & "Co"', 'url' => 'https://example.com/a?x=1&y="2"' ) );
$hostile_credit = Lunara_Dispatch_Publish_Gate::credit_paragraph( $hostile );
gate_check( false === strpos( $hostile_credit, '<script' ) && false === strpos( $hostile_credit, 'y="2"' ) && false !== strpos( $hostile_credit, '&amp;' ), 'the credit does not escape the publication name and the URL' );

gate_check( '' === Lunara_Dispatch_Publish_Gate::credit_paragraph( array_merge( $item, array( 'url' => 'http://example.com/lisbon-sequel' ) ) ), 'a source that is not https got a credit link' );
gate_check( $written === Lunara_Dispatch_Publish_Gate::append_source_credit( $written, array_merge( $item, array( 'url' => 'javascript:alert(1)' ) ) ), 'a script URL reached the body' );
$radar = array_merge( $item, array( 'source_label' => 'IFTTT Source Radar — example.com', 'automation_signal_id' => 77, 'url' => 'https://www.example.com/lisbon-sequel' ) );
gate_check( false !== strpos( Lunara_Dispatch_Publish_Gate::credit_paragraph( $radar ), '>example.com</a>' ), 'a Source Radar item is not credited to the outlet a reader knows' );

// --- A good draft passes -------------------------------------------------

$good = Lunara_Dispatch_Publish_Gate::evaluate( array( 'body' => $body, 'item' => $item, 'context' => $context ) );
gate_check( array( 'passed', 'checks', 'checked_at', 'dispatch_version' ) === array_keys( $good ), 'the verdict does not have the four contract keys' );
gate_check( true === $good['passed'] && array() === gate_failed( $good ), 'a good draft did not pass: ' . json_encode( gate_failed( $good ) ) );
gate_check( array( 'model_written', 'source_context', 'source_link', 'source_fresh', 'length', 'voice', 'quotes', 'first_person', 'source_credit', 'image' ) === array_keys( $good['checks'] ), 'the verdict does not list every check' );
foreach ( $good['checks'] as $name => $check ) {
	gate_check( array( 'ok', 'note' ) === array_keys( $check ) && is_bool( $check['ok'] ) && is_string( $check['note'] ) && '' !== $check['note'], "check {$name} is not an ok flag with a note" );
}
gate_check( '2026-12-01T18:00:00+00:00' === $good['checked_at'] && 'fixture' === $good['dispatch_version'], 'the verdict does not carry its GMT time and the Dispatch version' );

/** Evaluate the good draft with one thing changed. */
function gate_with( array $change ) {
	global $body, $item, $context;
	return Lunara_Dispatch_Publish_Gate::evaluate( array(
		'body'    => array_key_exists( 'body', $change ) ? $change['body'] : $body,
		'item'    => array_merge( $item, isset( $change['item'] ) ? $change['item'] : array() ),
		'context' => array_merge( $context, isset( $change['context'] ) ? $change['context'] : array() ),
	) );
}

// --- Each failing check, alone -------------------------------------------

$cases = array(
	'a source packet'                         => array( array( 'context' => array( 'provider' => 'source_packet', 'source_packet_mode' => true ) ), array( 'model_written' ) ),
	'the local composer'                      => array( array( 'context' => array( 'provider' => 'local-composer' ) ), array( 'model_written' ) ),
	'a source story that could not be read'   => array( array( 'item' => array( 'full_context_status' => 'fallback' ) ), array( 'source_context' ) ),
	'a source with no publication time'       => array( array( 'item' => array( 'published_at' => '' ) ), array( 'source_fresh' ) ),
	'a source 37 hours old'                   => array( array( 'item' => array( 'published_at' => '2026-11-30T05:00:00+00:00' ) ), array( 'source_fresh' ) ),
	'a voice revision that left a tell'       => array( array( 'context' => array( 'voice_revision' => array( 'tells_found' => array( 'delves into' ), 'revised' => true, 'tells_remaining' => array( 'delves into' ), 'error_code' => '' ) ) ), array( 'voice' ) ),
	'a quote that is not in the source'       => array( array( 'body' => str_replace( 'We wanted a city that had not been filmed to death', 'We wanted the most beautiful city in all of Europe', $body ) ), array( 'quotes' ) ),
	'a viewing claim'                         => array( array( 'body' => str_replace( 'and I believe that.', 'and I believe that. I watched it twice.', $body ) ), array( 'first_person' ) ),
	'a claim to have been in the room'        => array( array( 'body' => str_replace( 'and I believe that.', 'and at the screening the room agreed.', $body ) ), array( 'first_person' ) ),
	'a body with no link to the source'       => array( array( 'body' => $written ), array( 'source_credit' ) ),
	'a body of two paragraphs'                => array( array( 'body' => '<p>' . $paragraphs[0] . ' ' . $paragraphs[1] . '</p><p>' . $paragraphs[2] . ' ' . $paragraphs[3] . '</p>' . $credit ), array( 'length' ) ),
	'a body of 60 words'                      => array( array( 'body' => '<p>' . $sentence . '</p><p>' . $sentence . '</p><p>' . $sentence . '</p>' . $credit ), array( 'length' ) ),
	'a body of 900 words'                     => array( array( 'body' => str_repeat( '<p>' . str_repeat( $sentence, 10 ) . '</p>', 4 ) . $credit ), array( 'length' ) ),
);
foreach ( $cases as $label => $case ) {
	$verdict = gate_with( $case[0] );
	gate_check( false === $verdict['passed'] && $case[1] === gate_failed( $verdict ), "{$label}: expected " . json_encode( $case[1] ) . ' to fail alone, got ' . json_encode( gate_failed( $verdict ) ) );
}

// A source that is not https has no credit link either, so both checks fail.
$http = gate_with( array( 'item' => array( 'url' => 'http://example.com/lisbon-sequel' ) ) );
gate_check( array( 'source_link', 'source_credit' ) === gate_failed( $http ), 'a source that is not https passed the link check: ' . json_encode( gate_failed( $http ) ) );
// A feed that names no publication is credited to its host, so the name check holds.
$unnamed = gate_with( array( 'item' => array( 'source_label' => '' ) ) );
gate_check( true === $unnamed['checks']['source_link']['ok'], 'a source with no label was not credited to its host' );

// --- The edges of each rule ----------------------------------------------

// The source time: 36 hours passes, one minute more fails.
gate_check( true === gate_with( array( 'item' => array( 'published_at' => '2026-11-30T06:00:00+00:00' ) ) )['passed'], 'a source exactly 36 hours old failed' );
gate_check( false === gate_with( array( 'item' => array( 'published_at' => '2026-11-30T05:59:00+00:00' ) ) )['passed'], 'a source 36 hours and one minute old passed' );
gate_check( 'fresh' === Lunara_Dispatch_Publish_Gate::source_age_state( '2026-12-01 17:00:00', $GLOBALS['dispatch_test']['now'] ), 'a GMT time with no zone was not read as GMT' );
gate_check( 'unknown' === Lunara_Dispatch_Publish_Gate::source_age_state( '2026-12-03T00:00:00+00:00', $GLOBALS['dispatch_test']['now'] ) && 'unknown' === Lunara_Dispatch_Publish_Gate::source_age_state( 'not a date', $GLOBALS['dispatch_test']['now'] ), 'a time in the future or an unreadable time was trusted' );

// Quotes: curly quotes, an em dash and extra spaces do not hide a real quote.
$typeset = str_replace( '"We wanted a city that had not been filmed to death,"', "\xE2\x80\x9CWe  wanted a city that had not been filmed to death,\xE2\x80\x9D", $body );
gate_check( true === gate_with( array( 'body' => $typeset ) )['checks']['quotes']['ok'], 'typeset quote marks and spacing broke a quote that is in the source' );
gate_check( true === gate_with( array( 'item' => array( 'full_context' => str_replace( '"We wanted a city that had not been filmed to death,"', "\xE2\x80\x9CWe wanted a city that had not been filmed to death,\xE2\x80\x9D", $source_text ) ) ) )['checks']['quotes']['ok'], 'typeset quote marks in the source broke the match' );
// A quoted passage of four words is too short to check.
gate_check( true === gate_with( array( 'body' => str_replace( 'and I believe that.', 'and "filmed to death" is right.', $body ) ) )['checks']['quotes']['ok'], 'a quoted passage under five words was checked' );


// Quotes the model made up, in the shapes that slip past a check that pairs
// marks in order. Each replaces the second paragraph, or adds one after it.
$real      = 'We wanted a city that had not been filmed to death';
$invented  = 'This sequel will be the greatest heist film ever made';
$lq        = "\xE2\x80\x9C";
$rq        = "\xE2\x80\x9D";
$ls        = "\xE2\x80\x98";
$rs        = "\xE2\x80\x99";
$second    = '<p>' . $paragraphs[1] . '</p>';
$with_p2   = static function ( $html ) use ( $body, $second ) { return str_replace( $second, $html, $body ); };
$tail      = ' ' . $sentence;
$fabricated = array(
	'single typeset quote marks'                 => $with_p2( "<p>The director said {$ls}{$invented},{$rs} and meant it.{$tail}</p>" ),
	'single straight quote marks'                => $with_p2( "<p>The director said '{$invented},' and meant it.{$tail}</p>" ),
	'single marks around a possessive'           => $with_p2( "<p>The director said {$ls}The actors{$rs} union knows {$invented},{$rs} and meant it.{$tail}</p>" ),
	'a stray inch mark before the quote'         => $with_p2( "<p>The 6'2\" actor told the director \"{$invented}\" on the set.{$tail}</p>" ),
	'a stray inch mark and a quote left open'    => $with_p2( "<p>The 6'2\" actor told the director \"{$invented} and it never closed.{$tail}</p>" ),
	'a typeset quote that runs over a paragraph' => $with_p2( "<p>The director went on: {$lq}It was hard.</p>\n<p>{$lq}{$invented} and nobody can stop us now,{$rq} the director said.{$tail}</p>" ),
	'a straight quote that runs over a paragraph' => $with_p2( "<p>The director went on: \"It was hard.</p>\n<p>\"{$invented} and nobody can stop us now,\" the director said.{$tail}</p>" ),
	'a quote left open at the end of a paragraph' => $with_p2( "<p>The director went on: {$lq}{$invented} and that is all there is to say about it.</p>\n<p>{$tail}</p>" ),
	'a quote carried on with no opening mark'    => $with_p2( "<p>The director went on: {$lq}It was hard.</p>\n<p>{$invented} and nobody can stop us now,{$rq} the director said.{$tail}</p>" ),
	'a block quote with no marks'                => $with_p2( "<p>The director put it this way.{$tail}</p>\n<blockquote><p>{$invented}.</p><cite>The director, to Example Trade</cite></blockquote>" ),
	'an inline quote element'                    => $with_p2( "<p>The director said <q>{$invented}</q> and meant it.{$tail}</p>" ),
	'a real quote, then a made-up one'           => $with_p2( "<p>The director said \"{$real},\" and then, with a straight face and no warning at all, \"{$invented}.\"{$tail}</p>" ),
);
foreach ( $fabricated as $label => $fabricated_body ) {
	$verdict = gate_with( array( 'body' => $fabricated_body ) );
	gate_check( false === $verdict['passed'] && array( 'quotes' ) === gate_failed( $verdict ), "a made-up quote in {$label} was not held by the quote check alone: " . json_encode( gate_failed( $verdict ) ) );
	gate_check( false !== strpos( $verdict['checks']['quotes']['note'], 'This sequel will be' ) || false !== strpos( $verdict['checks']['quotes']['note'], 'The actors' ), "the note for {$label} does not show the passage that is not in the source" );
}

// The same shapes with a quote that is in the source pass. So do apostrophes.
$genuine = array(
	'single typeset quote marks'                 => $with_p2( "<p>The director said {$ls}{$real},{$rs} and meant it.{$tail}</p>" ),
	'single straight quote marks'                => $with_p2( "<p>The director said '{$real},' and meant it.{$tail}</p>" ),
	'a quote that runs over a paragraph'         => $with_p2( "<p>The director went on: {$lq}We wanted a city that had not been filmed.</p>\n<p>{$lq}{$real},{$rq} the director said.{$tail}</p>" ),
	'a block quote'                              => $with_p2( "<p>The director put it this way.{$tail}</p>\n<blockquote><p>{$real}.</p><cite>The director, to Example Trade</cite></blockquote>" ),
	'two real quotes with a long clause between' => $with_p2( "<p>The director said \"{$real},\" and then, with a straight face and no warning at all, \"a city that had not been filmed to death.\"{$tail}</p>" ),
	'apostrophes, possessives and a decade'      => $with_p2( "<p>It's the studios{$rs} money and the actors' time, and the '90s aren't coming back for anybody's sake, so don't wait. The director said \"{$real}.\"{$tail}</p>" ),
	'a short title in single marks'              => $with_p2( "<p>The director of 'The Long Night' said \"{$real},\" and the actors' union agreed with the plan as it stands today.{$tail}</p>" ),
);
foreach ( $genuine as $label => $genuine_body ) {
	$verdict = gate_with( array( 'body' => $genuine_body ) );
	gate_check( true === $verdict['checks']['quotes']['ok'], "a quote that is in the source was held in {$label}: " . $verdict['checks']['quotes']['note'] );
}
// A quote inside a quote changes its marks from one outlet to the next.
$nested_source = str_replace( '"We wanted a city that had not been filmed to death,"', '"We wanted a city \'that had not\' been filmed to death,"', $source_text );
gate_check( true === gate_with( array( 'item' => array( 'full_context' => $nested_source ) ) )['checks']['quotes']['ok'], 'marks inside the source quote broke the match' );
// A body with no quote at all says so.
gate_check( 'The body has no quoted passage of 5 or more words.' === gate_with( array( 'body' => $with_p2( "<p>{$tail}{$tail}</p>" ) ) )['checks']['quotes']['note'], 'a body with no quote does not say so' );

// The editor may supply the viewing claim. Then it is his, and it stands.
$claim_body = str_replace( 'and I believe that.', 'and I believe that. I watched it twice.', $body );
gate_check( true === gate_with( array( 'body' => $claim_body, 'item' => array( 'editor_angle' => 'I watched it twice and the second half is the film.' ) ) )['checks']['first_person']['ok'], 'a viewing claim the editor supplied was refused' );
gate_check( false === gate_with( array( 'body' => $claim_body, 'item' => array( 'editor_angle' => 'Lead with the location.' ) ) )['checks']['first_person']['ok'], 'an editor angle that says nothing about viewing allowed the claim' );
// A word that only contains the phrase is not a claim.
gate_check( true === gate_with( array( 'body' => str_replace( 'and I believe that.', 'and Hawaii saw the same thing.', $body ) ) )['checks']['first_person']['ok'], 'a word that ends in the phrase was read as a viewing claim' );

// A revision that cleared every tell passes the voice check.
gate_check( true === gate_with( array( 'context' => array( 'voice_revision' => array( 'tells_found' => array( 'delves into' ), 'revised' => true, 'tells_remaining' => array(), 'error_code' => '' ) ) ) )['passed'], 'a revision that removed every tell did not pass' );

// --- The image is reported and never fails the gate ----------------------

Lunara_Dispatch_Publish_Gate::store( 700, $good );
$no_image = Lunara_Dispatch_Publish_Gate::note_image( 700 );
gate_check( true === $no_image['passed'] && true === $no_image['checks']['image']['ok'] && 'No featured image.' === $no_image['checks']['image']['note'], 'a draft with no image was failed, or the note does not say so' );

update_post_meta( 700, '_thumbnail_id', 801 );
$unverified = Lunara_Dispatch_Publish_Gate::note_image( 700 );
gate_check( true === $unverified['passed'] && 'Featured image attached. Reuse rights are not verified.' === $unverified['checks']['image']['note'], 'an image with no verified rights is not reported as such' );
update_post_meta( 801, '_lunara_dispatch_image_rights_verified', '1' );
gate_check( 'Featured image attached. Reuse rights are verified.' === Lunara_Dispatch_Publish_Gate::note_image( 700 )['checks']['image']['note'], 'an image with verified rights is not reported as such' );
gate_check( $unverified['checks']['length'] === $good['checks']['length'] && get_post_meta( 700, Lunara_Dispatch_Publish_Gate::META, true )['passed'], 'the image note changed another check or was not stored' );
gate_check( array() === Lunara_Dispatch_Publish_Gate::note_image( 999 ), 'a draft with no verdict got one from the image step' );

// The theme's publish guard (theme 3.2.165) adds its reason to the note. An
// empty reason, which is what it gave above, adds nothing.
function lunara_featured_image_guard_reason( $post_id ) {
	return isset( $GLOBALS['dispatch_test']['guard'][ (int) $post_id ] ) ? $GLOBALS['dispatch_test']['guard'][ (int) $post_id ] : '';
}
$GLOBALS['dispatch_test']['guard'] = array( 700 => 'The image is smaller than 1200 pixels.' );
$guarded = Lunara_Dispatch_Publish_Gate::note_image( 700 );
gate_check( true === $guarded['passed'] && false !== strpos( $guarded['checks']['image']['note'], 'The theme publish guard would block it: The image is smaller than 1200 pixels.' ), 'the theme guard reason is not in the image note, or it failed the gate' );

// --- The short form for the run report -----------------------------------

$held    = gate_with( array( 'item' => array( 'published_at' => '' ) ) );
$summary = Lunara_Dispatch_Publish_Gate::summarize( 701, $held );
gate_check( array( 'post_id' => 701, 'passed' => false, 'failed' => array( 'source_fresh' => 'The source story has no usable publication time.' ), 'image' => 'The featured image is assigned after this check.' ) === $summary, 'the report form of a held verdict is wrong: ' . json_encode( $summary ) );

// A draft that never went through the model path gets a refusal in the same shape.
$refusal = Lunara_Dispatch_Publish_Gate::refusal( 'The local composer wrote this draft. The model did not.' );
gate_check( false === $refusal['passed'] && array( 'model_written' ) === gate_failed( $refusal ) && array( 'passed', 'checks', 'checked_at', 'dispatch_version' ) === array_keys( $refusal ), 'a refusal is not a failing verdict in the contract shape' );

// --- Who reads the verdict -------------------------------------------------

// Journal Foundation 1.6.0 has no reader. A class with the lane's name that
// reads another meta key is not a reader of this verdict either. The modes of
// a real reader are in tests/dispatch-foundation-ownership-runtime.php.
gate_check( 'none' === Lunara_Dispatch_Publish_Gate::foundation_reader(), 'a site with no automatic publication lane has a reader of the verdict' );
if ( ! class_exists( 'Lunara_Journal_Autopublish' ) ) {
	final class Lunara_Journal_Autopublish {
		const META_GATE = '_some_other_verdict';
		public static function mode() { return 'on'; }
	}
}
gate_check( 'none' === Lunara_Dispatch_Publish_Gate::foundation_reader(), 'a lane that reads another meta key counts as a reader of this verdict' );

fwrite( STDOUT, "Dispatch publish gate runtime passed: {$GLOBALS['dispatch_test']['checks']} checks.\n" );
