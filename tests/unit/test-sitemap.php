<?php
/**
 * Multilingual sitemap sync: pure rules. The first block is the unit suite of the
 * stand-alone plugin (1.1.0), check for check, so both behave the same on the same tables.
 */
function sm_rejected( $fn, $reason = '' ) {
	try {
		$fn();
	} catch ( AITP_Sitemap_Error $e ) {
		return $reason === '' || $e->reason === $reason;
	}
	return false;
}

/** The fixture of the stand-alone suite: an Italian original and one Chinese translation. */
function sm_fixture() {
	$origin  = 'https://origin.test/it/articolo/';
	$loc     = 'https://b.test/zh/文/?a=1&b=3';
	$loc_xml = htmlspecialchars( $loc, ENT_XML1 );
	$links   = '<xhtml:link rel="alternate" hreflang="it" href="' . $origin . '"/><xhtml:link href="' . $loc_xml . '" hreflang="zh-CN" rel="alternate"/>';
	$xml     = '<url><loc>' . $origin . '</loc>' . $links . '</url><url><loc>' . $loc_xml . '</loc>' . $links . '<image:image><image:loc>https://i.test/a</image:loc></image:image></url>';
	$t       = AITP_Sitemap_Logic::epoch( '2025-09-10T23:00:00Z' );
	return array(
		'origin'   => $origin,
		'loc'      => $loc,
		'xml'      => $xml,
		'settings' => array( 'default-language' => 'it_IT', 'publish-languages' => array( 'it_IT', 'zh_CN' ) ),
		'id'       => AITP_Sitemap_Logic::id( AITP_Sitemap_Logic::url( $loc ), 'zh-cn', $origin ),
		't'        => $t,
	);
}

function sm_csv_rows( $f ) {
	$file = fopen( 'php://memory', 'w+' );
	fwrite( $file, "\xEF\xBB\xBF" . implode( ',', AITP_Sitemap_Logic::COLUMNS ) . "\r\n" );
	fputcsv( $file, array( $f['loc'], 'zh_CN', AITP_Sitemap_Logic::iso( $f['t'] ), hash( 'sha256', 'a' ), hash( 'sha256', 'b' ), 'sample-1', 'YES' ), ',', '"', '' );
	rewind( $file );
	$rows = AITP_Sitemap_Logic::csv( $file );
	fclose( $file );
	return $rows;
}

test( 'sitemap: addresses are normalised (host, percent-encoding, UTF-8)', function () {
	$L = 'AITP_Sitemap_Logic';
	eq( $L::url( 'https://site.example/a/雪/~' ), $L::url( 'HTTPS://SITE.Example:443/a/%e9%9b%aa/%7E' ) );
	ok( $L::url( 'https://x.test/a%2fb' ) !== $L::url( 'https://x.test/a/b' ), 'reserved slash not decoded' );
	ok( $L::url( 'https://x.test/a' ) !== $L::url( 'https://x.test/a/' ), 'trailing slash retained' );
	foreach ( array( 'javascript:alert(1)', 'https://foo@site.test/', 'https://site.test/a#x', 'http://a.test/%zz' ) as $bad ) {
		eq( '', $L::url( $bad ), $bad );
	}
} );

test( 'sitemap: dates are strict about the calendar and the time zone', function () {
	$L = 'AITP_Sitemap_Logic';
	eq( $L::epoch( '2024-02-29T00:00:00Z' ), $L::epoch( '2024-02-29T01:00:00+01:00' ) );
	eq( 0, $L::epoch( '2024-02-31T00:00:00Z' ) );
	eq( '2024-02-29', $L::format_stamp( $L::epoch( '2024-02-29' ), true ), 'valid leap day' );
} );

test( 'sitemap: fingerprint ignores format and punctuation', function () {
	eq( AITP_Sitemap_Logic::fingerprint( 'Good&nbsp;lens.' ), AITP_Sitemap_Logic::fingerprint( 'Good <b>lens</b>!' ) );
	eq( '', AITP_Sitemap_Logic::fingerprint( ' ... ' ) );
} );

test( 'sitemap: a date is inserted when missing, every other byte stays', function () {
	$f = sm_fixture();
	list( $changed, $routes ) = AITP_Sitemap_Logic::fragment( $f['xml'], $f['settings'], array( $f['id'] => $f['t'] ), $f['t'] );
	ok( $changed !== $f['xml'] );
	eq( $f['xml'], str_replace( '<lastmod>' . AITP_Sitemap_Logic::iso( $f['t'] ) . '</lastmod>', '', $changed ) );
	eq( 1, count( $routes ) );
	eq( 'zh-cn', $routes[ $f['id'] ]['lang'] );
	eq( $f['origin'], $routes[ $f['id'] ]['source'] );
} );

test( 'sitemap: a record from the future is ignored', function () {
	$f = sm_fixture();
	eq( $f['xml'], AITP_Sitemap_Logic::fragment( $f['xml'], $f['settings'], array( $f['id'] => $f['t'] ), $f['t'] - 1 )[0] );
	eq( $f['xml'], AITP_Sitemap_Logic::fragment( $f['xml'], $f['settings'], array( $f['id'] => '2025-09-11' ), $f['t'] )[0], 'future day' );
} );

test( 'sitemap: unclear languages leave the XML alone', function () {
	$f      = sm_fixture();
	$events = array( $f['id'] => $f['t'] );
	$short  = str_replace( 'zh-CN', 'zh', $f['xml'] );
	eq( $short, AITP_Sitemap_Logic::fragment( $short, array( 'default-language' => 'it_IT', 'publish-languages' => array( 'it_IT', 'zh_CN', 'zh_TW' ) ), $events, $f['t'] )[0], 'ambiguous regional locale' );
	eq( $f['xml'], AITP_Sitemap_Logic::fragment( $f['xml'], array( 'default-language' => 'zh_CN', 'publish-languages' => array( 'it_IT', 'zh_CN' ) ), $events, $f['t'] )[0], 'mismatched default' );
	eq( $f['xml'], AITP_Sitemap_Logic::fragment( $f['xml'], array(), $events, $f['t'] )[0], 'missing settings' );
} );

test( 'sitemap: malformed or ambiguous XML is returned untouched, no routes', function () {
	$f      = sm_fixture();
	$xml    = $f['xml'];
	$events = array( $f['id'] => $f['t'] );
	$bad    = array(
		substr( $xml, 0, -3 ),
		'<!DOCTYPE a>' . $xml,
		'<!-- bad -->' . $xml,
		$xml . $xml,
		str_replace( '<image:image>', '<lastmod>2025-02-29</lastmod><image:image>', $xml ),
		str_replace( '<image:image>', '<loc>https://evil.test/</loc><image:image>', $xml ),
	);
	foreach ( $bad as $i => $b ) {
		eq( array( $b, array() ), AITP_Sitemap_Logic::fragment( $b, $f['settings'], $events, $f['t'] ), 'case ' . ( $i + 1 ) );
	}
} );

/** A group as the SEO Pack writes it (after Yoast SEO): original, two translations, an image each. */
function sm_seo_pack_group( $q = "'" ) {
	$urls = array( 'en' => 'https://s.test/a/', 'fr' => 'https://s.test/fr/a/', 'de-DE' => 'https://s.test/de/a/' );
	$alt  = '';
	foreach ( $urls as $lang => $u ) {
		$alt .= "<xhtml:link rel={$q}alternate{$q} hreflang={$q}{$lang}{$q} href={$q}{$u}{$q} />\n";
	}
	$alt .= "<xhtml:link rel={$q}alternate{$q} hreflang={$q}x-default{$q} href={$q}https://s.test/a/{$q} />\n";
	$xml  = "\t<url>\n\t\t<loc>https://s.test/a/</loc>\n\t\t<lastmod>2025-01-02T03:04:05+00:00</lastmod>\n\t\t<image:image>\n\t\t\t<image:loc>https://s.test/i.jpg</image:loc>\n\t\t</image:image>\n" . $alt . '</url>';
	foreach ( array( 'fr', 'de-DE' ) as $lang ) {
		$xml .= "\n<url>\n<loc>" . $urls[ $lang ] . "</loc>\n<lastmod>2025-01-02T03:04:05+00:00</lastmod>\n<image:image><image:loc>https://s.test/i.jpg</image:loc></image:image>\n" . $alt . "</url>\n";
	}
	return $xml . "\n";
}

/** [quick reading, DOM reading] of a group, without the quick reading's own numbers. */
function sm_both_readings( $xml ) {
	$out = array();
	foreach ( array( 'scan', 'read' ) as $name ) {
		$m = new ReflectionMethod( 'AITP_Sitemap_Logic', $name );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		$r = $m->invoke( null, $xml );
		$out[] = $r === null ? null : array_map(
			function ( $b ) {
				return array_slice( $b, 0, 3 );
			},
			$r
		);
	}
	return $out;
}

test( 'sitemap: the quick reading gives exactly what the DOM gives, or leaves it to the DOM', function () {
	$g  = sm_seo_pack_group();
	$fr = 'https://s.test/fr/a/';
	// Shapes the quick reading takes: it must agree with the DOM.
	$quick = array(
		'seo pack'           => $g,
		'double quotes'      => sm_seo_pack_group( '"' ),
		'crlf'               => str_replace( "\n", "\r\n", $g ),
		'named references'   => str_replace( $fr, 'https://s.test/fr/a/?x=1&amp;y=&apos;2&apos;', $g ),
		'link without rel'   => str_replace( "rel='alternate' hreflang='fr'", "hreflang='fr'", $g ),
		'other rel'          => str_replace( "rel='alternate' hreflang='fr'", "rel='nofollow' hreflang='fr'", $g ),
		'no lastmod'         => preg_replace( '~\s*<lastmod>[^<]*</lastmod>~', '', $g ),
		'bare link'          => str_replace( "<xhtml:link rel='alternate' hreflang='x-default'", "<xhtml:link />\n<xhtml:link rel='alternate' hreflang='x-default'", $g ),
		'trailing space'     => $g . "  \n\t",
	);
	foreach ( $quick as $name => $xml ) {
		list( $scan, $dom ) = sm_both_readings( $xml );
		ok( $scan !== null, $name . ': read quickly' );
		eq( $dom, $scan, $name . ': same as the DOM' );
	}
	// Anything else goes to the DOM (whatever it decides, the quick reading must not decide).
	$other = array(
		'numeric reference'  => str_replace( $fr, 'https://s.test/fr/a/?x=1&#038;y=2', $g ),
		'attribute twice'    => str_replace( "rel='alternate' hreflang='fr'", "rel='alternate' rel='alternate' hreflang='fr'", $g ),
		'lastmod after image' => preg_replace( '~(<lastmod>[^<]*</lastmod>)(\s*)(<image:image>.*?</image:image>)~s', '$3$2$1', $g, 1 ),
		'link before image'  => sm_fixture()['xml'],
		'other element'      => str_replace( "</loc>\n<lastmod>", "</loc>\n<news:news><news:title>t</news:title></news:news>\n<lastmod>", $g ),
		'text inside url'    => str_replace( "<url>\n<loc>", "<url>\nnote<loc>", $g ),
		'text between'       => $g . 'x',
		'two loc'            => str_replace( "</loc>\n<lastmod>", "</loc>\n<loc>https://s.test/b/</loc>\n<lastmod>", $g ),
		'not closed'         => substr( $g, 0, strrpos( $g, '</url>' ) ),
		'url with a space'   => str_replace( "\n<url>\n", "\n<url >\n", $g ),
		'cdata'              => str_replace( '<loc>' . $fr, '<loc><![CDATA[' . $fr . ']]>', $g ),
		'bad utf-8'          => str_replace( $fr, 'https://s.test/fr/a/' . "\xC3", $g ),
		'xml forbids U+FFFE' => str_replace( $fr, 'https://s.test/fr/a/' . "\xEF\xBF\xBE", $g ),
		'control character'  => str_replace( "href='" . $fr, "href='" . $fr . "\x01", $g ),
		'end of cdata'       => str_replace( '<loc>' . $fr, '<loc>' . $fr . ']]>', $g ),
		'> in an attribute'  => str_replace( "hreflang='fr'", "hreflang='fr>'", $g ),
	);
	foreach ( $other as $name => $xml ) {
		list( $scan ) = sm_both_readings( $xml );
		ok( $scan === null, $name . ': left to the DOM' );
	}
} );

test( 'sitemap: a SEO Pack group is dated like any other, and malformed ones stay untouched', function () {
	$g        = sm_seo_pack_group();
	$settings = array( 'default-language' => 'en_US', 'publish-languages' => array( 'en_US', 'fr_FR', 'de_DE' ) );
	$fr       = AITP_Sitemap_Logic::id( 'https://s.test/fr/a/', 'fr-fr', 'https://s.test/a/' );
	$de       = AITP_Sitemap_Logic::id( 'https://s.test/de/a/', 'de-de', 'https://s.test/a/' );
	$now      = AITP_Sitemap_Logic::epoch( '2026-12-19T00:00:00Z' );
	list( $xml, $routes ) = AITP_Sitemap_Logic::fragment( $g, $settings, array( $fr => '2026-12-01' ), $now );
	eq( array( $fr, $de ), array_keys( $routes ), 'both translations found, the original is not one' );
	eq( str_replace( "<loc>https://s.test/fr/a/</loc>\n<lastmod>2025-01-02T03:04:05+00:00", "<loc>https://s.test/fr/a/</loc>\n<lastmod>2026-12-01", $g ), $xml, 'only the French date moved' );
	$bad = array(
		$g . $g,
		str_replace( "<lastmod>2025-01-02T03:04:05+00:00</lastmod>\n<image", "<lastmod>2025-02-30T03:04:05+00:00</lastmod>\n<image", $g ),
		'<!DOCTYPE a>' . $g,
		'<!-- x -->' . $g,
		'<?xml version="1.0"?>' . $g,
		substr( $g, 0, -9 ),
	);
	foreach ( $bad as $i => $b ) {
		eq( array( $b, array() ), AITP_Sitemap_Logic::fragment( $b, $settings, array( $fr => '2026-12-01' ), $now ), 'bad ' . ( $i + 1 ) );
	}
} );

test( 'sitemap: signature moves with the output, not with the clock', function () {
	$f      = sm_fixture();
	$events = array( $f['id'] => $f['t'] );
	$routes = AITP_Sitemap_Logic::fragment( $f['xml'], $f['settings'], $events, $f['t'] )[1];
	eq( '', AITP_Sitemap_Logic::signature( $routes, array(), $f['t'] ) );
	eq( AITP_Sitemap_Logic::signature( $routes, $events, $f['t'] ), AITP_Sitemap_Logic::signature( $routes, $events, $f['t'] + 100 ) );
	eq( '', AITP_Sitemap_Logic::signature( array( $f['id'] => array( 'base' => $f['t'] ) ), $events, $f['t'] ), 'no effective change' );
	ok( AITP_Sitemap_Logic::signature( $routes, array( $f['id'] => '2025-09-10' ), $f['t'] ) !== AITP_Sitemap_Logic::signature( $routes, array( $f['id'] => AITP_Sitemap_Logic::epoch( '2025-09-10' ) ), $f['t'] ), 'precision is part of the signature' );
} );

test( 'sitemap: CSV with a UTF-8 BOM, size guard, wrong header', function () {
	$f    = sm_fixture();
	$rows = sm_csv_rows( $f );
	eq( 1, count( AITP_Sitemap_Logic::rows( $rows, $f['t'] ) ) );
	ok( sm_rejected( function () use ( $rows, $f ) {
		AITP_Sitemap_Logic::rows( array_fill( 0, 1001, $rows[0] ), $f['t'] );
	}, 'batch_size' ) );
	$file = fopen( 'php://memory', 'w+' );
	fwrite( $file, 'not-a-header' );
	rewind( $file );
	ok( sm_rejected( function () use ( $file ) {
		AITP_Sitemap_Logic::csv( $file );
	}, 'csv_header' ) );
	fclose( $file );
} );

test( 'sitemap: a UTC day is accepted, anything looser is refused', function () {
	$f    = sm_fixture();
	$rows = sm_csv_rows( $f );
	$rows[0]['effective_at'] = '2025-09-10';
	$parsed                  = AITP_Sitemap_Logic::rows( $rows, $f['t'] );
	eq( 1, reset( $parsed )['day_only'] );
	foreach ( array( '2025-09-11', '2025-02-29', '2025-09-31', '2025-9-1', '09/10/2025', '2025-09-10Z', '2025-09-10T00:00:00', '2025-09-10T23:00:01Z', '0000-00-00', '' ) as $bad ) {
		$test                    = $rows;
		$test[0]['effective_at'] = $bad;
		ok( sm_rejected( function () use ( $test, $f ) {
			AITP_Sitemap_Logic::rows( $test, $f['t'] );
		}, 'row_time' ), 'reject ' . $bad );
	}
} );

test( 'sitemap: a day is written without a time, and never over a sitemap date of that day', function () {
	$f   = sm_fixture();
	$day = '2025-09-10';
	$out = AITP_Sitemap_Logic::fragment( $f['xml'], $f['settings'], array( $f['id'] => $day ), $f['t'] )[0];
	ok( $out !== $f['xml'] );
	eq( $f['xml'], str_replace( '<lastmod>' . $day . '</lastmod>', '', $out ) );
	foreach ( array( '2025-09-10', '2025-09-10T00:00:00Z', '2025-09-10T21:00:01Z', '2025-09-11T00:00:00Z', '2025-09-09T20:00:00-05:00' ) as $upstream ) {
		$with = str_replace( '<image:image>', '<lastmod>' . $upstream . '</lastmod><image:image>', $f['xml'] );
		eq( $with, AITP_Sitemap_Logic::fragment( $with, $f['settings'], array( $f['id'] => $day ), $f['t'] )[0], 'upstream ' . $upstream );
	}
} );

/* ---- Added with the merge. ---- */

test( 'sitemap: an existing older date is replaced in place', function () {
	$f    = sm_fixture();
	$with = str_replace( '<image:image>', '<lastmod>2025-01-02T03:04:05+00:00</lastmod><image:image>', $f['xml'] );
	// lastmod must follow <loc> directly to be replaced; here it does not, so nothing changes.
	eq( $with, AITP_Sitemap_Logic::fragment( $with, $f['settings'], array( $f['id'] => $f['t'] ), $f['t'] )[0] );
	$loc_xml = htmlspecialchars( $f['loc'], ENT_XML1 );
	$direct  = str_replace( '<loc>' . $loc_xml . '</loc>', '<loc>' . $loc_xml . '</loc><lastmod>2025-01-02T03:04:05+00:00</lastmod>', $f['xml'] );
	$out     = AITP_Sitemap_Logic::fragment( $direct, $f['settings'], array( $f['id'] => $f['t'] ), $f['t'] )[0];
	eq( str_replace( '2025-01-02T03:04:05+00:00', AITP_Sitemap_Logic::iso( $f['t'] ), $direct ), $out );
	eq( strlen( $direct ) - strlen( '2025-01-02T03:04:05+00:00' ) + 20, strlen( $out ) );
} );

test( 'sitemap: rows are refused with the line and the reason', function () {
	$f    = sm_fixture();
	$good = sm_csv_rows( $f )[0];
	$bad  = array(
		'row_url'      => array( 'url' => 'ftp://x.test/' ),
		'row_evidence' => array( 'verified' => 'yes' ),
		'row_hash'     => array( 'before_sha256' => hash( 'sha256', '' ) ),
		'row_same'     => array( 'after_sha256' => $good['before_sha256'] ),
		'row_field'    => array( 'evidence' => null ),
	);
	foreach ( $bad as $reason => $change ) {
		try {
			AITP_Sitemap_Logic::rows( array( $good, array_merge( $good, array( 'url' => 'https://b.test/zh/other/' ), $change ) ), $f['t'] );
			ok( false, $reason . ' accepted' );
		} catch ( AITP_Sitemap_Error $e ) {
			eq( $reason, $e->reason );
			eq( 3, $e->row_line, $reason );
		}
	}
	ok( sm_rejected( function () use ( $good, $f ) {
		AITP_Sitemap_Logic::rows( array( $good, $good ), $f['t'] );
	}, 'row_duplicate' ) );
} );

test( 'sitemap: text given as before / after becomes fingerprints only', function () {
	$row = AITP_Sitemap_Logic::from_text( array( 'url' => 'https://b.test/zh/', 'language' => 'zh_CN', 'effective_at' => '2025-09-10', 'evidence' => 'r-1', 'verified' => 'YES', 'before_text' => 'Old <b>text</b>', 'after_text' => 'New text', 'extra' => 'x' ) );
	eq( AITP_Sitemap_Logic::COLUMNS, array_values( array_intersect( AITP_Sitemap_Logic::COLUMNS, array_keys( $row ) ) ) );
	eq( 7, count( $row ) );
	eq( AITP_Sitemap_Logic::fingerprint( 'Old text' ), $row['before_sha256'] );
} );

test( 'sitemap: what may follow the current record of an address', function () {
	$day  = 86400 * 20000;
	$row  = function ( $stamp, $day_only, $hash ) {
		return array( 'line' => 2, 'stamp' => $stamp, 'day_only' => $day_only, 'after_sha256' => $hash );
	};
	$last = function ( $stamp, $day_only, $hash ) {
		return array( 'stamp' => (string) $stamp, 'day_only' => (string) $day_only, 'body_hash' => $hash );
	};
	$L    = 'AITP_Sitemap_Logic';
	eq( 'add', $L::follow( null, $row( $day, 0, 'a' ) ) );
	eq( 'repeat', $L::follow( $last( $day, 0, 'a' ), $row( $day + 5, 0, 'a' ) ), 'same text again' );
	eq( 'add', $L::follow( $last( $day, 1, 'a' ), $row( $day + 3600, 0, 'a' ) ), 'same day, same text: the exact time refines the day' );
	eq( 'older', $L::follow( $last( $day + 86400 * 3, 0, 'a' ), $row( $day, 0, 'b' ) ) );
	eq( 'add', $L::follow( $last( $day, 0, 'a' ), $row( $day + 60, 0, 'b' ) ), 'two exact times on one day' );
	ok( sm_rejected( function () use ( $L, $last, $row, $day ) {
		$L::follow( $last( $day, 1, 'a' ), $row( $day + 60, 0, 'b' ) );
	}, 'same_day' ), 'different text on a day known only as a day' );
	ok( sm_rejected( function () use ( $L, $last, $row, $day ) {
		$L::follow( $last( $day + 60, 0, 'a' ), $row( $day + 60, 0, 'b' ) );
	}, 'same_time' ) );
} );

test( 'sitemap: index date is the later of Yoast and the last change by records', function () {
	$L = 'AITP_Sitemap_Logic';
	$t = $L::epoch( '2025-09-10T23:00:00Z' );
	eq( '2025-09-10T23:00:00Z', $L::index_date( '2025-09-01 10:00:00', $t, $t + 10 ) );
	eq( null, $L::index_date( '2025-09-11 10:00:00', $t, $t + 86400 * 2 ), 'Yoast is newer' );
	eq( '2025-09-10T23:00:00Z', $L::index_date( '', $t, $t ), 'no date from Yoast' );
	eq( null, $L::index_date( 'garbage', $t, $t + 10 ) );
	eq( null, $L::index_date( '2025-09-01 10:00:00', $t, $t - 1 ), 'never a time in the future' );
	eq( null, $L::index_date( '2025-09-01 10:00:00', 0, $t ) );
} );

test( 'sitemap: who handles the sitemap', function () {
	$d    = function ( array $f ) {
		return AITP_Sitemap_Logic::decide( $f + array( 'off' => false, 'standalone' => false, 'missing' => array(), 'schema' => '', 'install_error' => '' ) );
	};
	eq( 'install', $d( array() ), 'everything there, no tables yet' );
	eq( 'ready', $d( array( 'schema' => '2' ) ) );
	eq( 'upgrade', $d( array( 'schema' => '1' ) ), 'tables of the stand-alone plugin 1.0.x' );
	eq( 'newer', $d( array( 'schema' => '3' ) ), 'tables of a version this code does not know' );
	eq( 'failed', $d( array( 'install_error' => 'need_innodb' ) ) );
	eq( 'ready', $d( array( 'schema' => '2', 'install_error' => 'need_innodb' ) ), 'tables came from elsewhere meanwhile' );
	eq( 'missing', $d( array( 'schema' => '2', 'missing' => array( 'yoast' ) ) ) );
	eq( 'standalone', $d( array( 'schema' => '2', 'standalone' => true ) ), 'the stand-alone plugin is active: never both' );
	eq( 'standalone', $d( array( 'standalone' => true, 'missing' => array( 'yoast' ) ) ) );
	eq( 'off', $d( array( 'schema' => '2', 'off' => true, 'standalone' => true ) ) );
} );

test( 'sitemap: the files of the index, own host only', function () {
	$xml = '<?xml version="1.0"?><sitemapindex><sitemap><loc>https://example.com/page-sitemap.xml</loc><lastmod>2026-01-01</lastmod></sitemap>'
		. '<sitemap><loc> https://example.com/post-sitemap2.xml </loc></sitemap>'
		. '<sitemap><loc>https://example.com/page-sitemap.xml</loc></sitemap>'
		. '<sitemap><loc>https://evil.example/page-sitemap.xml</loc></sitemap>'
		. '<sitemap><loc>https://example.com:8443/page-sitemap.xml</loc></sitemap>'
		. '<sitemap><loc>https://example.com/x.xml?u=https://evil.example/</loc></sitemap>'
		. '<sitemap><loc>https://user@example.com/a-sitemap.xml</loc></sitemap>'
		. '<sitemap><loc>ftp://example.com/a-sitemap.xml</loc></sitemap>'
		. '<sitemap><loc>https://example.com/wp-admin/</loc></sitemap></sitemapindex>';
	eq( array( 'https://example.com/page-sitemap.xml', 'https://example.com/post-sitemap2.xml' ), AITP_Sitemap_Logic::index_files( $xml, 'https://example.com/sitemap_index.xml' ) );
	eq( array(), AITP_Sitemap_Logic::index_files( '<html>login</html>', 'https://example.com/sitemap_index.xml' ) );
	eq( array( 'http://localhost:8088/page-sitemap.xml' ), AITP_Sitemap_Logic::index_files( '<sitemap><loc>http://localhost:8088/page-sitemap.xml</loc></sitemap><sitemap><loc>http://localhost/page-sitemap.xml</loc></sitemap>', 'http://localhost:8088/sitemap_index.xml' ) );
} );

test( 'sitemap feed: which rows of a repair count', function () {
	ok( AITP_Sitemap_Feed_Logic::counts( 'dictionary', 'ok' ) );
	foreach ( array( 'wrong', 'english', 'refused', 'left', 'duplicate', 'manual', 'gone' ) as $cat ) {
		ok( ! AITP_Sitemap_Feed_Logic::counts( 'dictionary', $cat ), $cat );
	}
	ok( ! AITP_Sitemap_Feed_Logic::counts( 'gettext', 'ok' ), 'interface strings show on every page' );
	eq(
		array( 'https://e.com/fr/a/' ),
		AITP_Sitemap_Feed_Logic::own_pages(
			array(
				'k1' => array( 'url' => 'https://e.com/fr/a/', 'lang' => 'fr_FR', 'from' => 'meta' ),
				'k2' => array( 'url' => 'https://e.com/fr/b/', 'lang' => 'fr_FR', 'from' => 'map' ),
				'k3' => array( 'url' => '', 'lang' => 'fr_FR', 'from' => 'meta' ),
			)
		),
		'only the pages TranslatePress links the row to'
	);
	eq( 'aitp-batch-12', AITP_Sitemap_Feed_Logic::evidence( 12 ) );
	eq( 12, AITP_Sitemap_Feed_Logic::batch_of( 'aitp-batch-12' ) );
	eq( 0, AITP_Sitemap_Feed_Logic::batch_of( 'review-2026-12' ) );
} );

test( 'sitemap feed: one record per page and language', function () {
	$t   = 1797700000;
	$out = AITP_Sitemap_Feed_Logic::records(
		array(
			array( 'lang' => 'fr_FR', 'row_id' => 9, 'old' => 'Vieux texte B', 'new' => 'Nouveau texte B', 'pages' => array( 'https://e.com/fr/a/' ) ),
			array( 'lang' => 'fr_FR', 'row_id' => 3, 'old' => 'Vieux texte A', 'new' => 'Nouveau texte A', 'pages' => array( 'https://e.com/fr/a/', 'https://e.com/fr/b/' ) ),
			array( 'lang' => 'de_DE', 'row_id' => 3, 'old' => 'Alt', 'new' => 'Neu', 'pages' => array( 'https://e.com/de/a/' ) ),
			array( 'lang' => 'fr_FR', 'row_id' => 5, 'old' => 'Bonjour , le monde', 'new' => 'Bonjour, le monde !', 'pages' => array( 'https://e.com/fr/c/' ) ),
			array( 'lang' => 'fr_FR', 'row_id' => 6, 'old' => '…', 'new' => 'Texte', 'pages' => array( 'https://e.com/fr/d/' ) ),
			array( 'lang' => 'fr_FR', 'row_id' => 7, 'old' => 'x', 'new' => 'y', 'pages' => array() ),
		),
		'aitp-batch-4',
		$t
	);
	eq( 3, count( $out['rows'] ) );
	eq( array( 'https://e.com/de/a/', 'https://e.com/fr/a/', 'https://e.com/fr/b/' ), array_column( $out['rows'], 'url' ) );
	$a = $out['rows'][1];
	eq( 'fr_FR', $a['language'] );
	eq( gmdate( 'Y-m-d\TH:i:s\Z', $t ), $a['effective_at'] );
	eq( 'aitp-batch-4', $a['evidence'] );
	eq( 'YES', $a['verified'] );
	eq( AITP_Sitemap_Logic::fingerprint( "Vieux texte A\nVieux texte B" ), $a['before_sha256'], 'rows joined in the order of their ids' );
	eq( AITP_Sitemap_Logic::fingerprint( "Nouveau texte A\nNouveau texte B" ), $a['after_sha256'] );
	eq( 2, $out['meta'][1]['rows'] );
	eq( array( 'same_text', 'empty_text' ), array_column( $out['skipped'], 'reason' ), 'punctuation alone is no change; no text before is no record' );
	// The rows are accepted by the records as they are.
	$checked = AITP_Sitemap_Logic::rows( $out['rows'], $t + 10 );
	eq( 3, count( $checked ) );
	eq( 0, reset( $checked )['day_only'] );
} );

test( 'sitemap feed: pages of a hand-started repair all visited again', function () {
	$urls = array( array( 'url' => 'https://e.com/fr/a/', 'lang' => 'fr_FR' ), array( 'url' => 'https://e.com/de/a/', 'lang' => 'de_DE' ) );
	$q    = array(
		array( 'url' => 'https://e.com/fr/a/', 'lang' => 'fr_FR', 'status' => 'done', 'last_visit_at' => 200 ),
		array( 'url' => 'https://e.com/de/a/', 'lang' => 'de_DE', 'status' => 'failed', 'last_visit_at' => 150 ),
	);
	ok( AITP_Sitemap_Feed_Logic::visited( $urls, $q, 100 ) );
	ok( ! AITP_Sitemap_Feed_Logic::visited( $urls, $q, 180 ), 'one visit is from before the batch' );
	$q[1]['status'] = 'pending';
	ok( ! AITP_Sitemap_Feed_Logic::visited( $urls, $q, 100 ), 'one page still waits' );
	ok( ! AITP_Sitemap_Feed_Logic::visited( $urls, array( $q[0] ), 100 ), 'one page is not in the queue' );
	ok( ! AITP_Sitemap_Feed_Logic::visited( array(), $q, 100 ), 'a batch without known pages is not checked by itself' );
} );
