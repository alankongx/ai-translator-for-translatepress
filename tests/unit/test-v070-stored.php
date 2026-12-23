<?php
/**
 * 0.7.0, last part: what the check may call "certainly wrong", and what never goes to a model.
 * Every case is a row found on a real site (2026-12), where 5,740 of 9,075 were false alarms.
 */

/** Finding of one stored row: '' (nothing), or "tier:codes". */
function stored( $src, $tgt, $tl = 'fr_FR' ) {
	$f = AITP_Audit_Logic::check_row( new AITP_Validator( okay_rules() ), $src, $tgt, AITP_Languages::info( 'en_US' ), AITP_Languages::info( $tl ) );
	return $f ? AITP_Audit_Logic::tier( $f['severity'], $f['codes'] ) . ':' . implode( ',', $f['codes'] ) : '';
}

/** A post title as TranslatePress keeps it: original escaped, translation with real tags. */
function post_title( $text, $escaped = true ) {
	return $escaped
		? '&lt;trp-post-container data-trp-post-id=&#039;2506&#039;&gt;' . $text . '&lt;/trp-post-container&gt;'
		: '<trp-post-container data-trp-post-id="2506">' . $text . '</trp-post-container>';
}

test( 'stored rows: a translated post title is not a broken one', function () {
	$src = 'What Are the Model Differences in Kids&#8217; Sunglasses Across Age Groups?';
	$good = 'Quelles sont les différences entre les modèles de lunettes de soleil pour enfants selon l’âge ?';
	eq( '', stored( post_title( $src ), post_title( $good, false ) ) );
	eq( '', stored( post_title( 'Kids Sunglasses' ), post_title( 'キッズサングラス', false ), 'ja' ) );
	eq( '', stored( post_title( $src ), post_title( $good ) ), 'both escaped' );
} );

test( 'stored rows: real damage in a post title is still found', function () {
	$src = 'What Are the Model Differences in Kids&#8217; Sunglasses Across Age Groups?';
	has( 'markup_mismatch', explode( ',', substr( stored( post_title( $src ), '<b>Quelles sont les différences entre les modèles de lunettes pour enfants ?</b>' ), 2 ) ), 'other tags' );
	ok( strpos( stored( post_title( $src ), post_title( 'Quoi ?', false ) ), 'a:' ) === 0, 'cut short' );
	ok( strpos( stored( post_title( $src ), post_title( 'What Are the Model Differences in Kids’ Sunglasses Across Age Groups?', false ) ), 'untranslated' ) !== false );
	ok( stored( 'Read <a href="/faq">our FAQ</a> first', 'Lisez d’abord notre FAQ' ) !== '', 'real tags lost' );
} );

test( 'stored rows: a changed product code is certainly wrong, one inside a sentence is for a person', function () {
	eq( 'a:protected_pattern_missing,code_changed', stored( post_title( 'OK-NEW08' ), post_title( 'OK-NUEVO08', false ), 'es_MX' ) );
	ok( strpos( stored( post_title( 'OK-11092' ), post_title( 'حسناً-11092', false ), 'ar' ), 'a:' ) === 0 );
	eq( '', stored( post_title( 'OK-11092' ), post_title( 'OK-11092', false ), 'ar' ) );
	eq( 'b', substr( stored( 'Model OK-11092 is ready to ship', 'Le modèle OK-NOUVEAU est prêt à être expédié 11092' ), 0, 1 ) );
	ok( AITP_Rules::is_code_only( 'OK-11092 / OK-11093' ) );
	ok( ! AITP_Rules::is_code_only( 'OK-11092 Kids' ) );
	ok( ! AITP_Rules::is_code_only( 'Kids Sunglasses' ) );
	ok( ! AITP_Rules::is_code_only( '2026' ) );
	// Words, units and dates with a number: written differently in other languages.
	foreach ( array( 'STEP-1' => 'Étape 1', 'STEP-100' => 'Étape 100', 'NO.1' => 'N° 1', '300PCS' => '300 pièces', '24H' => '24 h', '30-DAY' => '30 jours', '3-IN-1' => '3-en-1', '2-PACK' => 'Lot de 2', '9AM-6PM' => '9h00-18h00', '100ML' => '100 ml', 'DEC2026' => 'Déc. 2026', 'EUR500' => '500 €', 'MOQ-300' => 'Minimum 300', 'SALE2026' => 'Soldes 2026', 'EST2010' => 'Depuis 2010', 'HKD500' => '500 HK$', 'ANTI-UV400' => 'Anti-UV 400', 'EC1935/2004' => 'CE 1935/2004', 'COVID-19' => 'Covid 19', 'EU2016/425' => 'UE 2016/425' ) as $src => $fr ) {
		ok( ! AITP_Rules::is_code_only( $src ), $src );
		ok( strpos( stored( $src, $fr ), 'code_changed' ) === false, $src );
	}
	foreach ( array( 'OK-NEW08', 'OK-BT22189', 'OK-11092', 'A1001', 'X200', 'AB-1001' ) as $src ) {
		ok( AITP_Rules::is_code_only( $src ), $src );
	}
	$t = microtime( true );
	$x = '';
	for ( $i = 1000; $i < 10000; $i++ ) {
		$x .= 'OK-' . $i . 'A ';
	}
	ok( AITP_Rules::is_code_only( $x ) && microtime( true ) - $t < 0.3, 'many codes, still quick' );
	ok( ! AITP_Rules::is_code_only( '<img src="a.jpg" alt="Kids Sunglasses">OK-11092' ), 'a picture text to translate' );
} );

test( 'stored rows: loan words written the German way are not certainly wrong', function () {
	foreach ( array( 'Cadmium screening' => 'Cadmium-Screening', 'Upgrade option' => 'Upgrade-Option', 'Disney logo' => 'Disney-Logo' ) as $s => $t ) {
		eq( '', stored( $s, $t, 'de_DE' ), $s );
	}
	foreach ( array( 'landed cost' => 'Landed Cost', 'Baseball, softball, tennis' => 'Baseball, Softball, Tennis', 'Related products' => 'Related Products', 'Shipping policy' => 'Shipping Policy' ) as $s => $t ) {
		eq( 'b:capitals_only', stored( $s, $t, 'de_DE' ), $s . ': only capitals were added, a person may look' );
	}
	foreach ( array( 'OEM/ODM branding' => 'OEM/ODM-Branding', 'Social media links' => 'Social-Media-Links' ) as $s => $t ) {
		eq( 'b:identical', stored( $s, $t, 'de_DE' ), $s . ': several words, a person may look' );
	}
	eq( '', stored( 'Reversible?', '¿Reversible?', 'es_MX' ) );
	eq( '', stored( 'Certifications?', 'Certifications ?' ) );
	eq( 'a:untranslated', stored( 'Social media links', 'Social media links', 'de_DE' ), 'left as it was' );
	eq( 'a:untranslated', stored( 'Contact our sales team today', 'Contact Our Sales Team Today', 'de_DE' ), 'English with capitals' );
	eq( 'a:untranslated', stored( 'Contact sales team', 'Contact Sales Team', 'ja' ), 'other writing systems: capitals prove nothing' );
} );

test( 'new translations: English with other punctuation is not a translation', function () {
	$v    = new AITP_Validator( okay_rules() );
	$hard = function ( $s, $t, $l ) use ( $v ) {
		return $v->check( $s, $t, AITP_Languages::info( 'en_US' ), AITP_Languages::info( $l ) )['hard'];
	};
	foreach ( array( 'Contact sales team' => 'Contact sales-team', 'Add to cart' => 'Add to-cart', 'High quality frames made in China' => 'High-quality frames made in China', 'Fast delivery, low prices' => 'Fast delivery - low prices', 'Contact sales team today' => 'Contact Sales Team Today' ) as $s => $t ) {
		has( 'untranslated', $hard( $s, $t, 'de_DE' ), $s );
	}
	foreach ( array( 'Kids’ sunglasses wholesale supplier' => "Kids' sunglasses wholesale supplier", 'Children’s frames' => "Children's frames", 'Loading more frames…' => 'Loading more frames...', 'Fast delivery – low prices' => 'Fast delivery - low prices' ) as $s => $t ) {
		has( 'untranslated', $hard( $s, $t, 'fr_FR' ), $s );
		has( 'untranslated', $hard( $s, $t, 'de_DE' ), $s );
	}
	// German spelling of a borrowed term: asked once more, then kept.
	$c = $v->check( 'SKU management', 'SKU-Management', AITP_Languages::info( 'en_US' ), AITP_Languages::info( 'de_DE' ) );
	eq( array(), $c['hard'] );
	has( AITP_Validator::CONFIRM_IDENTICAL, $c['soft'] );
	// A whole answer copied with straight quotes: nothing of it is saved.
	$tr = new AITP_Test_Transport( pseudo_responder( function ( $out, $items ) { return str_replace( array( '’', '…' ), array( "'", '...' ), $items ); } ) );
	$in = array( 'Kids’ sunglasses wholesale supplier', 'Children’s frames in stock', 'Loading more frames…', 'Today’s best sellers', 'Men’s and women’s styles' );
	eq( array(), make_translator( $tr )->translate( $in, 'en_US', 'fr_FR', later() )['translations'] );
} );

test( 'stored rows: words quoted from Chinese or Japanese in the source may stay', function () {
	$s = 'Ask for a 13% VAT invoice (增值税发票) for your sample order. Only a registered factory can issue one.';
	eq( '', stored( $s, 'Demandez une facture avec TVA de 13 % (增值税发票) pour votre commande d’échantillon. Seule une usine enregistrée peut en établir une.' ) );
	ok( strpos( stored( 'Ask for an invoice for your sample order.', 'Demandez une facture (增值税发票) pour votre commande.' ), 'foreign_script' ) !== false, 'not in the source' );
	// The answer in Chinese, or partly: the source has two of these characters, the answer many.
	$s2 = 'Ask your supplier for a VAT invoice (发票) for every sample order you place.';
	foreach ( array( 'fr_FR', 'ar', 'ru_RU' ) as $l ) {
		ok( strpos( stored( $s2, '请向您的供应商索取每个样品订单的增值税发票，以便办理退税手续和海关申报。', $l ), 'source_residue' ) !== false, $l );
	}
	ok( strpos( stored( $s2, 'Demandez à votre fournisseur 每个样品订单的增值税发票 pour chaque commande.' ), 'source_residue' ) !== false, 'half and half' );
	ok( strpos( stored( 'The words 太阳镜 and 眼镜 mean sunglasses and glasses in Chinese.', 'Les mots 太镜阳 et 眼镜 veulent dire lunettes de soleil et lunettes en chinois.' ), 'source_residue' ) !== false, 'not as they are in the source' );
	// Only the quoted words given back: the rest of the text is gone.
	foreach ( array( 'fr_FR', 'ar', 'ru_RU' ) as $l ) {
		eq( 'a:source_residue', stored( 'VAT invoice (增值税发票)', '增值税发票', $l ), $l );
	}
	eq( '', stored( 'VAT invoice (增值税发票)', 'Facture de TVA (增值税发票)' ) );
	$v = new AITP_Validator( okay_rules() );
	has( 'source_residue', $v->check( '儿童太阳镜批发，支持定制', 'Lunettes 儿童太阳镜批发 personnalisées', AITP_Languages::info( 'zh_CN' ), AITP_Languages::info( 'fr_FR' ) )['hard'], 'the source language itself' );
	has( 'source_residue', $v->check( '儿童太阳镜批发，支持定制', 'Lunettes 儿童太阳镜批发 personnalisées', AITP_Languages::info( 'en_US' ), AITP_Languages::info( 'fr_FR' ) )['hard'], 'a Chinese text on an English site' );
} );

test( 'stored rows: tags alone have nothing to translate', function () {
	foreach ( array( '</body>', '</script>', '<?xml version="1.0" encoding="UTF-8"?>', '<!DOCTYPE html>', '&lt;/html&gt;' ) as $s ) {
		eq( '', stored( $s, '' ), $s );
		eq( $s, AITP_Translator::fixed_translation( $s, AITP_Languages::info( 'fr_FR' ) ), $s );
	}
	eq( 'a:empty', stored( '<b>Kids</b>', '' ) );
	eq( 'a:empty', stored( '<img src="a.jpg" alt="Kids sunglasses">', '' ), 'a picture text' );
	ok( AITP_Translator::fixed_translation( '<img src="a.jpg" alt="Kids sunglasses">', AITP_Languages::info( 'fr_FR' ) ) === null );
	eq( null, AITP_Translator::fixed_translation( '< 5 mm', AITP_Languages::info( 'fr_FR' ) ) );
} );

test( 'cut-off tags and bare product codes never go to a model', function () {
	foreach ( array( '<span id="footnote', '<a class="btn" href="/x', '&lt;span id=&quot;footnote' ) as $s ) {
		ok( AITP_Text::is_tag_fragment( $s ), $s );
		eq( '', stored( $s, $s, 'ar' ), $s );
	}
	foreach ( array( '< 5 mm', '<b', '<name', '<span id="x">Hi', '<img alt="Kids sunglasses for', 'a < b = c' ) as $s ) {
		ok( ! AITP_Text::is_tag_fragment( $s ), $s );
	}
	$tr = new AITP_Test_Transport( pseudo_responder() );
	$in = array( 'cut' => '<span id="footnote', 'code' => '<trp-post-container data-trp-post-id=\'8547\'>OK-NEW08</trp-post-container>', 'text' => 'Frames for kids' );
	$r  = make_translator( $tr )->translate( $in, 'en_US', 'ar', later() );
	eq( array( 'cut', 'code', 'text' ), array_keys( $r['translations'] ) );
	eq( $in['cut'], $r['translations']['cut'] );
	eq( $in['code'], $r['translations']['code'] );
	eq( 2, $r['stats']['fixed'] );
	eq( 1, count( $tr->calls ) );
	eq( 15, $r['stats']['sent_bytes'], 'only "Frames for kids" is paid for (a neighbour may be shown as context)' );
} );

test( 'costs of a repair: the instructions sent with every small request count', function () {
	$p = array( 1.5, 7.5 );
	list( $lo, $hi )   = AITP_Home_Logic::estimate_cost( 100000, $p );
	list( $lo2, $hi2 ) = AITP_Home_Logic::estimate_cost( 100000, $p, 1000 );
	ok( abs( ( $lo2 - $lo ) - 1000 * 0.2 * 560 * 1.5 / 1000000 ) < 1e-9 );
	ok( abs( ( $hi2 - $hi ) - 1000 * 0.8 * 560 * 1.5 / 1000000 ) < 1e-9 );
	eq( array( $lo, $hi ), AITP_Home_Logic::estimate_cost( 100000, $p, -3 ) );
	// Hosted test site, 2026-12-21: 24 requests, 77 rows, 13,210 bytes; 17,417 tokens in, 5,525 out.
	list( $a, $b ) = AITP_Home_Logic::estimate_cost( 13210, $p, 77 );
	$real          = ( 17417 * 1.5 + 5525 * 7.5 ) / 1000000;
	ok( $a < $real && $real < $b, "$a < $real < $b" );
} );

test( 'stored rows: post titles in another language, and a finding looked at again', function () {
	$o = post_title( 'Langues disponibles' );
	$t = post_title( 'Langues disponibles', false );
	ok( AITP_Audit_Logic::unchanged( $o, $t ) );
	ok( ! AITP_Audit_Logic::unchanged( $o, post_title( 'Autres langues', false ) ) );
	$f = array( 'severity' => 'error', 'codes' => array( 'untranslated' ), 'details' => array() );
	eq( array( 'identical_native' ), AITP_Audit_Logic::native_identical( $f, $o, $t, false )['codes'] );
	eq( array( 'untranslated' ), AITP_Audit_Logic::native_identical( $f, $o, $t, true )['codes'] );
	eq( '', stored( post_title( 'Izipizi' ), post_title( 'Izipizi', false ) ), 'one name: the words of the wrapper do not count' );
	ok( stored( 'Use the &lt;strong&gt; tag for bold text here', 'Utilisez la balise <strong> pour le texte en gras ici' ) !== '', 'escaped example code became a real tag' );
	// Just before a repair.
	eq( null, AITP_Audit_Logic::again( array( 'markup_mismatch', 'too_short' ), null ), 'a false alarm of an older version' );
	eq( $f, AITP_Audit_Logic::again( array( 'markup_mismatch' ), $f ) );
	$ai = AITP_Audit_Logic::again( array( 'ai_mismatch' ), null );
	eq( 'a', AITP_Audit_Logic::tier( $ai['severity'], $ai['codes'] ), 'what the AI found stays' );
	$near = AITP_Audit_Logic::again( array( 'near_misaligned', 'too_short' ), null );
	eq( 'ref', AITP_Audit_Logic::tier( $near['severity'], $near['codes'] ) );
} );

test( 'out of time after an answer that needs another one: not paid for on every view', function () {
	$now  = 1000.0;
	$fail = new AITP_Memory_Failures();
	$tr   = new AITP_Test_Transport( pseudo_responder( function ( $out, $items ) use ( &$now ) {
		$now += 5; // A slow model: no time left for a second question on this view.
		return $items; // A name, answered as it is: asked once more before it is kept.
	} ) );
	$view = function () use ( &$now, $fail, $tr ) {
		$n = count( $tr->calls );
		$t = make_translator( $tr, array(), array( 'failures' => $fail, 'clock' => function () use ( &$now ) { return $now; } ) );
		$r = $t->translate( array( 'n' => 'Luna Kids Eyewear' ), 'en_US', 'fr_FR', $now + 10 );
		return array( count( $tr->calls ) - $n, isset( $r['failed']['n'] ) ? $r['failed']['n'] : 'saved' );
	};
	eq( array( 1, 'deferred' ), $view() );
	eq( array( 1, 'deferred' ), $view() );
	eq( array( 0, 'held' ), $view(), 'waits now, and leaves the time to the other texts' );
} );
