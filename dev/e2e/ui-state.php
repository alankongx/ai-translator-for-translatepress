<?php
// Test bench only: the card of "my own AI" in a phase, for a look at the page. wp eval-file /e2e/ui-state.php <phase>
$p = isset( $args[0] ) ? $args[0] : '';
if ( $p === 'connect' ) { echo wp_json_encode( AITP_Agent::connect( 'codex', 1 ) ? 'connected' : 'no' ); return; }
$s = get_option( 'aitp_agent' );
$s = is_array( $s ) ? $s : array();
$s = array_merge( $s, array( 'phase' => $p, 'halt' => '', 'trusted' => $p === 'trial' || $p === 'look' ? 0 : 1, 'run' => time() - 1800, 'ended' => in_array( $p, array( 'done', 'undone' ), true ) ? time() - 60 : 0, 'limit' => $p === 'limit' ? 1000 : 0, 'leg' => $p === 'limit' ? 1000 : 320, 'fixed' => 1240, 'added' => 5308, 'copied' => 1290, 'rule' => 12, 'back' => 33, 'gave_up' => 4, 'last' => time() - 20, 'tool' => 'codex', 'by' => 1, 'lang' => 'fr_FR' ) );
if ( $p === 'undone' ) { $s['undo'] = array( 'left' => array(), 'restored' => 6548, 'stuck' => 0, 'idle' => 0, 'later' => 0 ); }
update_option( 'aitp_agent', $s, false );
echo $p;
