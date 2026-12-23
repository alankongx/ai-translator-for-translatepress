<?php
/** wp eval-file /e2e/reset.php — empties test translations (TranslatePress dictionaries of the test site) and plugin state. */
// Switches of the test site that an interrupted group may have left on (a page cache would
// serve old pages to every group after it).
foreach ( array( 'aitp_e2e_page_cache', 'aitp_e2e_few_probe', 'aitp_e2e_ldjson', 'aitp_e2e_block_visits' ) as $o ) {
	delete_option( $o );
}
array_map( 'unlink', glob( WP_CONTENT_DIR . '/e2e-cache/*.html' ) ?: array() );

global $wpdb;
foreach ( $wpdb->get_col( "SHOW TABLES LIKE '{$wpdb->prefix}trp_dictionary_%'" ) as $t ) {
	$wpdb->query( "TRUNCATE TABLE $t" );
}
foreach ( array( 'trp_machine_translation_locks', 'aitp_cache', 'aitp_failures', 'aitp_review', 'aitp_log' ) as $t ) {
	$wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}$t" );
}
update_option( 'trp_machine_translation_counter', 0 );
delete_option( 'aitp_breaker' );
delete_option( 'aitp_caps' );
echo "reset\n";
