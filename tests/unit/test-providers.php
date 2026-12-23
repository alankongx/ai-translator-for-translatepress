<?php
test( 'gemini: key in header, never in URL; schema and thinking set', function () {
	$p = new AITP_Provider_Gemini( array( 'api_key' => 'AIzaSECRETKEY1234567890', 'model' => 'gemini-3.5-flash' ) );
	$r = $p->build_request( 'sys', 'user', 4000, $p->default_caps() );
	ok( strpos( $r['url'], 'AIza' ) === false && strpos( $r['url'], 'key=' ) === false, 'url clean' );
	eq( 'AIzaSECRETKEY1234567890', $r['headers']['x-goog-api-key'] );
	$b = json_decode( $r['body'], true );
	eq( 'application/json', $b['generationConfig']['responseMimeType'] );
	ok( isset( $b['generationConfig']['responseSchema'] ) );
	eq( 'low', $b['generationConfig']['thinkingConfig']['thinkingLevel'] );
	eq( 4000, $b['generationConfig']['maxOutputTokens'] );
} );

test( 'gemini: 3.5-flash LOW like the OKAY production engine, default sampling', function () {
	foreach ( array( 'low' => 'low', 'auto' => 'low', 'off' => 'minimal' ) as $mode => $level ) {
		$p = new AITP_Provider_Gemini( array( 'api_key' => 'k123456', 'model' => 'gemini-3.5-flash', 'thinking' => $mode ) );
		$g = json_decode( $p->build_request( 's', 'u', 100, $p->default_caps() )['body'], true )['generationConfig'];
		eq( $level, $g['thinkingConfig']['thinkingLevel'], $mode );
		ok( ! isset( $g['temperature'] ) && ! isset( $g['topP'] ) && ! isset( $g['candidateCount'] ), 'default sampling' );
	}
} );

test( 'gemini: 2.5-flash uses thinking budget 0', function () {
	$p = new AITP_Provider_Gemini( array( 'api_key' => 'k123456', 'model' => 'gemini-2.5-flash', 'thinking' => 'off' ) );
	$b = json_decode( $p->build_request( 's', 'u', 100, $p->default_caps() )['body'], true );
	eq( 0, $b['generationConfig']['thinkingConfig']['thinkingBudget'] );
} );

test( 'gemini: finish reasons and thought parts', function () {
	$p   = new AITP_Provider_Gemini( array( 'api_key' => 'k123456', 'model' => 'gemini-3.5-flash' ) );
	$res = function ( $parts, $finish ) {
		return json_encode( array( 'candidates' => array( array( 'content' => array( 'parts' => $parts ), 'finishReason' => $finish ) ) ) );
	};
	$r = $p->parse_response( 200, array(), $res( array( array( 'text' => 'thinking...', 'thought' => true ), array( 'text' => '{"a":1}' ) ), 'STOP' ) );
	eq( 'stop', $r['finish'] );
	eq( '{"a":1}', $r['text'] );
	eq( 'length', $p->parse_response( 200, array(), $res( array( array( 'text' => '{"tr' ) ), 'MAX_TOKENS' ) )['finish'] );
	eq( 'safety', $p->parse_response( 200, array(), $res( array(), 'SAFETY' ) )['finish'] );
	eq( 'other', $p->parse_response( 200, array(), $res( array( array( 'text' => 'x' ) ), 'MALFORMED_FUNCTION_CALL' ) )['finish'] );
	eq( 'safety', $p->parse_response( 200, array(), json_encode( array( 'promptFeedback' => array( 'blockReason' => 'SAFETY' ) ) ) )['finish'] );
	eq( 'invalid_response', $p->parse_response( 200, array(), 'not json' )['error'] );
} );

test( 'gemini: error classification and retry delay', function () {
	$p   = new AITP_Provider_Gemini( array( 'api_key' => 'AIzaSECRETKEY1234567890', 'model' => 'gemini-3.5-flash' ) );
	$err = function ( $code, $status, $msg, $details = array() ) {
		return json_encode( array( 'error' => array( 'code' => $code, 'status' => $status, 'message' => $msg, 'details' => $details ) ) );
	};
	eq( 'auth', $p->parse_response( 400, array(), $err( 400, 'INVALID_ARGUMENT', 'API key not valid. Please pass a valid API key.' ) )['error'] );
	$r = $p->parse_response( 429, array(), $err( 429, 'RESOURCE_EXHAUSTED', 'Quota exceeded for metric generate_content_requests_per_minute', array( array( '@type' => 'type.googleapis.com/google.rpc.RetryInfo', 'retryDelay' => '37s' ) ) ) );
	eq( 'rate_limit', $r['error'] );
	eq( 37, $r['retry_after'] );
	eq( 'quota_daily', $p->parse_response( 429, array(), $err( 429, 'RESOURCE_EXHAUSTED', 'Quota exceeded for metric generate_requests_per_model_per_day' ) )['error'] );
	eq( 'not_found', $p->parse_response( 404, array(), $err( 404, 'NOT_FOUND', 'models/gemini-9 is not found' ) )['error'] );
	eq( 'server', $p->parse_response( 503, array(), $err( 503, 'UNAVAILABLE', 'The model is overloaded.' ) )['error'] );
	$r = $p->parse_response( 400, array(), $err( 400, 'INVALID_ARGUMENT', 'Invalid JSON payload received. Unknown name "responseSchema" at generation_config' ), $p->default_caps() );
	eq( 'schema', $r['unsupported'] );
	$r = $p->parse_response( 400, array(), $err( 400, 'INVALID_ARGUMENT', 'Thinking level is not supported for this model.' ), $p->default_caps() );
	eq( 'thinking', $r['unsupported'] );
} );

test( 'provider: redaction removes keys everywhere', function () {
	$p = new AITP_Provider_Gemini( array( 'api_key' => 'AIzaSECRETKEY1234567890', 'model' => 'm' ) );
	$s = $p->redact( 'GET https://x/y?key=AIzaSECRETKEY1234567890&alt=json Authorization: Bearer sk-abcdefghijklmnop other AIzaOTHERKEY99999999' );
	ok( strpos( $s, 'SECRET' ) === false && strpos( $s, 'sk-abc' ) === false && strpos( $s, 'OTHERKEY' ) === false, $s );
} );

test( 'openai: request shape, schema, bearer, max tokens', function () {
	$p = new AITP_Provider_OpenAI( array( 'api_key' => 'sk-test-1234567890', 'model' => 'gpt-4.1-mini', 'base_url' => 'https://api.openai.com/v1/' ) );
	$r = $p->build_request( 'sys', 'user', 3000, $p->default_caps() );
	eq( 'https://api.openai.com/v1/chat/completions', $r['url'] );
	eq( 'Bearer sk-test-1234567890', $r['headers']['Authorization'] );
	$b = json_decode( $r['body'], true );
	eq( 'json_schema', $b['response_format']['type'] );
	eq( 3000, $b['max_completion_tokens'] );
	ok( ! isset( $b['reasoning_effort'] ) );
} );

test( 'openai: relay uses max_tokens, reasoning model gets effort', function () {
	$p = new AITP_Provider_OpenAI( array( 'api_key' => 'k123456', 'model' => 'deepseek-chat', 'base_url' => 'https://api.deepseek.com/v1' ) );
	$b = json_decode( $p->build_request( 's', 'u', 100, $p->default_caps() )['body'], true );
	eq( 100, $b['max_tokens'] );
	$p = new AITP_Provider_OpenAI( array( 'api_key' => 'k123456', 'model' => 'gpt-5-mini' ) );
	$b = json_decode( $p->build_request( 's', 'u', 100, $p->default_caps() )['body'], true );
	eq( 'low', $b['reasoning_effort'] );
} );

test( 'openai: finish reasons, refusal, error inside 200', function () {
	$p   = new AITP_Provider_OpenAI( array( 'api_key' => 'k123456', 'model' => 'gpt-4.1-mini' ) );
	$res = function ( $content, $finish, $extra = array() ) {
		return json_encode( array( 'id' => 'r1', 'choices' => array( array( 'message' => array_merge( array( 'content' => $content ), $extra ), 'finish_reason' => $finish ) ) ) );
	};
	eq( 'stop', $p->parse_response( 200, array(), $res( '{}', 'stop' ) )['finish'] );
	eq( 'length', $p->parse_response( 200, array(), $res( '{"tr', 'length' ) )['finish'] );
	eq( 'safety', $p->parse_response( 200, array(), $res( null, 'stop', array( 'refusal' => 'I cannot' ) ) )['finish'] );
	eq( 'safety', $p->parse_response( 200, array(), $res( '', 'content_filter' ) )['finish'] );
	$r = $p->parse_response( 200, array(), json_encode( array( 'error' => array( 'message' => 'Insufficient balance', 'code' => 402 ) ) ) );
	ok( ! $r['ok'] );
	eq( 'billing', $r['error'] );
	eq( 'billing', $p->parse_response( 429, array(), '{"error":{"type":"insufficient_quota","message":"You exceeded your current quota"}}' )['error'] );
	// A24: status 200, the error inside, its code a word.
	eq( 'auth', $p->parse_response( 200, array(), '{"error":{"message":"Incorrect API key provided","type":"invalid_request_error","code":"invalid_api_key"}}' )['error'] );
	eq( 'auth', $p->parse_response( 200, array(), '{"error":{"message":"无效的令牌","type":"new_api_error"}}' )['error'] );
	eq( 'billing', $p->parse_response( 200, array(), '{"error":{"message":"You exceeded your current quota","code":"insufficient_quota"}}' )['error'] );
	eq( 'billing', $p->parse_response( 200, array(), '{"error":"账户余额不足"}' )['error'] );
	eq( 'billing', $p->parse_response( 200, array(), '{"error":{"message":"用户剩余额度不足"}}' )['error'] );
	eq( 'billing', $p->parse_response( 200, array(), '{"error":{"message":"该令牌额度已用尽"}}' )['error'] );
	eq( 'billing', $p->parse_response( 200, array(), '{"error":{"message":"user quota is not enough"}}' )['error'] );
	eq( 'billing', $p->parse_response( 200, array(), '{"error":{"message":"insufficient_user_quota 预扣费额度失败, 用户剩余额度: $0.01"}}' )['error'] );
	// The same words for an allowance that comes back by itself are a limit, not an unpaid bill.
	eq( 'quota_daily', $p->parse_response( 200, array(), '{"error":{"message":"每日免费额度已用完，请明天再试"}}' )['error'] );
	eq( 'quota_daily', $p->parse_response( 200, array(), '{"error":{"message":"daily quota is not enough, resets tomorrow"}}' )['error'] );
	eq( 'rate_limit', $p->parse_response( 200, array(), '{"error":{"message":"每分钟额度不足，请稍后重试"}}' )['error'] );
	eq( 'auth', $p->parse_response( 200, array(), '{"error":{"message":"该令牌已过期"}}' )['error'] );
	ok( $p->parse_response( 200, array(), '{"error":{"message":"invalid tokens count: max 4096"}}' )['error'] !== 'auth' );
	ok( $p->parse_response( 200, array(), '{"error":{"message":"invalid token at position 5"}}' )['error'] !== 'auth' );
	ok( $p->parse_response( 200, array(), '{"error":{"message":"Invalid token: unexpected end of input"}}' )['error'] !== 'auth' );
	eq( 'auth', $p->parse_response( 200, array(), '{"error":{"message":"invalid token (request id: 2026)"}}' )['error'] );
	ok( ! in_array( $p->parse_response( 200, array(), '{"error":{"message":"authentication service overloaded, try again later"}}' )['error'], array( 'auth', 'billing' ), true ), 'their servers, not this key' );
	eq( 'billing', $p->parse_response( 200, array(), '{"error":{"message":"insufficient_user_quota: please recharge, contact us today"}}' )['error'] );
	eq( 'billing', $p->parse_response( 200, array(), '{"error":{"message":"额度不足，请稍后充值再试"}}' )['error'] );
	eq( 'billing', AITP_Provider::classify_error( 403, '用户额度不足 insufficient_user_quota' ) );
	eq( 'billing', AITP_Provider::classify_error( 403, 'token quota is not enough, pre_consume_token_quota_failed' ) );
	eq( 'rate_limit', AITP_Provider::classify_error( 403, 'Rate Limit Exceeded' ), 'a limit answered with 403: the key is fine' );
	eq( 'quota_daily', AITP_Provider::classify_error( 403, '该模型今日免费额度不足，请明天再试' ) );
	eq( 'auth', AITP_Provider::classify_error( 403, '403 Forbidden load balancer' ), '"balancer" is not a balance' );
	eq( 'auth', AITP_Provider::classify_error( 403, 'Country, region, or territory not supported' ) );
	eq( 'billing', AITP_Provider::classify_error( 429, 'Your prepayment credits are depleted. Please go to AI Studio to manage your project and billing.' ) );
	eq( 'billing', AITP_Provider::classify_error( 429, 'Your project has exceeded its monthly spending cap.' ) );
	eq( 'billing', AITP_Provider::classify_error( 429, '该令牌额度已用尽' ) );
	eq( 'quota_daily', AITP_Provider::classify_error( 429, '每日免费额度已用完，请明天再试' ) );
	eq( 'billing', $p->parse_response( 200, array(), '{"error":{"message":"You have run out of credits"}}' )['error'] );
	ok( $p->parse_response( 200, array(), '{"error":{"message":"JSON decode error: invalid token"}}' )['error'] !== 'auth' );
	ok( $p->parse_response( 200, array(), '{"error":{"message":"upstream authentication failed, please try again later"}}' )['error'] !== 'auth' );
	eq( 'rate_limit', $p->parse_response( 200, array(), '{"error":{"message":"Rate limit reached for requests","code":"rate_limit_exceeded"}}' )['error'] );
	eq( 'not_found', $p->parse_response( 200, array(), '{"error":{"message":"The model `gpt-9` does not exist","code":"model_not_found"}}' )['error'] );
	eq( 'server', $p->parse_response( 200, array(), '{"error":{"message":"upstream error","code":"internal_error"}}' )['error'] );
	eq( 'server', $p->parse_response( 200, array(), '{"error":{"message":"当前分组无可用渠道","code":"model_not_found"}}' )['error'], 'a short outage of a relay' );
	eq( 'server', $p->parse_response( 200, array(), '{"error":{"message":"something","code":0}}' )['error'] );
	eq( 'rate_limit', $p->parse_response( 429, array( 'retry-after' => '20' ), '{"error":{"message":"Rate limit reached"}}' )['error'] );
	eq( 20, $p->parse_response( 429, array( 'retry-after' => '20' ), '{"error":{"message":"Rate limit reached"}}' )['retry_after'] );
} );

test( 'openai: unsupported features detected and downgraded', function () {
	$p    = new AITP_Provider_OpenAI( array( 'api_key' => 'k123456', 'model' => 'some-model', 'base_url' => 'https://relay.example.com/v1' ) );
	$caps = $p->default_caps();
	$r    = $p->parse_response( 400, array(), '{"error":{"message":"response_format type json_schema is not supported"}}', $caps );
	eq( 'schema', $r['unsupported'] );
	$caps = $p->downgrade( $caps, 'schema' );
	ok( ! $caps['schema'] && $caps['json'] );
	$caps = $p->downgrade( $caps, 'json' );
	ok( ! $caps['json'] );
	eq( null, $p->downgrade( $caps, 'json' ) );
	$b = json_decode( $p->build_request( 's', 'u', 10, $caps )['body'], true );
	ok( ! isset( $b['response_format'] ) );
} );
