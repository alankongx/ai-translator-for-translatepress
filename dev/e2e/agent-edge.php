<?php
/**
 * Test site only. wp eval-file /e2e/agent-edge.php [case]
 *
 * What may go wrong while the owner's own AI translates (scenario group "agentedge"): requests that
 * end in the middle, a database that takes nothing, many packs at once, texts stored twice, somebody
 * rolling back meanwhile … Empties the dictionaries, plants its own few rows for every case and makes
 * the calls of the tools inside this process. One JSON object: case => what happened.
 */
global $wpdb;
$only  = isset( $args[0] ) ? (string) $args[0] : '';
$admin = (int) get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->ID;
wp_set_current_user( $admin );
$wpdb->suppress_errors( true );

$dict  = function ( $l ) use ( $wpdb ) { return $wpdb->prefix . 'trp_dictionary_en_us_' . strtolower( $l ); };
$src   = function ( $n ) { return "Our team checks every pair of lenses with number $n before the parcel leaves the warehouse."; };
$dst   = function ( $n, $l ) {
	return $l === 'ja' ? "当社のチームは、荷物が倉庫を出る前に番号{$n}のレンズをすべて確認します。" : "Notre équipe vérifie chaque paire de verres portant le numéro $n avant que le colis ne quitte l'entrepôt.";
};
$plant = function ( $l, $original, $translated, $status, $block = 0 ) use ( $wpdb, $dict ) {
	$wpdb->insert( $dict( $l ), array( 'original' => $original, 'translated' => $translated, 'status' => $status, 'block_type' => $block ) );
	return (int) $wpdb->insert_id;
};
$plain = function ( $l, $from, $count ) use ( $plant, $src ) {
	for ( $i = 0; $i < $count; $i++ ) {
		$plant( $l, $src( $from + $i ), $i % 2 ? null : '', 0 );
	}
};
$fresh = function () use ( $wpdb, $dict ) {
	foreach ( AITP_Queue::tp_languages() as $l ) {
		$wpdb->query( 'TRUNCATE ' . $dict( $l ) );
	}
	foreach ( array( 'audit', 'repair', 'batches', 'tasks', 'review', 'protect', 'journal' ) as $t ) {
		$wpdb->query( 'TRUNCATE ' . AITP_Schema::table( $t ) );
	}
	foreach ( array( 'aitp_agent', 'aitp_agent_keys', 'aitp_agent_old', 'aitp_agent_todo', 'aitp_agent_lock', 'aitp_agent_count', 'aitp_write_lock', 'aitp_fixall', 'aitp_autofix_state', 'aitp_audit_state', 'aitp_audit_lock', 'aitp_recheck' ) as $o ) {
		delete_option( $o );
	}
	delete_transient( 'aitp_agent_badkey' );
	wp_clear_scheduled_hook( 'aitp_agent_purge' );
};
$connect = function ( $tool = 'claude' ) use ( $admin ) {
	return (string) AITP_Agent::connect( $tool, $admin )['key'];
};
$trust = function () { // As if the owner had looked at the first texts.
	$s            = AITP_Agent::state();
	$s['trusted'] = 1;
	$s['phase']   = 'rest';
	update_option( 'aitp_agent', $s, false );
};
$answer = function ( array $p ) use ( $dst ) {
	$out = array();
	foreach ( $p['items'] as $i ) {
		$out[] = array( 'id' => $i['id'], 'text' => preg_replace_callback( '~Our team checks every pair of lenses with number (\d+) before the parcel leaves the warehouse\.~', function ( $m ) use ( $dst, $p ) { return $dst( (int) $m[1], $p['code'] ); }, $i['text'] ) );
	}
	return $out;
};
$submit = function ( array $p, $key ) use ( $answer ) {
	return AITP_Agent::call( 'submit', array( 'pack' => $p['pack'], 'translations' => $answer( $p ) ), $key );
};
// Until told to stop. How often each text was handed out goes to $seen.
$work = function ( $key, &$seen = array(), $max = 60 ) use ( $submit ) {
	$r = AITP_Agent::call( 'next', array(), $key );
	$p = $r;
	for ( $n = 0; $n < $max && ( isset( $p['pack'] ) || ! empty( $p['wait'] ) ); $n++ ) {
		if ( ! isset( $p['pack'] ) ) {
			$r = AITP_Agent::call( 'next', array(), $key );
			$p = $r;
			continue;
		}
		foreach ( $p['items'] as $i ) {
			$k          = $p['code'] . ':' . $i['id'];
			$seen[ $k ] = ( isset( $seen[ $k ] ) ? $seen[ $k ] : 0 ) + 1;
		}
		$r = $submit( $p, $key );
		$p = isset( $r['next'] ) ? $r['next'] : ( isset( $r['wait'] ) ? $r : array() );
	}
	return $r + array( 'calls' => $n );
};
$scan = function () {
	AITP_Audit::start_scan();
	while ( AITP_Audit::step( 20 )['result'] === 'running' ) {
		continue;
	}
};
$done = function ( $l ) use ( $wpdb, $dict ) { return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $dict( $l ) . ' WHERE status = 1' ); };
$sums = function () use ( $wpdb, $dict ) {
	$out = '';
	foreach ( AITP_Queue::tp_languages() as $l ) {
		$out .= implode( "\n", $wpdb->get_col( 'SELECT CONCAT(id, "|", status, "|", IF(translated IS NULL, "NULL", MD5(translated))) FROM ' . $dict( $l ) . ' ORDER BY id' ) ) . "\n\n";
	}
	return md5( $out );
};
$undo = function () {
	AITP_Agent::undo_start();
	for ( $i = 0; $i < 20 && ! AITP_Agent::undo_step( 10 ); $i++ ) {
		continue;
	}
	return AITP_Agent::state()['undo'];
};
$waiting = function () use ( $wpdb ) { return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . AITP_Schema::table( 'repair' ) . " WHERE restored = ''" ); };
$card = function () use ( $admin ) {
	AITP_Admin::owner_language( $admin );
	ob_start();
	AITP_Admin_Agent::card();
	$h = (string) ob_get_clean();
	return array( 'stage' => preg_match( '~data-stage="(\w*)"~', $h, $m ) ? $m[1] : '', 'text' => mb_substr( trim( (string) preg_replace( '~\s+~', ' ', wp_strip_all_tags( str_replace( '<', ' <', $h ) ) ) ), 0, 260 ), 'buttons' => preg_match_all( '~name="do" value="([a-z_]+)"~', $h, $m ) ? array_values( array_unique( $m[1] ) ) : array() );
};
// The request ends at the nth query of this kind.
$die_at = function ( $begins, $nth, $fn ) {
	$n = 0;
	$f = function ( $q ) use ( $begins, $nth, &$n ) {
		if ( strpos( $q, $begins ) === 0 && ++$n === $nth ) {
			throw new Exception( 'dies here' );
		}
		return $q;
	};
	add_filter( 'query', $f );
	try {
		$fn();
		$died = false;
	} catch ( Exception $e ) {
		$died = true;
	}
	remove_filter( 'query', $f );
	return $died;
};
// The database refuses some queries.
$refuse = function ( $test ) {
	$f = function ( $q ) use ( $test ) { return $test( $q ) ? 'INSERT INTO no_such_table VALUES (1)' : $q; };
	add_filter( 'query', $f );
	return function () use ( $f ) { remove_filter( 'query', $f ); };
};
$repair = AITP_Schema::table( 'repair' );
$audit  = AITP_Schema::table( 'audit' );

$cases = array(

	// A request dies while it saves a pack. The tool hands the pack in again; "undo" puts everything back.
	'died'      => function () use ( $fresh, $plain, $connect, $submit, $die_at, $dict, $done, $sums, $undo, $waiting ) {
		$out = array();
		foreach ( array( 'again', 'pause', 'undo' ) as $then ) {
			$fresh();
			$plain( 'fr_FR', 1000, 60 );
			$was = $sums();
			$key = $connect();
			$p   = $submit( AITP_Agent::call( 'next', array(), $key ), $key )['next']; // One pack went well before.
			AITP_Agent::pause();
			AITP_Agent::go_on(); // A new batch begins with the next one.
			$o = array( 'died' => $die_at( 'UPDATE `' . $dict( 'fr_FR' ), 7, function () use ( $submit, $p, $key ) { $submit( $p, $key ); } ), 'on_the_site' => $done( 'fr_FR' ), 'stage' => AITP_Agent::stage() );
			if ( $then === 'again' ) {
				$r              = $submit( $p, $key );
				$o['again']     = array( 'saved' => $r['saved'], 'next' => isset( $r['next'] ) );
				$o['now']       = $done( 'fr_FR' );
				$o['counted']   = AITP_Agent::state()['added'];
			} elseif ( $then === 'pause' ) {
				AITP_Agent::pause();
				$o['counted'] = AITP_Agent::state()['added'];
			}
			$u                = $undo();
			$o['restored']    = $u['restored'];
			$o['as_before']   = $sums() === $was;
			$o['not_undone']  = $waiting();
			$out[ $then ]     = $o;
		}
		return $out;
	},

	// The same while the site repairs by rule, with the first pack after the trial.
	'died_rule' => function () use ( $fresh, $plant, $src, $dst, $scan, $connect, $trust, $die_at, $dict, $sums, $undo, $waiting ) {
		$fresh();
		for ( $i = 0; $i < 12; $i++ ) {
			$plant( 'ja', $src( 3000 + $i ), $dst( 3000 + $i, 'ja' ) . '.', 1 );
		}
		$scan();
		$was = $sums();
		$key = $connect();
		$trust();
		$died = $die_at( 'UPDATE `' . $dict( 'ja' ), 5, function () use ( $key ) { AITP_Agent::call( 'next', array(), $key ); } );
		$n    = $waiting();
		$u    = $undo();
		return array( 'died' => $died, 'changed' => $n, 'restored' => $u['restored'], 'as_before' => $sums() === $was, 'not_undone' => $waiting() );
	},

	// A request dies while it looks for the next pack: the one handed in counts.
	'died_next' => function () use ( $fresh, $plain, $connect, $submit, $die_at, $dict, $done ) {
		$fresh();
		$plain( 'fr_FR', 1000, 60 );
		$key  = $connect();
		$p    = AITP_Agent::call( 'next', array(), $key );
		$died = $die_at( 'SELECT id, original, translated, status, original_id FROM `' . $dict( 'fr_FR' ), 1, function () use ( $submit, $p, $key ) { $submit( $p, $key ); } );
		$s    = AITP_Agent::state();
		$r    = $submit( $p, $key );
		return array( 'died' => $died, 'counted' => $s['added'], 'saved' => $done( 'fr_FR' ), 'again' => array( 'saved' => $r['saved'], 'known' => isset( $r['note'] ), 'next' => isset( $r['next'] ) ) );
	},

	// Nothing can be backed up: it stops at once, and goes on by itself when that works again.
	'no_backup' => function () use ( $fresh, $plain, $connect, $trust, $submit, $refuse, $repair, $done, $card, $work ) {
		$fresh();
		$plain( 'fr_FR', 1000, 90 );
		$key = $connect();
		$trust();
		$p    = AITP_Agent::call( 'next', array(), $key );
		$okay = $refuse( function ( $q ) use ( $repair ) { return strpos( $q, "INSERT INTO `$repair`" ) === 0; } );
		$r    = $submit( $p, $key );
		$more = AITP_Agent::call( 'next', array(), $key );
		$s    = AITP_Agent::state();
		$c    = $card();
		$okay();
		$again = $submit( $p, $key );
		$seen  = array();
		$end   = $work( $key, $seen );
		return array( 'first' => array( 'saved' => $r['saved'], 'not_saved' => $r['not_saved'], 'stop' => $r['stop'], 'say' => $r['say'] ), 'more' => array( 'stop' => ! empty( $more['stop'] ), 'pack' => isset( $more['pack'] ) ), 'phase' => $s['phase'], 'gave_up' => $s['gave_up'], 'card' => $c, 'again' => array( 'saved' => $again['saved'], 'next' => isset( $again['next'] ) ), 'all' => $done( 'fr_FR' ), 'end' => AITP_Agent::state()['phase'] );
	},

	// One single text cannot be backed up: left for a person, the others go on.
	'one_row'   => function () use ( $fresh, $plain, $connect, $trust, $refuse, $repair, $done, $work ) {
		$fresh();
		$plain( 'fr_FR', 1000, 90 );
		$key = $connect();
		$trust();
		$okay = $refuse( function ( $q ) use ( $repair ) { return strpos( $q, "INSERT INTO `$repair`" ) === 0 && strpos( $q, 'number 1041 ' ) !== false; } );
		$seen = array();
		$end  = $work( $key, $seen );
		$okay();
		$left = AITP_Agent::given_up();
		return array( 'saved' => $done( 'fr_FR' ), 'end' => AITP_Agent::state()['phase'], 'most' => max( $seen ), 'left' => array_map( function ( $c ) { return $c['c']; }, $left ) );
	},

	// The list of what was handed out cannot be written: nothing is handed out.
	'no_list'   => function () use ( $fresh, $plain, $connect, $refuse, $done, $work ) {
		$fresh();
		$plain( 'fr_FR', 1000, 40 );
		$key  = $connect();
		$okay = $refuse( function ( $q ) { return strpos( $q, 'INSERT IGNORE INTO ' . AITP_Schema::table( 'tasks' ) ) === 0; } );
		$r    = AITP_Agent::call( 'next', array(), $key );
		$okay();
		$seen = array();
		$end  = $work( $key, $seen );
		return array( 'stop' => ! empty( $r['stop'] ), 'pack' => isset( $r['pack'] ), 'say' => $r['say'], 'afterwards' => $done( 'fr_FR' ), 'most' => max( $seen ) );
	},

	// Many packs asked for before the first is handed in: not past the trial, not past the limit.
	'many'      => function () use ( $fresh, $plain, $connect, $submit, $done ) {
		$fresh();
		$plain( 'fr_FR', 1000, 300 );
		$key  = $connect();
		$take = function ( $n ) use ( $key ) {
			$packs = array();
			$notes = 0;
			for ( $i = 0; $i < $n; $i++ ) {
				$p = AITP_Agent::call( 'next', array(), $key );
				if ( isset( $p['pack'] ) ) {
					$packs[ $p['pack'] ] = $p;
					$notes              += isset( $p['note'] ) ? 1 : 0;
				}
			}
			return array( $packs, $notes );
		};
		$count = function ( array $packs ) { return array_sum( array_map( function ( $p ) { return count( $p['items'] ); }, $packs ) ); };
		list( $packs, $notes ) = $take( 20 );
		foreach ( $packs as $p ) {
			$submit( $p, $key );
		}
		$out = array( 'trial' => array( 'texts' => $count( $packs ), 'told' => $notes, 'saved' => $done( 'fr_FR' ), 'phase' => AITP_Agent::state()['phase'] ) );
		AITP_Agent::set_limit( 40 );
		AITP_Agent::go_on();
		list( $packs, $notes ) = $take( 10 );
		$other = $connect( 'codex' );
		$x     = AITP_Agent::call( 'next', array(), $other );
		foreach ( $packs as $p ) {
			$submit( $p, $key );
		}
		$out['limit'] = array( 'texts' => $count( $packs ), 'told' => $notes, 'saved' => $done( 'fr_FR' ) - 50, 'phase' => AITP_Agent::state()['phase'], 'another_tool' => array( 'stop' => ! empty( $x['stop'] ), 'say' => $x['say'] ) );
		AITP_Agent::set_limit( 0 );
		list( $packs, $notes ) = $take( 25 );
		$out['free'] = array( 'packs' => count( $packs ), 'told' => $notes, 'different' => count( array_unique( array_merge( ...array_values( array_map( function ( $p ) { return wp_list_pluck( $p['items'], 'id' ); }, $packs ) ) ) ) ) === $count( $packs ) );
		return $out;
	},

	// Fewer texts than the trial holds, and some that only need a rule or are known: all is done at the end.
	'small'     => function () use ( $fresh, $plain, $plant, $src, $dst, $scan, $connect, $work, $dict, $card, $undo, $sums, $wpdb ) {
		$fresh();
		$plain( 'fr_FR', 1000, 20 );
		for ( $i = 0; $i < 6; $i++ ) {
			$plant( 'ja', $src( 5000 + $i ), $dst( 5000 + $i, 'ja' ) . '.', 1 );
		}
		for ( $i = 0; $i < 4; $i++ ) {
			$plant( 'ja', 'OK-A77' . ( 30 + $i ), 'オーケー-A77' . ( 30 + $i ), 1 );
		}
		$scan();
		AITP_Agent::count_step( 5 );
		$was = $sums();
		$key = $connect();
		$end = $work( $key );
		$s   = AITP_Agent::state();
		$out = array( 'end' => $end['say'], 'phase' => $s['phase'], 'added' => $s['added'], 'rule' => $s['rule'], 'left' => array_sum( AITP_Agent::todo()['fix'] ) + array_sum( AITP_Agent::todo()['new'] ), 'by_rule_left' => AITP_Audit::quick_count(), 'codes' => $wpdb->get_col( 'SELECT translated FROM ' . $dict( 'ja' ) . " WHERE original LIKE 'OK-A77%' ORDER BY id" ), 'card' => $card() );
		$undo();
		$out['as_before'] = $sums() === $was;
		return $out;
	},

	// Little for the AI, much to repair by rule, in two batches; and somebody else is changing translations meanwhile.
	'rule_only' => function () use ( $fresh, $plain, $src, $dst, $scan, $connect, $trust, $submit, $work, $sums, $undo, $wpdb, $dict ) {
		$fresh();
		$vals = array();
		for ( $i = 0; $i < 700; $i++ ) {
			$vals[] = $wpdb->prepare( '(%s,%s,1,0)', $src( 5000 + $i ), $dst( 5000 + $i, 'ja' ) . '.' );
		}
		$wpdb->query( 'INSERT INTO ' . $dict( 'ja' ) . ' (original, translated, status, block_type) VALUES ' . implode( ',', $vals ) );
		$plain( 'fr_FR', 100, 5 );
		$scan();
		$was = $sums();
		$out = array( 'found' => AITP_Audit::quick_count() );
		$key = $connect();
		$trust();
		AITP_Lock::acquire( AITP_Audit::WRITE_LOCK, 60, 'repair' ); // Another request changes translations.
		$p = AITP_Agent::call( 'next', array(), $key );
		$b = $submit( $p, $key );
		$out['busy'] = array( 'wait' => ! empty( $b['wait'] ), 'saved' => $b['saved'], 'still_out' => count( $p['items'] ) );
		AITP_Lock::release( AITP_Audit::WRITE_LOCK );
		AITP_Agent::call( 'next', array(), $key ); // The first 300.
		$s               = AITP_Agent::state();
		$out['step']     = $s['rule'];
		$s['rule_batch'] = 0; // As if the batch were full.
		update_option( 'aitp_agent', $s, false );
		$submit( $p, $key );
		$end   = $work( $key );
		$s     = AITP_Agent::state();
		$out  += array( 'left' => AITP_Audit::quick_count(), 'rule' => $s['rule'], 'added' => $s['added'], 'phase' => $s['phase'], 'batches' => count( $s['batches'] ), 'examples' => array_values( array_unique( wp_list_pluck( AITP_Agent::samples( 10 ), 'lang' ) ) ) );
		$first = min( $s['rules'] );
		$r     = AITP_Audit::rollback( $first ); // The first of the two, not the one filled last.
		$s     = AITP_Agent::state();
		$out['one_back'] = array( 'restored' => $r['restored'], 'rule' => $s['rule'], 'added' => $s['added'], 'fixed' => $s['fixed'], 'phase' => $s['phase'] );
		$u = $undo();
		$out['as_before'] = $sums() === $was;
		return $out;
	},

	// The same text in several rows. What a visitor sees is what TranslatePress picks.
	'twins'     => function () use ( $fresh, $plant, $src, $dst, $connect, $work, $dict, $wpdb ) {
		$fresh();
		$person = 'Une phrase que quelqu’un a écrite avec soin, numéro 1.';
		$plant( 'fr_FR', $src( 1 ), null, 0 );
		$plant( 'fr_FR', $src( 1 ), $person, 2 );
		$plant( 'fr_FR', $src( 2 ), null, 0 );
		$plant( 'fr_FR', $src( 2 ), $dst( 2, 'fr_FR' ), 1 );
		$plant( 'fr_FR', $src( 2 ), '', 0 );
		$plant( 'fr_FR', $src( 3 ), null, 0 );
		$plant( 'fr_FR', $src( 3 ), '', 0 );
		$plant( 'fr_FR', $src( 3 ), null, 0 );
		$plant( 'fr_FR', strtoupper( $src( 3 ) ), null, 0 ); // Another text, though the database calls it equal.
		$plant( 'fr_FR', $src( 4 ), null, 0 );
		AITP_Agent::count_step( 5 );
		$todo = AITP_Agent::todo()['new'];
		$key  = $connect();
		$p    = AITP_Agent::call( 'next', array(), $key );
		$plant( 'fr_FR', $src( 4 ), $person, 2 ); // A person writes one while the pack is out.
		$texts = wp_list_pluck( $p['items'], 'text' );
		$r     = AITP_Agent::call( 'submit', array( 'pack' => $p['pack'], 'translations' => array_map( function ( $i ) use ( $dst ) { preg_match( '~\d+~', $i['text'], $m ); return array( 'id' => $i['id'], 'text' => $i['text'] === strtoupper( $i['text'] ) ? mb_strtoupper( $dst( (int) $m[0], 'fr_FR' ) ) : $dst( (int) $m[0], 'fr_FR' ) ); }, $p['items'] ) ), $key );
		$seen  = array();
		foreach ( array( 1, 2, 3, 4 ) as $n ) {
			$d          = TRP_Translate_Press::get_trp_instance()->get_component( 'query' )->get_existing_translations( array( $src( $n ) ), 'fr_FR' );
			$d          = reset( $d );
			$seen[ $n ] = $d ? $d->translated : null;
		}
		sort( $texts );
		return array( 'counted' => $todo['fr_FR'], 'handed_out' => $texts, 'saved' => $r['saved'], 'visitors_see_the_person' => $seen[1] === $person && $seen[4] === $person, 'others_shown' => $seen[2] === $dst( 2, 'fr_FR' ) && $seen[3] === $dst( 3, 'fr_FR' ), 'empty_ones' => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $dict( 'fr_FR' ) . ' WHERE status = 0' ) );
	},

	// The owner rolls repairs back on the repair page while the AI is at work: it waits.
	'rollback'  => function () use ( $fresh, $plain, $plant, $src, $dst, $scan, $connect, $trust, $submit, $done, $card, $work, $wpdb, $dict ) {
		$fresh();
		$plain( 'fr_FR', 1000, 90 );
		$key = $connect();
		$trust();
		$r     = $submit( AITP_Agent::call( 'next', array(), $key ), $key );
		$batch = AITP_Agent::state()['batch'];
		$b     = AITP_Audit::rollback( $batch );
		$x     = AITP_Agent::call( 'next', array(), $key );
		$s     = AITP_Agent::state();
		$out   = array( 'saved' => $r['saved'], 'restored' => $b['restored'], 'keys' => array_keys( $b ), 'phase' => $s['phase'], 'counted' => $s['added'], 'told' => ! empty( $x['stop'] ), 'on_the_site' => $done( 'fr_FR' ), 'is_paused' => AITP_Agent::is_paused() );
		// The pack that came with the answer is still taken; those put back are done when the owner says so.
		$out['in_hand'] = $submit( $r['next'], $key )['saved'];
		AITP_Agent::go_on();
		$work( $key );
		$out['after_go_on'] = $done( 'fr_FR' );
		// A repair by rule from before, not of this run.
		$fresh();
		$plant( 'ja', $src( 1 ), $dst( 1, 'ja' ) . '.', 1 );
		$scan();
		$q   = AITP_Audit::quick_fix();
		$key = $connect();
		$trust();
		AITP_Agent::call( 'status', array(), $key );
		$b   = AITP_Audit::rollback( $q['batch'] );
		$x   = AITP_Agent::call( 'next', array(), $key );
		$out['another_batch'] = array( 'restored' => $b['restored'], 'told' => ! empty( $x['stop'] ), 'phase' => AITP_Agent::state()['phase'], 'stays' => substr( (string) $wpdb->get_var( 'SELECT translated FROM ' . $dict( 'ja' ) ), -1 ) === '.' );
		return $out;
	},

	// "Undo" in two goes: rows that waited for the batch done in the first one are put back in the second.
	'since'     => function () use ( $fresh, $plant, $src, $dst, $repair, $dict, $waiting, $wpdb ) {
		$fresh();
		$old = $dst( 1, 'ja' ) . '.';
		$id  = $plant( 'ja', $src( 1 ), $old, 1 );
		$row = function ( $batch, $was ) use ( $wpdb, $repair, $id, $src ) { $wpdb->insert( $repair, array( 'batch' => $batch, 'kind' => 'dictionary', 'lang' => 'ja', 'row_id' => $id, 'finding_id' => 0, 'original' => $src( 1 ), 'translated' => $was, 'status' => 1, 'exact' => 1, 'created_at' => current_time( 'mysql', true ) ) ); };
		// The AI's batch 1000 was begun first and changed the row last.
		AITP_Batches::save( 1000, array( 'time' => time(), 'state' => 'done', 'auto' => 0, 'agent' => 1, 'reset' => 1, 'journal' => 0 ) );
		AITP_Batches::save( 2000, array( 'time' => time(), 'state' => 'done', 'auto' => 0, 'quick' => 1, 'reset' => 1, 'journal' => 0 ) );
		$row( 2000, $old );
		$row( 1000, rtrim( $old, '.' ) );
		$wpdb->update( $dict( 'ja' ), array( 'translated' => $dst( 1, 'ja' ) . 'x' ), array( 'id' => $id ) );
		$one = AITP_Audit::rollback( 2000 ); // The first go got only this far.
		$two = AITP_Audit::rollback_since( time() - 60, false, 20 );
		return array( 'first' => array( $one['restored'], $one['newer'] ), 'second' => array( $two['restored'], $two['left'] ), 'as_before' => $wpdb->get_var( 'SELECT translated FROM ' . $dict( 'ja' ) ) === $old, 'not_undone' => $waiting() );
	},

	// Hundreds of texts that need no AI lie on top during the trial: they are not gone through with every pack.
	'trial'     => function () use ( $fresh, $plant, $src, $scan, $connect, $wpdb, $dict ) {
		$fresh();
		for ( $i = 0; $i < 25; $i++ ) { // Left in English.
			$plant( 'ja', $src( 100 + $i ), $src( 100 + $i ), 1 );
			$plant( 'fr_FR', $src( 100 + $i ), "Notre équipe vérifie chaque paire de verres, numéro " . ( 100 + $i ) . ", avant que le colis ne parte.", 1 );
		}
		for ( $i = 0; $i < 600; $i++ ) {
			$plant( 'ja', 'OK-B' . ( 1000 + $i ), 'オーケー-B' . ( 1000 + $i ), 1 );
		}
		$scan();
		$key = $connect();
		$n   = 0;
		$f   = function ( $q ) use ( &$n ) { $n++; return $q; };
		add_filter( 'query', $f );
		$calls = array();
		$sizes = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$n       = 0;
			$p       = AITP_Agent::call( 'next', array( 'language' => 'ja' ), $key );
			$calls[] = $n;
			$sizes[] = isset( $p['items'] ) ? count( $p['items'] ) : 0;
		}
		remove_filter( 'query', $f );
		return array( 'queries' => $calls, 'texts' => $sizes, 'rule' => AITP_Agent::state()['rule'] );
	},

	// The same tool is connected again while a pack is out; another tool is connected while one works.
	'connect'   => function () use ( $fresh, $plain, $connect, $submit, $card ) {
		$fresh();
		$plain( 'fr_FR', 1000, 10 ); // Exactly one pack.
		$old = $connect();
		$p   = AITP_Agent::call( 'next', array(), $old );
		$new = $connect();
		$q   = AITP_Agent::call( 'next', array(), $new );
		$out = array( 'old_key' => AITP_Agent::auth( $old ) === null, 'gets_them' => isset( $q['items'] ) ? count( $q['items'] ) : $q, 'only_once' => count( AITP_Agent::keys() ) );
		$out['told_about_the_old_key'] = (bool) get_transient( 'aitp_agent_badkey' );
		delete_transient( 'aitp_agent_badkey' );
		AITP_Agent::auth( 'aitp_' . str_repeat( 'x', 43 ) );
		$out['told_about_a_made_up_one'] = (bool) get_transient( 'aitp_agent_badkey' );
		$busy  = array( AITP_Agent::busy() );
		$codex = $connect( 'codex' );
		$busy[] = AITP_Agent::busy();
		$out['busy']  = $busy;
		$out['stage'] = AITP_Agent::stage();
		AITP_Agent::disconnect( AITP_Agent::auth( $new )['id'] ); // The one that was at work.
		$out['packs_out'] = AITP_Tasks::count( 'agent' );
		return $out;
	},

	// Who did the work: not a tool that only asked.
	'credit'    => function () use ( $fresh, $plain, $connect, $work, $card ) {
		$fresh();
		$plain( 'fr_FR', 1000, 80 );
		$claude = $connect();
		$work( $claude );
		$codex = $connect( 'codex' );
		AITP_Agent::call( 'status', array(), $codex );
		AITP_Agent::call( 'next', array(), $codex );
		return array( 'tool' => AITP_Agent::state()['tool'], 'card' => $card() );
	},

	// The owner closes the page during "undo": the site goes on by itself.
	'undo_cron' => function () use ( $fresh, $plain, $connect, $trust, $work, $sums ) {
		$fresh();
		$plain( 'fr_FR', 1000, 60 );
		$was = $sums();
		$key = $connect();
		$trust();
		$work( $key );
		AITP_Agent::undo_start();
		$event = wp_next_scheduled( 'aitp_agent_purge' );
		wp_clear_scheduled_hook( 'aitp_agent_purge' ); // As WordPress does before it runs one.
		do_action( 'aitp_agent_purge' );
		return array( 'event' => $event && $event - time() <= 121, 'phase' => AITP_Agent::state()['phase'], 'restored' => AITP_Agent::state()['undo']['restored'], 'as_before' => $sums() === $was );
	},

	// Tags as TranslatePress stores them, and tags it takes something out of.
	'tags'      => function () use ( $fresh, $plant, $src, $connect, $work, $scan, $wpdb, $dict, $audit ) {
		$fresh();
		$ids = array();
		foreach ( array(
			'style'    => '<span style="color: #333; font-size: 14px;">' . $src( 1 ) . '</span>',
			'amp'      => '<a href="https://example.com/x?a=1&b=2">' . $src( 2 ) . '</a>',
			'click'    => '<a href="#" onclick="go()">' . $src( 3 ) . '</a>',
			'whatsapp' => '<a href="whatsapp://send?phone=861234567">' . $src( 4 ) . '</a>',
			'plain'    => $src( 5 ),
		) as $k => $o ) {
			$ids[ $k ] = $plant( 'fr_FR', $o, null, 0 );
		}
		AITP_Agent::count_step( 5 );
		$todo = AITP_Agent::todo()['new']['fr_FR'];
		$key  = $connect();
		$seen = array();
		$work( $key, $seen );
		$scan();
		return array( 'counted' => $todo, 'handed_out' => array_keys( array_filter( $ids, function ( $id ) use ( $seen ) { return isset( $seen[ 'fr_FR:' . $id ] ); } ) ), 'most' => max( $seen ), 'saved' => AITP_Agent::state()['added'], 'wrong' => $wpdb->get_col( "SELECT codes FROM $audit WHERE state = 'open' AND tier = 'a' AND kind = 'dictionary'" ) );
	},
);

$out = array();
foreach ( $cases as $name => $fn ) {
	if ( $only === '' || $only === $name ) {
		$t            = microtime( true );
		$out[ $name ] = $fn();
		$out[ $name ]['ms'] = (int) round( 1000 * ( microtime( true ) - $t ) );
	}
}
$fresh();
echo wp_json_encode( $out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
