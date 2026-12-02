<?php
/**
 * A rejected key or an empty account at Gemini or Grok (3.5.0).
 *
 * The Claude and OpenAI clients already name these failures ai_auth_error
 * and ai_billing_error. The Gemini and Grok clients gave every failed answer
 * one code, so a run filed a source packet and spent the story. Each case
 * here sends one provider answer through the real client and asks the health
 * class whether the run must keep the story.
 *
 * Run: php tests/dispatch-provider-refusal-runtime.php
 */

$root = dirname( __DIR__ );
define( 'ABSPATH', $root . DIRECTORY_SEPARATOR );

$provider_answer = array( 'code' => 200, 'body' => array() );
$provider_calls  = array();
$checks          = 0;

function refusal_check( $ok, $message ) {
	global $checks;
	$checks++;
	if ( ! $ok ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

class WP_Error {
	private $code;
	private $message;
	private $data;
	public function __construct( $code = '', $message = '', $data = null ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function get_option( $key, $default = false ) {
	return in_array( $key, array( 'lunara_dispatch_gemini_key', 'lunara_dispatch_grok_key' ), true ) ? 'test-key' : $default;
}
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_safe_remote_post( $url, $args ) {
	global $provider_answer, $provider_calls;
	unset( $args );
	$provider_calls[] = $url;
	return array(
		'response' => array( 'code' => $provider_answer['code'] ),
		'body'     => json_encode( $provider_answer['body'] ),
	);
}
function wp_remote_retrieve_response_code( $response ) { return (int) $response['response']['code']; }
function wp_remote_retrieve_body( $response ) { return (string) $response['body']; }

final class Lunara_Dispatch_Prompts {
	public static function system_prompt() { return 'Write a Journal draft.'; }
	public static function user_directive_prompt() { return 'Use only supplied sources.'; }
	public static function user_directive( $news_data ) { return "NEWS\n" . $news_data; }
}

final class Lunara_Dispatch_Control_Plane_Client {
	public static $provider = 'gemini';
	public static function provider() { return self::$provider; }
	public static function max_tokens() { return 4096; }
	public static function model_for_provider( $provider, $fallback ) { unset( $provider ); return $fallback; }
}

require_once $root . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'class-ai-client.php';
require_once $root . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'class-health.php';

/** Send one provider answer through the client and return the error code. */
function refusal_code_for( $provider, $status, $message ) {
	global $provider_answer;
	Lunara_Dispatch_Control_Plane_Client::$provider = $provider;
	$provider_answer = array( 'code' => $status, 'body' => array( 'error' => array( 'message' => $message ) ) );
	$result = ( new Lunara_Dispatch_AI_Client() )->generate( 'A source item.' );
	return is_wp_error( $result ) ? $result->get_error_code() : 'no_error';
}

// provider, HTTP status, provider message, expected code, must the run keep the story.
$cases = array(
	array( 'grok', 401, 'Incorrect API key provided.', 'ai_auth_error', true ),
	array( 'grok', 403, 'Your team does not have permission to use this model.', 'ai_auth_error', true ),
	array( 'grok', 403, 'Your team has no credits. Purchase credits to use the API.', 'ai_billing_error', true ),
	array( 'grok', 402, 'Payment required.', 'ai_billing_error', true ),
	array( 'grok', 429, 'Your team has used all its credits and reached its monthly spending limit.', 'ai_billing_error', true ),
	array( 'grok', 429, 'Too many requests. Slow down.', 'ai_rate_limit', false ),
	array( 'grok', 500, 'The server had an error.', 'ai_api_error', false ),
	array( 'gemini', 400, 'API key not valid. Please pass a valid API key.', 'ai_auth_error', true ),
	array( 'gemini', 401, 'Request had invalid authentication credentials.', 'ai_auth_error', true ),
	array( 'gemini', 403, 'Permission denied: the caller does not have permission.', 'ai_auth_error', true ),
	array( 'gemini', 403, 'This API method requires billing to be enabled.', 'ai_billing_error', true ),
	array( 'gemini', 400, 'Invalid JSON payload received.', 'gemini_api_error', false ),
	array( 'gemini', 503, 'The model is overloaded. Please try again later.', 'gemini_api_error', false ),
);
foreach ( $cases as $case ) {
	list( $provider, $status, $message, $expected, $keeps_story ) = $case;
	$code = refusal_code_for( $provider, $status, $message );
	refusal_check( $expected === $code, "{$provider} HTTP {$status} \"{$message}\" gave {$code}, expected {$expected}" );
	refusal_check( $keeps_story === Lunara_Dispatch_Health::is_hard_ai_error( $code ), "{$provider} HTTP {$status}: the run would " . ( $keeps_story ? 'file a source packet and spend the story' : 'treat a passing failure as a key or billing failure' ) );
}
refusal_check( count( $cases ) === count( $provider_calls ), 'a case never reached the provider stand-in' );

// A working answer is still a draft.
Lunara_Dispatch_Control_Plane_Client::$provider = 'grok';
$provider_answer = array( 'code' => 200, 'body' => array( 'choices' => array( array( 'message' => array( 'content' => '<h3>A Headline</h3><p>Body.</p>' ) ) ) ) );
refusal_check( '<h3>A Headline</h3><p>Body.</p>' === ( new Lunara_Dispatch_AI_Client() )->generate( 'A source item.' ), 'a working Grok answer was not returned' );
Lunara_Dispatch_Control_Plane_Client::$provider = 'gemini';
$provider_answer = array( 'code' => 200, 'body' => array( 'candidates' => array( array( 'content' => array( 'parts' => array( array( 'text' => '<h3>A Headline</h3><p>Body.</p>' ) ) ) ) ) ) );
refusal_check( '<h3>A Headline</h3><p>Body.</p>' === ( new Lunara_Dispatch_AI_Client() )->generate( 'A source item.' ), 'a working Gemini answer was not returned' );

fwrite( STDOUT, "Dispatch provider refusal runtime passed: {$checks} checks.\n" );
