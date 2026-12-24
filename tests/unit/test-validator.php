<?php
$hard = function ( $src, $tgt, $tl, $rules = null ) {
	return vcheck( $src, $tgt, $tl, $rules )['hard'];
};

/* --- Real OKAY failures: must be rejected. --- */
test( 'validator: "20+ Countries" -> person name rejected (fr/ja/ar)', function () use ( $hard ) {
	$s = 'Serving Brands Across 20+ Countries';
	ok( (bool) $hard( $s, 'Dr. Claire C.', 'fr_FR' ), 'fr' );
	ok( (bool) $hard( $s, 'クレア・C博士', 'ja' ), 'ja' );
	ok( (bool) $hard( $s, 'د. كلير سي.', 'ar' ), 'ar' );
} );

test( 'validator: slogan -> country name rejected (fr/ja/ar)', function () use ( $hard ) {
	$s = 'Your Brand, Built on Our Manufacturing Foundation';
	has( 'too_short', $hard( $s, 'Indonésie', 'fr_FR' ) );
	has( 'too_short', $hard( $s, 'インドネシア', 'ja' ) );
	has( 'too_short', $hard( $s, 'إندونيسيا', 'ar' ) );
} );

test( 'validator: long paragraph -> one word rejected', function () use ( $hard ) {
	$s = 'We work with distributors, retailers and private-label brands to develop sunglasses and optical frames that match their market. Our team handles design, sampling, quality inspection and shipping, so you can focus on selling.';
	has( 'too_short', $hard( $s, 'فيتنام.', 'ar' ) );
} );

test( 'validator: brand capitals on ordinary word rejected', function () use ( $hard ) {
	has( 'brand_case', $hard( 'Explore our complete eyewear range', 'Découvrez notre gamme complète d\'EYEWEAR', 'fr_FR' ) );
	eq( array(), $hard( 'Explore the OKAY EYEWEAR range', 'Découvrez la gamme OKAY EYEWEAR', 'fr_FR' ) );
} );

test( 'validator: brand missing / translated rejected', function () use ( $hard ) {
	has( 'protected_term_missing', $hard( 'Welcome to OKAY EYEWEAR', 'Bienvenue chez OKAY LUNETTES', 'fr_FR' ) );
} );

test( 'validator: Arabic letters inside Spanish rejected', function () use ( $hard ) {
	has( 'foreign_script', $hard( 'Blend in with any outfit', 'Blendانهن con cualquier atuendo', 'es_MX' ) );
} );

test( 'validator: English left in Japanese rejected', function () use ( $hard ) {
	has( 'english_residue', $hard( 'Our team will help you choose the right frames for your market', '私たちの team will help you choose the right frames です', 'ja' ) );
} );

test( 'validator: English left in French rejected', function () use ( $hard ) {
	has( 'english_residue', $hard( 'Our team will help you choose the right frames for your market and your customers', 'Notre équipe will help you choose the right frames for your market', 'fr_FR' ) );
} );

test( 'validator: identical English sentence rejected', function () use ( $hard ) {
	has( 'untranslated', $hard( 'Contact our sales team today', 'Contact our sales team today', 'de_DE' ) );
} );

test( 'validator: size codes translated rejected', function () use ( $hard ) {
	has( 'size_changed', $hard( 'L/XL', 'G/XG', 'es_MX' ) );
	eq( array(), $hard( 'L/XL', 'L/XL', 'es_MX' ) );
} );

test( 'validator: number changed rejected', function () use ( $hard ) {
	has( 'number_mismatch', $hard( 'MOQ 300 pieces per model', 'MOQ 500 piezas por modelo', 'es_MX' ) );
	eq( array(), $hard( 'MOQ 300 pieces per model', 'MOQ 300 piezas por modelo', 'es_MX' ) );
	eq( array(), $hard( 'Over 1,000 models', 'Plus de 1 000 modèles', 'fr_FR' ) );
} );

test( 'validator: code and standard changed rejected', function () use ( $hard ) {
	has( 'protected_pattern_missing', $hard( 'TR90 frames with UV400 lenses', 'Montures TR 90 avec verres UV 400', 'fr_FR' ) );
	has( 'protected_pattern_missing', $hard( 'Tested to EN ISO 12312-1', 'Testé selon la norme ISO 12312', 'fr_FR' ) );
} );

test( 'validator: markup changed rejected, attribute text may change', function () use ( $hard ) {
	has( 'markup_mismatch', $hard( 'Read <a href="/faq">our FAQ</a> first', 'Lisez d\'abord notre FAQ', 'fr_FR' ) );
	has( 'markup_mismatch', $hard( 'Read <a href="/faq">our FAQ</a> first', 'Lisez <a href="/fr/faq">notre FAQ</a>', 'fr_FR' ) );
	eq( array(), $hard( '<img src="a.jpg" alt="Black frames"> Shop now', '<img src="a.jpg" alt="Montures noires"> Achetez maintenant', 'fr_FR' ) );
} );

test( 'validator: what TranslatePress does to a tag when it stores it is no other tag', function () use ( $hard ) {
	$same = function ( $a, $b ) {
		return AITP_Markup::signatures( $a ) === AITP_Markup::signatures( $b );
	};
	// It writes styles without the last ";", and "&" as "&amp;".
	ok( $same( '<span style="font-weight: 400;">a</span>', '<span style="font-weight: 400">b</span>' ) );
	ok( $same( '<span style="color: #333; font-size: 14px;">a</span>', '<span style="color: #333;font-size: 14px">b</span>' ) );
	ok( $same( "<span style=\"color: red;\n\tfont-family: a, b;\">a</span>", '<span style="color:red;font-family: a, b">b</span>' ) );
	ok( $same( '<a href="https://example.com/x?a=1&b=2">a</a>', '<a href="https://example.com/x?a=1&amp;b=2">b</a>' ) );
	ok( $same( '<a href="/x" title="A &amp; B">a</a>', '<a href="/x" title="C">b</a>' ), 'text for readers may change' );
	// Anything else is another tag.
	ok( ! $same( '<span style="font-weight: 400;">a</span>', '<span style="font-weight: 700">b</span>' ) );
	ok( ! $same( '<span style="color: red; font-size: 14px">a</span>', '<span style="color: red">b</span>' ) );
	ok( ! $same( '<span style="color: red">a</span>', '<span style="color: red; background: url(https://evil.example/x)">b</span>' ) );
	ok( ! $same( '<a href="/x?a=1&b=2">a</a>', '<a href="/x?a=1&b=3">b</a>' ) );
	ok( ! $same( '<a href="/x">a</a>', '<a href="/x&quot; onclick=&quot;y">b</a>' ) );
	ok( ! $same( '<span style="">a</span>', '<span>b</span>' ) );
	not_has( 'markup_mismatch', $hard( '<span style="font-weight: 400;">Read our guide first</span>', '<span style="font-weight: 400">Lisez d\'abord notre guide</span>', 'fr_FR' ) );
} );

test( 'validator: placeholders and links kept', function () use ( $hard ) {
	has( 'placeholder_mismatch', $hard( 'You have %d items in %s', 'Vous avez %d articles', 'fr_FR' ) );
	has( 'link_changed', $hard( 'Email sales@okayeyewear.com for a quote', 'Écrivez à ventes@okayeyewear.com pour un devis', 'fr_FR' ) );
} );

test( 'validator: model output leaked into text rejected', function () use ( $hard ) {
	has( 'format_leak', $hard( 'Hello world', '{"id":"t1","text":"Hola mundo"}', 'es_MX' ) );
	has( 'empty', $hard( 'Hello world', '   ', 'es_MX' ) );
} );

/* --- Soft flags (saved + review list by default). --- */
test( 'validator: tinted -> polarized flagged, not rejected', function () {
	$r = vcheck( 'Fashion sunglasses with tinted lenses', 'Lentes de sol de moda con micas polarizadas', 'es_MX' );
	eq( array(), $r['hard'] );
	has( 'added_claim:polarized', $r['soft'] );
	has( 'glossary_forbidden', $r['soft'] );
} );

test( 'validator: flexible -> reinforced flagged (ar)', function () {
	$r = vcheck( 'Flexible frames for everyday comfort', 'إطارات مقواة للراحة اليومية', 'ar' );
	eq( array(), $r['hard'] );
	has( 'added_claim:reinforced', $r['soft'] );
} );

test( 'validator: existing models -> in stock flagged (ja)', function () {
	$r = vcheck( 'Customize existing models with your logo', '在庫モデルにロゴを入れてカスタマイズ', 'ja' );
	eq( array(), $r['hard'] );
	has( 'added_claim:in_stock', $r['soft'] );
} );

test( 'validator: guarantee added flagged', function () {
	$r = vcheck( 'Quality inspection before shipping', 'Inspection qualité garantie avant expédition', 'fr_FR' );
	has( 'added_claim:guarantee', $r['soft'] );
} );

/* --- Legitimately unchanged or correct: must pass. --- */
test( 'validator: brand, codes, OEM, URL, numbers unchanged pass', function () use ( $hard ) {
	foreach ( array( 'OKAY EYEWEAR', 'UV400', 'TR-90', 'OEM', 'OEM / ODM', 'https://okayeyewear.com/contact/', '123', '2024', 'CE', 'FDA' ) as $s ) {
		foreach ( array( 'fr_FR', 'ja', 'ar', 'es_MX', 'de_DE' ) as $tl ) {
			eq( array(), $hard( $s, $s, $tl ), "$s -> $tl" );
		}
	}
} );

test( 'validator: proper names identical only ask to confirm', function () {
	foreach ( array( array( 'Taizhou', 'fr_FR' ), array( 'Baby', 'de_DE' ), array( 'Aviator', 'es_MX' ) ) as $c ) {
		$r = vcheck( $c[0], $c[0], $c[1] );
		eq( array(), $r['hard'], $c[0] );
		has( AITP_Validator::CONFIRM_IDENTICAL, $r['soft'] );
	}
} );

test( 'validator: correct translations pass (fr/ja/ar/es/de/pt)', function () use ( $hard ) {
	$cases = array(
		array( 'Serving Brands Across 20+ Countries', 'Au service de marques dans plus de 20 pays', 'fr_FR' ),
		array( 'Serving Brands Across 20+ Countries', '20か国以上のブランドにサービスを提供', 'ja' ),
		array( 'Serving Brands Across 20+ Countries', 'نخدم العلامات التجارية في أكثر من 20 دولة', 'ar' ),
		array( 'Your Brand, Built on Our Manufacturing Foundation', '御社のブランドを、当社の製造基盤の上に', 'ja' ),
		array( 'Your Brand, Built on Our Manufacturing Foundation', 'Tu marca, construida sobre nuestra base de fabricación', 'es_MX' ),
		array( 'Explore the OKAY EYEWEAR range of TR90 sunglasses', 'Entdecken Sie die OKAY EYEWEAR Kollektion von TR90-Sonnenbrillen', 'de_DE' ),
		array( 'Fashion sunglasses with tinted lenses', 'Lentes de sol de moda con micas tintadas', 'es_MX' ),
		array( 'Lead time: 30-45 days after sample approval', 'Prazo de entrega: 30-45 dias após a aprovação da amostra', 'pt_BR' ),
		array( 'Read <a href="/faq">our FAQ</a> first', 'Lisez d\'abord <a href="/faq">notre FAQ</a>', 'fr_FR' ),
	);
	foreach ( $cases as $c ) {
		eq( array(), $hard( $c[0], $c[1], $c[2] ), $c[1] );
	}
} );

test( 'validator: no claim flags on faithful translations', function () {
	$r = vcheck( 'Fashion sunglasses with tinted lenses', 'Lentes de sol de moda con micas tintadas', 'es_MX' );
	eq( array(), $r['soft'] );
} );

test( 'validator: hints mention the problem', function () {
	$ti = AITP_Languages::info( 'ja' );
	$h  = AITP_Validator::hint( 'number_mismatch', array( 'missing_numbers' => array( '20' ) ), $ti );
	ok( strpos( $h, '20' ) !== false, $h );
	$h = AITP_Validator::hint( 'too_short', array(), $ti );
	ok( $h !== '', 'too_short hint' );
} );

test( 'validator: claim markers do not match inside other words', function () {
	eq( array(), vcheck( 'Existing styles', 'Bestehende Stile', 'de_DE' )['soft'] );
	eq( array(), vcheck( 'Check hinges, temples and assembly against the approved sample.', 'افحص المفصلات والهياكل والتجميع مقارنة بالعينة المعتمدة.', 'ar' )['soft'] );
	eq( array(), vcheck( 'Polarization filters glare to increase visual comfort', 'La polarización filtra el resplandor para mejorar el confort visual', 'es_MX' )['soft'] );
	has( 'added_claim:best', vcheck( 'Choose a frame for your kids', 'Elija el mejor armazón para sus hijos', 'es_MX' )['soft'] );
	has( 'added_claim:all_items', vcheck( 'Check our models', 'تحقق من جميع موديلاتنا', 'ar' )['soft'] );
} );

test( 'validator: Arabic "include" is not "guarantee" (cases from the HHG repair)', function () {
	$soft = function ( $s, $t ) {
		return vcheck( $s, $t, 'ar' )['soft'];
	};
	not_has( 'added_claim:guarantee', $soft( 'Long-term risks linked to unprotected exposure include', 'وتتضمن المخاطر طويلة الأجل المرتبطة بالتعرض دون حماية' ) );
	not_has( 'added_claim:guarantee', $soft( 'The kit includes a case', 'تتضمن المجموعة علبة' ) );
	not_has( 'added_claim:guarantee', $soft( 'The kit includes a case', 'يتضمن الطقم علبة' ) );
	has( 'added_claim:guarantee', $soft( 'Quality checks', 'فحوصات الجودة تضمن السلامة' ) );
	has( 'added_claim:guarantee', $soft( 'Quality checks', 'فحوصات الجودة وضمان السلامة' ) );
	not_has( 'added_claim:guarantee', $soft( 'Quality guarantee', 'ضمان الجودة' ) );
} );

test( 'text: URL boundaries with quotes, markdown and parentheses', function () {
	$m = function ( $s ) {
		return AITP_Text::matches( $s, array( AITP_Text::URL_REGEX ) );
	};
	eq( array( 'https://schema.org' ), $m( '“https://schema.org”' ) );
	eq( array( 'https://okayeyewear.com/x/' ), $m( '[Silicone loop](https://okayeyewear.com/x/)s need' ) );
	eq( array( 'https://en.wikipedia.org/wiki/Foo_(bar)' ), $m( 'See https://en.wikipedia.org/wiki/Foo_(bar).' ) );
	eq( array( 'www.okayeyewear.com' ), $m( 'Visit www.okayeyewear.com.' ) );
	eq( array(), vcheck( 'Visit “https://okayeyewear.com/contact/” today', 'Visitez « https://okayeyewear.com/contact/ » aujourd\'hui', 'fr_FR' )['hard'] );
} );

test( 'text: an address ends where Chinese, Japanese, Korean or Thai goes on without a space', function () {
	$a = function ( $s ) {
		return AITP_Text::addresses( $s );
	};
	foreach ( array( '请访问https://www.example.com了解更多信息。', '请访问 https://www.example.com。', '詳細はhttps://www.example.comをご覧ください。', 'こちら：https://www.example.com。', '자세한 내용은 https://www.example.com을 방문하세요.', 'เยี่ยมชมhttps://www.example.comเพื่อดูข้อมูล', 'See https://www.example.com.', 'Katso https://www.example.com/.', 'HTTPS://WWW.Example.com' ) as $s ) {
		eq( array( 'https://www.example.com' ), $a( $s ), $s );
	}
	eq( array( 'https://example.com/a%20b/care?x=1&y=2' ), $a( '<a href="https://example.com/a%20b/care?x=1&amp;y=2">' ) );
	eq( array( 'sales@example.com' ), $a( '请发送邮件至Sales@example.com索取' ) );
	eq( array( 'https://example.com.evil.example' ), $a( 'https://example.com.evil.example。' ), 'another site stays another site' );
	eq( array( 'https://ja.wikipedia.org/wiki/眼鏡と', 'https://example.com/時計や', 'www.example.net/x' ), $a( 'https://ja.wikipedia.org/wiki/眼鏡とHTTPS://example.com/時計やwww.example.net/x をご覧ください' ), 'one right behind the other' );
	eq( array( 'https://web.archive.org/web/2020/https://example.com', 'https://example.com/go?to=https://example.net/眼鏡' ), $a( 'https://web.archive.org/web/2020/https://example.com/ https://example.com/go?to=https://example.net/眼鏡' ), 'one inside the other' );
	eq( array(), $a( '没有网址。' ) );
} );

test( 'validator: text right behind an address is read, not taken for a part of it', function () use ( $hard ) {
	$src = 'Visit https://www.example.com for more information about our lenses.';
	foreach ( array( 'zh_CN' => '请访问https://www.example.com了解有关我们镜片的更多信息。', 'ja' => 'https://www.example.comで当社のレンズの詳細をご覧ください。', 'th' => 'เยี่ยมชมhttps://www.example.comเพื่อดูข้อมูลเพิ่มเติมเกี่ยวกับเลนส์ของเรา', 'ko_KR' => '렌즈에 대한 자세한 내용은 https://www.example.com을 방문하세요.' ) as $l => $t ) {
		eq( array(), $hard( $src, $t, $l ), $t );
	}
	eq( array(), $hard( 'Visit https://www.example.com/ for more information about our lenses.', 'https://www.example.com/をご覧いただくと当社のレンズの詳細がわかります。', 'ja' ), 'with a "/" at its end' );
	has( 'too_short', $hard( $src, '请访问https://www.example.com。', 'zh_CN' ), 'only the address is there' );
	$m = function ( $s ) {
		return AITP_Text::matches( $s, array( AITP_Text::URL_REGEX ) );
	};
	eq( array( 'https://ja.wikipedia.org/wiki/眼鏡' ), $m( '参照：https://ja.wikipedia.org/wiki/眼鏡。' ), 'letters that belong to it' );
	eq( array( 'https://example.com/münchen' ), $m( 'https://example.com/münchen' ) );
	eq( array( 'https://example.com' ), $m( 'See https://example.com…' ) );
} );

test( 'validator: a site written in Chinese or Japanese keeps its addresses, too', function () use ( $hard ) {
	$from = function ( $src, $tgt, $lang, $to = 'en_US' ) {
		return ( new AITP_Validator( new AITP_Rules() ) )->check( $src, $tgt, AITP_Languages::info( $lang ), AITP_Languages::info( $to ) )['hard'];
	};
	foreach ( array(
		array( 'zh_CN', '请访问https://www.example.com了解有关我们镜片的更多信息。', 'Visit https://www.example.com for more information about our lenses.' ),
		array( 'zh_CN', '如需了解更多信息，请访问 https://www.example.com。', 'For more information, visit https://www.example.com.' ),
		array( 'ja', '詳細はhttps://www.example.com/guideをご覧ください。', 'See https://www.example.com/guide for details.' ),
		array( 'zh_CN', '目录：https://www.example.com/产品/眼镜', 'Catalogue: https://www.example.com/产品/眼镜' ),
	) as $c ) {
		not_has( 'link_changed', $from( $c[1], $c[2], $c[0] ), $c[1] );
	}
	has( 'link_changed', $from( '请访问https://www.example.com了解更多信息。', 'Visit https://www.example.org for more information.', 'zh_CN' ) );
	has( 'link_changed', $from( '请访问https://www.example.com了解更多信息。', 'Visit our website for more information.', 'zh_CN' ) );
	has( 'link_changed', $from( '目录：https://www.example.com/产品/眼镜', 'Catalogue: https://www.example.com/products/glasses', 'zh_CN' ) );
	// Text right behind an address with letters of its own.
	not_has( 'link_changed', $from( '产品目录见https://www.example.com/产品/眼镜页面。', 'The catalogue is at https://www.example.com/产品/眼镜.', 'zh_CN' ) );
	has( 'link_changed', $from( '产品目录见https://www.example.com/产品/眼镜页面。', 'The catalogue is at https://www.example.net/产品/眼镜.', 'zh_CN' ), 'another website' );
	not_has( 'link_changed', $from( '参见https://example.com/产品和https://example.net/价格了解详情。', 'See https://example.com/产品 and https://example.net/价格 for details.', 'zh_CN' ), 'two, one right behind the other' );
	has( 'link_changed', $from( '参见https://example.com/产品和https://example.net/价格了解详情。', 'See https://example.com/产品 for details.', 'zh_CN' ), 'one of two is lost' );
	// A language with spaces: the address is all of it.
	foreach ( array(
		array( 'See https://ja.wikipedia.org/wiki/眼鏡 for details.', '詳細はhttps://ja.wikipedia.org/wiki/鏡をご覧ください。', 'ja' ),
		array( 'Meet the people at https://example.com/équipe today.', 'Rencontrez l’équipe sur https://example.com/été aujourd’hui.', 'fr_FR' ),
		array( 'Order at https://müller-optik.example today.', 'Bestellen Sie noch heute unter https://möbel-casino.example.', 'de_DE' ),
	) as $c ) {
		has( 'link_changed', $from( $c[0], $c[1], 'en_US', $c[2] ), $c[1] );
	}
	not_has( 'link_changed', $from( 'See https://ja.wikipedia.org/wiki/眼鏡 for details.', '詳細はhttps://ja.wikipedia.org/wiki/眼鏡をご覧ください。', 'en_US', 'ja' ) );
} );

test( 'validator: a sign right behind an address belongs to the sentence, in every language', function () {
	$from = function ( $src, $tgt, $lang, $to ) {
		return ( new AITP_Validator( new AITP_Rules() ) )->check( $src, $tgt, AITP_Languages::info( $lang ), AITP_Languages::info( $to ) )['hard'];
	};
	// In the translation.
	foreach ( array(
		array( 'ar', 'For the complete list of our lenses visit https://www.example.com, or ask our sales team.', 'للاطلاع على القائمة الكاملة لعدساتنا تفضل بزيارة https://www.example.com، أو اسأل فريق المبيعات لدينا.' ),
		array( 'hi_IN', 'You find the complete list of our lenses at https://www.example.com/shop.', 'हमारे लेंसों की पूरी सूची आपको यहाँ मिलेगी: https://www.example.com/shop।' ),
		array( 'de_DE', 'Our shop at https://www.example.com is open all year.', 'Unser Shop unter https://www.example.com— das ganze Jahr geöffnet.' ),
		array( 'he_IL', 'Our shop at https://www.example.com is open all year.', "החנות שלנו בכתובת https://www.example.com\u{200F} פתוחה כל השנה." ),
		array( 'zh_CN', 'Visit https://www.example.com and contact our sales team at any time.', '请访问https://www.example.com，欢迎随时联系我们的销售团队。' ),
	) as $c ) {
		$h = $from( $c[1], $c[2], 'en_US', $c[0] );
		not_has( 'link_changed', $h, $c[2] );
		not_has( 'link_added', $h, $c[2] );
	}
	has( 'link_changed', $from( 'For the complete list visit https://www.example.com, or ask us.', 'للاطلاع على القائمة الكاملة تفضل بزيارة https://www.example.net، أو اسألنا.', 'en_US', 'ar' ), 'another website' );
	// In the source text.
	foreach ( array( '——', '—', '～', '|', '｜', '→', '·', '・', '★', '／', "\u{200B}", '👉', '•', '＋', '，', '。', '' ) as $sign ) {
		foreach ( array( 'https://www.example.com', 'https://www.example.com/shop', 'www.example.com' ) as $u ) {
			$src = '我们工厂所有镜片的完整价目表请见' . $u . $sign . '欢迎随时与我们的销售团队联系';
			not_has( 'link_changed', $from( $src, "You find the complete price list of all lenses from our factory at $u. Please contact our sales team at any time.", 'zh_CN', 'en_US' ), $u . $sign );
			has( 'link_changed', $from( $src, 'You find the complete price list of all lenses from our factory at ' . str_replace( 'example', 'another', $u ) . '. Please contact our sales team at any time.', 'zh_CN', 'en_US' ), 'another website: ' . $u . $sign );
		}
	}
	// "," and the like right behind the bare name of a website.
	foreach ( array( ',', ';', '!', '-', '~', '&', '+', '(' ) as $sign ) {
		foreach ( array( 'https://example.com', 'https://www.example.com', 'https://example.com/shop' ) as $u ) {
			not_has( 'link_changed', $from( '我们工厂所有镜片的完整价目表请见' . $u . $sign . '欢迎随时与我们的销售团队联系', "You find the complete price list of all lenses from our factory at $u. Please contact our sales team at any time.", 'zh_CN', 'en_US' ), $u . $sign );
		}
	}
	// A sign with another address right behind it.
	foreach ( array( '|', '｜', '•', '—', '★' ) as $sign ) {
		$src = 'The websites of our two shops: www.example.com' . $sign . 'https://second.example';
		has( 'link_changed', $from( $src, 'Les sites de nos deux boutiques : www.example.com', 'en_US', 'fr_FR' ), 'the second is lost: ' . $sign );
		has( 'link_changed', $from( $src, 'Les sites de nos deux boutiques : www.example.com' . $sign . 'https://evil.example', 'en_US', 'fr_FR' ), 'the second is another one: ' . $sign );
		not_has( 'link_changed', $from( $src, 'Les sites de nos deux boutiques : www.example.com' . $sign . 'https://second.example', 'en_US', 'fr_FR' ), $sign );
		not_has( 'link_changed', $from( $src, 'Les sites de nos deux boutiques : www.example.com et https://second.example', 'en_US', 'fr_FR' ), $sign );
	}
	// The name of a website is never cut short.
	has( 'link_changed', $from( '更多信息请访问https://www.example.中国。', 'For more information visit https://www.example.公司.', 'zh_CN', 'en_US' ) );
	has( 'link_changed', $from( '请访问https://眼镜.中国了解我们工厂所有镜片的更多信息。', 'Visit https://眼睛.中国 for more information about all lenses of our factory.', 'zh_CN', 'en_US' ) );
	not_has( 'link_changed', $from( '更多信息请访问https://www.example.com.详情请咨询我们的销售团队。', 'For more information visit https://www.example.com. Our sales team will be happy to help.', 'zh_CN', 'en_US' ), 'a sentence behind a full stop' );
	// A "-" that belongs to the address is no dash.
	has( 'link_changed', $from( 'See https://www.example.com/blue-light for details of our lenses.', 'Voir https://www.example.com/blue pour les détails de nos verres.', 'en_US', 'fr_FR' ) );
} );

test( 'languages: where a sentence goes on right behind an address', function () {
	foreach ( array( 'zh_CN' => true, 'zh_TW' => true, 'ja' => true, 'ko_KR' => true, 'th' => true, 'fr_FR' => false, 'ru_RU' => false, 'ar' => false, 'hi_IN' => false, 'en_US' => false ) as $l => $want ) {
		eq( $want, AITP_Languages::runs_on( AITP_Languages::info( $l )['script'] ), $l );
	}
} );

test( 'text: shortcodes vs bracketed words', function () {
	$p = AITP_Text::placeholder_patterns();
	eq( array( '[gallery ids="1,2"]', '[/caption]', '[number]' ), AITP_Text::matches( 'a [gallery ids="1,2"] b [/caption] c [number] d [Silicone loop]', $p ) );
} );

test( 'text: structured data detected', function () {
	ok( AITP_Text::is_structured_data( "{\n  &#8220;@context&#8221;: &#8220;https://schema.org&#8221;,\n  &#8220;@type&#8221;: &#8220;FAQPage&#8221;" ) );
	ok( AITP_Text::is_structured_data( '[{"a":1}]' ) );
	ok( ! AITP_Text::is_structured_data( '[Silicone loop] keeps glasses on' ) );
	ok( ! AITP_Text::is_structured_data( '{name} is ready' ) );
} );
