<?php
/** Monthly spending limit. */

class AITP_Test_Spend implements AITP_Spend_Limit {
	public $limit;
	public $seen = array();
	public function __construct( $limit ) {
		$this->limit = $limit; // Tokens.
	}
	public function blocked( array $pending = array() ) {
		$n            = ( isset( $pending['input'] ) ? $pending['input'] : 0 ) + ( isset( $pending['output'] ) ? $pending['output'] : 0 );
		$this->seen[] = $n;
		return $n >= $this->limit;
	}
}

test( 'spending limit: what is typed', function () {
	foreach ( array( '20' => '20', ' 20.50 ' => '20.5', 'US$ 20' => '20', '$5' => '5', '12,50' => '12.5', '1,000' => '1000', '1,000.75' => '1000.75', '20美元' => '20', '20 USD' => '20', '.5' => '0.5', '0.001' => '0.01', '0' => '', '' => '', '0.00' => '' ) as $in => $want ) {
		eq( $want, AITP_Spend_Logic::clean_cap( (string) $in ), 'typed: ' . $in );
	}
	foreach ( array( 'abc', '-5', '1e3', '5 to 10', '10%', '1.2.3' ) as $bad ) {
		eq( null, AITP_Spend_Logic::clean_cap( $bad ), 'refused: ' . $bad );
	}
	eq( '', AITP_Spend_Logic::clean_cap( null ) );
	eq( '1000000', AITP_Spend_Logic::clean_cap( '99999999' ), 'capped' );
} );

test( 'spending limit: cost is fixed when it happens; older records use the current price', function () {
	$cheap = array( 1.0, 10.0 );
	$dear  = array( 2.0, 20.0 );
	$row   = AITP_Spend_Logic::add( array(), array( 'input' => 1000000, 'output' => 100000, 'thinking' => 100000, 'requests' => 2 ), $cheap );
	eq( 3.0, $row['usd'], 'thinking billed as output' );
	eq( array( 3.0, true ), AITP_Spend_Logic::row_cost( $row, $dear ), 'a dearer model later does not change it' );
	eq( array( 3.0, true ), AITP_Spend_Logic::row_cost( $row, null ), 'known although the new model has no price' );
	$row = AITP_Spend_Logic::add( $row, array( 'input' => 1000000, 'output' => 0, 'requests' => 1 ), $dear );
	eq( 5.0, $row['usd'] );
	eq( 3, $row['requests'] );
	$row = AITP_Spend_Logic::add( $row, array( 'input' => 500000, 'output' => 0, 'requests' => 1 ), null );
	eq( array( 5.0, false ), AITP_Spend_Logic::row_cost( $row, null ), 'part without a price' );
	eq( array( 6.0, true ), AITP_Spend_Logic::row_cost( $row, $dear ) );
	$old = array( 'input' => 1000000, 'output' => 100000, 'thinking' => 0, 'requests' => 3 ); // Written before 0.7.0.
	eq( array( 2.0, true ), AITP_Spend_Logic::row_cost( $old, $cheap ) );
} );

test( 'spending limit: a month, a day, by language', function () {
	$all = array(
		'2026-11-30' => array( 'fr_FR' => array( 'input' => 9000000, 'output' => 0, 'requests' => 9 ) ),
		'2026-12-01' => array( 'fr_FR' => array( 'input' => 1000000, 'output' => 0, 'requests' => 1 ), 'ja' => array( 'input' => 2000000, 'output' => 0, 'requests' => 5 ) ),
		'2026-12-19' => array( 'fr_FR' => array( 'input' => 500000, 'output' => 0, 'requests' => 1 ), 'broken' => 'x' ),
		'2026-12'    => 'x',
	);
	$p = array( 1.0, 1.0 );
	eq( array( 3.5, true ), AITP_Spend_Logic::sum( $all, '2026-12', $p ) );
	eq( array( 0.5, true ), AITP_Spend_Logic::sum( $all, '2026-12-19', $p ) );
	eq( array( 1.5, true ), AITP_Spend_Logic::sum( $all, '2026-12', $p, 'fr_FR' ) );
	eq( array( 0.0, true ), AITP_Spend_Logic::sum( array(), '2026-12', null ) );
	$l = AITP_Spend_Logic::by_language( $all, '2026-12', $p );
	eq( array( 'ja', 'fr_FR' ), array_keys( $l ), 'most requests first' );
	eq( 1.5, $l['fr_FR']['usd'] );
	eq( 2, $l['fr_FR']['requests'] );
} );

test( 'spending limit: the dearest price stands in for an unknown one; when a month begins', function () {
	eq( array( 3.0, 9.0 ), AITP_Spend_Logic::dearest( array( 'a' => array( 3.0, 1.0 ), 'b' => array( 0.5, 9.0 ) ) ) );
	eq( null, AITP_Spend_Logic::dearest( array() ) );
	eq( '2027-01-01 00:01', gmdate( 'Y-m-d H:i', AITP_Spend_Logic::next_month( gmmktime( 23, 59, 0, 12, 31, 2026 ) ) ) );
	eq( '2026-03-01 00:01', gmdate( 'Y-m-d H:i', AITP_Spend_Logic::next_month( gmmktime( 12, 0, 0, 2, 1, 2026 ) ) ) );
	eq( '2026-02-01 00:01', gmdate( 'Y-m-d H:i', AITP_Spend_Logic::next_month( gmmktime( 12, 0, 0, 1, 31, 2026 ) ) ), 'not the day after a short month' );
} );

test( 'spending limit: the translator sends nothing once it is reached, but still answers from its cache', function () {
	$tr = new AITP_Test_Transport( function ( $r ) {
		return gemini_ok( array_map( 'pseudo', req_items( $r )[0] ) );
	} );
	$cache = new AITP_Memory_Cache();
	$f     = new AITP_Memory_Failures();
	make_translator( $tr, array(), array( 'cache' => $cache ) )->translate( array( 'Alpha frames for men' ), 'en_US', 'fr_FR', later() );
	eq( 1, count( $tr->calls ) );
	$t = make_translator( $tr, array(), array( 'cache' => $cache, 'failures' => $f, 'spend' => new AITP_Test_Spend( 0 ) ) );
	$r = $t->translate( array( 'a' => 'Alpha frames for men' ), 'en_US', 'fr_FR', later() );
	ok( isset( $r['translations']['a'] ), 'made before: still there' );
	$r = $t->translate( array( 'b' => 'Bravo frames for women' ), 'en_US', 'fr_FR', later() );
	eq( 1, count( $tr->calls ), 'no request' );
	eq( 'month_cap', $r['failed']['b'] );
	eq( 'month_cap', $r['stats']['stop_reason'] );
	eq( array(), $f->rows, 'not the text\'s fault: not held back later' );
} );

test( 'spending limit: reached in the middle of a call stops the next round', function () {
	$n  = 0;
	$tr = new AITP_Test_Transport( function ( $r ) use ( &$n ) {
		$n++;
		$src   = req_items( $r )[0];
		$items = array_map( 'pseudo', $src );
		if ( $n === 1 ) {
			$items['t5'] = $src['t5']; // One came back untranslated: it would be asked for again.
		}
		return gemini_ok( $items );
	} );
	$spend = new AITP_Test_Spend( 20 ); // The fake answers report 10 + 10 tokens.
	$usage = new AITP_Memory_Usage();
	$r     = make_translator( $tr, array(), array( 'spend' => $spend, 'usage' => $usage ) )->translate( array( 'Alpha frames for men', 'Bravo frames for women', 'Delta frames with cases', 'Gamma lenses for driving', 'Omega cloth for cleaning' ), 'en_US', 'fr_FR', later() );
	eq( 1, count( $tr->calls ), 'the round after the limit is not sent' );
	eq( array( 0, 20 ), $spend->seen, 'tokens of this call count before they are recorded' );
	eq( 4, count( $r['translations'] ), 'what was paid for is kept' );
	eq( array( 'month_cap' ), array_values( $r['failed'] ) );
	eq( 1, count( $usage->rows ) );
} );

test( 'spending limit: queue, auto repair and AI check know the reason', function () {
	$d = AITP_Queue_Logic::decide( array( 'visits' => 2 ), array( 'http' => 200, 'report' => true, 'stop' => 'month_cap', 'calls' => 1, 'translated' => 0 ), 1000 );
	eq( 'pending', $d['status'] );
	eq( 'month_cap', $d['note'] );
	eq( 2, $d['visits'], 'the page is not at fault' );
	ok( $d['queue_wait'] > 0, 'the whole queue waits' );
	eq( 'month_cap', AITP_Autofix_Logic::visit_stop( 'month_cap' ) );
	$tr = new AITP_Test_Transport( function () {
		return gemini_ok( array( 'c1' => 'match' ) );
	} );
	$p  = new AITP_Provider_Gemini( array( 'api_key' => 'k', 'model' => 'gemini-3.8-flash' ) );
	$si = AITP_Languages::info( 'en_US' );
	$ti = AITP_Languages::info( 'fr_FR' );
	$c  = new AITP_Pair_Checker( $p, $p->default_caps(), array( 'transport' => $tr, 'spend' => new AITP_Test_Spend( 0 ) ) );
	$r  = $c->check( array( '7' => array( 'Frames', 'Montures' ) ), $si, $ti, later() );
	eq( 'month_cap', $r['stop'] );
	eq( 0, count( $tr->calls ) );
	$u = new AITP_Memory_Usage();
	$c = new AITP_Pair_Checker( $p, $p->default_caps(), array( 'transport' => $tr, 'usage' => $u, 'spend' => new AITP_Test_Spend( 1 ) ) );
	$c->check( array( '7' => array( 'Frames', 'Montures' ) ), $si, $ti, later() );
	eq( array( array( 'target' => 'fr_FR', 'input' => 10, 'output' => 10, 'thinking' => 0, 'requests' => 1 ) ), $u->rows, 'the AI check is counted too' );
} );

test( 'spending limit: banners', function () {
	$use = array( 'configured' => true, 'tested_ok' => true, 'engine_selected' => true, 'mt_on' => true, 'checked_at' => 5, 'loopback_ok' => true );
	eq( array( 'month_cap' ), AITP_Home_Logic::banners( array_merge( $use, array( 'month_cap' => true, 'cap_unpriced' => true ) ) ), 'one is enough' );
	eq( array( 'cap_unpriced' ), AITP_Home_Logic::banners( array_merge( $use, array( 'cap_unpriced' => true ) ) ) );
	eq( array( 'mt_off' ), AITP_Home_Logic::banners( array_merge( $use, array( 'mt_on' => false, 'month_cap' => true ) ) ), 'nothing is translated anyway' );
} );

test( 'spending limit: a request without an answer counts as an estimate, for visitors and for the AI check', function () {
	$late = new AITP_Test_Transport( function () {
		return array( 'status' => 0, 'headers' => array(), 'body' => '', 'error' => 'cURL error 28: Operation timed out', 'error_type' => 'timeout', 'duration_ms' => 9000 );
	} );
	$usage = new AITP_Memory_Usage();
	$text  = str_repeat( 'Flexible frames for kids. ', 12 );
	make_translator( $late, array( 'http_timeout' => 30 ), array( 'usage' => $usage ) )->translate( array( $text ), 'en_US', 'fr_FR', microtime( true ) + 9 );
	eq( 1, count( $usage->rows ), 'cut off by the page view\'s own time' );
	ok( $usage->rows[0]['input'] > AITP_Text::estimate_tokens( $text ), 'the instructions count too' );
	ok( $usage->rows[0]['output'] >= AITP_Text::estimate_tokens( $text ) && $usage->rows[0]['output'] < 3 * AITP_Text::estimate_tokens( $text ), 'an answer about as long as the text, not the reserve' );
	$spend = new AITP_Test_Spend( 100 );
	$n     = count( $late->calls );
	make_translator( $late, array( 'http_timeout' => 2 ), array( 'spend' => $spend ) )->translate( array( $text, $text . ' Two' ), 'en_US', 'fr_FR', later() );
	eq( $n + 1, count( $late->calls ), 'the halves are not sent when the lost request alone reached the limit' );
	$p = new AITP_Provider_Gemini( array( 'api_key' => 'k', 'model' => 'gemini-3.8-flash' ) );
	$u = new AITP_Memory_Usage();
	( new AITP_Pair_Checker( $p, $p->default_caps(), array( 'transport' => $late, 'usage' => $u ) ) )->check( array( '7' => array( 'Frames', 'Montures' ) ), AITP_Languages::info( 'en_US' ), AITP_Languages::info( 'fr_FR' ), later() );
	eq( 1, count( $u->rows ) );
	ok( $u->rows[0]['input'] > 100 && $u->rows[0]['output'] === 16 && $u->rows[0]['requests'] === 1 );
} );

test( 'spending limit: only rows nothing was asked for are put back after a reset by hand', function () {
	$b    = array( array( 'kind' => 'dictionary', 'lang' => 'ja', 'row_id' => 1 ), array( 'kind' => 'dictionary', 'lang' => 'ja', 'row_id' => 2 ), array( 'kind' => 'dictionary', 'lang' => 'ja', 'row_id' => 3 ) );
	$cats = array( 'dictionary|ja|1' => 'left', 'dictionary|ja|2' => 'refused', 'dictionary|ja|3' => 'ok' );
	eq( array( 0 ), array_keys( AITP_Audit_Logic::only_bad( $b, $cats, array( 'left' ) ) ) );
	eq( array( 0, 1 ), array_keys( AITP_Audit_Logic::only_bad( $b, $cats ) ), 'as before without a choice' );
} );

class AITP_Test_Ahead_Cache extends AITP_Memory_Cache {
	public $primed = array();
	public function prime( array $keys ) {
		$this->primed[] = count( $keys );
	}
}

test( 'translator: stores that can are asked for all texts of a call at once', function () {
	$tr = new AITP_Test_Transport( function ( $r ) {
		return gemini_ok( array_map( 'pseudo', req_items( $r )[0] ) );
	} );
	$c = new AITP_Test_Ahead_Cache();
	$r = make_translator( $tr, array(), array( 'cache' => $c ) )->translate( array( 'Alpha frames for men', '', 'Bravo frames for women' ), 'en_US', 'fr_FR', later() );
	eq( array( 2 ), $c->primed, 'once, without the empty text' );
	eq( 2, count( $r['translations'] ) );
} );
