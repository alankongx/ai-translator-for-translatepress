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

test( 'stored rows: a title inside the same escaped wrapper is compared without it', function () {
	$src = 'How to Develop Exclusive Kids Sunglasses for Your Own Brand?';
	eq( '', stored( post_title( $src ), post_title( '自社ブランド専用の子供用サングラスを開発する方法は？' ), 'ja' ), 'ja' );
	eq( '', stored( post_title( $src ), post_title( 'كيف تطوّر نظارات شمسية حصرية للأطفال لعلامتك التجارية؟' ), 'ar' ), 'ar' );
	// Real damage inside it is still found.
	ok( strpos( stored( post_title( $src ), post_title( $src ), 'ja' ), 'untranslated' ) !== false, 'left in English' );
	ok( strpos( stored( post_title( 'How we develop exclusive kids sunglasses for your own brand' ), post_title( '自社 develop exclusive kids sunglasses for your own brand の方法' ), 'ja' ), 'english_residue' ) !== false, 'half English' );
	eq( 'a:protected_pattern_missing,code_changed', stored( post_title( 'OK-NEW08' ), post_title( 'OK-NUEVO08' ), 'es_MX' ), 'product code' );
	// A wrapper for another post, or a broken one, is not "the same".
	$other = str_replace( '2506', '2507', post_title( '自社ブランド専用の子供用サングラスを開発する方法は？' ) );
	ok( stored( post_title( $src ), $other, 'ja' ) !== '', 'another post' );
	ok( stored( post_title( $src ), str_replace( '&lt;/trp-post-container&gt;', '', post_title( '自社ブランド専用の子供用サングラスを開発する方法は？' ) ), 'ja' ) !== '', 'not closed' );
} );

test( 'stored rows: a Greek letter alone is a symbol, Greek words are not', function () {
	eq( '', stored( 'Delta E measurement', '色差（ΔE）の測定', 'ja' ) );
	eq( '', stored( 'TR90; beta-titanium optional', 'TR90。βチタンも選択可', 'ja' ) );
	eq( '', stored( 'Set a Delta E tolerance.', 'Définissez une tolérance ΔE.' ) );
	ok( strpos( stored( 'Lenses for children', 'Φακοί για παιδιά', 'ja' ), 'foreign_script' ) !== false );
	ok( strpos( stored( 'Hold and grip tips', 'イヤー आढळ / グリップチップ', 'ja' ), 'foreign_script' ) !== false );
	eq( '', stored( 'Delta E measurement', 'Μέτρηση ΔE', 'el' ) );
} );

test( 'stored rows: a changed product code is certainly wrong, one inside a sentence is for a person', function () {
	eq( 'a:protected_pattern_missing,code_changed', stored( post_title( 'OK-NEW08' ), post_title( 'OK-NUEVO08', false ), 'es_MX' ) );
	ok( strpos( stored( post_title( 'OK-11092' ), post_title( 'حسناً-11092', false ), 'ar' ), 'a:' ) === 0 );
	eq( '', stored( post_title( 'OK-11092' ), post_title( 'OK-11092', false ), 'ar' ) );
	// Inside other text too (real site: "OK-NEW18 - image 1" as "OK-NOUVEAU18 - image 1").
	eq( 'a', substr( stored( 'Model OK-11092 is ready to ship', 'Le modèle OK-NOUVEAU est prêt à être expédié 11092' ), 0, 1 ) );
	eq( 'a:protected_pattern_missing,code_changed', stored( 'OK-NEW18 - image 1', 'OK-NOUVEAU18 - image 1' ) );
	eq( '', stored( 'OK-NEW18 - image 1', 'OK-NEW18 - image 1' ), 'a code and one word, left as they are' );
	eq( '', stored( 'OK-11092 - Okay Eyewear', 'OK-11092 - Okay Eyewear', 'de_DE' ), 'a code and a name' );
	// A material name is not a product code: a person looks.
	eq( 'b', substr( stored( 'Frames made of TR90 for children', 'Montures en TR 90 pour les enfants' ), 0, 1 ) );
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


/* --- 2026-12-23: damage older engines left on a real site (530,000 rows, six languages) --- */

/** Short JSON for messages. */
function wp_json( $v ) {
	return (string) json_encode( $v, JSON_UNESCAPED_UNICODE );
}

/** quick_fix() of one stored row: the repaired text and its kinds, or null. */
function quick( $src, $tgt, $tl = 'de_DE' ) {
	$q = AITP_Audit_Logic::quick_fix( new AITP_Validator( okay_rules() ), $src, $tgt, AITP_Languages::info( 'en_US' ), AITP_Languages::info( $tl ) );
	return $q ? $q['translated'] . ' [' . implode( '+', $q['kinds'] ) . ']' : null;
}

test( 'rule repair: the number cut off at the start is put back', function () {
	$src = '4. Official eCFR source for 21 CFR 801.410, detailing the mandatory drop ball test for impact resistance.';
	$tgt = 'Offizielle eCFR-Quelle für 21 CFR 801.410, die den obligatorischen Kugelfalltest für die Schlagfestigkeit beschreibt.';
	eq( 'a:number_mismatch,lead_lost', stored( $src, $tgt, 'de_DE' ) );
	eq( '4. ' . $tgt . ' [lead_lost]', quick( $src, $tgt ) );
	eq( '', stored( $src, '4. ' . $tgt, 'de_DE' ), 'repaired: nothing left to find' );
	eq( '1) Erster Schritt der Prüfung [lead_lost]', quick( '1) First step of the inspection', 'Erster Schritt der Prüfung' ) );
	// Decimals and thousands lost the same way.
	eq( '0.4 مم [lead_lost]', quick( '0.4 mm', '4 مم', 'ar' ) );
	eq( '1.5–2.0 mm Wandstärke [lead_lost]', quick( '1.5–2.0 mm wall thickness', '5–2.0 mm Wandstärke' ) );
	eq( '16.8 kg por caja [lead_lost]', quick( '16.8 kg per carton', '8 kg por caja', 'es_MX' ) );
	eq( '1.000+ uds por color [lead_lost]', quick( '1,000+ pcs per color', '000+ uds por color', 'es_MX' ) );
	// Arabic-Indic digits and tags in front.
	eq( '<strong>2. Schritt</strong> [lead_lost]', quick( '<strong>2. Step</strong>', '<strong>Schritt</strong>' ) );
} );

test( 'rule repair: nothing is put back when the number is there, moved, or written another way', function () {
	eq( null, quick( '4. Background on the standard', '4. Hintergrund zur Norm' ) );
	eq( null, quick( '4. Background on the standard', '٤. خلفية عن المعيار', 'ar' ), 'Arabic-Indic digits' );
	eq( null, quick( '2. Check the lens', 'Schritt 2: Linse prüfen' ), 'moved: no number is missing' );
	eq( null, quick( '4. Background on the standard', '④ 規格の背景', 'ja' ), 'numbered another way' );
	eq( null, quick( '0.4 mm', '0,4 mm' ), 'decimal comma' );
	eq( null, quick( '0.4 mm', 'vier Zehntel Millimeter' ), 'does not open with what came after the point' );
	eq( null, quick( 'Background on the standard', 'Hintergrund zur Norm' ) );
	eq( null, quick( '{"@context":"https://schema.org","position":"4. x"}', '{"@context":"https://schema.org","position":"x"}' ), 'structured data is never touched' );
	// Putting it back must not make anything else worse (here the text would open "4. 4.").
	eq( null, quick( '4. Four steps', '4 étapes', 'fr_FR' ) );
} );

test( 'rule repair: a number the translation wrote its own way is not put back', function () {
	// The translation numbers in words: the number was translated, not cut off.
	eq( null, quick( '1. Material Selection', '一、材料选择', 'zh_CN' ) );
	eq( null, quick( '3. Quality Control', '第三步：质量控制', 'zh_CN' ) );
	eq( null, quick( '1. Choose the right frame', 'أولاً: اختر الإطار المناسب', 'ar' ) );
	eq( null, quick( '1. Quality', 'أولًا: الجودة', 'ar' ), 'the mark before the alif' );
	eq( null, quick( '2) Check the frame', 'दूसरा, फ्रेम जांचें', 'hi_IN' ) );
	eq( null, quick( '2) Check the frame', 'ประการที่สอง ตรวจสอบกรอบ', 'th' ) );
	eq( null, quick( '1. Check the frame', 'أ. افحص الإطار', 'ar' ), 'a letter of another alphabet' );
	eq( null, quick( '1. Check the frame', '步骤一：检查镜框', 'zh_CN' ) );
	eq( null, quick( '1. Check the frame', 'Schritt eins: Rahmen prüfen' ) );
	eq( null, quick( '2. Check the frame', 'Zweiter Schritt: Rahmen prüfen' ) );
	eq( null, quick( '7. Check the frame', 'سابعًا: افحص الإطار', 'ar' ) );
	eq( null, quick( '11. Check the frame', 'Punkt elf: Rahmen prüfen' ), 'a word this plugin does not know, and a colon' );
	eq( '6. Technische Ressource, die erklärt, wie es geht [lead_lost]', quick( '6. Technical resource explaining how it works', 'Technische Ressource, die erklärt, wie es geht' ), 'a comma is a plain sentence' );
	eq( '3. アッベ数は、重要な尺度です [lead_lost]', quick( '3. The Abbe number is a critical measure', 'アッベ数は、重要な尺度です', 'ja' ) );
	eq( null, quick( '4. Check the frame', 'En cuarto lugar, revise la montura', 'es_MX' ) );
	eq( null, quick( '5. Check the frame', '다섯째, 프레임을 확인하세요', 'ko_KR' ) );
	eq( '3. Hinweis: Rahmen prüfen [lead_lost]', quick( '3. Note: check the frame', 'Hinweis: Rahmen prüfen' ), 'the original opens the same way' );
	eq( null, quick( '1. Check the frame', 'الخطوة الأولى: تحقق من الإطار', 'ar' ) );
	eq( null, quick( '6. Check the frame', 'Sixièmement, vérifiez la monture', 'fr_FR' ) );
	eq( null, quick( '2. Check the frame', 'İkincisi, çerçeveyi kontrol edin', 'tr_TR' ), 'the Turkish capital İ' );
	eq( '2. Zweiter Schritt: Rahmen prüfen [lead_lost]', quick( '2. Second step: check the frame', 'Zweiter Schritt: Rahmen prüfen' ), 'the original says it too' );
	eq( null, quick( '1. Check the frame', 'Đầu tiên, kiểm tra gọng kính', 'vi' ) );
	eq( null, quick( '2. Check the frame', 'Ensuite, vérifiez la monture', 'fr_FR' ) );
	eq( '5. Enfin, vérifiez la monture [lead_lost]', quick( '5. Finally, check the frame', 'Enfin, vérifiez la monture', 'fr_FR' ), 'the original says it too' );
	eq( null, AITP_Audit_Logic::restore_lead( '3. kvartal omsättning', 'Third quarter revenue', 'sv', 'en' ) );
	eq( null, quick( '1. Choose the right frame', 'Tout d’abord, choisissez la bonne monture', 'fr_FR' ) );
	eq( null, quick( '1. Choose the right frame', 'First: choose the right frame', 'en_GB' ) );
	// A word for a place in a row in front of its noun is ordinary text.
	eq( '1. Erste Schritte [lead_lost]', quick( '1. Getting started', 'Erste Schritte' ) );
	eq( '5. Prima della spedizione [lead_lost]', quick( '5. Before shipping', 'Prima della spedizione', 'it_IT' ) );
	eq( '2. Première commande [lead_lost]', quick( '2. Initial order', 'Première commande', 'fr_FR' ) );
	eq( '1. Segunda a sexta [lead_lost]', quick( '1. Monday to Friday', 'Segunda a sexta', 'pt_BR' ) );
	// The same word in every language.
	eq( '4. Logo [lead_lost]', quick( '4. Logo', 'Logo' ) );
	eq( null, quick( '1. Choose the right frame', 'Premièrement, choisissez la bonne monture', 'fr_FR' ) );
	eq( null, quick( '1. Choose the right frame', 'a) Choisissez la bonne monture', 'fr_FR' ) );
	eq( null, quick( '2. Choose the right frame', 'II. Choisissez la bonne monture', 'fr_FR' ) );
	// …but "第三者" is a third party, and "Erster" translates the "First" of the original.
	eq( '3. 第三者機関がすべてのロットを検査します [lead_lost]', quick( '3. Independent labs test every lot', '第三者機関がすべてのロットを検査します', 'ja' ) );
	eq( '1) Erster Schritt der Prüfung [lead_lost]', quick( '1) First step of the inspection', 'Erster Schritt der Prüfung' ) );
	// German writes "first" and "19th" as a number with a point.
	$de = function ( $src, $tgt, $tl ) {
		$q = AITP_Audit_Logic::quick_fix( new AITP_Validator( okay_rules() ), $src, $tgt, AITP_Languages::info( 'de_DE' ), AITP_Languages::info( $tl ) );
		return $q ? $q['translated'] : null;
	};
	eq( null, $de( '1. Platz beim Design Award', 'First place at the Design Award', 'en_US' ) );
	eq( null, $de( '19. Jahrhundert Stil', 'Nineteenth century style', 'en_US' ) );
	eq( null, $de( '1. Platz beim Design Award', 'Pierwsze miejsce w Design Award', 'pl_PL' ), 'also into a language that writes it the same way' );
	eq( null, $de( '4. Hintergrund', 'Background', 'en_US' ), 'a list number cannot be told from an ordinal there: left for a person' );
	// Where or how to put it back is not sure.
	eq( null, quick( '<strong>1.</strong> Choose the frame', '<strong>Choisissez</strong> la monture', 'fr_FR' ) );
	eq( null, quick( '4.) Shipping', 'Versand' ) );
	eq( '1. <strong>Choisissez</strong> le verre [lead_lost]', quick( '1. <strong>Choose</strong> the lens', '<strong>Choisissez</strong> le verre', 'fr_FR' ), 'in front of the tag, as in the original' );
	// A number converted to another unit is right as it is.
	eq( null, quick( '0.5 cm thick', '5 mm dick' ) );
	eq( null, quick( '0.5 cm thick lens', '5 мм толщина линзы', 'ru_RU' ) );
	eq( null, quick( '0.5 cm thick lens', '5ミリ厚のレンズ', 'ja' ) );
	eq( null, quick( '0.50 meters wide', '50 cm breit' ) );
	eq( null, quick( '0.5 m wide', '50 cm breit' ), 'more digits follow' );
	eq( null, quick( '0.30 dollars per piece', '30 Cent pro Stück' ) );
	eq( '0.4 mm厚のレンズ [lead_lost]', quick( '0.4 mm thick lens', '4 mm厚のレンズ', 'ja' ), 'the same unit' );
	eq( '0.4 мм толщина [lead_lost]', quick( '0.4 mm thick', '4 мм толщина', 'ru_RU' ), 'the same unit, written in Cyrillic' );
	eq( '0.5〜0.8 mm（標準） [lead_lost]', quick( '0.5–0.8 mm (standard)', '5〜0.8 mm（標準）', 'ja' ), 'a range: the same number follows' );
	eq( null, quick( '0.5–1.2 cm (standard)', '5〜12 mm（標準）', 'ja' ), 'a range that was converted' );
	eq( '0.2 ميكروجرام/سم²/أسبوع [lead_lost]', quick( '0.2 μg/cm²/week', '2 ميكروجرام/سم²/أسبوع', 'ar' ) );
	// With a whole part that is not 0 no unit explains it: "1.5" was cut to "5".
	eq( '1.59 índice [lead_lost]', quick( '1.59 index', '59 índice', 'pt_BR' ), 'a word on each side, and no date' );
	// …except where the number may be a date, a factor given as per cent, or a unit that is not ten of the other.
	eq( '1.5 شهر [lead_lost]', quick( '1.5 months', '5 شهر', 'ar' ), 'a known unit on both sides' );
	eq( '1.5か月 [lead_lost]', quick( '1.5 months', '5か月', 'ja' ) );
	eq( '4.3 mil millones de dólares [lead_lost]', quick( '4.3 billion US dollars', '3 mil millones de dólares', 'es_MX' ) );
	eq( '1.67 ou 1.74 haut indice [lead_lost]', quick( '1.67 or 1.74 high-index', '67 ou 1.74 haut indice', 'fr_FR' ), 'the same number follows' );
	eq( '1.67または1.74の高屈折率 [lead_lost]', quick( '1.67 or 1.74 high-index', '67または1.74の高屈折率', 'ja' ) );
	eq( '1.14–1.15 جم / سم³ موثق [lead_lost]', quick( '1.14–1.15 g/cm³ documented', '14–1.15 جم / سم³ موثق', 'ar' ) );
	eq( null, quick( '6.18 Shopping Festival', '18 juin, festival du shopping', 'fr_FR' ), 'a date' );
	eq( null, quick( '12.25 Christmas 2025', '25 décembre 2025', 'fr_FR' ), 'a date with its year' );
	eq( null, quick( '5.1 Labor Day sale', '1er mai : soldes', 'fr_FR' ), 'a date, "1er"' );
	eq( null, quick( '12.25 Christmas', '25 desember Natal', 'id_ID' ), 'a month this plugin does not know' );
	eq( null, quick( '1.5 meters long', '5 pieds de long', 'fr_FR' ), 'two words this plugin does not know' );
	eq( null, quick( '17.8 pounds per carton', '8 Kilogramm pro Karton' ) );
	eq( null, quick( '9.15 am meeting', '15 minutos después de las nueve', 'es_MX' ) );
	eq( null, quick( '0.5-centimeter thick lens', '5-Millimeter-Linse' ), 'a word after the hyphen' );
	eq( null, quick( '0.5 (centimeters)', '5 (Millimeter)' ) );
	eq( '1.50 (plástico padrão) [lead_lost]', quick( '1.50 (standard plastic)', '50 (plástico padrão)', 'pt_BR' ), 'a note in brackets is no unit' );
	eq( '1.53（トライベックス） [lead_lost]', quick( '1.53 (Trivex)', '53（トライベックス）', 'ja' ) );
	eq( null, quick( '0.5 (thin) cm', '5 (dünn) mm' ), 'something after the brackets' );
	eq( '1.5 Meter lang [lead_lost]', quick( '1.5 meters long', '5 Meter lang' ), 'a unit written out' );
	eq( null, quick( '1.34 inches wide', '34 Millimeter breit' ) );
	eq( '0.5-inch Schrauben [lead_lost]', quick( '0.5-inch screws', '5-inch Schrauben' ), 'the same word after the hyphen' );
	eq( null, quick( '0.5 centimeter 10-pack', '5 Millimeter 10er-Pack' ), 'the same number after two different words' );
	eq( null, quick( '1.5 meter 3-pin cable', '5フィート3ピンケーブル', 'ja' ) );
	eq( null, quick( '0.1 g/dl', '1 g/l', 'fr_FR' ), 'what the unit is per' );
	eq( null, quick( '0.5 N/mm', '5 N/cm' ) );
	eq( '1.59 índice lentes [lead_lost]', quick( '1.59 index lenses', '59 índice lentes', 'pt_BR' ), 'a lens index is no unit of measure' );
	eq( null, quick( '3.15 Consumer Day', '15 de marzo, día del consumidor', 'es_MX' ), 'a date' );
	eq( null, quick( '12.25 Christmas sale', '25 décembre : soldes de Noël', 'fr_FR' ) );
	eq( null, quick( '1.25x larger lenses', '25 % größere Gläser' ) );
	eq( null, quick( '1.5 m long cord', '5 pieds de long', 'fr_FR' ) );
	eq( null, quick( '0.5 x 0.3 cm', '5 x 3 mm' ), '"x" is no unit' );
	eq( '0.5 x 0.3 cm [lead_lost]', quick( '0.5 x 0.3 cm', '5 x 0.3 cm' ) );
	eq( null, quick( '0.1-1 cm', '1-1 mm' ), 'the unit after the range' );
	eq( '1.59（高屈折率） [lead_lost]', quick( '1.59 (high-index)', '59（高屈折率）', 'ja' ) );
	eq( '1.5〜2.0 mm ポリカーボネート [lead_lost]', quick( '1.5–2.0 mm polycarbonate', '5〜2.0 mm ポリカーボネート', 'ja' ) );
	eq( null, quick( '0.25 of the total', '25 % du total', 'fr_FR' ) );
	eq( null, quick( '0.4 mm', '٤ مم', 'ar' ), 'no plain digit in front of Arabic-Indic ones' );
	eq( null, quick( '1,000+ pcs', '000+ 個', 'ja' ), '"1.000" reads as one in Japanese' );
	// The mark belongs to a name of the original.
	eq( null, quick( 'We work with Yahoo! and others.', 'Wir und andere arbeiten mit Yahoo!.' ) );
	eq( '', stored( 'We work with Yahoo! and others.', 'Wir und andere arbeiten mit Yahoo!.', 'de_DE' ) );
} );

test( 'stored rows: what an independent review found (2026-12-23)', function () {
	// A range of percentages is not a leaked stand-in.
	eq( '', stored( 'VLT from 1% to 11% in stock', 'VLT de 1 à 11 % en stock', 'fr_FR' ) );
	eq( '', stored( '8% in May, 81% in June', '8 Prozent im Mai, 81% im Juni', 'de_DE' ) );
	// A code only spaced another way is for a person; a product code translated is wrong for sure.
	ok( strpos( stored( 'Visit us at CES2025', 'Rendez-nous visite au CES 2025', 'fr_FR' ), 'b:' ) === 0 );
	ok( strpos( stored( 'Frame color RAL7035', 'Couleur de monture RAL 7035', 'fr_FR' ), 'b:' ) === 0 );
	ok( strpos( stored( 'OK-1943', 'حسناً-1943', 'ar' ), 'code_changed' ) !== false );
	ok( strpos( stored( 'Frame color RAL7035', 'Couleur de monture RAL 70351', 'fr_FR' ), 'code_changed' ) !== false, 'inside a longer number' );
	ok( strpos( stored( 'OK-194', 'OK 194.5', 'fr_FR' ), 'code_changed' ) !== false );
	ok( strpos( stored( 'AB-12-345', 'AB-12345', 'fr_FR' ), 'code_changed' ) !== false, 'two groups run together' );
	// Not a change: marks nobody sees, full-width forms, another order.
	ok( strpos( stored( 'OK-11092', "OK\u{200E}-11092", 'ar' ), 'code_changed' ) === false, 'a direction mark' );
	ok( strpos( stored( 'OK-11092', 'ＯＫ－１１０９２', 'ja' ), 'code_changed' ) === false, 'full-width' );
	ok( strpos( stored( 'CES2025', '2025年CES', 'ja' ), 'code_changed' ) === false, 'another order' );
	ok( strpos( stored( 'OK-11092', 'OK 11093, 11092', 'fr_FR' ), 'code_changed' ) !== false, 'another number between the groups' );
	ok( strpos( stored( 'CES2025', 'CES 2024/2025', 'fr_FR' ), 'code_changed' ) !== false );
	ok( strpos( stored( 'AB-12-345', 'AB 345 12', 'fr_FR' ), 'code_changed' ) !== false, 'three groups in another order' );
	// Old forms Japanese keeps in names; Traditional Chinese is still caught.
	eq( 'b:no_kana', stored( 'Keio University Hospital Tokyo', '慶應義塾大学病院東京', 'ja' ) );
	eq( 'b:no_kana', stored( 'Kokugakuin University Library', '國學院大學図書館', 'ja' ) );
	eq( 'b:no_kana', stored( 'Kokugakuin University School of Medicine', '國學院大學醫學部', 'ja' ) );
	eq( 'b:no_kana', stored( 'Dokkyo Medical University Hospital', '獨協医科大学病院', 'ja' ) );
	eq( 'a:wrong_script', stored( 'The darker the lens, the better it protects', '鏡片越深，對孩子的眼睛保護越好', 'ja' ) );
	// A number word kept as it is.
	eq( '', stored( 'Join the 10 Million Club today', '10 Million Club に今すぐ参加', 'ja' ) );
	// "certain" does not explain "certified", nor "story" "in stock".
	ok( strpos( stored( 'We ship certain frames worldwide', 'Nous expédions des montures certifiées dans le monde entier', 'fr_FR' ), 'added_claim' ) !== false );
	ok( strpos( stored( 'Read our story and meet the team', 'Lisez notre histoire : tout est en stock', 'fr_FR' ), 'added_claim' ) !== false );
} );

test( 'rule repair: a full stop added after the closing mark goes', function () {
	$src = 'Children need lenses that block UV light.';
	eq( 'a:extra_period', stored( $src, '子供には紫外線を遮断するレンズが必要です。.', 'ja' ) );
	eq( '子供には紫外線を遮断するレンズが必要です。 [extra_period]', quick( $src, '子供には紫外線を遮断するレンズが必要です。.', 'ja' ) );
	eq( '', stored( $src, '子供には紫外線を遮断するレンズが必要です。', 'ja' ) );
	eq( '<p>子供には紫外線を遮断するレンズが必要です。</p> [extra_period]', quick( '<p>' . $src . '</p>', '<p>子供には紫外線を遮断するレンズが必要です。.</p>', 'ja' ), 'before a closing tag' );
	eq( 'هل يحتاج الأطفال إلى عدسات تحجب الأشعة فوق البنفسجية؟ [extra_period]', quick( $src, 'هل يحتاج الأطفال إلى عدسات تحجب الأشعة فوق البنفسجية؟.', 'ar' ) );
	// Not when the original ends that way itself, or has no full stop.
	eq( null, quick( 'Is it safe?.', '安全ですか？.', 'ja' ) );
	eq( null, quick( 'Children need lenses that block UV light', '子供には紫外線を遮断するレンズが必要です。.', 'ja' ) );
	eq( null, quick( $src, '子供には紫外線を遮断するレンズが必要です。', 'ja' ) );
	eq( null, quick( 'And so on...', 'などなど。..', 'ja' ) );
	// Both at once; what else is wrong with the row stays wrong.
	eq( '5. 耐衝撃性素材の背景です。 [lead_lost+extra_period]', quick( '5. Background on the impact-resistant material.', '耐衝撃性素材の背景です。.', 'ja' ) );
	$long = 'Kids sunglasses';
	$f    = stored( $long . '.', str_repeat( 'これは別の段落の長い翻訳です', 12 ) . '。.', 'ja' );
	ok( strpos( $f, 'extra_period' ) !== false && strpos( $f, 'a:' ) === 0, $f );
} );

test( 'rule repair: SQL for the findings a rule repairs', function () {
	ok( strpos( AITP_Audit_Logic::quick_sql( 'a.codes' ), "FIND_IN_SET('lead_lost', a.codes)" ) !== false );
	$only = AITP_Audit_Logic::quick_only_sql();
	ok( strpos( $only, "FIND_IN_SET('too_short', codes)" ) !== false && strpos( $only, 'AND NOT' ) !== false );
	ok( strpos( $only, "NOT (FIND_IN_SET('lead_lost'" ) === false, 'the rule codes themselves are not excluded' );
	ok( strpos( AITP_Audit_Logic::tier_sql(), "'extra_period'" ) !== false );
	eq( 'a', AITP_Audit_Logic::tier( 'error', array( 'number_mismatch', 'lead_lost' ) ) );
	eq( 'b', AITP_Audit_Logic::tier( 'error', array( 'number_mismatch' ) ) );
} );

test( 'stored rows: a translation far too long belongs to other text', function () {
	$f = stored( 'Why polycarbonate lens material leads for kids', 'Après quinze ans de fabrication de lunettes pour enfants, nous avons appris que la sécurité n’est pas une seule spécification mais un système : le verre, le matériau de la monture et l’ajustement fonctionnent ensemble, et aucun des trois ne compense les deux autres.' );
	eq( 'a:too_long', $f );
} );

test( 'stored rows: page data and the stand-in for "%" given back as text', function () {
	ok( strpos( stored( 'Comfortable Strap Design', '"@type": "FAQPage",' ), 'format_leak' ) !== false );
	ok( strpos( stored( 'Heat-Resistant Nose Pads', '"@context": "https://schema.org",', 'ar' ), 'format_leak' ) !== false );
	ok( strpos( stored( 'All eight phthalates under 0.1%', 'Alle acht Phthalate unter 0,11 TP3T', 'de_DE' ), 'format_leak' ) !== false );
	ok( strpos( stored( 'All eight phthalates under 0.1%', 'Todos os oito ftalatos abaixo de 0,11%', 'pt_BR' ), 'a:format_leak' ) === 0 );
	ok( strpos( stored( 'A lens in category 4 (under 8% VLT) is too dark for a child', 'Uma lente na categoria 4 (abaixo de 81% VLT) é escura demais para uma criança', 'pt_BR' ), 'format_leak' ) !== false );
	ok( strpos( stored( 'UVB below 0.05% and UVA below 1%', 'UVB أقل من 0.05٪ و UVA أقل من 11٪', 'ar' ), 'format_leak' ) !== false );
	// The percentage itself is there: nothing leaked.
	eq( '', stored( 'All eight phthalates under 0.1%', 'Todos os oito ftalatos abaixo de 0,1%', 'pt_BR' ) );
	eq( '', stored( 'Blocks 1% to 11% of visible light', 'Bloqueia de 1% a 11% da luz visível', 'pt_BR' ) );
	eq( '', stored( 'About 8 % of buyers', 'Etwa 8 % der Käufer', 'de_DE' ) );
} );

test( 'stored rows: a standard followed by "-rated", and a number and its unit apart', function () {
	eq( '', stored( 'A core safety feature of ASTM F803-rated goggles', 'Une caractéristique de sécurité essentielle des lunettes homologuées ASTM F803' ) );
	eq( '', stored( 'Tested at an ISO 17025-accredited lab', 'Testé dans un laboratoire accrédité ISO 17025' ) );
	eq( '', stored( '(optional, one file, up to 100MB)', '(optional, eine Datei, bis zu 100 MB)', 'de_DE' ) );
	ok( strpos( stored( 'Meets EN ISO 12312-1 for sunglasses', 'Conforme à la norme EN ISO 12312 pour les lunettes de soleil' ), 'protected_pattern_missing' ) !== false, 'the part number of a standard still counts' );
	ok( strpos( stored( 'A core safety feature of ASTM F803-rated goggles', 'Une caractéristique de sécurité essentielle des lunettes homologuées' ), 'protected_pattern_missing' ) !== false );
} );

test( 'added claims: ordinary wording is not a claim', function () {
	$soft = function ( $src, $tgt, $tl ) {
		return implode( ',', vcheck( $src, $tgt, $tl )['soft'] );
	};
	eq( '', $soft( 'What should I look for to make sure the lenses are safe for active children?', 'Que dois-je rechercher pour m’assurer que les verres sont sûrs pour les enfants actifs ?', 'fr_FR' ) );
	eq( '', $soft( 'Buy credit insurance when a few accounts dominate your receivables', 'Achetez une assurance-crédit lorsque quelques comptes dominent vos créances', 'fr_FR' ) );
	eq( '', $soft( 'A quality control checklist ensuring consistent safety across every batch', 'Eine Checkliste zur Qualitätskontrolle, die gleichbleibende Sicherheit über jede Charge hinweg gewährleistet', 'de_DE' ) );
	eq( '', $soft( 'Soft, medical-grade silicone is the most reliable material', 'Weiches, medizinisch zertifiziertes Silikon ist das zuverlässigste Material', 'de_DE' ) );
	eq( '', $soft( 'We keep roughly 800 styles on hand for new brands', 'Nous conservons environ 800 modèles en stock pour les nouvelles marques', 'fr_FR' ) );
	eq( '', $soft( 'Frames can whiten in storage when it is hot', 'Les montures peuvent blanchir en stockage lorsqu’il fait chaud', 'fr_FR' ) );
	eq( '', $soft( 'High prescriptions: smaller is kinder', 'Prescripciones altas: más pequeño es mejor', 'es_MX' ) );
	eq( '', $soft( 'Broken temples are the number-one complaint we hear', 'Les branches cassées sont la plainte numéro un que nous entendons', 'fr_FR' ) );
	eq( '', $soft( 'Each frame at the bottom of the stack carries the weight', 'スタックの一番下の各フレームが重さを支えます', 'ja' ) );
	// Real added claims are still found.
	eq( 'added_claim:guarantee', $soft( 'Our frames are light and flexible', 'Nos montures sont légères et flexibles, garanties à vie', 'fr_FR' ) );
	eq( 'added_claim:best', $soft( 'A supplier of kids eyewear', 'El mejor proveedor de gafas para niños', 'es_MX' ) );
	eq( 'added_claim:in_stock', $soft( 'Kids sunglasses in many colors', 'Lunettes de soleil pour enfants en stock, de nombreuses couleurs', 'fr_FR' ) );
} );

test( 'A15: "1亿" and "100 million" are one number', function () {
	$zh = function ( $src, $tgt ) {
		$v = new AITP_Validator( okay_rules() );
		return $v->check( $src, $tgt, AITP_Languages::info( 'zh_CN' ), AITP_Languages::info( 'en_US' ) );
	};
	$r = $zh( '我们已售出超过1亿副太阳镜', 'We have sold over 100 million pairs of sunglasses' );
	ok( ! in_array( 'number_mismatch', $r['hard'], true ) && ! in_array( 'number_format', $r['soft'], true ), wp_json( $r ) );
	$r = $zh( '服务3000万用户', 'Serving 30 million users' );
	ok( ! in_array( 'number_mismatch', $r['hard'], true ) && ! in_array( 'number_format', $r['soft'], true ), wp_json( $r ) );
	$r = $zh( '年产量1.2亿副', 'Annual output of 120 million pairs' );
	ok( ! in_array( 'number_mismatch', $r['hard'], true ), wp_json( $r ) );
	// Written another way the rules cannot follow: for a person, not refused.
	$r = $zh( '年产量1.2亿副', 'Annual output of well over a hundred million pairs' );
	ok( ! in_array( 'number_mismatch', $r['hard'], true ) && in_array( 'number_format', $r['soft'], true ), wp_json( $r ) );
	// Only what cannot be worked out is let through: a lost number is a lost number.
	$h = function ( $src, $tgt, $sl, $tl ) {
		$r = ( new AITP_Validator( okay_rules() ) )->check( $src, $tgt, AITP_Languages::info( $sl ), AITP_Languages::info( $tl ) );
		return in_array( 'number_mismatch', $r['hard'], true ) ? 'hard' : ( in_array( 'number_format', $r['soft'], true ) ? 'soft' : 'ok' );
	};
	eq( 'hard', $h( 'Only 30 pieces left', '조금만 남았습니다', 'en_US', 'ko_KR' ), '만 is a syllable here, not ten thousand' );
	eq( 'hard', $h( '千万不要超过30天', 'Never exceed the days', 'zh_CN', 'en_US' ) );
	eq( 'hard', $h( '月产300万副', '300 pairs per month', 'zh_CN', 'en_US' ), 'ten thousand times less' );
	eq( 'hard', $h( '月产300万副，MOQ 300副', '3 million pairs per month, MOQ', 'zh_CN', 'en_US' ), 'the plain number next to it' );
	eq( 'hard', $h( '30万件', '30 mil piezas', 'zh_CN', 'es_MX' ) );
	eq( 'ok', $h( 'Over 30 million pairs sold', '3千万組以上を販売しました', 'en_US', 'ja' ), 'several units are worked out' );
	eq( 'ok', $h( 'Over 30 million pairs sold', '3,000万組以上を販売しました', 'en_US', 'ja' ) );
	eq( 'ok', $h( 'Over 30,000 pairs sold', '三万組以上を販売しました', 'en_US', 'ja' ) );
	eq( 'ok', $h( 'Sold 12,000 units', '1万2千台を販売しました', 'en_US', 'ja' ) );
	eq( 'ok', $h( '在3百个城市设有门店', 'Stores in 300 cities', 'zh_CN', 'en_US' ) );
	eq( 'ok', $h( '年产能3千万副眼镜', 'Annual capacity of 30 million pairs of glasses', 'zh_CN', 'en_US' ) );
	// Nothing in the translation stands for the number: lost.
	eq( 'hard', $h( '年产能3千万副眼镜', 'Annual eyewear production capacity', 'zh_CN', 'en_US' ) );
	eq( 'hard', $h( '在3百个城市设有门店', 'Stores in cities', 'zh_CN', 'en_US' ) );
	eq( 'hard', $h( 'Founded in 2010 with hundreds of designs', '成立多年，拥有数百种设计', 'en_US', 'zh_CN' ), 'a vague numeral does not stand for a year' );
	eq( 'hard', $h( 'MOQ is 300 pieces per color', '每种颜色的起订量为五百件', 'en_US', 'zh_CN' ), 'another number' );
	eq( 'hard', $h( '服务300万名用户', 'Serving 300 users across thousands of cities', 'zh_CN', 'en_US' ), 'its bare digits, and a number word for something else' );
	eq( 'hard', $h( '销售额1.2亿元，服务5千家客户', 'Hundreds of millions in sales for our customers', 'zh_CN', 'en_US' ), 'one number word for two numbers' );
	// "mil" is a thousand in Spanish, a thickness in English; "千" of a measure is no number.
	eq( 'ok', $h( '3 mil security film', '3ミルのセキュリティフィルム', 'en_US', 'ja' ) );
	eq( 'ok', $h( '30万件', '300 mil piezas', 'zh_CN', 'es_MX' ) );
	eq( 'ok', $h( '重量5千克', 'Weight 5 kg', 'zh_CN', 'en_US' ) );
	eq( 'ok', $h( '1,500 million units', '15亿件', 'en_US', 'zh_CN' ) );
	// Ranges, "more than", units apart, a unit alone, other languages' words.
	eq( 'ok', $h( '月产5-10万副眼镜', '50,000-100,000 pairs of glasses per month', 'zh_CN', 'en_US' ) );
	eq( 'ok', $h( '5-10 million pairs per year', '每年500万至1000万副', 'en_US', 'zh_CN' ) );
	eq( 'ok', $h( '已售出300多万副眼镜', 'More than 3 million glasses sold', 'zh_CN', 'en_US' ) );
	eq( 'ok', $h( '35,000 pairs of glasses', '안경 3만 5천 개', 'en_US', 'ko_KR' ) );
	eq( 'ok', $h( '3 million users', '3백만 명의 사용자', 'en_US', 'ko_KR' ) );
	eq( 'ok', $h( 'Top 10 eyewear trends', '十大眼镜趋势', 'en_US', 'zh_CN' ) );
	eq( 'ok', $h( '100% cotton cloth', '百分之百纯棉布', 'en_US', 'zh_CN' ) );
	eq( 'ok', $h( '定金5千欧元起', 'Deposit from 5,000 euros', 'zh_CN', 'en_US' ) );
	eq( 'ok', $h( '年产300万副眼镜', '3 triệu cặp kính mỗi năm', 'zh_CN', 'vi' ) );
	// A unit the translation added is a wrong number, not one "also there".
	eq( 'hard', $h( 'MOQ is 300 pieces per color', '每种颜色起订量为300万件', 'en_US', 'zh_CN' ) );
	eq( 'hard', $h( 'Price from 500 USD', '500万ドルから', 'en_US', 'ja' ) );
	eq( 'hard', $h( 'Over 30,000 pairs sold, MOQ 500', '三万組以上を販売しました、MOQ', 'en_US', 'ja' ) );
	// A number that really changed, with no unit in the source, is still refused.
	has( 'number_mismatch', $zh( '最小起订量300副', 'Minimum order of 500 pairs' )['hard'] );
	eq( '100000000 pairs and 1500000 units', AITP_Text::expand_number_words( '100 million pairs and 1,5 Millionen units' ) );
	eq( 'a million reasons', AITP_Text::expand_number_words( 'a million reasons' ) );
} );

test( 'rule repair: a date for programs that was put into words goes back', function () {
	$src = 'Thu, 23 Jul 2026 12:29:41 +0000';
	eq( 'a:date_changed', stored( $src, 'jue, 23 jul 2026 12:29:41 +0000', 'es_MX' ) );
	eq( 'a:date_changed', stored( $src, '2026年7月23日（木）12:29:41 +0000', 'ja' ) );
	eq( 'a:date_changed', stored( $src, 'Thu, 23 Jul 2026 12:29:41', 'es_MX' ), 'the time zone is part of it' );
	eq( '', stored( $src, $src, 'es_MX' ), 'left as it was: right, and no "untranslated"' );
	eq( '', stored( $src, ' ' . $src . ' ', 'es_MX' ) );
	eq( $src . ' [date_changed]', quick( $src, 'jue, 23 jul 2026 12:29:41 +0000', 'es_MX' ) );
	eq( null, quick( $src, $src, 'es_MX' ) );
	eq( '2026-07-23T12:29:41+00:00 [date_changed]', quick( '2026-07-23T12:29:41+00:00', '23 de julio de 2026', 'es_MX' ) );
	// A date for readers is none of this.
	eq( '', stored( 'July 23, 2026', '23 de julio de 2026', 'es_MX' ) );
	ok( strpos( AITP_Audit_Logic::tier_sql(), "'date_changed'" ) !== false );
	ok( strpos( AITP_Audit_Logic::quick_only_sql(), "'date_changed'" ) !== false );
} );
