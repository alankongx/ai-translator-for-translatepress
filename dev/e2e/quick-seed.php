<?php
/**
 * Test site only. wp eval-file /e2e/quick-seed.php <seed|check>
 *
 * seed   Adds machine translations with the damage a rule repairs (a number cut off at the
 *        start, a doubled full stop), next to rows that must never be touched: a manual
 *        translation, a good row, and one where something else is wrong too. In rows of
 *        translated pages: three doubled full stops (ja), two left in English (fr_FR).
 * check  Current text and status of every planted row.
 */
global $wpdb;
$mode = isset( $args[0] ) ? $args[0] : 'check';
$file = WP_CONTENT_DIR . '/e2e-state/quick-seed.json';
$dict = function ( $l ) use ( $wpdb ) {
	return $wpdb->prefix . 'trp_dictionary_en_us_' . strtolower( $l );
};
$long = str_repeat( 'これは別の段落の長い翻訳で、見出しとは関係がありません', 6 );
$rows = array(
	// name => lang, original, damaged translation, repaired translation ('' = a rule must not change it), status.
	'lead'     => array( 'de_DE', '4. Official source for the mandatory drop ball test of lenses.', 'Offizielle Quelle für den obligatorischen Kugelfalltest von Gläsern.', '4. Offizielle Quelle für den obligatorischen Kugelfalltest von Gläsern.', 1 ),
	'decimal'  => array( 'ar', '0.4 mm', '4 مم', '0.4 مم', 1 ),
	'thousand' => array( 'es_MX', '1,000+ pcs per color', '000+ uds por color', '1.000+ uds por color', 1 ),
	'period'   => array( 'ja', 'Children need lenses that block ultraviolet light.', '子供には紫外線を遮断するレンズが必要です。.', '子供には紫外線を遮断するレンズが必要です。', 1 ),
	'both'     => array( 'ja', '5. Background on the impact-resistant lens material.', '耐衝撃性レンズ素材の背景です。.', '5. 耐衝撃性レンズ素材の背景です。', 1 ),
	'changed'  => array( 'ja', 'Flexible frames return to their shape after bending.', '柔軟なフレームは曲げた後も元の形に戻ります。.', '', 1 ), // Edited after the check.
	'accepted' => array( 'ja', 'Each pair is checked by hand before packing.', '各ペアは梱包前に手作業で検査されます。.', '', 1 ), // On the accepted list.
	'manual'   => array( 'ja', 'Our factory opened in the year two thousand ten.', '当社の工場は二千十年に開業しました。.', '', 2 ),
	'good'     => array( 'ja', 'Soft nose pads keep the frame in place.', '柔らかいノーズパッドがフレームを固定します。', '', 1 ),
	'more'     => array( 'ja', 'Kids sunglasses buying guide.', $long . '。.', $long . '。', 1 ), // Repaired by rule, and still far too long.
);
if ( $mode === 'seed' ) {
	$out = array();
	foreach ( $rows as $name => $r ) {
		$t = $dict( $r[0] );
		$wpdb->delete( $t, array( 'original' => $r[1] ) );
		$wpdb->insert( $t, array( 'original' => $r[1], 'translated' => $r[2], 'status' => $r[4] ) );
		$out[ $name ] = array( 'lang' => $r[0], 'id' => (int) $wpdb->insert_id, 'original' => $r[1], 'bad' => $r[2], 'fixed' => $r[3], 'status' => $r[4] );
	}
	// Rows of real pages (the pages were translated before): three get the doubled full stop,
	// two are left in English, which only the AI repairs.
	$t = $dict( 'ja' );
	foreach ( $wpdb->get_results( "SELECT id, original, translated FROM $t WHERE status = 1 AND original LIKE '%.' AND translated LIKE '%.' AND translated NOT LIKE '%..' AND original NOT LIKE '%<%' AND CHAR_LENGTH(original) BETWEEN 40 AND 250 ORDER BY id LIMIT 3", ARRAY_A ) as $i => $r ) {
		$fixed = substr( $r['translated'], 0, -1 ) . '。';
		$wpdb->update( $t, array( 'translated' => $fixed . '.' ), array( 'id' => $r['id'] ) );
		$out[ 'page' . ( $i + 1 ) ] = array( 'lang' => 'ja', 'id' => (int) $r['id'], 'original' => $r['original'], 'bad' => $fixed . '.', 'fixed' => $fixed, 'status' => 1 );
	}
	$t = $dict( 'fr_FR' );
	foreach ( $wpdb->get_results( "SELECT id, original, translated FROM $t WHERE status = 1 AND original NOT LIKE '%<%' AND CHAR_LENGTH(original) BETWEEN 60 AND 250 AND original LIKE '% % % % % % % %' ORDER BY id LIMIT 2", ARRAY_A ) as $i => $r ) {
		$wpdb->update( $t, array( 'translated' => $r['original'] ), array( 'id' => $r['id'] ) );
		$out[ 'ai' . ( $i + 1 ) ] = array( 'lang' => 'fr_FR', 'id' => (int) $r['id'], 'original' => $r['original'], 'bad' => $r['original'], 'fixed' => $r['translated'], 'status' => 1 );
	}
	wp_mkdir_p( dirname( $file ) );
	file_put_contents( $file, wp_json_encode( $out ) );
	echo wp_json_encode( array( 'rows' => $out ) );
	return;
}
$seed = json_decode( (string) file_get_contents( $file ), true );
$audit = AITP_Schema::table( 'audit' );
$out  = array();
foreach ( $seed as $name => $s ) {
	$r = $wpdb->get_row( $wpdb->prepare( 'SELECT translated, status FROM ' . $dict( $s['lang'] ) . ' WHERE id = %d', $s['id'] ), ARRAY_A );
	$f = $wpdb->get_row( $wpdb->prepare( "SELECT id, state, tier, codes, batch FROM $audit WHERE kind = 'dictionary' AND lang = %s AND row_id = %d", $s['lang'], $s['id'] ), ARRAY_A );
	$out[ $name ] = array(
		'is_bad'   => $r && $r['translated'] === $s['bad'],
		'is_fixed' => $r && $s['fixed'] !== '' && $r['translated'] === $s['fixed'],
		'status'   => $r ? (int) $r['status'] : -1,
		'text'     => $r ? mb_substr( (string) $r['translated'], 0, 60 ) : null,
		'md5'      => $r ? md5( (string) $r['translated'] ) : '',
		'bad_md5'  => md5( $s['bad'] ),
		'finding'  => $f ? $f['state'] . ':' . $f['tier'] . ':' . $f['codes'] : '',
		'fid'      => $f ? (int) $f['id'] : 0,
		'batch'    => $f ? (int) $f['batch'] : 0,
	);
}
echo wp_json_encode( array( 'rows' => $out, 'quick' => AITP_Audit::quick_count(), 'quick_only' => AITP_Audit::quick_count( true ) ) );
