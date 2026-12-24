<?php
/**
 * Test site only. wp eval-file /e2e/agent-seed.php <seed|check|sums|twice>
 *
 * For "Let my own AI translate" (scenario group "agent").
 * seed   After pages were translated: takes the translation away from two thirds of the rows
 *        (half NULL, half empty, as both occur), leaves some in English and damages some by
 *        rule, and adds rows no AI may get: a code, structured data, a form, a part of a block
 *        taken apart, a translation by a person, a text that is far too long.
 * check  How the planted rows and the emptied ones are now.
 * sums   One checksum per language over id, status and translation (NULL and '' differ).
 * twice  In the middle of a run: a row that is changed by rule first and by the AI afterwards,
 *        while the batch of the rule repairs is the one begun later (the one before was full).
 */
global $wpdb;
$mode  = isset( $args[0] ) ? $args[0] : 'check';
$file  = WP_CONTENT_DIR . '/e2e-state/agent-seed.json';
$langs = array( 'fr_FR', 'es_MX', 'ja', 'ar', 'de_DE', 'pt_BR' );
$dict  = function ( $l ) use ( $wpdb ) {
	return $wpdb->prefix . 'trp_dictionary_en_us_' . strtolower( $l );
};
$twice = array( 'The bridge is molded as one flexible piece with the front.', 'ブリッジは前面と一体の柔軟な قطعةとして成形されています。.' );
if ( $mode === 'twice' ) {
	$wpdb->insert( $dict( 'ja' ), array( 'original' => $twice[0], 'translated' => $twice[1], 'status' => 1, 'block_type' => 0 ) );
	$id = (int) $wpdb->insert_id;
	$f  = AITP_Audit_Logic::check_row( new AITP_Validator( AITP_Settings::rules() ), $twice[0], $twice[1], AITP_Languages::info( 'en_US' ), AITP_Languages::info( 'ja' ) );
	$wpdb->insert( AITP_Schema::table( 'audit' ), array( 'kind' => 'dictionary', 'lang' => 'ja', 'row_id' => $id, 'original_hash' => sha1( $twice[0] ), 'translated_hash' => sha1( $twice[1] ), 'severity' => $f['severity'], 'codes' => implode( ',', $f['codes'] ), 'details' => wp_json_encode( $f['details'] ), 'source' => 'scan', 'state' => 'open', 'tier' => AITP_Audit_Logic::tier( $f['severity'], $f['codes'] ), 'updated_at' => current_time( 'mysql', true ) ) );
	$s = get_option( 'aitp_agent' );
	$s['rule_batch'] = 0;
	update_option( 'aitp_agent', $s, false );
	echo wp_json_encode( array( 'id' => $id, 'codes' => $f['codes'] ) );
	return;
}
if ( $mode === 'sums' ) {
	$out = array();
	foreach ( $langs as $l ) {
		$out[ $l ] = md5( implode( "\n", $wpdb->get_col( 'SELECT CONCAT(id, "|", status, "|", IF(translated IS NULL, "NULL", MD5(translated))) FROM ' . $dict( $l ) . ' WHERE original <> "' . esc_sql( $twice[0] ) . '" ORDER BY id' ) ) );
	}
	echo wp_json_encode( $out );
	return;
}
$plant = array(
	// name => lang, original, translated, status, block_type.
	'code'    => array( 'fr_FR', 'OK-A7731', null, 0, 0 ),
	'json'    => array( 'fr_FR', '{&quot;@context&quot;:&quot;https://schema.org&quot;,&quot;@type&quot;:&quot;FAQPage&quot;,&quot;name&quot;:&quot;Lens care questions&quot;}', null, 0, 0 ),
	'form'    => array( 'fr_FR', 'Tell us what you need <input type="text" name="need"> and we answer soon', null, 0, 0 ),
	'part'    => array( 'fr_FR', 'This sentence belongs to a block that was taken apart', null, 0, 2 ),
	'long'    => array( 'fr_FR', str_repeat( 'A very long text about frames and lenses. ', 520 ), null, 0, 0 ),
	'person'  => array( 'fr_FR', 'A person translated this sentence with care.', 'Une personne a traduit cette phrase avec soin.', 2, 0 ),
	'english' => array( 'ja', 'Our testing lab checks every single delivery of lenses.', 'Our testing lab checks every single delivery of lenses.', 1, 0 ),
	'elsewhere' => array( 'pt_BR', 'Our testing lab checks every single delivery of lenses.', 'Nosso laboratório verifica cada entrega de lentes.', 1, 0 ), // A text only one language has, unchanged, counts as written in that language.
	'link'    => array( 'de_DE', 'See the <a href="https://example.com/a%20b/care-guide">care guide for frames</a> before you order.', null, 0, 0 ),
	'entity'  => array( 'de_DE', 'Frames &amp; lenses for kids don&#8217;t break easily', null, 0, 0 ),
	'rule'    => array( 'ja', 'Children need lenses that block ultraviolet light.', '子供には紫外線を遮断するレンズが必要です。.', 1, 0 ),
	'sku'     => array( 'ja', 'OK-A7732', 'オーケー-A7732', 1, 0 ), // A code that was changed: known without an AI.
);
if ( $mode === 'seed' ) {
	$out = array( 'plant' => array(), 'emptied' => 0, 'english' => array() );
	foreach ( $langs as $l ) {
		$t = $dict( $l );
		$out['emptied'] += (int) $wpdb->query( "UPDATE $t SET translated = NULL, status = 0 WHERE status = 1 AND id % 3 = 0" );
		$out['emptied'] += (int) $wpdb->query( "UPDATE $t SET translated = '', status = 0 WHERE status = 1 AND id % 3 = 1" );
		// Three left in English by the engine before.
		foreach ( $wpdb->get_col( "SELECT id FROM $t WHERE status = 1 AND original NOT LIKE '%<%' AND CHAR_LENGTH(original) BETWEEN 60 AND 250 AND original LIKE '% % % % % % % %' ORDER BY id LIMIT 3" ) as $id ) {
			$wpdb->query( "UPDATE $t SET translated = original WHERE id = " . (int) $id );
			$out['english'][ $l ][] = (string) $id;
		}
	}
	foreach ( $plant as $name => $r ) {
		$t = $dict( $r[0] );
		$wpdb->delete( $t, array( 'original' => $r[1] ) );
		$wpdb->insert( $t, array( 'original' => $r[1], 'translated' => $r[2], 'status' => $r[3], 'block_type' => $r[4] ) );
		$out['plant'][ $name ] = array( 'lang' => $r[0], 'id' => (int) $wpdb->insert_id );
	}
	wp_mkdir_p( dirname( $file ) );
	file_put_contents( $file, wp_json_encode( $out ) );
	echo wp_json_encode( $out );
	return;
}
$seed = json_decode( (string) file_get_contents( $file ), true );
$out  = array( 'plant' => array(), 'open' => array(), 'done' => array(), 'wrong' => array() );
$v    = new AITP_Validator( AITP_Settings::rules() );
$si   = AITP_Languages::info( 'en_US' );
foreach ( $seed['plant'] as $name => $p ) {
	$r = $wpdb->get_row( $wpdb->prepare( 'SELECT translated, status FROM ' . $dict( $p['lang'] ) . ' WHERE id = %d', $p['id'] ), ARRAY_A );
	$out['plant'][ $name ] = array( 'text' => $r['translated'], 'status' => (int) $r['status'], 'as_it_was' => $r['translated'] === $plant[ $name ][2] && (int) $r['status'] === $plant[ $name ][3] );
}
foreach ( $langs as $l ) {
	$t  = $dict( $l );
	$ti = AITP_Languages::info( $l );
	$out['open'][ $l ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t WHERE " . AITP_Agent::NEW_SQL );
	$out['done'][ $l ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t WHERE status = 1" );
	foreach ( $wpdb->get_results( "SELECT id, original, translated FROM $t WHERE status = 1", ARRAY_A ) as $r ) {
		$f = AITP_Audit_Logic::check_row( $v, $r['original'], $r['translated'], $si, $ti );
		if ( $f && AITP_Audit_Logic::tier( $f['severity'], $f['codes'] ) === 'a' ) {
			$out['wrong'][] = $l . ':' . $r['id'] . ':' . implode( ',', $f['codes'] );
		}
	}
}
echo wp_json_encode( $out );
