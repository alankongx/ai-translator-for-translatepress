<?php
/** Log lines for people, and what a download must not hold. */

test( 'log: every event that is written has a topic', function () {
	$seen = array();
	foreach ( array( 'core', 'wp', 'providers' ) as $d ) {
		foreach ( glob( dirname( __DIR__, 2 ) . "/includes/$d/*.php" ) as $f ) {
			preg_match_all( '~log\(\s*(?:\$[^,]{1,60}|\'(?:info|notice|warning|error)\'),\s*\'([a-z_]+)\'~', (string) file_get_contents( $f ), $m );
			$seen = array_merge( $seen, $m[1] );
		}
	}
	$seen = array_values( array_unique( $seen ) );
	ok( count( $seen ) > 35, 'events found in the code: ' . count( $seen ) );
	eq( array(), array_values( array_filter( $seen, function ( $e ) { return AITP_Log_Logic::topic( $e ) === ''; } ) ), 'events without a topic' );
	eq( '', AITP_Log_Logic::topic( 'something_else' ) );
	eq( 'repair', AITP_Log_Logic::topic( 'autofix_batch' ) );
	eq( 'translate', AITP_Log_Logic::topic( 'call' ) );
} );

test( 'log: the summary leaves out what is empty and never cuts a character in half', function () {
	eq( 'n=3 ok=yes list=["a/b","法"]', AITP_Log_Logic::summary( '{"target":"fr_FR","n":3,"ok":true,"none":"","nil":null,"empty":[],"list":["a\/b","\u6cd5"]}' ) );
	eq( '', AITP_Log_Logic::summary( 'not json' ) );
	for ( $max = 8; $max < 16; $max++ ) {
		$s = AITP_Log_Logic::summary( '{"m":"法语译文没有保存"}', $max );
		ok( preg_match( '//u', $s ) === 1 && substr( $s, -3 ) === '…', "cut at $max: $s" );
	}
	eq( 'm=abc', AITP_Log_Logic::summary( '{"m":"abc"}', 400 ) );
} );

test( 'log: keys and signatures never reach a download', function () {
	$s = AITP_Provider::without_secrets( 'url=https://x.example/fr/?aitp_nc=12345678&a=1 {"u":"https:\/\/x.example\/?sig=abcdef&_wpnonce=1a2b3c"} key my-own-secret-key Bearer abc.def', 'my-own-secret-key' );
	foreach ( array( '12345678', 'abcdef', '1a2b3c', 'my-own-secret-key', 'abc.def' ) as $x ) {
		ok( strpos( $s, $x ) === false, "$x is still in: $s" );
	}
	ok( strpos( $s, 'a=1' ) !== false && strpos( $s, 'https://x.example/fr/' ) !== false, 'the rest stays readable' );
} );

test( 'home: private addresses are recognised by their spelling', function () {
	foreach ( array( 'localhost', '127.0.0.1', '10.1.2.3', '192.168.0.5', '172.20.0.1', '[::1]', '169.254.169.254', 'ollama', 'gpu.local', 'ai.internal', 'fd00::1' ) as $h ) {
		ok( AITP_Home_Logic::is_private_host( $h ), $h );
	}
	foreach ( array( '', 'api.openai.com', 'api.deepseek.com', '8.8.8.8', 'localhost.example.com', 'generativelanguage.googleapis.com' ) as $h ) {
		ok( ! AITP_Home_Logic::is_private_host( $h ), $h );
	}
} );
