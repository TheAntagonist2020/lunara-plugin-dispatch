<?php
/**
 * Lunara_Dispatch_AI_Client
 *
 * Provider-agnostic dispatcher. Same Lunara editorial system prompt is
 * sent to whichever provider you select, so the voice stays identical
 * across Claude / ChatGPT / Gemini / Grok — only the brain changes.
 *
 * Supported providers (option key 'lunara_dispatch_provider'):
 *   - 'claude'  → Anthropic Messages API
 *   - 'openai'  → OpenAI Chat Completions (ChatGPT / GPT-4 family)
 *   - 'gemini'  → Google Gemini generateContent
 *   - 'grok'    → xAI Grok (OpenAI-compatible Chat Completions)
 *
 * Each provider has its own stored API key + model so you can switch
 * without re-pasting credentials.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Lunara_Dispatch_AI_Client {

	const MAX_INPUT_CHARS = 18000;
	const MAX_RESPONSE_BYTES = 2097152;
	const OPENAI_DEFAULT_MODEL = 'gpt-5.4-mini';
	const OPENAI_MAX_OUTPUT_TOKENS = 2200;
	const CLAUDE_DEFAULT_MODEL = 'claude-opus-5';
	// Opus 5 thinks before it writes; the effort sets how hard. Drafts run on
	// WP-Cron with nobody waiting, so the voice gets the deeper pass.
	const CLAUDE_EFFORT = 'high';
	const CLAUDE_TIMEOUT = 300;
	const CLAUDE_FALLBACK_BETA = 'server-side-fallback-2026-07-01';

	/** @var array<string,mixed> */
	private $last_usage = array();

    /**
     * Generate the Lunara Journal HTML from a block of news data,
     * using whichever provider is currently selected.
     *
     * @param  string $news_data
     * @param  array  $revision  Optional second pass: 'draft' (the model's own
     *                           HTML) and 'note' (what to fix). Claude sees it
     *                           as a follow-up turn; other providers get the
     *                           draft and note appended to the same request.
     * @return string|WP_Error  HTML on success, WP_Error on failure.
     */
    public function generate($news_data, array $revision = array()) {
        $news_data = $this->limit_text((string) $news_data, self::MAX_INPUT_CHARS);
        $provider = class_exists('Lunara_Dispatch_Control_Plane_Client') ? Lunara_Dispatch_Control_Plane_Client::provider() : sanitize_key(get_option('lunara_dispatch_provider', 'openai'));
        $system   = Lunara_Dispatch_Prompts::system_prompt();
        $user_prompt = Lunara_Dispatch_Prompts::user_directive_prompt();
        $user     = Lunara_Dispatch_Prompts::user_directive($news_data);
        $tokens   = $this->resolve_max_tokens();
        $revision = $this->normalize_revision($revision);
        if (!empty($revision) && 'claude' !== $provider) {
            $user .= "\n\nYOUR DRAFT:\n" . $revision['draft'] . "\n\n" . $revision['note'];
        }

        switch ($provider) {
            case 'openai':
                return $this->call_openai($system, $user, $tokens);
            case 'gemini':
                return $this->call_gemini($system, $user, $tokens);
            case 'grok':
                return $this->call_grok($system, $user, $tokens);
            case 'claude':
            default:
                return $this->call_claude($system, $user_prompt, $news_data, $tokens, $revision);
        }
    }

    private function normalize_revision(array $revision) {
        $draft = isset($revision['draft']) && is_scalar($revision['draft']) ? trim((string) $revision['draft']) : '';
        $note  = isset($revision['note']) && is_scalar($revision['note']) ? trim((string) $revision['note']) : '';
        if ('' === $draft || '' === $note) {
            return array();
        }
        return array(
            'draft' => $this->limit_text($draft, self::MAX_INPUT_CHARS),
            'note'  => $this->limit_text($note, 2000),
        );
    }

    /**
     * Claude 5-family models take adaptive thinking, effort, and server-side
     * fallbacks. An older Claude ID keeps the plain request it has always
     * accepted (adaptive thinking would be a 400 there).
     */
    public static function is_claude_5($model) {
        return 1 === preg_match('/^claude-(?:opus|sonnet|fable|mythos)-5(?:[-.]|$)/', (string) $model);
    }

    private function resolve_max_tokens() {
        $t = class_exists('Lunara_Dispatch_Control_Plane_Client') ? Lunara_Dispatch_Control_Plane_Client::max_tokens() : (int) get_option('lunara_dispatch_max_tokens', 4096);
        if ($t < 1024)  { $t = 1024; }
        if ($t > 16000) { $t = 16000; }
        return $t;
    }

    /* ──────────────────────────── CLAUDE ──────────────────────────── */

    private function call_claude($system, $user_prompt, $news_data, $max_tokens, array $revision = array()) {
        $key = $this->resolve_secret('claude');
        if (empty($key)) {
            return new WP_Error('missing_api_key', 'Anthropic API key is not set.');
        }
        $model = class_exists('Lunara_Dispatch_Control_Plane_Client') ? Lunara_Dispatch_Control_Plane_Client::model_for_provider('claude', self::CLAUDE_DEFAULT_MODEL) : sanitize_text_field(get_option('lunara_dispatch_claude_model', self::CLAUDE_DEFAULT_MODEL));
        $modern = self::is_claude_5($model);
        $this->last_usage = array(
            'provider'          => 'claude',
            'requested_model'   => $model,
            'effective_model'   => $model,
            'max_output_tokens' => (int) $max_tokens,
        );

        $messages = array(array(
            'role'    => 'user',
            'content' => array(
                array(
                    'type'          => 'text',
                    'text'          => $user_prompt,
                    'cache_control' => array('type' => 'ephemeral'),
                ),
                array(
                    'type' => 'text',
                    'text' => "\n" . $news_data,
                ),
            ),
        ));
        if (!empty($revision)) {
            // The model sees its own draft as its previous turn, then the note.
            $messages[] = array('role' => 'assistant', 'content' => $revision['draft']);
            $messages[] = array('role' => 'user', 'content' => $revision['note']);
        }

        $body = array(
            'model'      => $model,
            'max_tokens' => (int) $max_tokens,
            // The system prompt carries Dalton's full exemplars; caching it
            // makes a same-run revision pass cheap.
            'system'     => array(array(
                'type'          => 'text',
                'text'          => $system,
                'cache_control' => array('type' => 'ephemeral'),
            )),
            'messages'   => $messages,
        );
        $headers = array(
            'Content-Type'      => 'application/json',
            'x-api-key'         => $key,
            'anthropic-version' => '2023-06-01',
        );
        if ($modern) {
            $body['thinking']      = array('type' => 'adaptive');
            $body['output_config'] = array('effort' => self::CLAUDE_EFFORT);
            // A policy decline is re-run server-side on Anthropic's recommended model.
            $body['fallbacks']     = 'default';
            $headers['anthropic-beta'] = self::CLAUDE_FALLBACK_BETA;
        }

        $response = wp_safe_remote_post('https://api.anthropic.com/v1/messages', array(
            'timeout' => $modern ? self::CLAUDE_TIMEOUT : 120,
            'redirection' => 0,
            'reject_unsafe_urls' => true,
            'limit_response_size' => self::MAX_RESPONSE_BYTES,
            'headers' => $headers,
            'body' => wp_json_encode($body),
        ));

        if (is_wp_error($response)) { return $response; }

        $status = (int) wp_remote_retrieve_response_code($response);
        $parsed = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($parsed)) {
            return new WP_Error('ai_invalid_response', 'Claude returned an unreadable response.');
        }

        if ($status !== 200) {
            $type = sanitize_key((string) ($parsed['error']['type'] ?? ''));
            $msg  = sanitize_text_field((string) ($parsed['error']['message'] ?? ('HTTP ' . $status)));
            $code = 'claude_api_error';
            if (401 === $status || 403 === $status || 'authentication_error' === $type || 'permission_error' === $type) {
                $code = 'ai_auth_error';
            } elseif (false !== stripos($msg, 'credit balance') || 'billing_error' === $type) {
                $code = 'ai_billing_error';
            } elseif (429 === $status || 'rate_limit_error' === $type) {
                $code = 'ai_rate_limit';
            }
            return new WP_Error($code, 'Claude error: ' . $msg, array('status' => $status, 'type' => $type));
        }

        $usage = !empty($parsed['usage']) && is_array($parsed['usage']) ? $parsed['usage'] : array();
        $uncached    = max(0, (int) ($usage['input_tokens'] ?? 0));
        $cache_write = max(0, (int) ($usage['cache_creation_input_tokens'] ?? 0));
        $cache_read  = max(0, (int) ($usage['cache_read_input_tokens'] ?? 0));
        $output      = max(0, (int) ($usage['output_tokens'] ?? 0));
        $effective   = sanitize_text_field((string) ($parsed['model'] ?? $model));
        $this->last_usage = array_merge($this->last_usage, array(
            'effective_model'     => '' !== $effective ? $effective : $model,
            'input_tokens'        => $uncached + $cache_write + $cache_read,
            'cached_input_tokens' => $cache_read,
            'output_tokens'       => $output,
            'estimated_cost_usd'  => $this->estimate_claude_cost($effective, $uncached, $cache_write, $cache_read, $output),
        ));

        // Check why the turn ended before reading any text: a refusal can
        // arrive with partial or no content, and a draft cut off at the token
        // ceiling is not a draft.
        $stop = (string) ($parsed['stop_reason'] ?? '');
        if ('refusal' === $stop) {
            return new WP_Error('ai_refusal', 'Claude declined to write from these items.');
        }
        if ('max_tokens' === $stop) {
            return new WP_Error('ai_truncated', 'Claude reached the output limit before finishing the entry.');
        }

        // Only text blocks are the entry; thinking and fallback blocks are not.
        $html = '';
        if (!empty($parsed['content']) && is_array($parsed['content'])) {
            foreach ($parsed['content'] as $block) {
                if (($block['type'] ?? '') === 'text') {
                    $html .= $block['text'] ?? '';
                }
            }
        }
        return trim($html) !== '' ? trim($html) : new WP_Error('claude_empty', 'Claude returned no text.');
    }

    /** USD per million tokens: input, cache write, cache read, output. */
    private function estimate_claude_cost($model, $uncached, $cache_write, $cache_read, $output) {
        $rates = array(
            'claude-opus-5' => array(5.00, 6.25, 0.50, 25.00),
        );
        if (!isset($rates[$model])) {
            return null;
        }
        $r = $rates[$model];
        return round((($uncached * $r[0]) + ($cache_write * $r[1]) + ($cache_read * $r[2]) + ($output * $r[3])) / 1000000, 6);
    }

    /* ──────────────────────────── OPENAI ──────────────────────────── */

	private function call_openai($system, $user, $max_tokens) {
		$key = $this->resolve_secret('openai');
		if (empty($key)) {
			return new WP_Error('missing_api_key', 'OpenAI API key is not set.');
		}
		$requested_model = class_exists('Lunara_Dispatch_Control_Plane_Client')
			? Lunara_Dispatch_Control_Plane_Client::model_for_provider('openai', self::OPENAI_DEFAULT_MODEL)
			: sanitize_text_field(get_option('lunara_dispatch_openai_model', self::OPENAI_DEFAULT_MODEL));
		$model = $this->resolve_openai_model($requested_model);
		$max_output_tokens = max(512, min(self::OPENAI_MAX_OUTPUT_TOKENS, (int) $max_tokens));
		$this->last_usage = array(
			'provider'        => 'openai',
			'requested_model' => sanitize_text_field((string) $requested_model),
			'effective_model' => $model,
			'max_output_tokens' => $max_output_tokens,
		);

		$response = wp_safe_remote_post('https://api.openai.com/v1/responses', array(
			'timeout' => 120,
			'redirection' => 0,
			'reject_unsafe_urls' => true,
            'limit_response_size' => self::MAX_RESPONSE_BYTES,
            'headers' => array(
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $key,
			),
			'body' => wp_json_encode(array(
				'model'             => $model,
				'instructions'      => $system,
				'input'             => $user,
				'max_output_tokens' => $max_output_tokens,
				'store'             => false,
				'reasoning'         => array(
					'effort' => 'none',
				),
				'text'              => array(
					'verbosity' => 'medium',
				),
			)),
		));

		return $this->parse_openai_response($response, $model);
	}

	/**
	 * Enforce a small, explicit model allowlist so a stale Control Plane value
	 * cannot silently move Dispatch onto a frontier-priced model.
	 */
	private function resolve_openai_model($requested_model) {
		$requested_model = trim(sanitize_text_field((string) $requested_model));
		$allowed_patterns = array(
			'/^gpt-5\.4-mini(?:-\d{4}-\d{2}-\d{2})?$/',
			'/^gpt-5\.4-nano(?:-\d{4}-\d{2}-\d{2})?$/',
		);

		foreach ($allowed_patterns as $pattern) {
			if (preg_match($pattern, $requested_model)) {
				return $requested_model;
			}
		}

		return self::OPENAI_DEFAULT_MODEL;
	}

	private function parse_openai_response($response, $model) {
		if (is_wp_error($response)) {
			return $response;
		}

		$status = (int) wp_remote_retrieve_response_code($response);
		$parsed = json_decode(wp_remote_retrieve_body($response), true);
		if (!is_array($parsed)) {
			return new WP_Error('ai_invalid_response', 'OpenAI returned an unreadable response.');
		}

		if ($status < 200 || $status >= 300) {
			$type = sanitize_key((string) ($parsed['error']['type'] ?? ''));
			$api_code = sanitize_key((string) ($parsed['error']['code'] ?? ''));
			$message = sanitize_text_field((string) ($parsed['error']['message'] ?? ('HTTP ' . $status)));
			$error_code = 'ai_api_error';
			if (401 === $status || 'invalid_api_key' === $api_code) {
				$error_code = 'ai_auth_error';
			} elseif (
				'insufficient_quota' === $type ||
				in_array($api_code, array('insufficient_quota', 'billing_not_active', 'billing_hard_limit_reached'), true)
			) {
				$error_code = 'ai_billing_error';
			} elseif (429 === $status) {
				$error_code = 'ai_rate_limit';
			}

			return new WP_Error($error_code, 'OpenAI error: ' . $message, array(
				'status' => $status,
				'type'   => $type,
				'code'   => $api_code,
			));
		}

		$text = '';
		if (!empty($parsed['output_text']) && is_scalar($parsed['output_text'])) {
			$text = (string) $parsed['output_text'];
		} elseif (!empty($parsed['output']) && is_array($parsed['output'])) {
			foreach ($parsed['output'] as $item) {
				if (empty($item['content']) || !is_array($item['content'])) {
					continue;
				}
				foreach ($item['content'] as $content) {
					if (in_array(($content['type'] ?? ''), array('output_text', 'text'), true) && isset($content['text'])) {
						$text .= (string) $content['text'];
					}
				}
			}
		}

		$usage = !empty($parsed['usage']) && is_array($parsed['usage']) ? $parsed['usage'] : array();
		$input_tokens = max(0, (int) ($usage['input_tokens'] ?? 0));
		$output_tokens = max(0, (int) ($usage['output_tokens'] ?? 0));
		$cached_tokens = max(0, (int) ($usage['input_tokens_details']['cached_tokens'] ?? 0));
		$this->last_usage = array_merge($this->last_usage, array(
			'input_tokens'        => $input_tokens,
			'cached_input_tokens' => $cached_tokens,
			'output_tokens'       => $output_tokens,
			'estimated_cost_usd'  => $this->estimate_openai_cost($model, $input_tokens, $cached_tokens, $output_tokens),
			'response_id'         => sanitize_text_field((string) ($parsed['id'] ?? '')),
		));

		return trim($text) !== '' ? trim($text) : new WP_Error('ai_empty', 'OpenAI returned no text.');
	}

	private function estimate_openai_cost($model, $input_tokens, $cached_tokens, $output_tokens) {
		$rates = array(
			'gpt-5.4-mini' => array(0.75, 0.075, 4.50),
			'gpt-5.4-nano' => array(0.20, 0.020, 1.25),
		);
		$base_model = preg_replace('/-\d{4}-\d{2}-\d{2}$/', '', (string) $model);
		if (!isset($rates[$base_model])) {
			return null;
		}

		$uncached_tokens = max(0, (int) $input_tokens - (int) $cached_tokens);
		return round((
			($uncached_tokens * $rates[$base_model][0]) +
			($cached_tokens * $rates[$base_model][1]) +
			($output_tokens * $rates[$base_model][2])
		) / 1000000, 6);
	}

	public function get_last_usage() {
		return $this->last_usage;
	}

    /* ───────────────────────────── GROK ───────────────────────────── */

    private function call_grok($system, $user, $max_tokens) {
        $key = $this->resolve_secret('grok');
        if (empty($key)) {
            return new WP_Error('missing_api_key', 'xAI Grok API key is not set.');
        }
        $model = class_exists('Lunara_Dispatch_Control_Plane_Client') ? Lunara_Dispatch_Control_Plane_Client::model_for_provider('grok', 'grok-4') : sanitize_text_field(get_option('lunara_dispatch_grok_model', 'grok-4'));

        $response = wp_safe_remote_post('https://api.x.ai/v1/chat/completions', array(
            'timeout' => 120,
            'redirection' => 0,
            'reject_unsafe_urls' => true,
            'limit_response_size' => self::MAX_RESPONSE_BYTES,
            'headers' => array(
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $key,
            ),
            'body' => wp_json_encode(array(
                'model'       => $model,
                'max_tokens'  => $max_tokens,
                'temperature' => 0.7,
                'messages'    => array(
                    array('role' => 'system', 'content' => $system),
                    array('role' => 'user',   'content' => $user),
                ),
            )),
        ));

        return $this->parse_openai_compatible($response, 'Grok');
    }

    private function parse_openai_compatible($response, $label) {
        if (is_wp_error($response)) { return $response; }
        $status = (int) wp_remote_retrieve_response_code($response);
        $parsed = json_decode(wp_remote_retrieve_body($response), true);
        if ($status !== 200) {
            $msg = is_array($parsed) && isset($parsed['error']['message']) && is_scalar($parsed['error']['message'])
                ? (string) $parsed['error']['message']
                : (is_array($parsed) && isset($parsed['error']) && is_scalar($parsed['error']) ? (string) $parsed['error'] : 'HTTP ' . $status);
            $msg = sanitize_text_field($msg);
            return new WP_Error(self::refusal_code($status, $msg, 'ai_api_error'), $label . ' error: ' . $msg, array('status' => $status));
        }
        $html = $parsed['choices'][0]['message']['content'] ?? '';
        return trim($html) !== '' ? $html : new WP_Error('ai_empty', $label . ' returned no text.');
    }

    /* ──────────────────────────── GEMINI ──────────────────────────── */

    private function call_gemini($system, $user, $max_tokens) {
        $key = $this->resolve_secret('gemini');
        if (empty($key)) {
            return new WP_Error('missing_api_key', 'Google Gemini API key is not set.');
        }
        $model = class_exists('Lunara_Dispatch_Control_Plane_Client') ? Lunara_Dispatch_Control_Plane_Client::model_for_provider('gemini', 'gemini-2.5-pro') : sanitize_text_field(get_option('lunara_dispatch_gemini_model', 'gemini-2.5-pro'));

        $endpoint = 'https://generativelanguage.googleapis.com/v1beta/models/'
            . rawurlencode($model) . ':generateContent';

        $response = wp_safe_remote_post($endpoint, array(
            'timeout' => 120,
            'redirection' => 0,
            'reject_unsafe_urls' => true,
            'limit_response_size' => self::MAX_RESPONSE_BYTES,
            'headers' => array(
                'Content-Type' => 'application/json',
                'x-goog-api-key' => $key,
            ),
            'body' => wp_json_encode(array(
                'systemInstruction' => array(
                    'parts' => array(array('text' => $system)),
                ),
                'contents' => array(array(
                    'role'  => 'user',
                    'parts' => array(array('text' => $user)),
                )),
                'generationConfig' => array(
                    'maxOutputTokens' => $max_tokens,
                    'temperature'     => 0.7,
                ),
            )),
        ));

        if (is_wp_error($response)) { return $response; }
        $status = (int) wp_remote_retrieve_response_code($response);
        $parsed = json_decode(wp_remote_retrieve_body($response), true);
        if ($status !== 200) {
            $msg = is_array($parsed) && isset($parsed['error']['message']) && is_scalar($parsed['error']['message'])
                ? sanitize_text_field((string) $parsed['error']['message'])
                : 'HTTP ' . $status;
            // Google answers a bad key with 400, not 401.
            $key_refused = 400 === $status && false !== stripos($msg, 'API key');
            return new WP_Error($key_refused ? 'ai_auth_error' : self::refusal_code($status, $msg, 'gemini_api_error'), 'Gemini error: ' . $msg, array('status' => $status));
        }
        $html = '';
        if (!empty($parsed['candidates'][0]['content']['parts'])) {
            foreach ($parsed['candidates'][0]['content']['parts'] as $part) {
                if (isset($part['text'])) { $html .= $part['text']; }
            }
        }
        return trim($html) !== '' ? $html : new WP_Error('gemini_empty', 'Gemini returned no text.');
    }

    /**
     * The error code for a provider answer that is not a success. A rejected
     * key and an empty account get the same codes the Claude and OpenAI
     * clients use, so the run files no source packet and keeps the story.
     *
     * @param int    $status   HTTP status.
     * @param string $message  The provider's error message.
     * @param string $fallback Code for every other failure.
     * @return string
     */
    public static function refusal_code($status, $message, $fallback) {
        $status  = (int) $status;
        $billing = 1 === preg_match('/\b(?:credits?|billing|payment|spending limit|insufficient (?:quota|funds|balance))\b/i', (string) $message);
        if (402 === $status || ((403 === $status || 429 === $status) && $billing)) {
            return 'ai_billing_error';
        }
        if (401 === $status || 403 === $status) {
            return 'ai_auth_error';
        }
        if (429 === $status) {
            return 'ai_rate_limit';
        }
        return (string) $fallback;
    }

    public static function secret_is_configured($provider) {
        $client = new self();
        return '' !== $client->resolve_secret($provider);
    }

    private function resolve_secret($provider) {
        $provider = sanitize_key((string) $provider);
        $constants = array(
            'claude' => 'LUNARA_DISPATCH_CLAUDE_API_KEY',
            'openai' => 'LUNARA_DISPATCH_OPENAI_API_KEY',
            'gemini' => 'LUNARA_DISPATCH_GEMINI_API_KEY',
            'grok'   => 'LUNARA_DISPATCH_GROK_API_KEY',
        );
        if (empty($constants[$provider])) {
            return '';
        }

        $constant = $constants[$provider];
        if (defined($constant) && is_scalar(constant($constant))) {
            $value = trim((string) constant($constant));
            if ('' !== $value) {
                return $value;
            }
        }

        $environment = getenv($constant);
        if (is_string($environment) && '' !== trim($environment)) {
            return trim($environment);
        }

        return trim((string) get_option('lunara_dispatch_' . $provider . '_key', ''));
    }

    private function limit_text($text, $max_chars) {
        $max_chars = max(1, (int) $max_chars);
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            return mb_strlen($text) > $max_chars ? mb_substr($text, 0, $max_chars) : $text;
        }
        return strlen($text) > $max_chars ? substr($text, 0, $max_chars) : $text;
    }
}
