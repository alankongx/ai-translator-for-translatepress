<?php
/**
 * Test site only. wp eval-file /e2e/agent-edge.php [case] (cases with "_" in front only when asked for)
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
// Time goes by.
$later = function ( $minutes ) {
	$s         = AITP_Agent::state();
	$s['last'] = max( 0, (int) $s['last'] - 60 * $minutes );
	update_option( 'aitp_agent', $s, false );
	foreach ( AITP_Tasks::first( 'agent', 1000, true ) as $id => $c ) {
		$c['u'] -= 60 * $minutes;
		AITP_Tasks::update( $id, $c );
	}
};
// Wrong translations: some only a rule can put right, some it only makes better (the AI does the rest).
$dots  = function ( $from, $count ) use ( $plant, $src, $dst ) {
	for ( $i = 0; $i < $count; $i++ ) {
		$plant( 'ja', $src( $from + $i ), $dst( $from + $i, 'ja' ) . '.', 1 );
	}
};
$half  = function ( $from, $count ) use ( $plant, $src ) {
	for ( $i = 0; $i < $count; $i++ ) {
		$plant( 'ja', $src( $from + $i ), '当社のチームは every pair of lenses with number ' . ( $from + $i ) . ' before the parcel leaves the warehouse を確認します。.', 1 );
	}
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

	// The rollback itself dies half way: the numbers of the card go by what was put back.
	'rollback_cut' => function () use ( $fresh, $plain, $dots, $scan, $connect, $trust, $submit, $done, $work, $die_at, $dict ) {
		$out = array();
		$at  = function () { return array_intersect_key( AITP_Agent::state(), array( 'phase' => 1, 'fixed' => 1, 'added' => 1, 'rule' => 1 ) ); };
		foreach ( array( 'go_on', 'again' ) as $then ) {
			$fresh();
			$plain( 'fr_FR', 1000, 60 );
			$dots( 1, 40 );
			$scan();
			$key = $connect();
			$trust();
			$submit( AITP_Agent::call( 'next', array(), $key ), $key );
			$s = AITP_Agent::state();
			$o = array( 'before' => $at(), 'died' => array() );
			foreach ( array( array( $s['batch'], 'fr_FR' ), array( $s['rules'][0], 'ja' ) ) as $b ) {
				$o['died'][] = $die_at( 'UPDATE `' . $dict( $b[1] ), 11, function () use ( $b ) { AITP_Audit::rollback( $b[0] ); } );
			}
			if ( $then === 'go_on' ) {
				AITP_Agent::go_on();
				$o['then'] = $at();
				$work( $key );
			} else {
				$o['restored'] = array( AITP_Audit::rollback( $s['batch'] )['restored'], AITP_Audit::rollback( $s['rules'][0] )['restored'] );
				$o['then']     = $at();
				AITP_Agent::go_on();
				$work( $key );
			}
			$out[ $then ] = $o + array( 'end' => $at(), 'on_the_site' => $done( 'fr_FR' ), 'left' => AITP_Audit::quick_count() );
		}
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

	// One query of a call fails, each in turn: nothing is forgotten, lost, done twice or taken for finished.
	'hiccup'    => function () use ( $fresh, $plain, $half, $dots, $scan, $connect, $trust, $submit, $work, $refuse, $sums, $undo, $waiting, $done, $wpdb, $audit ) {
		$out = array();
		foreach ( array( 'read' => '~^\s*SELECT~i', 'write' => '~^\s*(?:INSERT|UPDATE|DELETE|REPLACE)~i' ) as $kind => $re ) {
			foreach ( array( 'next', 'submit', 'undo' ) as $call ) {
				$fresh();
				$new = $call === 'submit' ? ( $kind === 'read' ? 900 : 3300 ) : 90; // Each query takes another pack.
				$plain( 'fr_FR', 1000, $new );
				$half( 5000, 30 );
				$dots( 6000, 40 );
				$scan();
				$was  = $sums();
				$key  = $connect();
				$trust();
				$bad  = array();
				$p    = null;
				$told = 0;
				$n    = 0;
				do {
					if ( $call === 'undo' ) {
						if ( AITP_Agent::state()['phase'] !== 'undoing' ) {
							$work( $key, $seen, 2 );
							AITP_Agent::undo_start();
						}
					} elseif ( $call === 'submit' && ! isset( $p['pack'] ) ) {
						$p = AITP_Agent::call( 'next', array(), $key );
					}
					$i    = 0;
					$n++;
					$okay = $refuse( function ( $q ) use ( $re, $n, &$i ) { return preg_match( $re, $q ) && ++$i === $n; } );
					if ( $call === 'undo' ) {
						$r = array( 'wait' => ! AITP_Agent::undo_step( 5 ) );
					} else {
						$r = $call === 'next' ? AITP_Agent::call( 'next', array(), $key ) : $submit( $p, $key );
					}
					$okay();
					$told += empty( $r['wait'] ) ? 0 : 1;
					if ( $call !== 'undo' ) {
						$q = isset( $r['next'] ) ? $r['next'] : $r;
						if ( ! empty( $r['stop'] ) && empty( $r['not_saved'] ) && ! preg_match( '~takes no new entries~', $r['say'] ) ) {
							$bad[] = "$n: " . $r['say'];
						}
						if ( $call === 'next' && isset( $q['pack'] ) ) {
							AITP_Agent::call( 'release', array( 'pack' => $q['pack'] ), $key );
						} elseif ( $call === 'submit' ) {
							$p = isset( $r['saved'] ) && empty( $r['wait'] ) && empty( $r['not_saved'] ) ? ( isset( $r['next'] ) ? $r['next'] : null ) : $p;
						}
						AITP_Agent::go_on(); // Should it have stopped.
						$trust();
					}
				} while ( $i >= $n && $n < 150 );
				if ( $call === 'undo' ) {
					$undo();
					$o = array( 'as_before' => $sums() === $was, 'not_undone' => $waiting() );
				} else {
					$seen = array();
					$end  = $work( $key, $seen, 200 );
					$s    = AITP_Agent::state();
					$o    = array( 'phase' => $s['phase'], 'missing' => $new - $done( 'fr_FR' ), 'counted' => array( $s['added'] - $new, $s['fixed'] ), 'rule' => $s['rule'], 'gave_up' => $s['gave_up'], 'open' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $audit WHERE state = 'open' AND tier = 'a' AND kind = 'dictionary'" ), 'changed' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $audit WHERE state = 'changed'" ) );
					$undo();
					$o   += array( 'as_before' => $sums() === $was, 'not_undone' => $waiting() );
				}
				$out[ $kind . '_' . $call ] = array( 'queries' => $n - 1, 'all' => $i < $n, 'told_to_wait' => $told, 'wrong_stop' => $bad ) + $o;
			}
		}
		return $out;
	},

	// The same for the site's own check, its repair by rule and the rollback.
	'hiccup_own' => function () use ( $fresh, $plain, $half, $dots, $scan, $refuse, $sums, $waiting, $wpdb, $audit ) {
		$nth  = function ( $re, $n, &$i ) use ( $refuse ) {
			$i = 0;
			return $refuse( function ( $q ) use ( $re, $n, &$i ) { return preg_match( $re, $q ) && ++$i === $n; } );
		};
		$list = function () use ( $wpdb, $audit ) { return $wpdb->get_col( "SELECT CONCAT_WS('|', kind, lang, row_id, codes, state) FROM $audit ORDER BY 1" ); };
		$out  = array();
		foreach ( array( 'read' => '~^\s*(?:SELECT|SHOW|SET)~i', 'write' => '~^\s*(?:INSERT|UPDATE|DELETE|REPLACE)~i' ) as $kind => $re ) {
			$fresh();
			$half( 5000, 3 );
			$dots( 6000, 5 );
			$scan();
			$right = $list();
			$wrong = array();
			$n     = 0;
			do {
				$n++;
				$wpdb->query( "DELETE FROM $audit WHERE row_id = 6" ); // One to be found again, and one that is not wrong any more.
				$wpdb->insert( $audit, array( 'kind' => 'dictionary', 'lang' => 'ja', 'row_id' => 9999, 'state' => 'open', 'tier' => 'a', 'codes' => 'truncated', 'source' => 'scan', 'scan' => 1 ) );
				AITP_Audit::start_scan();
				$okay = $nth( $re, $n, $i );
				$r    = AITP_Audit::step( 20 );
				$okay();
				wp_cache_flush(); // The next request.
				for ( $k = 0; $k < 50 && AITP_Audit::state()['status'] === 'running'; $k++ ) {
					AITP_Audit::step( 20 );
				}
				$now = $list();
				if ( $now !== $right ) {
					$wrong[ $n ] = array( $r['result'], count( $now ), AITP_Audit::state()['status'] );
				}
			} while ( $i >= $n && $n < 300 );
			$out[ 'check_' . $kind ] = array( 'found' => count( $right ), 'queries' => $n - 1, 'all' => $i < $n, 'wrong' => $wrong );
			$fresh();
			$dots( 6000, 300 );
			$scan();
			$was  = $sums();
			$from = time();
			$n    = 0;
			do {
				$n++;
				$okay = $nth( $re, $n, $i );
				AITP_Audit::quick_fix( 4 );
				$okay();
			} while ( $i >= $n && $n < 150 );
			for ( $k = 0; $k < 20 && AITP_Audit::quick_count(); $k++ ) {
				AITP_Audit::quick_fix( 300 );
			}
			$o = array( 'queries' => $n - 1, 'left' => AITP_Audit::quick_count(), 'states' => $wpdb->get_results( "SELECT state, COUNT(*) AS n FROM $audit WHERE kind = 'dictionary' GROUP BY state", OBJECT_K ), 'backups' => $waiting() );
			$n = 0;
			do {
				$n++;
				$okay = $nth( $re, $n, $i );
				AITP_Audit::rollback_since( $from, false, 1 );
				$okay();
			} while ( $i >= $n && $n < 150 && $waiting() );
			$o['rollback'] = $n;
			AITP_Audit::rollback_since( $from, false, 30 );
			$out[ $kind ] = $o + array( 'as_before' => $sums() === $was, 'not_undone' => $waiting() );
		}
		return $out;
	},

	// Connecting a tool again, and disconnecting it, while one query fails, whichever it is: either all is as before,
	// or the new key was shown and works (and the old one does not).
	'key_db'    => function () use ( $fresh, $plain, $connect, $refuse ) {
		$out  = array( 'connect' => array(), 'disconnect' => array() );
		$left = array();
		foreach ( array( 'connect', 'disconnect' ) as $what ) {
			for ( $n = 1; $n < 80; $n++ ) {
				$fresh();
				$plain( 'fr_FR', 1000, 10 );
				$old = $connect();
				AITP_Agent::call( 'next', array(), $old );
				$i    = 0;
				$okay = $refuse( function ( $q ) use ( $n, &$i ) { return ++$i === $n; } );
				$r    = $what === 'connect' ? AITP_Agent::connect( 'claude', get_current_user_id() ) : AITP_Agent::disconnect();
				$okay();
				$works = function ( $key ) { return ! isset( AITP_Agent::call( 'status', array(), $key )['error'] ); };
				if ( $what === 'connect' ) {
					$k = isset( $r['key'] ) ? 'new:' . ( $works( $r['key'] ) ? 'works' : 'broken' ) . ',old:' . ( $works( $old ) ? 'works' : 'ended' ) : 'no:old ' . ( $works( $old ) ? 'works' : 'ended' );
					if ( isset( $r['key'] ) ) {
						$p      = AITP_Agent::call( 'next', array(), $r['key'] );
						$left[] = isset( $p['items'] ) ? count( $p['items'] ) : 0;
					}
				} else {
					$k = ( $r ? 'yes' : 'no' ) . ':old ' . ( $works( $old ) ? 'works' : 'ended' );
				}
				$out[ $what ][ $k ] = ( isset( $out[ $what ][ $k ] ) ? $out[ $what ][ $k ] : 0 ) + 1;
				if ( $i < $n ) {
					break;
				}
			}
			$out[ $what . '_queries' ] = $n - 1;
		}
		$out['texts'] = array_count_values( $left );
		return $out;
	},

	// A table the database never answers for: after ten minutes the check goes on without it, and what was
	// found there before stays in the list. The next check reads it again.
	'left_out'  => function () use ( $fresh, $dots, $plant, $src, $scan, $refuse, $dict, $wpdb, $audit ) {
		$open = function () use ( $wpdb, $audit ) { return array_map( 'intval', array_column( $wpdb->get_results( "SELECT lang, COUNT(*) AS n FROM $audit WHERE state = 'open' AND kind = 'dictionary' GROUP BY lang", ARRAY_A ), 'n', 'lang' ) ); };
		$go   = function ( $bad ) use ( $refuse ) {
			AITP_Audit::start_scan();
			$okay = $refuse( $bad );
			$seen = array();
			for ( $k = 0; $k < 40 && AITP_Audit::state()['status'] === 'running'; $k++ ) {
				$r      = AITP_Audit::step( 20 );
				$seen[] = $r['result'] . ( isset( $r['why'] ) ? ':' . $r['why'] : '' );
				$s      = get_option( 'aitp_audit_state' );
				if ( ! empty( $s['since'] ) ) {
					$s['since'] -= 150; // Two and a half minutes later.
					update_option( 'aitp_audit_state', $s, false );
				}
			}
			$okay();
			return array( 'steps' => array_count_values( $seen ), 'status' => AITP_Audit::state()['status'], 'left' => AITP_Audit::state()['left'] );
		};
		$out  = array();
		foreach ( array( 'rows' => 'WHERE tt.status = 1 AND tt.id > ', 'shared' => 'GROUP_CONCAT(tt.id' ) as $k => $part ) {
			$fresh();
			$dots( 6000, 5 );
			for ( $i = 0; $i < 4; $i++ ) {
				$plant( 'fr_FR', $src( 7000 + $i ), $src( 7000 + $i ), 1 );
				$plant( 'fr_FR', 'Unlike number ' . $i . ' ' . md5( $i ), 'Une seule traduction pour tous ces textes', 1 );
			}
			$scan();
			$o = array( 'before' => $open() );
			$wpdb->query( 'UPDATE ' . $dict( 'ja' ) . ' SET status = 2 LIMIT 2' ); // Put right by hand meanwhile: two in either language.
			$wpdb->query( 'UPDATE ' . $dict( 'fr_FR' ) . " SET status = 2 WHERE original LIKE 'Our team%' LIMIT 2" );
			$fr           = $dict( 'fr_FR' );
			$o['with']    = $go( function ( $q ) use ( $fr, $part ) { return strpos( $q, "`$fr`" ) !== false && strpos( $q, $part ) !== false; } );
			$o['then']    = $open();
			$o['again']   = $go( '__return_false' );
			$o['at_last'] = $open();
			$out[ $k ]    = $o;
		}
		return $out;
	},

	// "Undo" while the database does not take the old translations: it goes on trying, nothing is given up.
	'undo_db'   => function () use ( $fresh, $plain, $connect, $trust, $work, $refuse, $dict, $sums, $undo, $waiting, $card ) {
		$out = array();
		$fr  = 'UPDATE `' . $dict( 'fr_FR' );
		foreach ( array( 'all' => '', 'one' => 'WHERE id = 7 ' ) as $k => $which ) {
			$fresh();
			$plain( 'fr_FR', 1000, 40 );
			$was = $sums();
			$key = $connect();
			$trust();
			$work( $key );
			$test = function ( $q ) use ( $fr, $which ) { return strpos( $q, $fr ) === 0 && ( $which === '' || strpos( $q, $which ) !== false ); };
			$okay = $refuse( $test );
			AITP_Agent::undo_start();
			for ( $i = 0; $i < 3; $i++ ) {
				AITP_Agent::undo_step( 5 );
			}
			$s = AITP_Agent::state();
			$o = array( 'phase' => $s['phase'], 'restored' => $s['undo']['restored'], 'card' => $card()['text'] );
			if ( $k === 'one' ) { // For ten minutes: the run ends without it, and the list of repairs still has it.
				$batch              = (int) $s['undo']['left'][0];
				$s['undo']['stuck'] = time() - 700;
				update_option( 'aitp_agent', $s, false );
				AITP_Agent::undo_step( 5 );
				AITP_Agent::undo_step( 5 );
				$s          = AITP_Agent::state();
				$o['later'] = array( 'phase' => $s['phase'], 'restored' => $s['undo']['restored'], 'lost' => $s['undo']['lost'], 'card' => $card()['text'] );
				$okay();
				$o['by_hand'] = AITP_Audit::rollback( $batch )['restored'];
			} else {
				$okay();
				$o['restored_then'] = $undo()['restored'];
			}
			$out[ $k ] = $o + array( 'as_before' => $sums() === $was, 'not_undone' => $waiting() );
		}
		return $out;
	},

	// "Go on" in a page that was open while the AI finished: the run is not forgotten.
	'stale'     => function () use ( $fresh, $plain, $connect, $trust, $work, $sums, $undo ) {
		$fresh();
		$plain( 'fr_FR', 1000, 40 );
		$was = $sums();
		$key = $connect();
		$trust();
		$work( $key );
		$a = AITP_Agent::state();
		AITP_Agent::go_on();
		$b = AITP_Agent::state();
		$work( $key );
		$c = AITP_Agent::state();
		$undo();
		return array( 'phases' => array( $a['phase'], $b['phase'], $c['phase'] ), 'counted' => array( $a['added'], $b['added'], $c['added'] ), 'as_before' => $sums() === $was );
	},

	// Backups can be saved, but not the translations: the same few texts are tried, not one pack after the other.
	'full'      => function () use ( $fresh, $plain, $connect, $trust, $submit, $refuse, $dict, $done, $card, $work, $later, $waiting ) {
		$fresh();
		$plain( 'fr_FR', 1000, 90 );
		$key = $connect();
		$trust();
		$okay  = $refuse( function ( $q ) use ( $dict ) { return strpos( $q, 'UPDATE `' . $dict( 'fr_FR' ) ) === 0; } );
		$texts = array();
		$sizes = array();
		$p     = AITP_Agent::call( 'next', array(), $key );
		for ( $i = 0; $i < 6; $i++ ) { // The owner says "go on" again and again; later a new conversation begins.
			if ( isset( $p['pack'] ) ) {
				$sizes[] = count( $p['items'] );
				$texts   = array_merge( $texts, wp_list_pluck( $p['items'], 'id' ) );
				$r       = $submit( $p, $key );
			}
			if ( $i === 2 ) {
				$later( 31 );
			}
			$p = AITP_Agent::call( 'next', array(), $key );
		}
		$s   = AITP_Agent::state();
		$out = array( 'packs' => $sizes, 'different' => count( array_unique( $texts ) ), 'saved' => $r['saved'], 'stop' => ! empty( $r['stop'] ), 'gave_up' => $s['gave_up'], 'backups' => $waiting() );
		$okay();
		$seen = array();
		$work( $key, $seen );
		$s = AITP_Agent::state();
		return $out + array( 'then' => $done( 'fr_FR' ), 'end' => $s['phase'], 'counted' => $s['added'], 'left' => $s['gave_up'] );
	},

	// One text the database never takes: left for a person after a few tries, the others go on.
	'one_write' => function () use ( $fresh, $plain, $connect, $trust, $refuse, $dict, $done, $work ) {
		$fresh();
		$plain( 'fr_FR', 1000, 90 );
		$key = $connect();
		$trust();
		$okay = $refuse( function ( $q ) use ( $dict ) { return strpos( $q, 'UPDATE `' . $dict( 'fr_FR' ) ) === 0 && strpos( $q, 'numéro 1041 ' ) !== false; } );
		$seen = array();
		$work( $key, $seen );
		$okay();
		arsort( $seen );
		$s = AITP_Agent::state();
		return array( 'saved' => $done( 'fr_FR' ), 'end' => $s['phase'], 'sent_back' => $s['back'], 'most' => array_slice( array_values( $seen ), 0, 2 ), 'left' => array_map( function ( $c ) { return $c['c']; }, AITP_Agent::given_up() ) );
	},

	// The user only asks for one language: the end is the end when nothing is left elsewhere, and new texts are found later.
	'one_lang'  => function () use ( $fresh, $plain, $dots, $scan, $connect, $trust, $submit, $dict, $wpdb ) {
		$fresh();
		$dots( 5000, 20 );
		$plain( 'ja', 1000, 20 );
		$scan();
		$key = $connect();
		$trust();
		$ask = function () use ( $key, $submit ) {
			$r = AITP_Agent::call( 'next', array( 'language' => 'ja' ), $key );
			$n = 0;
			for ( $i = 0; $i < 20 && ( isset( $r['pack'] ) || isset( $r['next'] ) || ! empty( $r['wait'] ) ); $i++ ) {
				$p = isset( $r['next'] ) ? $r['next'] : $r;
				if ( isset( $p['pack'] ) ) {
					$r  = $submit( $p, $key );
					$n += $r['saved'];
				} else {
					$r = AITP_Agent::call( 'next', array( 'language' => 'ja' ), $key );
				}
			}
			$s = AITP_Agent::state();
			return array( 'saved' => $n, 'say' => $r['say'], 'phase' => $s['phase'], 'rule' => $s['rule'] );
		};
		$out = array( 'nothing_elsewhere' => $ask() );
		$plain( 'fr_FR', 2000, 5 );
		$plain( 'ja', 2000, 10 );
		$out['something_elsewhere'] = $ask();
		$plain( 'ja', 3000, 10 );
		$out['new_ones'] = $ask();
		$out['french']   = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $dict( 'fr_FR' ) . ' WHERE status = 0' );
		return $out;
	},

	// Repairs by rule: one text whose backup cannot be saved does not hold up the others, and what a tool has in hand is left alone.
	'rule_hand' => function () use ( $fresh, $plain, $dots, $half, $scan, $connect, $trust, $submit, $refuse, $repair, $work, $wpdb, $audit ) {
		$fresh();
		$dots( 5000, 20 );
		$plain( 'fr_FR', 1000, 5 );
		$scan();
		$key = $connect();
		$trust();
		$okay = $refuse( function ( $q ) use ( $repair ) { return strpos( $q, "INSERT INTO `$repair`" ) === 0 && strpos( $q, 'number 5007 ' ) !== false; } );
		$work( $key );
		$okay();
		$s   = AITP_Agent::state();
		$out = array( 'one' => array( 'rule' => $s['rule'], 'phase' => $s['phase'], 'halt' => $s['halt'] ) );
		$fresh();
		$half( 5000, 60 );
		$scan();
		$a = $connect();
		$b = $connect( 'codex' );
		$trust();
		$p = AITP_Agent::call( 'next', array(), $a );
		$q = AITP_Agent::call( 'next', array(), $b );
		$n = count( array_intersect( wp_list_pluck( $p['items'], 'id' ), wp_list_pluck( $q['items'], 'id' ) ) );
		AITP_Agent::call( 'next', array(), $b );
		$out['hand'] = array( 'packs' => array( count( $p['items'] ), count( $q['items'] ) ), 'same' => $n, 'saved' => array( $submit( $p, $a )['saved'], $submit( $q, $b )['saved'] ), 'open' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM $audit WHERE state = 'open' AND tier = 'a' AND kind = 'dictionary'" ) );
		return $out;
	},

	// The last texts of a run, and every conversation ends with them: after a few times they are left for a person.
	'last_pack' => function () use ( $fresh, $plain, $connect, $trust, $later ) {
		$out = array();
		foreach ( array( 10, 31 ) as $gap ) {
			$fresh();
			$plain( 'fr_FR', 1000, 6 );
			$key = $connect();
			$trust();
			$n = 0;
			for ( $i = 0; $i < 14; $i++ ) {
				$n += isset( AITP_Agent::call( 'next', array(), $key )['pack'] ) ? 1 : 0;
				$later( $gap );
			}
			$s           = AITP_Agent::state();
			$out[ $gap ] = array( 'packs' => $n, 'phase' => $s['phase'], 'gave_up' => $s['gave_up'], 'why' => array_values( array_unique( array_map( function ( $c ) { return $c['c']; }, AITP_Agent::given_up() ) ) ) );
		}
		// Asked for again at once (an answer that got lost): that counts for nothing.
		$fresh();
		$plain( 'fr_FR', 1000, 6 );
		$key = $connect();
		$trust();
		for ( $i = 0; $i < 10; $i++ ) {
			$r = AITP_Agent::call( 'next', array(), $key );
		}
		$out['at_once'] = isset( $r['pack'] );
		return $out;
	},

	// Numbers of the card: texts, not changes; counted while the AI works; after one batch was rolled back.
	'numbers'   => function () use ( $fresh, $plain, $half, $scan, $connect, $trust, $submit, $work, $undo, $dict, $wpdb ) {
		$fresh();
		$half( 9000, 20 ); // The rule changes each of them, then the AI.
		$scan();
		$key = $connect();
		$trust();
		$work( $key );
		$s = AITP_Agent::state();
		$wpdb->query( 'UPDATE ' . $dict( 'ja' ) . " SET translated = CONCAT(translated, '!'), status = 2 ORDER BY id LIMIT 5" );
		$u   = $undo();
		$out = array( 'twice' => array( 'fixed' => $s['fixed'], 'rule' => $s['rule'], 'restored' => $u['restored'], 'kept' => $u['kept'] ) );
		$fresh();
		$plain( 'fr_FR', 1000, 900 );
		$key = $connect();
		$trust();
		AITP_Agent::count_step( 0.0001 ); // Only the first rows, then the AI is faster.
		$c = get_option( 'aitp_agent_todo' );
		$r = $submit( AITP_Agent::call( 'next', array(), $key ), $key );
		for ( $i = 0; $i < 14; $i++ ) {
			$r = $submit( $r['next'], $key );
		}
		$now = array_sum( AITP_Agent::todo()['new'] );
		while ( ! AITP_Agent::count_step( 5 ) ) {
			continue;
		}
		$out['count'] = array( 'first' => $c['n']['fr_FR'], 'meanwhile' => $now, 'says' => array_sum( AITP_Agent::todo()['new'] ), 'really' => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $dict( 'fr_FR' ) . ' WHERE status = 0' ) );
		return $out;
	},

	// Page titles of a Chinese title template that is no longer in use are not handed out, nor counted.
	'old_titles' => function () use ( $fresh, $plain, $plant, $connect, $trust, $work, $wpdb, $dict ) {
		$fresh();
		$was = get_option( 'wpseo_titles' );
		$old = array( 'Kids Eyewear归档 - Page 2 sur 9 - Okay', '您正搜索 - Page 83 sur 152 - Okay', 'Jane Doe，作者Okay - Page 3 sur 9', '(/ﾟДﾟ)/没找到页面 - Okay' );
		$now = array( 'Kids Eyewear Archives - Page 2 sur 9 - Okay', 'Wenzhou Okay Glasses (温州欧凯眼镜) makes frames' );
		$out = array();
		try {
			update_option( 'wpseo_titles', array( 'title-tax-category' => '%%term_title%% Archives %%page%% %%sep%% %%sitename%%', 'noindex' => false ) );
			$plain( 'fr_FR', 1000, 260 );
			foreach ( $old as $i => $o ) {
				$plant( 'fr_FR', $o, $i % 2 ? null : '', 0 );
			}
			for ( $i = 0; $i < 450; $i++ ) { // More than two reads in a row of nothing else.
				$plant( 'fr_FR', 'Shop归档 - Page ' . $i . ' sur 450 - Okay', null, 0 );
			}
			// A count of the version before is on hand.
			update_option( 'aitp_agent_todo', array( 'ti' => 9, 'at' => 'fr_FR', 'down' => 0, 'n' => array( 'fr_FR' => 999 ), 'base' => array( 'fr_FR' => 0 ), 'done' => time() ), false );
			$out['before'] = AITP_Agent::todo()['counting'];
			while ( ! AITP_Agent::count_step( 5 ) ) {
				continue;
			}
			$out['count'] = array_sum( AITP_Agent::todo()['new'] );
			$key = $connect();
			$trust();
			$r = $work( $key );
			$out['phase'] = AITP_Agent::state()['phase'];
			$out['added'] = AITP_Agent::state()['added'];
			$out['left']  = array_sum( AITP_Agent::todo()['new'] );
			$t            = $dict( 'fr_FR' );
			$out['untouched'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t WHERE status = 0 AND (translated IS NULL OR translated = '')" );
			// What is on the pages now is handed out: titles of today, and Chinese inside a text.
			$got = function ( array $texts, $templates ) use ( $fresh, $plant, $connect ) {
				$fresh();
				update_option( 'wpseo_titles', $templates );
				foreach ( $texts as $o ) {
					$plant( 'fr_FR', $o, null, 0 );
				}
				$p = AITP_Agent::call( 'next', array(), $connect() );
				return isset( $p['items'] ) ? count( array_intersect( $texts, wp_list_pluck( $p['items'], 'text' ) ) ) : 0;
			};
			$out['of_today'] = $got( array_merge( $now, $old ), array( 'title-tax-category' => '%%term_title%% Archives' ) );
			$out['in_use']   = $got( $old, array( 'title-tax-category' => '%%term_title%%归档 %%page%%', 'title-search-wpseo' => '您正搜索 %%searchphrase%%' ) );
			$out['no_yoast'] = $got( $old, array() );
		} finally {
			false === $was ? delete_option( 'wpseo_titles' ) : update_option( 'wpseo_titles', $was );
		}
		return $out;
	},

	// A table in the old "utf8" cannot hold an emoji, and WordPress refuses to ask it for one, every time. That is no
	// trouble with the database: nothing is left out, and the check finds what it finds without it.
	'old_utf8'  => function () use ( $fresh, $dots, $plant, $src, $dict, $wpdb, $audit ) {
		$fresh();
		$dots( 6000, 5 );
		foreach ( array( 'Free shipping on all orders 🚚 today', $src( 7000 ), $src( 6001 ), 'Look here 👓 for the new frames of this season' ) as $o ) {
			$plant( 'fr_FR', $o, $o, 1 );
		}
		$old = function ( $set, $table ) use ( $dict ) { return strtolower( trim( $table, '`' ) ) === $dict( 'ja' ) ? 'utf8' : $set; };
		$out = array();
		foreach ( array( 'utf8', 'utf8mb4' ) as $k ) {
			$wpdb->query( "TRUNCATE $audit" );
			if ( $k === 'utf8' ) {
				add_filter( 'pre_get_table_charset', $old, 10, 2 );
			}
			AITP_Audit::start_scan();
			for ( $i = 0; $i < 60 && AITP_Audit::step( 20 )['result'] === 'running'; $i++ ) {
				continue;
			}
			remove_filter( 'pre_get_table_charset', $old, 10 );
			$s         = AITP_Audit::state();
			$out[ $k ] = array( 'status' => $s['status'], 'left' => $s['left'], 'rows' => array( $s['rows']['dictionary:fr_FR'], $s['rows']['dictionary:ja'] ), 'found' => $wpdb->get_col( "SELECT CONCAT_WS('|', lang, row_id, codes, severity) FROM $audit WHERE kind = 'dictionary' ORDER BY 1" ) );
		}
		return $out;
	},

	// A few texts the database never takes, or a list of findings it cannot write to, do not hold up the rest of a rollback.
	'few_rows'  => function () use ( $fresh, $dots, $scan, $refuse, $dict, $sums, $waiting, $wpdb, $audit ) {
		$out  = array();
		$ja   = $dict( 'ja' );
		$rows = function () use ( $wpdb, $ja ) { return $wpdb->get_results( "SELECT id, translated, status FROM $ja ORDER BY id", OBJECT_K ); };
		foreach ( array( 'rows', 'findings', 'all' ) as $k ) {
			$fresh();
			$dots( 5000, 40 );
			$was  = $rows();
			$sum  = $sums();
			$scan();
			$b    = AITP_Audit::quick_fix( 300 )['batch'];
			$n    = 0;
			$okay = $refuse( function ( $q ) use ( $k, $ja, $audit, &$n ) {
				$bad = $k === 'findings' ? strpos( $q, "UPDATE `$audit`" ) === 0 : strpos( $q, "UPDATE `$ja`" ) === 0 && ( $k === 'all' || preg_match( '~id = (?:3[6-9]|40) AND~', $q ) );
				$n  += $bad ? 1 : 0;
				return $bad;
			} );
			$o    = array( 'goes' => array(), 'open' => array() );
			for ( $i = 0; $i < 3; $i++ ) {
				$r           = AITP_Audit::rollback( $b );
				$o['goes'][] = array( $r['restored'], $r['failed'] );
				$o['open'][] = count( array_udiff_assoc( $rows(), $was, function ( $x, $y ) { return $x == $y ? 0 : 1; } ) );
			}
			$okay();
			$o['refused'] = $n;
			$r            = AITP_Audit::rollback( $b );
			$out[ $k ]    = $o + array( 'then' => $r['restored'], 'as_before' => $sums() === $sum, 'not_undone' => $waiting() );
			$scan();
			$out[ $k ]['found_again'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $audit WHERE state = 'open' AND kind = 'dictionary'" );
		}
		return $out;
	},

	// The same with sixty in a row, and with one that takes the database long to refuse (somebody else has it locked).
	'many_rows' => function () use ( $fresh, $dots, $scan, $refuse, $dict, $sums, $waiting ) {
		$out = array();
		$ja  = $dict( 'ja' );
		foreach ( array( 'sixty' => '(?:3[1-9]|[4-8]\d|90)', 'slow' => '100' ) as $k => $ids ) {
			$fresh();
			$dots( 5000, 100 );
			$sum  = $sums();
			$scan();
			$b    = AITP_Audit::quick_fix( 300 )['batch'];
			$okay = $refuse( function ( $q ) use ( $k, $ja, $ids ) {
				$bad = preg_match( "~^UPDATE `$ja` .* id = $ids AND~s", $q );
				if ( $bad && $k === 'slow' ) {
					sleep( 6 );
				}
				return $bad;
			} );
			$r         = AITP_Audit::rollback( $b );
			$out[ $k ] = array( 'goes' => array( $r['restored'], $r['failed'] ) );
			$okay();
			$out[ $k ] += array( 'then' => AITP_Audit::rollback( $b )['restored'], 'as_before' => $sums() === $sum, 'not_undone' => $waiting() );
		}
		return $out;
	},

	// Texts deleted since the repair: nothing is left to roll back, and the test journal can be undone. Backups of
	// before 0.8.0, and those of another main language, stay; they do not stand in the way of that either.
	'gone'      => function () use ( $fresh, $dots, $scan, $dict, $sums, $waiting, $wpdb ) {
		$out = array();
		$off = function ( $s ) { return array_merge( (array) $s, array( 'machine-translation' => 'no' ) ); }; // The journal is not undone while pages are translated.
		add_filter( 'option_trp_machine_translation_settings', $off );
		foreach ( array( 'now' => '', 'before_080' => 'unset', 'other_main' => 'de_DE' ) as $k => $from ) {
			$fresh();
			delete_option( 'aitp_journal_state' );
			$dots( 5000, 3 );
			AITP_Journal::start( 'edge' );
			AITP_Journal::stop();
			$scan();
			$b = AITP_Audit::quick_fix( 300 )['batch'];
			if ( $from !== '' ) {
				$info = AITP_Batches::get( $b );
				unset( $info['from'] );
				AITP_Batches::save( $b, $info + ( $from === 'unset' ? array() : array( 'from' => $from ) ) );
			}
			$open = AITP_Journal::undo_blocker()[0];
			$wpdb->query( 'DELETE FROM ' . $dict( 'ja' ) . ' WHERE id < 3' );
			$r         = AITP_Audit::rollback( $b );
			$out[ $k ] = array( 'before' => $open, 'restored' => $r['restored'], 'skipped' => $r['skipped'], 'not_undone' => $waiting(), 'then' => AITP_Journal::undo_blocker()[0] );
		}
		remove_filter( 'option_trp_machine_translation_settings', $off );
		delete_option( 'aitp_journal_state' );
		// The table is empty for a while, to be filled again: the backups wait for that.
		$fresh();
		$dots( 5000, 5 );
		$sum = $sums();
		$scan();
		$b    = AITP_Audit::quick_fix( 300 )['batch'];
		$rows = $wpdb->get_results( 'SELECT * FROM ' . $dict( 'ja' ), ARRAY_A );
		$wpdb->query( 'DELETE FROM ' . $dict( 'ja' ) );
		$out['empty'] = array( 'skipped' => AITP_Audit::rollback( $b )['skipped'], 'not_undone' => $waiting() );
		foreach ( $rows as $r ) {
			$wpdb->insert( $dict( 'ja' ), $r );
		}
		$out['empty'] += array( 'then' => AITP_Audit::rollback( $b )['restored'], 'as_before' => $sums() === $sum );
		return $out;
	},

	// One text changed by a batch, by another, and by the first again (both were open): it ends as it began.
	'in_turns'  => function () use ( $fresh, $plant, $src, $dict, $repair, $waiting, $wpdb ) {
		$out = array();
		$t   = AITP_Audit::table_for( 'dictionary', 'ja' );
		foreach ( array( 'both' => null, 'first' => array( 1000, 2000, 1000 ), 'second' => array( 2000, 1000, 2000, 1000 ) ) as $k => $order ) {
			$fresh();
			$id = $plant( 'ja', $src( 1 ), 'T0', 1 );
			foreach ( array( 1000, 2000 ) as $b ) {
				AITP_Batches::save( $b, array( 'time' => time(), 'state' => 'done', 'auto' => 0, 'reset' => 1, 'journal' => 0 ) );
			}
			foreach ( array( array( 1000, 'T1' ), array( 2000, 'T2' ), array( 1000, 'T3' ) ) as $c ) {
				AITP_Audit::backup( $c[0], 'dictionary', 'ja', AITP_Audit::rows( $t, array( $id ) )[ $id ], 0 );
				$wpdb->update( $dict( 'ja' ), array( 'translated' => $c[1] ), array( 'id' => $id ) );
			}
			foreach ( (array) $order as $b ) {
				AITP_Audit::rollback( $b );
			}
			if ( ! $order ) {
				AITP_Audit::rollback_since( time() - 60, false, 30 );
			}
			$out[ $k ] = array( 'text' => $wpdb->get_var( 'SELECT translated FROM ' . $dict( 'ja' ) ), 'not_undone' => $waiting() );
		}
		return $out;
	},

	// "Undo" of several batches, some of which the database does not take: the others do not wait for them, and
	// they have another go as soon as it takes something again.
	'undo_turns' => function () use ( $fresh, $plain, $connect, $trust, $work, $refuse, $dict, $sums, $waiting ) {
		$fresh();
		$was = $sums();
		$key = $connect();
		$trust();
		for ( $i = 0; $i < 4; $i++ ) { // Four batches of ten texts.
			$plain( 'fr_FR', 1000 + 100 * $i, 10 );
			$i ? AITP_Agent::go_on() : null;
			$work( $key );
			$s            = AITP_Agent::state();
			$info         = AITP_Batches::get( (int) max( $s['batches'] ) );
			$info['time'] = time() - DAY_IN_SECONDS; // An old one is not filled any more.
			AITP_Batches::save( (int) max( $s['batches'] ), $info );
			usleep( 3000 );
		}
		$out  = array( 'batches' => count( AITP_Agent::state()['batches'] ), 'texts' => AITP_Agent::state()['added'] );
		$fr   = $dict( 'fr_FR' );
		$from = 21; // The two newest.
		$okay = $refuse( function ( $q ) use ( $fr, &$from ) { return preg_match( "~^UPDATE `$fr` .* id = (\d+) AND~s", $q, $m ) && (int) $m[1] >= $from; } );
		$go   = function ( $n, $minutes = 0 ) {
			for ( $i = 0; $i < $n; $i++ ) {
				$s = AITP_Agent::state();
				if ( $minutes && ! empty( $s['undo']['stuck'] ) ) {
					$s['undo']['stuck'] -= 60 * $minutes;
					update_option( 'aitp_agent', $s, false );
				}
				AITP_Agent::undo_step( 5 );
			}
			$s = AITP_Agent::state();
			return array( 'phase' => $s['phase'], 'restored' => $s['undo']['restored'], 'left' => count( $s['undo']['left'] ), 'later' => count( $s['undo']['later'] ) );
		};
		AITP_Agent::undo_start();
		$out['others_first'] = $go( 4 );
		$out['patient']      = $go( 5, 1 );
		$out['gives_one_up'] = $go( 2, 4 );
		$from                = 99;
		$out['again']        = $go( 3 );
		$okay();
		return $out + array( 'lost' => AITP_Agent::state()['undo']['lost'], 'cleared' => $sums() !== $was && (int) $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM $fr WHERE status <> 0" ) === 0, 'not_undone' => $waiting() );
	},

	// The database takes no translations for some minutes. Eight texts were changed by one batch, then by another: the
	// first waits for the second, also when that one was given up for the moment.
	'undo_waits' => function () use ( $fresh, $plant, $src, $connect, $trust, $refuse, $dict, $sums, $waiting ) {
		$fresh();
		$ids = array( 'fr_FR' => array(), 'ja' => array() );
		foreach ( array_keys( $ids ) as $l ) {
			for ( $i = 0; $i < 8; $i++ ) {
				$ids[ $l ][] = $plant( $l, $src( 100 + $i ), "old $l $i", 1 );
			}
		}
		$was = $sums();
		$connect();
		$trust();
		$b0 = (int) round( microtime( true ) * 1000 );
		for ( $n = 0; $n < 5; $n++ ) {
			AITP_Batches::save( $b0 + $n, array( 'time' => time(), 'state' => 'done', 'agent' => 1, 'reset' => 8, 'from' => AITP_Audit::default_language(), 'journal' => 0, 'wide' => true ) );
		}
		$change = function ( $n, $l, $id ) use ( $b0 ) {
			$t = AITP_Audit::table_for( 'dictionary', $l );
			$r = AITP_Audit::rows( $t, array( $id ) )[ $id ];
			AITP_Audit::backup( $b0 + $n, 'dictionary', $l, $r, 0 );
			AITP_Audit::write_row( $t, $r, "batch $n" );
		};
		foreach ( array( 0, 1 ) as $n ) {
			foreach ( $ids['fr_FR'] as $id ) {
				$change( $n, 'fr_FR', $id );
			}
		}
		foreach ( $ids['ja'] as $i => $id ) {
			$change( 2 + (int) floor( $i / 3 ), 'ja', $id );
		}
		$s            = AITP_Agent::state();
		$s['batches'] = range( $b0, $b0 + 4 );
		update_option( 'aitp_agent', $s, false );
		AITP_Agent::undo_start();
		$fr   = $dict( 'fr_FR' );
		$ja   = $dict( 'ja' );
		$okay = $refuse( function ( $q ) use ( $fr, $ja ) { return strpos( $q, "UPDATE `$fr`" ) === 0 || strpos( $q, "UPDATE `$ja`" ) === 0; } );
		for ( $min = 1; $min <= 40; $min++ ) { // One step a minute, as WP-Cron does.
			if ( $min === 13 ) {
				$okay();
			}
			if ( AITP_Agent::undo_step( 20 ) ) {
				break;
			}
			$s = AITP_Agent::state();
			if ( $s['undo']['stuck'] ) {
				$s['undo']['stuck'] -= 60;
				update_option( 'aitp_agent', $s, false );
			}
		}
		return array( 'minutes' => $min, 'restored' => AITP_Agent::state()['undo']['restored'], 'lost' => AITP_Agent::state()['undo']['lost'], 'as_before' => $sums() === $was, 'not_undone' => $waiting() );
	},

	// Another plugin hears of every saved option, and its own query fails: ours is saved all the same.
	'listener'  => function () use ( $fresh, $plain, $connect, $trust, $work, $undo, $done, $wpdb ) {
		$fresh();
		$plain( 'fr_FR', 1000, 40 );
		$bad = function () use ( $wpdb ) { $wpdb->query( 'INSERT INTO no_such_activity_log VALUES (1)' ); };
		foreach ( array( 'added_option', 'updated_option', 'update_option' ) as $h ) {
			add_action( $h, $bad );
		}
		$key = $connect();
		$trust();
		$r   = $work( $key );
		$out = array( 'key' => $key !== '', 'saved' => $done( 'fr_FR' ), 'end' => AITP_Agent::state()['phase'], 'calls' => $r['calls'] );
		$out['undone'] = AITP_Agent::undo_start();
		foreach ( array( 'added_option', 'updated_option', 'update_option' ) as $h ) {
			remove_action( $h, $bad );
		}
		$undo();
		return $out + array( 'left' => $done( 'fr_FR' ) );
	},

	// The database did what it was told, but the connection broke before it could say so: the backup stays.
	'no_answer' => function () use ( $fresh, $plant, $src, $half, $scan, $dict, $sums, $waiting, $wpdb, $audit ) {
		$out = array();
		foreach ( array( 'reset' => 'fr_FR', 'reset_silent' => 'fr_FR', 'rule_silent' => 'ja' ) as $k => $l ) {
			$fresh();
			if ( $l === 'ja' ) {
				$half( 5000, 1 );
			} else {
				$plant( $l, $src( 1 ), $src( 1 ), 1 );
			}
			$was = $sums();
			$scan();
			$n = 0;
			$f = function ( $q ) use ( &$f, &$n, $k, $l, $dict, $wpdb ) {
				if ( strpos( $q, 'UPDATE `' . $dict( $l ) ) === 0 && ++$n === 1 ) {
					remove_filter( 'query', $f );
					$wpdb->query( $q );
					add_filter( 'query', $f );
					return 'UPDATE no_such_table SET x = 1';
				}
				return $n && strpos( $k, 'silent' ) && strpos( $q, $dict( $l ) ) ? 'SELECT 1 FROM no_such_table' : $q; // It says nothing more for a while.
			};
			add_filter( 'query', $f );
			$r = $l === 'ja' ? AITP_Audit::quick_fix( 300 ) : AITP_Audit::repair( array( (int) $wpdb->get_var( "SELECT id FROM $audit WHERE state = 'open' AND kind = 'dictionary'" ) ), array( 'unlinked' => true ) );
			remove_filter( 'query', $f );
			$o             = array( 'told' => array_intersect_key( $r, array( 'reset' => 1, 'fixed' => 1, 'blocked' => 1 ) ), 'changed' => $sums() !== $was, 'backups' => $waiting() );
			$b             = array_keys( AITP_Audit::batches() );
			$o['from']     = $b ? (array) AITP_Batches::get( $b[0] ) + array( 'from' => '' ) : array( 'from' => '' ); // Its record is there, and knows the main language.
			$o['from']     = $o['from']['from'];
			$o['restored'] = $b ? AITP_Audit::rollback( $b[0] )['restored'] : -1;
			$out[ $k ]     = $o + array( 'as_before' => $sums() === $was );
		}
		return $out;
	},

	// The monthly limit was reached, and the database does not answer for one table: the texts of the other language
	// are put back all the same, those of this one an hour later. A batch of the auto repair comes to an end too.
	'month'     => function () use ( $fresh, $plant, $src, $refuse, $dict, $scan, $wpdb, $audit ) {
		$set   = get_option( 'aitp_settings' );
		$usage = get_option( AITP_WP_Usage::OPTION );
		$fresh();
		$fr = $plant( 'fr_FR', $src( 1 ), $src( 1 ), 1 );
		$ja = $plant( 'ja', $src( 2 ), $src( 2 ), 1 );
		$scan();
		$out = array();
		$ids = array();
		foreach ( array( 'fr_FR', 'ja' ) as $l ) {
			$r             = AITP_Audit::repair( array( (int) $wpdb->get_var( "SELECT id FROM $audit WHERE lang = '$l' AND kind = 'dictionary'" ) ), array( 'unlinked' => true ) );
			$out['reset'][] = $r['reset'];
			$ids[ $l ]     = $r['batch'];
			usleep( 3000 );
		}
		update_option( 'aitp_settings', array_merge( (array) $set, array( 'month_cap' => '1' ) ) );
		AITP_Settings::flush();
		update_option( AITP_WP_Usage::OPTION, array( gmdate( 'Y-m-d' ) => array( 'fr_FR' => array( 'usd' => 5 ) ) ), false );
		delete_option( AITP_Spend::CUT );
		$out['reached'] = AITP_Spend::reached();
		$okay           = $refuse( function ( $q ) use ( $dict ) { return strpos( $q, $dict( 'ja' ) ) !== false && strpos( $q, 'SHOW' ) !== 0; } );
		$run            = function () {
			for ( $i = 1; $i <= 20; $i++ ) {
				wp_clear_scheduled_hook( AITP_Spend::CUT );
				AITP_Audit::month_cut();
				$next = wp_next_scheduled( AITP_Spend::CUT );
				if ( ! $next || $next > time() + 1800 ) {
					break;
				}
			}
			return array( $i, $next ? 'in an hour' : 'done' );
		};
		$out['goes']   = $run();
		$out['french'] = (int) $wpdb->get_var( 'SELECT status FROM ' . $dict( 'fr_FR' ) . " WHERE id = $fr" );
		// Now the second one is a batch the auto repair was in the middle of, paused by a person.
		delete_option( AITP_Spend::CUT );
		update_option( 'aitp_autofix_state', array_merge( AITP_Autofix::state(), array( 'status' => 'paused', 'batch' => array( 'id' => $ids['ja'], 'lang' => 'ja', 'urls' => array(), 'ui' => 0, 'pass' => 1, 'chars' => 0 ) ) ), false );
		$out['auto_goes'] = $run();
		$out['auto_left'] = AITP_Autofix::state()['batch'];
		$okay();
		$out['then']     = $run();
		$out['japanese'] = (int) $wpdb->get_var( 'SELECT status FROM ' . $dict( 'ja' ) . " WHERE id = $ja" );
		delete_option( AITP_Spend::CUT );
		wp_clear_scheduled_hook( AITP_Spend::CUT );
		update_option( 'aitp_settings', $set );
		AITP_Settings::flush();
		$usage === false ? delete_option( AITP_WP_Usage::OPTION ) : update_option( AITP_WP_Usage::OPTION, $usage, false );
		return $out;
	},

	// One request each, while the scenario switches TranslatePress off or takes the language off the site:
	// 40 texts the AI translated stay on the site, then they are put back.
	// One text in the spellings WordPress gives it (a title, the same title in a meta tag, in a feed): what the
	// site has a translation of is not handed out, and three spellings without one get one translation.
	'spellings' => function () use ( $fresh, $plant, $src, $dst, $connect, $trust, $undo, $sums, $refuse, $dict, $wpdb, $admin ) {
		$o    = function ( $n ) { return "Our team's checks cover every kids' frame & lens with number $n before the parcel leaves the warehouse."; };
		$fr   = function ( $n ) { return "Les contrôles de notre équipe couvrent chaque monture et chaque verre pour enfants portant le numéro $n avant que le colis ne quitte l’entrepôt."; };
		$attr = function ( $s ) { return str_replace( array( '&', "'" ), array( '&amp;', '&#039;' ), $s ); };
		$tex  = function ( $s ) { return str_replace( array( '&', "'" ), array( '&#038;', '’' ), $s ); };
		$n39  = function ( $s ) { return str_replace( array( '&', "'" ), array( '&amp;', '&#39;' ), $s ); };
		$tr   = function ( array $p ) use ( $fr, $dst ) {
			return array_map( function ( $i ) use ( $fr, $dst ) { preg_match( '~number (\d+)~', $i['text'], $m ); return array( 'id' => $i['id'], 'text' => strpos( $i['text'], 'Our team checks' ) === 0 ? $dst( (int) $m[1], 'fr_FR' ) : $fr( (int) $m[1] ) ); }, $p['items'] );
		};
		$person = 'Une phrase que quelqu’un a écrite avec soin pour le numéro 2, montures et verres pour enfants compris.';
		$seed   = function () use ( $fresh, $plant, $o, $fr, $attr, $tex, $n39, $src, $person ) {
			$fresh();
			$id      = array();
			$plant( 'fr_FR', $o( 1 ), $fr( 1 ), 1 );
			$id[1]   = $plant( 'fr_FR', $attr( $o( 1 ) ), null, 0 );  // The site has it.
			$plant( 'fr_FR', $tex( $o( 2 ) ), $person, 2 );
			$plant( 'fr_FR', $o( 2 ), $fr( 2 ), 1 );
			$id[2]   = $plant( 'fr_FR', $attr( $o( 2 ) ), '', 0 );    // Twice: a person's goes first.
			$id['3a'] = $plant( 'fr_FR', $o( 3 ), null, 0 );          // Three spellings, no translation.
			$id['3b'] = $plant( 'fr_FR', $attr( $o( 3 ) ), null, 0 );
			$id['3c'] = $plant( 'fr_FR', $n39( $o( 3 ) ), null, 0 );
			$plant( 'fr_FR', $o( 4 ), $o( 4 ), 1 );                   // Left in English: nothing to take.
			$id[4]   = $plant( 'fr_FR', $attr( $o( 4 ) ), null, 0 );
			$id[5]   = $plant( 'fr_FR', $src( 5 ), null, 0 );         // Nothing in it is written in two ways.
			$plant( 'fr_FR', 'Our <b>kids&#039;</b> frames', 'Nos montures <b>pour enfants</b>', 1 );
			return $id;
		};
		$row = function ( $id ) use ( $wpdb, $dict ) { return $wpdb->get_row( $wpdb->prepare( 'SELECT translated, status FROM ' . $dict( 'fr_FR' ) . ' WHERE id = %d', $id ), ARRAY_A ); };
		$run = function ( $key, &$texts ) use ( $tr ) {
			$p = AITP_Agent::call( 'next', array(), $key );
			for ( $n = 0; $n < 20 && ( isset( $p['pack'] ) || ! empty( $p['wait'] ) ); $n++ ) {
				if ( ! isset( $p['pack'] ) ) {
					$p = AITP_Agent::call( 'next', array(), $key );
					continue;
				}
				$texts = array_merge( $texts, wp_list_pluck( $p['items'], 'text' ) );
				$r     = AITP_Agent::call( 'submit', array( 'pack' => $p['pack'], 'translations' => $tr( $p ) ), $key );
				$p     = isset( $r['next'] ) ? $r['next'] : ( isset( $r['wait'] ) ? $r : array() );
			}
		};
		$out = array();
		// The owner has looked at the first texts.
		$id  = $seed();
		$was = $sums();
		while ( ! AITP_Agent::count_step( 5 ) ) {
			continue;
		}
		$out['counted'] = array_sum( AITP_Agent::todo()['new'] );
		$key = $connect();
		$trust();
		$texts = array();
		$run( $key, $texts );
		$s   = AITP_Agent::state();
		$out['handed_out'] = count( $texts );
		$out['of_3']       = count( array_filter( $texts, function ( $t ) { return strpos( $t, 'number 3 ' ) !== false; } ) );
		$out['state']      = array( 'phase' => $s['phase'], 'added' => $s['added'], 'copied' => $s['copied'], 'ai' => $s['leg'], 'left' => array_sum( AITP_Agent::todo()['new'] ) );
		$out['took']       = array( 1 => $row( $id[1] ), 2 => $row( $id[2] ), 4 => $row( $id[4] ) );
		$out['took_right'] = $out['took'][1] === array( 'translated' => $fr( 1 ), 'status' => '1' ) && $out['took'][2] === array( 'translated' => $person, 'status' => '1' ) && $out['took'][4]['translated'] === $fr( 4 );
		$three             = array_unique( array( $row( $id['3a'] )['translated'], $row( $id['3b'] )['translated'], $row( $id['3c'] )['translated'] ) );
		$out['one_for_3']  = $three === array( $fr( 3 ) );
		AITP_Admin::owner_language( $admin );
		ob_start();
		AITP_Admin_Agent::card();
		$out['card'] = (bool) preg_match( '~(?<!\d)4 条，网站里同一句话已经有译文|4 of the new ones took the translation~u', wp_strip_all_tags( (string) ob_get_clean() ) );
		$u           = $undo();
		$out['undo'] = array( 'restored' => $u['restored'], 'as_before' => $sums() === $was, 'added' => AITP_Agent::state()['added'] );
		// During the trial nothing is changed that the owner is not shown.
		$seed();
		$key   = $connect();
		$p     = AITP_Agent::call( 'next', array(), $key );
		$out['trial'] = array( 'handed_out' => count( $p['items'] ), 'copied' => AITP_Agent::state()['copied'], 'changed' => $sums() !== $was );
		// Its other spelling is with another tool: it waits for that, and takes its translation then.
		$id  = $seed();
		$one = $connect( 'claude' );
		$trust();
		$p   = AITP_Agent::call( 'next', array(), $one );
		$two = $connect( 'codex' );
		$q   = AITP_Agent::call( 'next', array(), $two );
		$out['other_tool'] = array( 'first_has_3' => count( array_filter( wp_list_pluck( $p['items'], 'text' ), function ( $t ) { return strpos( $t, 'number 3 ' ) !== false; } ) ), 'second_got' => isset( $q['items'] ) ? count( $q['items'] ) : 0 );
		AITP_Agent::call( 'submit', array( 'pack' => $p['pack'], 'translations' => $tr( $p ) ), $one );
		$texts = array();
		$run( $one, $texts );
		$out['other_tool'] += array( 'more_handed_out' => count( $texts ), 'one_for_3' => array_unique( array( $row( $id['3a'] )['translated'], $row( $id['3b'] )['translated'], $row( $id['3c'] )['translated'] ) ) === array( $fr( 3 ) ), 'phase' => AITP_Agent::state()['phase'], 'copied' => AITP_Agent::state()['copied'] );
		// The table does not take one of them: for a moment, and for good.
		foreach ( array( 'once' => 1, 'never' => 99 ) as $how => $times ) {
			$id   = $seed();
			$key  = $connect();
			$trust();
			$n    = 0;
			$stop = $refuse( function ( $q ) use ( $dict, $id, $times, &$n ) { return strpos( $q, 'UPDATE `' . $dict( 'fr_FR' ) ) === 0 && strpos( $q, 'WHERE id = ' . $id[1] . ' AND' ) !== false && $n++ < 2 * $times; } );
			$texts = array();
			$run( $key, $texts );
			$stop();
			$s           = AITP_Agent::state();
			$out[ $how ] = array( 'phase' => $s['phase'], 'copied' => $s['copied'], 'added' => $s['added'], 'gave_up' => $s['gave_up'], 'handed_out' => count( $texts ), 'row' => $row( $id[1] )['status'], 'left' => wp_list_pluck( AITP_Agent::given_up(), 'c' ), 'refused' => $n );
		}
		// A table in the old "utf8", and an emoji written out in a text: the database is not asked for what it cannot hold.
		$id  = $seed();
		$e   = $plant( 'fr_FR', 'Kids&#039; glasses &#x1f576; with number 8 for every team', null, 0 );
		$old = function ( $set, $table ) use ( $dict ) { return strtolower( trim( $table, '`' ) ) === $dict( 'fr_FR' ) ? 'utf8' : $set; };
		add_filter( 'pre_get_table_charset', $old, 10, 2 );
		$key = $connect();
		$trust();
		$texts = array();
		$run( $key, $texts );
		remove_filter( 'pre_get_table_charset', $old, 10 );
		$s = AITP_Agent::state();
		$out['old_utf8'] = array( 'phase' => $s['phase'], 'copied' => $s['copied'], 'added' => $s['added'], 'handed_out' => count( $texts ), 'took' => $row( $id[1] )['status'] );
		return $out;
	},

	// The pubDate of a feed is for programs: never handed out, and one that was translated goes back by rule.
	'feed_dates' => function () use ( $fresh, $plain, $plant, $scan, $connect, $trust, $work, $undo, $dict, $wpdb, $audit ) {
		$fresh();
		$plain( 'fr_FR', 1000, 3 );
		$new  = $plant( 'fr_FR', 'Tue, 29 Dec 2026 07:00:00 +0000', null, 0 );
		$iso  = $plant( 'fr_FR', '2026-12-29T07:00:00+00:00', null, 0 );
		$bad  = $plant( 'fr_FR', 'Thu, 23 Jul 2026 12:29:41 +0000', 'jeu., 23 juil. 2026 12:29:41 +0000', 1 );
		$kept = $plant( 'fr_FR', 'Wed, 22 Jul 2026 12:29:41 +0000', 'Wed, 22 Jul 2026 12:29:41 +0000', 1 );
		$plant( 'fr_FR', 'July 23, 2026', '23 juillet 2026', 1 ); // A date for readers.
		$row  = function ( $id ) use ( $wpdb, $dict ) { return $wpdb->get_row( $wpdb->prepare( 'SELECT translated, status FROM ' . $dict( 'fr_FR' ) . ' WHERE id = %d', $id ), ARRAY_A ); };
		$scan();
		$out  = array( 'found' => $wpdb->get_col( "SELECT CONCAT(row_id, ':', tier, ':', codes) FROM $audit WHERE state = 'open' AND kind = 'dictionary' ORDER BY row_id" ), 'bad' => $bad );
		while ( ! AITP_Agent::count_step( 5 ) ) {
			continue;
		}
		$out['counted'] = array_sum( AITP_Agent::todo()['new'] );
		$key  = $connect();
		$trust();
		$seen = array();
		$work( $key, $seen );
		$s    = AITP_Agent::state();
		$out += array( 'handed_out' => count( $seen ), 'phase' => $s['phase'], 'added' => $s['added'], 'rule' => $s['rule'], 'not_touched' => $row( $new ) === array( 'translated' => null, 'status' => '0' ) && $row( $iso ) === array( 'translated' => null, 'status' => '0' ) && $row( $kept )['translated'] === 'Wed, 22 Jul 2026 12:29:41 +0000', 'put_back' => $row( $bad ) );
		$out['still_open'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $audit WHERE state = 'open' AND kind = 'dictionary'" );
		$undo();
		$out['undone'] = $row( $bad )['translated'];
		return $out;
	},

	// 0.8.7, every short text once: the last few of one lot of rows and the first of the next lot go
	// into one pack. Each text is in it once, and the work goes on to the end.
	'short_lots' => function () use ( $fresh, $plant, $connect, $trust, $wpdb ) {
		$fresh();
		$long = str_repeat( 'A longer sentence about the shop. ', 3 ); // Read with the short texts, too long to be one of them.
		for ( $i = 0; $i < 360; $i++ ) {
			$far = $i >= 60 && $i < 70;
			$plant( 'fr_FR', $far ? $long . "Number $i." : "Lens cloth number $i", $far ? "Une phrase plus longue sur la boutique, trois fois. Numéro $i." : "Chiffon pour verres numéro $i", 1 );
		}
		$key = $connect();
		$trust();
		AITP_Agent::set_review( true );
		AITP_Agent::set_short( true );
		$logs  = function () use ( $wpdb ) { return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . AITP_Schema::table( 'log' ) . " WHERE event = 'agent_not_saved'" ); };
		$log0  = $logs();
		$seen  = array();
		$sizes = array();
		$twice = 0;
		$r     = AITP_Agent::call( 'next', array( 'language' => 'fr_FR' ), $key );
		$p     = $r;
		for ( $n = 0; $n < 40 && ( isset( $p['pack'] ) || ! empty( $p['wait'] ) ); $n++ ) {
			if ( ! isset( $p['pack'] ) ) {
				$r = AITP_Agent::call( 'next', array( 'language' => 'fr_FR' ), $key );
				$p = $r;
				continue;
			}
			$ids     = wp_list_pluck( $p['items'], 'id' );
			$twice  += count( $ids ) - count( array_unique( $ids ) );
			$sizes[] = count( $ids );
			$back    = array();
			foreach ( $p['items'] as $i ) {
				$seen[ $i['id'] ] = ( isset( $seen[ $i['id'] ] ) ? $seen[ $i['id'] ] : 0 ) + 1;
				$back[]           = array( 'id' => $i['id'], 'text' => $i['current'] );
			}
			$r = AITP_Agent::call( 'submit', array( 'pack' => $p['pack'], 'translations' => $back ), $key );
			$p = isset( $r['next'] ) ? $r['next'] : ( isset( $r['wait'] ) ? $r : array() );
		}
		$s   = AITP_Agent::state();
		$log = $logs() - $log0;
		return array( 'sizes' => $sizes, 'handed_out' => count( $seen ), 'most' => $seen ? max( $seen ) : 0, 'twice_in_a_pack' => $twice, 'phase' => $s['phase'], 'halt' => isset( $s['halt'] ) ? $s['halt'] : '', 'weak' => (int) $s['weak'], 'through' => ! empty( $s['sfin']['fr_FR'] ), 'end' => array( 'stop' => ! empty( $r['stop'] ), 'say' => isset( $r['say'] ) ? mb_substr( $r['say'], 0, 90 ) : '' ), 'errors_logged' => $log, 'open' => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . AITP_Schema::table( 'audit' ) . " WHERE state = 'open'" ), 'tasks' => AITP_Tasks::count( 'agent' ) );
	},

	// 0.8.7, the list of what is handed out takes fewer entries than a pack has texts. A text that is
	// noted for another pack is left out and the work goes on; only when the database took a text
	// nowhere does everything stop.
	'noted_twice' => function () use ( $fresh, $plant, $connect, $trust, $wpdb ) {
		$fresh();
		for ( $i = 0; $i < 100; $i++ ) {
			$plant( 'fr_FR', "Lens cloth number $i", "Chiffon pour verres numéro $i", 1 );
		}
		$a = $connect( 'claude' );
		$b = $connect( 'codex' );
		$trust();
		AITP_Agent::set_review( true );
		AITP_Agent::set_short( true );
		$want  = array( 'language' => 'fr_FR' );
		$logs  = function ( $event ) use ( $wpdb ) { return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . AITP_Schema::table( 'log' ) . ' WHERE event = %s', $event ) ); };
		$log0  = array( $logs( 'agent_twice' ), $logs( 'agent_not_saved' ) );
		$first = AITP_Agent::call( 'next', $want, $a );
		// As if the looking did not know what is handed out already.
		$blind = function ( $q ) { return strpos( $q, 'SELECT a.* FROM' ) === 0 ? str_replace( 'k.job IN (', '1 = 0 AND k.job IN (', $q ) : $q; };
		AITP_Agent::set_review( true ); // From the top again.
		add_filter( 'query', $blind );
		$all = AITP_Agent::call( 'next', $want, $b );
		remove_filter( 'query', $blind );
		$out = array( 'first' => count( $first['items'] ), 'all_noted' => array( 'wait' => ! empty( $all['wait'] ), 'pack' => isset( $all['pack'] ), 'phase' => AITP_Agent::state()['phase'], 'tasks' => AITP_Tasks::count( 'agent' ) ) );
		// Ten of them are free again.
		$free = array_slice( AITP_Tasks::first( 'agent', 100, true ), 0, 10, true );
		AITP_Tasks::remove( array_keys( $free ) );
		AITP_Agent::set_review( true );
		add_filter( 'query', $blind );
		$some = AITP_Agent::call( 'next', $want, $b );
		remove_filter( 'query', $blind );
		$ids  = isset( $some['items'] ) ? array_map( 'intval', wp_list_pluck( $some['items'], 'id' ) ) : array();
		$gone = array_map( 'intval', wp_list_pluck( $free, 'r' ) );
		sort( $ids );
		sort( $gone );
		$back = array();
		foreach ( isset( $some['items'] ) ? $some['items'] : array() as $i ) {
			$back[] = array( 'id' => $i['id'], 'text' => $i['current'] );
		}
		$r = isset( $some['pack'] ) ? AITP_Agent::call( 'submit', array( 'pack' => $some['pack'], 'translations' => $back ), $b ) : array();
		$out['some_noted'] = array( 'texts' => count( $ids ), 'the_free_ones' => $ids === $gone, 'phase' => AITP_Agent::state()['phase'], 'weak' => (int) AITP_Agent::state()['weak'], 'found_right' => isset( $r['found_right'] ) ? $r['found_right'] : null, 'mine_still' => count( array_filter( AITP_Tasks::first( 'agent', 100, true ), function ( $c ) use ( $first ) { return $c['p'] === $first['pack']; } ) ), 'logged' => $logs( 'agent_twice' ) - $log0[0], 'errors' => $logs( 'agent_not_saved' ) - $log0[1] );
		// The database says nothing and takes nothing.
		$mute = function ( $q ) { return strpos( $q, 'INSERT IGNORE INTO ' . AITP_Schema::table( 'tasks' ) ) === 0 ? 'DO 0' : $q; };
		add_filter( 'query', $mute );
		$none = AITP_Agent::call( 'next', $want, $b );
		remove_filter( 'query', $mute );
		// The sorting itself: found twice, sent back before, noted for another pack, noted nowhere.
		AITP_Tasks::clear( 'agent' );
		$c = function ( $row, $pack ) { return array( 'p' => $pack, 'k' => 'x', 'u' => time() + 600, 'l' => 'fr_FR', 'r' => $row, 'f' => 1 ); };
		AITP_Tasks::add( 'agent', array( $c( 1, 'mine' ), $c( 2, '' ), $c( 3, 'other' ) ), array( 'AITP_Agent', 'task_key' ) );
		$old   = array_search( 2, array_map( 'intval', wp_list_pluck( AITP_Tasks::first( 'agent', 10, true ), 'r' ) ), true );
		$noted = new ReflectionMethod( 'AITP_Agent', 'noted' );
		$noted->setAccessible( true );
		$item  = function ( $row, $task = 0 ) use ( $c ) { return array( 'c' => $c( $row, '' ), 'text' => "t$row" ) + ( $task ? array( 'task' => $task ) : array() ); };
		$kept  = $noted->invoke( null, 'mine', array( $item( 1 ), $item( 1 ), $item( 2, $old ), $item( 3 ) ) );
		$out['sorted'] = array( 'kept' => is_array( $kept ) ? implode( ',', array_map( function ( $i ) { return $i['c']['r']; }, $kept ) ) : null, 'nowhere' => $noted->invoke( null, 'mine', array( $item( 1 ), $item( 4 ) ) ) );
		AITP_Tasks::clear( 'agent' );
		$out['noted_nowhere'] = array( 'stop' => ! empty( $none['stop'] ), 'pack' => isset( $none['pack'] ), 'say' => isset( $none['say'] ) ? mb_substr( $none['say'], 0, 60 ) : '', 'phase' => AITP_Agent::state()['phase'], 'errors' => $logs( 'agent_not_saved' ) - $log0[1] );
		return $out;
	},

	'_leave'    => function () use ( $fresh, $plain, $connect, $trust, $work, $wpdb, $dict, $done ) {
		$fresh();
		$plain( 'fr_FR', 1000, 40 );
		$was = md5( wp_json_encode( $wpdb->get_results( 'SELECT id, translated, status FROM ' . $dict( 'fr_FR' ) . ' ORDER BY id' ) ) );
		$key = $connect();
		$trust();
		$work( $key );
		return array( 'was' => $was, 'done' => $done( 'fr_FR' ) );
	},
	'_undo'     => function () use ( $wpdb, $dict, $done, $waiting, $card ) {
		if ( AITP_Agent::state()['phase'] !== 'undoing' ) {
			AITP_Agent::undo_start();
		}
		for ( $i = 0; $i < 3 && ! AITP_Agent::undo_step( 5 ); $i++ ) {
			continue;
		}
		$s = AITP_Agent::state();
		return array( 'reach' => AITP_Audit::out_of_reach(), 'languages' => count( AITP_Queue::tp_languages() ), 'phase' => $s['phase'], 'restored' => $s['undo']['restored'], 'lost' => isset( $s['undo']['lost'] ) ? $s['undo']['lost'] : 0, 'now' => md5( wp_json_encode( $wpdb->get_results( 'SELECT id, translated, status FROM ' . $dict( 'fr_FR' ) . ' ORDER BY id' ) ) ), 'done' => $done( 'fr_FR' ), 'not_undone' => $waiting(), 'card' => $card()['text'] );
	},
);

$out = array();
foreach ( $cases as $name => $fn ) {
	if ( $only === '' ? $name[0] !== '_' : $only === $name ) {
		$t            = microtime( true );
		$out[ $name ] = $fn();
		$out[ $name ]['ms'] = (int) round( 1000 * ( microtime( true ) - $t ) );
	}
}
if ( $only === '' || $only[0] !== '_' ) {
	$fresh();
}
echo wp_json_encode( $out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
