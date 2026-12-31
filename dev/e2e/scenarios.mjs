// End-to-end scenarios: node dev/e2e/scenarios.mjs [name …]
import { execFileSync, execFile } from 'node:child_process';
import { writeFileSync, mkdirSync, readFileSync } from 'node:fs';
import { dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const DIR = dirname( fileURLToPath( import.meta.url ) );
const WP = 'http://127.0.0.1:8088';
const MOCK = 'http://127.0.0.1:8089';
const SLUG = { fr_FR: 'fr', es_MX: 'es', ja: 'ja', ar: 'ar', de_DE: 'de', pt_BR: 'pt' };
const LANGS = Object.keys( SLUG );
const PAGES = [ 'okay-home', 'okay-collection', 'okay-product', 'okay-article', 'edge-cases' ];

// Commands that ask before they change data: the tests answer yes (a test without it uses tryWp with NO_YES).
const NO_YES = '__no_yes';
const ASKS = [ 'audit rollback', 'journal undo', 'queue clear', 'map clear' ];
function wp( ...args ) {
	if ( args.includes( NO_YES ) ) args = args.filter( ( x ) => x !== NO_YES );
	else if ( args[ 0 ] === 'aitp' && ASKS.includes( args[ 1 ] + ' ' + args[ 2 ] ) && ! args.includes( '--yes' ) ) args = [ ...args, '--yes' ];
	const out = execFileSync( DIR + '/wp.sh', args, { encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'pipe' ] } );
	return out.split( '\n' ).filter( ( l ) => ! /Container /.test( l ) ).join( '\n' ).trim();
}
const json = ( s ) => JSON.parse( s.slice( s.indexOf( '{' ) ) );
// The mock server (and Apache) sometimes close a kept-alive connection: retry the control calls.
async function fetchRetry( url, opts ) {
	for ( let i = 0; ; i++ ) {
		try {
			return await fetch( url, opts );
		} catch ( e ) {
			if ( i >= 3 ) throw e;
			await new Promise( ( r ) => setTimeout( r, 500 ) );
		}
	}
}
const reset = () => { wp( 'eval-file', '/e2e/reset.php' ); return fetchRetry( MOCK + '/__mock/reset', { method: 'POST' } ); };
const mockResetOnly = () => fetchRetry( MOCK + '/__mock/reset', { method: 'POST' } );
const mock = ( cfg ) => fetchRetry( MOCK + '/__mock/config', { method: 'POST', body: JSON.stringify( cfg ) } );
const mockStats = async () => ( await fetchRetry( MOCK + '/__mock/stats' ) ).json();
const verify = ( langs ) => json( wp( 'eval-file', '/e2e/verify.php', langs.join( ',' ) ) );
const state = () => json( wp( 'eval-file', '/e2e/state.php' ) );
const setOpt = ( obj ) => wp( 'eval', `$s = get_option('aitp_settings'); foreach (json_decode('${ JSON.stringify( obj ) }', true) as $k => $v) $s[$k] = $v; update_option('aitp_settings', $s); echo 'ok';` );
const setLimit = ( n ) => wp( 'eval', `$m = get_option('trp_machine_translation_settings'); $m['machine_translation_limit'] = ${ n }; update_option('trp_machine_translation_settings', $m); echo 'ok';` );

async function visit( lang, page ) {
	// The WP-CLI calls block this process: let it notice first that the server closed an idle
	// connection meanwhile, or the request goes out on it and fails ("other side closed").
	await new Promise( ( r ) => setTimeout( r, 50 ) );
	const t = Date.now();
	const r = await fetch( `${ WP }/${ SLUG[ lang ] }/${ page }/`, { headers: { 'user-agent': 'aitp-e2e' } } );
	await r.text();
	return { lang, page, status: r.status, ms: Date.now() - t };
}

function sum( v ) {
	const o = { rows: 0, status0: 0, status1: 0, mismatch: 0, english_saved: 0 };
	for ( const l of Object.values( v ) ) for ( const k of Object.keys( o ) ) o[ k ] += l[ k ] || 0;
	return o;
}

const results = [];
function record( name, data, checks ) {
	const failed = Object.entries( checks ).filter( ( [ , ok ] ) => ! ok ).map( ( [ k ] ) => k );
	results.push( { name, pass: failed.length === 0, failed, ...data } );
	console.log( `${ failed.length ? 'FAIL' : 'PASS' }  ${ name }  ${ failed.join( ', ' ) }` );
	console.log( '      ' + JSON.stringify( data ).slice( 0, 600 ) );
}

const S = {
	async baseline() {
		await reset();
		const visits = [];
		for ( const l of LANGS ) for ( const p of PAGES ) visits.push( await visit( l, p ) );
		const v = verify( LANGS );
		const s = sum( v );
		const st = state();
		record( 'baseline: 5 pages × 6 languages', { visits: visits.length, max_ms: Math.max( ...visits.map( ( x ) => x.ms ) ), ...s, requests: st.requests, tp_counter: st.tp_counter, sent_bytes: st.sent_bytes, fail_reasons: st.fail_reasons, per_lang: Object.fromEntries( Object.entries( v ).map( ( [ k, x ] ) => [ k, `${ x.status1 }/${ x.rows }` ] ) ) }, {
			all_http_200: visits.every( ( x ) => x.status === 200 ),
			no_mismatch: s.mismatch === 0,
			no_english_saved: s.english_saved === 0,
			nearly_all_translated: s.status1 >= s.rows * 0.99,
			quota_counter_equals_sent: st.tp_counter === st.sent_bytes,
		} );
	},

	async faults() {
		const cases = [
			{ mode: 'shuffle', lang: 'fr_FR', expect: 'all' },
			{ mode: 'drop', lang: 'es_MX', expect: 'all', times: 1 },
			{ mode: 'drop', lang: 'pt_BR', expect: 'safe', page: 'okay-product' },
			{ mode: 'dup', lang: 'de_DE', expect: 'all', times: 2 },
			{ mode: 'extra', lang: 'pt_BR', expect: 'all', times: 2 },
			{ mode: 'bad_json', lang: 'ja', expect: 'all', times: 2 },
			{ mode: 'e503', lang: 'ar', expect: 'all', times: 2 },
			{ mode: 'schema_unsupported', lang: 'fr_FR', expect: 'all', times: 1, page: 'okay-collection' },
			{ mode: 'shift', lang: 'ja', expect: 'none' },
			{ mode: 'shift', lang: 'fr_FR', expect: 'none', page: 'okay-article' },
			{ mode: 'shift', lang: 'de_DE', expect: 'all', times: 1, page: 'okay-product' },
			{ mode: 'truncate', lang: 'ar', expect: 'none' },
			{ mode: 'english', lang: 'fr_FR', expect: 'none' },
			{ mode: 'short', lang: 'de_DE', expect: 'none', page: 'okay-article' },
			{ mode: 'e429', lang: 'pt_BR', expect: 'none' },
			{ mode: 'e401', lang: 'es_MX', expect: 'none' },
		];
		// These cases check how faults are handled and expect a page done in one view. Since
		// 0.7.0 a visitor waits at most 10 s by default (the rest follows on the next view, see
		// unit tests D11/A22), so they run with the earlier 25 s.
		setOpt( { time_budget: 25 } );
		for ( const c of cases ) {
			await reset();
			const page = c.page || 'okay-home';
			await mock( { mode: c.mode, times: c.times || 0, target: '' } );
			const v1 = await visit( c.lang, page );
			const ver = verify( [ c.lang ] )[ c.lang ];
			const st = state();
			const ms = await mockStats();
			// While the breaker is open/paused another page view sends nothing.
			let blocked = null;
			if ( st.breaker.status !== 'closed' ) {
				await visit( c.lang, 'okay-collection' );
				blocked = ( await mockStats() ).requests === ms.requests;
			}
			// Recovery: provider healthy again, admin presses "retry now" (or the backoff expires).
			await mock( { mode: 'ok' } );
			wp( 'eval', 'global $wpdb; delete_option("aitp_breaker"); $wpdb->query("DELETE FROM {$wpdb->prefix}aitp_failures"); $wpdb->query("DELETE FROM {$wpdb->prefix}trp_machine_translation_locks"); echo 1;' ); // TranslatePress keeps a page's texts for 50 s once one of them was saved.
			const v2 = await visit( c.lang, page );
			if ( blocked !== null ) await visit( c.lang, 'okay-collection' );
			const after = verify( [ c.lang ] )[ c.lang ];
			const data = { lang: c.lang, page, ms: v1.ms, blocked, first: `${ ver.status1 }/${ ver.rows }`, mismatch: ver.mismatch, english: ver.english_saved, requests: ms.requests, breaker: st.breaker, reasons: st.fail_reasons, counter: st.tp_counter, sent: st.sent_bytes, after: `${ after.status1 }/${ after.rows }`, after_mismatch: after.mismatch, samples: ver.samples.slice( 0, 2 ) };
			const checks = {
				http_200: v1.status === 200 && v2.status === 200,
				no_mismatch: ver.mismatch === 0 && after.mismatch === 0,
				no_english_saved: ver.english_saved === 0,
				quota_counter_equals_sent: st.tp_counter === st.sent_bytes,
				recovered: after.status1 >= after.rows * 0.95,
			};
			if ( c.expect === 'all' ) checks.all_translated_first_visit = ver.status1 >= ver.rows * 0.95;
			if ( c.expect === 'none' ) checks.nothing_saved = ver.status1 === ver.fixed;
			if ( c.mode === 'e429' ) checks.breaker_open = st.breaker.status === 'open';
			if ( c.mode === 'e401' ) checks.breaker_paused = st.breaker.status === 'paused';
			if ( c.mode === 'e429' || c.mode === 'e401' ) checks.at_most_one_wave = ms.requests <= 3;
			if ( blocked !== null ) checks.breaker_blocks_next_view = blocked;
			if ( c.mode === 'schema_unsupported' ) checks.schema_downgraded = JSON.stringify( st.caps ).includes( '"schema":false' );
			record( `fault ${ c.mode } (${ c.lang }, ${ page })`, data, checks );
		}
		await mock( { mode: 'ok' } );
		setOpt( { time_budget: 10 } );
	},

	async timeout() {
		await reset();
		setOpt( { http_timeout: 10, time_budget: 20 } );
		await mock( { mode: 'timeout' } );
		const v = await visit( 'fr_FR', 'okay-product' );
		const ver = verify( [ 'fr_FR' ] ).fr_FR;
		const st = state();
		await mock( { mode: 'ok' } );
		setOpt( { http_timeout: 30, time_budget: 25 } );
		record( 'timeout: provider hangs', { ms: v.ms, plugin_translated: st.translated, rows: ver.rows, reasons: st.fail_reasons, breaker: st.breaker, counter: st.tp_counter, sent: st.sent_bytes }, {
			page_finishes_within_budget: v.ms < 25000,
			plugin_saved_nothing: st.translated === 0,
			no_mismatch: ver.mismatch === 0,
			timed_out_bytes_counted: st.tp_counter === st.sent_bytes && st.sent_bytes > 0,
		} );
	},

	async quota() {
		await reset();
		setLimit( 3000 );
		await visit( 'es_MX', 'okay-article' );
		const ver = verify( [ 'es_MX' ] ).es_MX;
		const st = state();
		setLimit( 1000000 );
		record( 'quota: TranslatePress daily limit 3000', { saved: ver.status1, rows: ver.rows, counter: st.tp_counter, reasons: st.fail_reasons }, {
			counter_within_limit: st.tp_counter <= 3000,
			partial: ver.status1 > 0 && ver.status1 < ver.rows,
			no_mismatch: ver.mismatch === 0,
		} );
		// TranslatePress sets its counter back on a new day. With a persistent object cache that knows only the 0 of
		// the day before (here: the same request twice), WordPress writes nothing by itself.
		const days = json( wp( 'eval', `global $wpdb; $n = 'trp_machine_translation_counter'; $out = array();
			$l = TRP_Translate_Press::get_trp_instance()->get_component( 'machine_translator_logger' );
			foreach ( array( 'with', 'with', 'without' ) as $k ) {
				if ( $k === 'without' ) { remove_all_filters( 'pre_update_option_' . $n ); }
				$l->increase_counter_with_value( 400000 );
				update_option( $n, 0 ); // As in maybe_reset_counter_date().
				$out[] = (int) $l->get_current_counter();
			}
			$l->increase_counter_with_value( 5 );
			$out[] = AITP_TP_Quota::used_today();
			$wpdb->update( $wpdb->options, array( 'option_value' => 0 ), array( 'option_name' => $n ) ); wp_cache_flush();
			echo wp_json_encode( array( "days" => $out ) );` ) ).days;
		record( 'quota: the count of the day before goes on a new day, also with a persistent object cache', { days }, {
			back_to_zero_every_day: days[ 0 ] === 0 && days[ 1 ] === 0,
			not_without_the_plugin: days[ 2 ] === 400000,
			the_card_knows_the_real_number: days[ 3 ] === 400005,
		} );
	},

	async concurrent() {
		await reset();
		await mock( { mode: 'ok', delay_ms: 1500 } );
		const vs = await Promise.all( [ visit( 'de_DE', 'okay-article' ), visit( 'de_DE', 'okay-article' ), visit( 'de_DE', 'okay-article' ) ] );
		const ms = await mockStats();
		const ver = verify( [ 'de_DE' ] ).de_DE;
		await mock( { mode: 'ok' } );
		const items = ms.log.filter( ( x ) => /German/.test( x.target ) ).reduce( ( a, x ) => a + x.items, 0 );
		record( 'concurrent: 3 simultaneous views of one page', { items_sent: items, rows: ver.rows, saved: ver.status1, ms: vs.map( ( x ) => x.ms ) }, {
			no_double_translation: items <= ver.rows * 1.1,
			no_mismatch: ver.mismatch === 0,
		} );
	},

	async manual() {
		await reset();
		await visit( 'es_MX', 'okay-home' );
		// A human edits two translations (status 2) and two strings are reset to untranslated.
		const out = wp( 'eval', `global $wpdb; $t = $wpdb->prefix . 'trp_dictionary_en_us_es_mx';
			$ids = $wpdb->get_col("SELECT id FROM $t WHERE status = 1 AND id > 10 ORDER BY id LIMIT 4");
			$wpdb->query("UPDATE $t SET translated = 'TRADUCCION MANUAL', status = 2 WHERE id IN ({$ids[0]}, {$ids[1]})");
			$wpdb->query("UPDATE $t SET translated = '', status = 0 WHERE id IN ({$ids[2]}, {$ids[3]})");
			$wpdb->query("TRUNCATE {$wpdb->prefix}aitp_cache"); $wpdb->query("TRUNCATE {$wpdb->prefix}trp_machine_translation_locks");
			echo json_encode($ids);` );
		const ids = JSON.parse( out.slice( out.indexOf( '[' ) ) );
		await mock( { mode: 'ok' } );
		const before = ( await mockStats() ).log.length;
		await visit( 'es_MX', 'okay-home' );
		const log = ( await mockStats() ).log.slice( before );
		const rows = JSON.parse( wp( 'eval', `global $wpdb; echo json_encode($wpdb->get_results("SELECT id, status, translated FROM {$wpdb->prefix}trp_dictionary_en_us_es_mx WHERE id IN (${ ids.join( ',' ) })", ARRAY_A));` ).replace( /^[^\[]*/, '' ) );
		const byId = Object.fromEntries( rows.map( ( r ) => [ r.id, r ] ) );
		record( 'manual translations (status 2) untouched', { items_sent: log.reduce( ( a, x ) => a + x.items, 0 ), rows }, {
			manual_kept: [ ids[ 0 ], ids[ 1 ] ].every( ( i ) => byId[ i ].status === '2' && byId[ i ].translated === 'TRADUCCION MANUAL' ),
			reset_rows_filled: [ ids[ 2 ], ids[ 3 ] ].every( ( i ) => byId[ i ].status === '1' && byId[ i ].translated !== '' ),
			only_untranslated_sent: log.reduce( ( a, x ) => a + x.items, 0 ) === 2,
		} );
	},

	async queue() {
		const q = ( ...a ) => wp( 'aitp', 'queue', ...a );
		const qset = ( obj ) => wp( 'eval', `update_option('aitp_queue_settings', array_merge(AITP_Queue::defaults(), json_decode('${ JSON.stringify( obj ) }', true)), false); echo 'ok';` );
		const qstatus = () => json( q( 'status' ) );
		const run = ( ...extra ) => json( q( 'run', '--ignore-rate', '--minutes=8', ...extra ) );
		const fresh = async () => {
			await reset();
			wp( 'eval', 'global $wpdb; $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_queue"); delete_option("aitp_queue_state"); delete_option("aitp_queue_lock"); delete_option("aitp_e2e_page_cache"); exec("rm -rf " . WP_CONTENT_DIR . "/e2e-cache"); echo 1;' );
			qset( {} );
			q( 'sync' );
			q( 'start' );
		};
		const totals = ( p ) => Object.values( p ).reduce( ( a, by ) => { for ( const [ k, n ] of Object.entries( by ) ) a[ k ] = ( a[ k ] || 0 ) + n; return a; }, {} );

		// 1. Whole site translated with no visitor at all.
		await fresh();
		let t0 = Date.now();
		let r = run();
		let st = qstatus();
		let v = verify( LANGS );
		let s = sum( v );
		const ms = await mockStats();
		record( 'queue: whole site from scratch, no visitors', { run: r, secs: Math.round( ( Date.now() - t0 ) / 1000 ), progress: totals( st.progress ), ...s, requests: ms.requests, day_bytes: st.state.day_bytes, tp_counter: state().tp_counter }, {
			all_pages_done: ( totals( st.progress ).done || 0 ) === 54,
			all_strings_translated: s.status1 === s.rows && s.rows > 2000,
			no_mismatch: s.mismatch === 0,
			no_english_saved: s.english_saved === 0,
			queue_chars_match_tp_counter: st.state.day_bytes === state().tp_counter,
		} );

		// 2. Interrupted and resumed; a stale lock from a crashed run is taken over.
		await fresh();
		const r1 = json( q( 'run', '--ignore-rate', '--pages=7' ) );
		const mid = totals( qstatus().progress );
		wp( 'option', 'update', 'aitp_queue_lock', String( Math.floor( Date.now() / 1000 ) + 600 ) );
		const busy = json( q( 'run', '--ignore-rate', '--pages=1' ) );
		wp( 'option', 'update', 'aitp_queue_lock', String( Math.floor( Date.now() / 1000 ) - 10 ) );
		r = run();
		st = qstatus();
		v = verify( LANGS );
		s = sum( v );
		record( 'queue: interrupted, locked, resumed', { first: r1, mid, busy: busy.result, end: totals( st.progress ), mismatch: s.mismatch }, {
			stopped_after_7_visits: r1.visited === 7,
			second_run_blocked_by_lock: busy.result === 'busy',
			stale_lock_taken_over: ( totals( st.progress ).done || 0 ) === 54,
			no_mismatch: s.mismatch === 0,
		} );

		// 3. Queue's own daily cap.
		await fresh();
		qset( { queue_cap: 20000 } );
		r = run();
		st = qstatus();
		record( 'queue: own daily character cap 20000', { run: r, day_bytes: st.state.day_bytes, wait: st.state.wait_reason, progress: totals( st.progress ) }, {
			waits_for_cap: r.result === 'waiting' && st.state.wait_reason === 'queue_cap',
			overshoot_at_most_one_page: st.state.day_bytes >= 20000 && st.state.day_bytes < 20000 + 15000,
			not_all_done: ( totals( st.progress ).done || 0 ) < 54,
		} );

		// 4. TranslatePress limit with reserve for visitors (limit 50000, reserve 20% -> stop at 40000).
		await fresh();
		setLimit( 50000 );
		r = run();
		st = qstatus();
		const counter = state().tp_counter;
		setLimit( 1000000 );
		record( 'queue: keeps 20% of the TranslatePress limit for visitors', { run: r, tp_counter: counter, wait: st.state.wait_reason }, {
			waits_for_tp_limit: st.state.wait_reason === 'tp_limit',
			reserve_left: counter < 50000 && counter >= 40000,
		} );

		// 5. Provider rejects the key: the queue stops after one page.
		await fresh();
		await mock( { mode: 'e401' } );
		r = run();
		st = qstatus();
		const m5 = await mockStats();
		await mock( { mode: 'ok' } );
		wp( 'eval', 'delete_option("aitp_breaker"); echo 1;' );
		record( 'queue: invalid key stops the queue', { run: r, wait: st.state.wait_reason, requests: m5.requests, progress: totals( st.progress ) }, {
			queue_waits: r.result === 'waiting' && [ 'auth', 'breaker' ].includes( st.state.wait_reason ),
			one_page_tried: r.visited === 1,
			at_most_one_wave_sent: m5.requests <= 3,
			nothing_marked_done: ! totals( st.progress ).done,
		} );

		// 6. Forged, expired, foreign-path and replayed signatures.
		await fresh();
		const probes = Object.fromEntries( [ 'valid', 'forged', 'expired', 'other_path' ].map( ( m ) => [ m, json( wp( 'eval-file', '/e2e/warm-probe.php', m ) ) ] ) );
		record( 'queue: only a valid, unused signature is accepted', probes, {
			valid_accepted: probes.valid.first.report === true,
			replay_rejected: probes.valid.replay.report === false,
			forged_rejected: probes.forged.first.report === false,
			expired_rejected: probes.expired.first.report === false,
			other_path_rejected: probes.other_path.first.report === false,
			pages_still_served: [ probes.forged, probes.expired, probes.other_path ].every( ( p ) => p.first.http === 200 ),
		} );

		// 7. A visitor browses while the queue runs.
		await fresh();
		await mock( { mode: 'ok', delay_ms: 600 } );
		const runner = new Promise( ( res ) => { execFile( DIR + '/wp.sh', [ 'aitp', 'queue', 'run', '--ignore-rate', '--minutes=8' ], () => res() ); } );
		const views = [];
		for ( let i = 0; i < 3; i++ ) for ( const l of [ 'fr_FR', 'ja', 'ar' ] ) for ( const p of PAGES ) views.push( await visit( l, p ) );
		await runner;
		await mock( { mode: 'ok' } );
		const m7 = await mockStats();
		v = verify( LANGS );
		s = sum( v );
		const items = m7.log.reduce( ( a, x ) => a + x.items, 0 );
		record( 'queue: visitor browsing at the same time', { visitor_views: views.length, items_sent: items, rows: s.rows, ...s, max_view_ms: Math.max( ...views.map( ( x ) => x.ms ) ) }, {
			no_mismatch: s.mismatch === 0,
			all_translated: s.status1 === s.rows,
			no_double_translation: items <= s.rows * 1.05,
			views_ok: views.every( ( x ) => x.status === 200 ),
		} );

		// 8. Page caches.
		await fresh();
		wp( 'option', 'update', 'aitp_e2e_page_cache', 'query' );
		r = run();
		st = qstatus();
		const cached = wp( 'eval', 'echo count(glob(WP_CONTENT_DIR . "/e2e-cache/*.html") ?: array());' ).trim();
		record( 'queue: cache that keys on the query string', { run: r, progress: totals( st.progress ), cache_files: cached }, {
			all_done: ( totals( st.progress ).done || 0 ) === 54,
			queue_pages_not_stored_in_cache: cached === '0',
		} );
		await fresh();
		wp( 'option', 'update', 'aitp_e2e_page_cache', 'ignore_query' );
		await visit( 'fr_FR', 'okay-home' ); // A visitor fills the cache.
		wp( 'eval', 'global $wpdb; $wpdb->query("UPDATE {$wpdb->prefix}aitp_queue SET priority = 9"); $wpdb->query("UPDATE {$wpdb->prefix}aitp_queue SET priority = 0 WHERE url LIKE \'%/fr/okay-home/\'"); echo 1;' );
		const r8 = json( q( 'run', '--ignore-rate', '--pages=1' ) );
		const row = JSON.parse( wp( 'eval', 'global $wpdb; echo json_encode($wpdb->get_row("SELECT status, note FROM {$wpdb->prefix}aitp_queue WHERE url LIKE \'%/fr/okay-home/\'", ARRAY_A));' ).replace( /^[^{]*/, '' ) );
		wp( 'option', 'delete', 'aitp_e2e_page_cache' );
		record( 'queue: cache that ignores query strings is detected', { run: r8, row }, {
			not_marked_done: row.status !== 'done',
			reason_page_cache: row.note === 'no_report',
		} );

		// 9. Edited content goes back into the queue.
		await fresh();
		run();
		const pid = wp( 'post', 'list', '--post_type=page', '--name=okay-product', '--field=ID' ).trim();
		wp( 'post', 'update', pid, '--post_content=<p>Updated product text with 2 new sentences. Second sentence here.</p>' );
		st = qstatus();
		const again = totals( st.progress );
		r = run();
		v = verify( LANGS );
		s = sum( v );
		record( 'queue: edited page queued again and translated', { after_edit: again, run: r, mismatch: s.mismatch, untranslated: s.status0 }, {
			six_rows_requeued: again.pending === 6,
			retranslated: s.status0 === 0 && s.mismatch === 0,
		} );
	},

	async guard() {
		// The queue must not drive another engine (e.g. HHG) or run with automatic translation off.
		const q = ( ...a ) => wp( 'aitp', 'queue', ...a );
		const qs = () => json( wp( 'eval', 'echo wp_json_encode(AITP_Queue::state());' ) );
		const eng = ( v ) => wp( 'eval', `$m = get_option('trp_machine_translation_settings'); $m['translation-engine'] = '${ v }'; update_option('trp_machine_translation_settings', $m); echo 1;` );
		const auto = ( v ) => wp( 'eval', `$m = get_option('trp_machine_translation_settings'); $m['machine-translation'] = '${ v }'; update_option('trp_machine_translation_settings', $m); echo 1;` );
		const before = wp( 'eval', '$m = get_option("trp_machine_translation_settings"); echo $m["translation-engine"] . "|" . $m["machine-translation"];' ).trim().split( '|' );
		q( 'sync' );
		q( 'start' );
		const tpBefore = state().tp_counter;
		eng( 'hhgfotr_gemini' );
		const r1 = json( q( 'run', '--ignore-rate', '--pages=3' ) );
		const s1 = qs();
		const rep = json( wp( 'aitp', 'audit', 'repair', '--ids=1,2,3' ) );
		eng( before[ 0 ] );
		wp( 'eval', '$s = get_option("aitp_queue_state"); $s["wait_until"] = 0; $s["wait_reason"] = ""; update_option("aitp_queue_state", $s); echo 1;' );
		auto( 'no' );
		const r2 = json( q( 'run', '--ignore-rate', '--pages=3' ) );
		const s2 = qs();
		auto( before[ 1 ] );
		wp( 'eval', '$s = get_option("aitp_queue_state"); $s["wait_until"] = 0; $s["wait_reason"] = ""; update_option("aitp_queue_state", $s); echo 1;' );
		q( 'pause' );
		record( 'guard: queue waits when another engine is selected or automatic translation is off', { other_engine: { run: r1, reason: s1.wait_reason, repair: rep }, automatic_off: { run: r2, reason: s2.wait_reason }, tp_chars: state().tp_counter - tpBefore }, {
			no_visit_other_engine: r1.visited === 0 && s1.wait_reason === 'engine_not_selected',
			repair_refused_other_engine: rep.reset === 0 && rep.skipped.engine_not_selected === 3,
			no_visit_automatic_off: r2.visited === 0 && s2.wait_reason === 'automatic_off',
			nothing_sent: state().tp_counter === tpBefore,
		} );
	},

	async audit() {
		const q = ( ...a ) => wp( 'aitp', 'queue', ...a );
		const a = ( ...x ) => json( wp( 'aitp', 'audit', ...x ) );
		const seedc = ( ...x ) => json( wp( 'eval-file', '/e2e/audit-seed.php', ...x ) );
		const key = ( k, l, id ) => `${ k }|${ l }|${ id }`;
		const list = ( ...x ) => a( 'list', '--limit=5000', ...x ).rows;

		// Fully translated site (backfill queue), then plant the HHG failure types.
		await reset();
		wp( 'eval', 'global $wpdb; foreach (array("queue","audit","repair","batches") as $t) $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_$t"); foreach (array("aitp_queue_settings","aitp_queue_state","aitp_queue_lock","aitp_audit_state","aitp_audit_lock","aitp_repair_batches","aitp_audit_settings") as $o) delete_option($o); echo 1;' ); // Every language: another group may have left only one.
		q( 'sync' );
		q( 'start' );
		json( q( 'run', '--ignore-rate', '--minutes=8' ) );
		const before = sum( verify( LANGS ) );
		const seeded = seedc( 'seed' );
		const seed = seedc( 'dump' );
		const bad = seed.rows.filter( ( r ) => r.type !== 'manual' );
		const manualRows = seed.rows.filter( ( r ) => r.type === 'manual' );
		const isBad = new Set( bad.map( ( r ) => key( r.kind, r.lang, r.id ) ) );

		// 1. Check.
		let t0 = Date.now();
		const scan = a( 'scan', '--minutes=5' );
		const secs = ( Date.now() - t0 ) / 1000;
		let found = list();
		const byKey = Object.fromEntries( found.map( ( f ) => [ key( f.kind, f.lang, f.row_id ), f ] ) );
		const missed = bad.filter( ( r ) => ! byKey[ key( r.kind, r.lang, r.id ) ] );
		const missedErr = bad.filter( ( r ) => ( byKey[ key( r.kind, r.lang, r.id ) ] || {} ).severity !== 'error' );
		const falseErr = found.filter( ( f ) => f.severity === 'error' && ! isBad.has( key( f.kind, f.lang, f.row_id ) ) );
		const falseSus = found.filter( ( f ) => f.severity !== 'error' && ! isBad.has( key( f.kind, f.lang, f.row_id ) ) );
		record( 'audit: check finds planted bad translations', {
			translated_before: before.status1, seeded: seeded.seeded, scanned: scan.scanned, secs,
			findings: found.length, errors: found.filter( ( f ) => f.severity === 'error' ).length,
			missed: missed.map( ( r ) => r.type + ':' + r.lang ), not_error_yet: missedErr.map( ( r ) => r.type + ':' + r.lang + ( r.long ? ':long' : ':short' ) ),
			false_errors: falseErr.length, other_suspects: falseSus.length,
			shift_codes: bad.filter( ( r ) => r.type === 'shift' ).map( ( r ) => [ r.lang, r.long ? 'long' : 'short', ( byKey[ key( r.kind, r.lang, r.id ) ] || {} ).codes || null ] ),
			false_error_rows: falseErr.slice( 0, 5 ).map( ( f ) => [ f.kind, f.lang, f.row_id, f.codes, f.original.slice( 0, 80 ), f.translated.slice( 0, 80 ) ] ),
		}, {
			every_planted_row_found: missed.length === 0,
			truncated_structured_placeholder_are_errors: bad.filter( ( r ) => [ 'truncated', 'structured', 'placeholder' ].includes( r.type ) ).every( ( r ) => ( byKey[ key( r.kind, r.lang, r.id ) ] || {} ).severity === 'error' ),
			no_false_errors: falseErr.length === 0,
			manual_rows_not_listed: manualRows.every( ( r ) => ! byKey[ key( r.kind, r.lang, r.id ) ] ),
			nothing_changed_by_check: seedc( 'check' ).manual_sum === seed.manual_sum && seedc( 'check' ).rows.every( ( r ) => r.type === 'manual' ? r.status === 2 : r.is_bad ),
		} );

		// 2. AI check of the suspects (short shifted rows the rules cannot prove).
		wp( 'eval', 'update_option("aitp_audit_settings", array("ai_check" => true, "gettext" => true)); echo 1;' );
		const tpBefore = state().tp_counter;
		const ai = a( 'ai-check', '--severity=suspect' );
		const tpAfter = state().tp_counter;
		found = list();
		const byKey2 = Object.fromEntries( found.map( ( f ) => [ key( f.kind, f.lang, f.row_id ), f ] ) );
		const shiftNotErr = bad.filter( ( r ) => ( byKey2[ key( r.kind, r.lang, r.id ) ] || {} ).severity !== 'error' );
		const goodMarkedBad = found.filter( ( f ) => f.ai === 'mismatch' && ! isBad.has( key( f.kind, f.lang, f.row_id ) ) );
		record( 'audit: AI check confirms the short misplaced rows', { ai, tp_chars: tpAfter - tpBefore, still_not_error: shiftNotErr.length, good_rows_flagged: goodMarkedBad.length, good_flagged_rows: goodMarkedBad.slice( 0, 8 ).map( ( f ) => [ f.lang, f.row_id, f.original.slice( 0, 100 ), f.translated.slice( 0, 100 ) ] ) }, {
			every_planted_row_now_error: shiftNotErr.length === 0,
			good_neighbours_cleared: goodMarkedBad.length === 0,
			ai_counted_in_tp_limit: tpAfter > tpBefore,
		} );

		// 3. Repair: one planted row is fixed by someone else after the check -> skipped.
		const other = bad.find( ( r ) => r.type === 'english' && r.lang === 'fr_FR' );
		wp( 'eval-file', '/e2e/audit-seed.php', 'edit', other.lang, String( other.id ), other.good );
		// Planted rows include interface text and rows on no known page: opt in to reset them too
		// (the default, known pages only, is covered by the pagemap scenario).
		const rep = a( 'repair', '--severity=error', '--yes', '--include-unlinked' );
		let chk = seedc( 'check' );
		const resetRows = chk.rows.filter( ( r ) => r.type !== 'manual' && r.status === 0 && r.empty );
		record( 'audit: repair backs up and resets only unchanged machine rows', { repair: rep, reset_rows: resetRows.length }, {
			all_planted_reset_but_edited_one: rep.reset === bad.length - 1 && resetRows.length === bad.length - 1,
			edited_row_skipped: ( rep.skipped.changed || 0 ) === 1 && chk.rows.find( ( r ) => r.id === other.id && r.lang === other.lang ).is_good,
			manual_untouched: chk.manual_sum === seed.manual_sum,
			pages_queued: rep.pages > 0,
		} );

		// 4. Backfill queue translates them again.
		json( q( 'run', '--ignore-rate', '--minutes=5' ) );
		let v = sum( verify( LANGS ) );
		chk = seedc( 'check' );
		// The broken JSON-LD row is reset to untranslated; no page renders it, so nothing retranslates it.
		const notGood = chk.rows.filter( ( r ) => ! [ 'manual', 'structured' ].includes( r.type ) && r.kind === 'dictionary' && ! r.is_good );
		const structuredRow = chk.rows.find( ( r ) => r.type === 'structured' );
		record( 'audit: repaired rows translated again correctly', { verify: v, not_good: notGood.map( ( r ) => r.type + ':' + r.lang ) }, {
			no_mismatch_left: v.mismatch === 0,
			planted_rows_now_correct: notGood.length === 0,
			structured_left_untranslated: structuredRow.status === 0 && structuredRow.empty,
			manual_untouched: chk.manual_sum === seed.manual_sum,
		} );

		// 5. Rollback; one repaired row was corrected by hand in between and must be kept.
		const hand = bad.find( ( r ) => r.type === 'truncated' && r.lang === 'ja' );
		wp( 'eval-file', '/e2e/audit-seed.php', 'manual', hand.lang, String( hand.id ) );
		const rb = a( 'rollback', String( rep.batch ) );
		chk = seedc( 'check' );
		const restored = chk.rows.filter( ( r ) => r.is_bad && r.status === 1 && r.type !== 'manual' );
		record( 'audit: rollback restores the old text exactly, keeps manual work', { rollback: rb, restored_exact: restored.length }, {
			restored_all_but_manual: rb.restored === rep.reset - 1 && restored.length === rep.reset - 1,
			manual_kept: ( rb.skipped.manual || 0 ) === 1 && chk.rows.find( ( r ) => r.id === hand.id && r.lang === hand.lang ).status === 2,
			original_manual_rows_untouched: chk.rows.filter( ( r ) => r.type === 'manual' ).every( ( r ) => r.status === 2 && r.is_bad ),
		} );

		// 5b. Accepted list: rows people reviewed are listed but never repaired.
		const accRows = restored.filter( ( r ) => r.kind === 'dictionary' ).slice( 0, 4 ).map( ( r ) => seed.rows.find( ( x ) => x.id === r.id && x.lang === r.lang && x.kind === r.kind ) );
		// The last entry has a wrong id (copied database): it must be found by its original text.
		const accB64 = Buffer.from( JSON.stringify( { rows: accRows.map( ( r, i ) => ( { language: i === 3 ? r.lang.toLowerCase() : r.lang, id: i === 3 ? r.id + 900000 : r.id, original: r.original, new: r.bad, table: r.kind } ) ) } ) ).toString( 'base64' );
		wp( 'eval', `file_put_contents(WP_CONTENT_DIR . "/e2e-state/accepted.json", base64_decode("${ accB64 }")); echo 1;` );
		const prot = a( 'protect', '/var/www/html/wp-content/e2e-state/accepted.json', '--label=e2e reviewed' );
		a( 'scan', '--minutes=5' );
		const accKeys = new Set( accRows.map( ( r ) => key( r.kind, r.lang, r.id ) ) );
		const accFound = list( '--state=accepted' ).filter( ( f ) => accKeys.has( key( f.kind, f.lang, f.row_id ) ) );
		const openAcc = list().filter( ( f ) => accKeys.has( key( f.kind, f.lang, f.row_id ) ) );
		const accIds = list( '--state=all' ).filter( ( f ) => accKeys.has( key( f.kind, f.lang, f.row_id ) ) ).map( ( f ) => f.id );
		const accRep = a( 'repair', `--ids=${ accIds.join( ',' ) }` );
		chk = seedc( 'check' );
		const stillBad = chk.rows.filter( ( r ) => accKeys.has( key( r.kind, r.lang, r.id ) ) && r.is_bad && r.status === 1 );
		wp( 'aitp', 'audit', 'unprotect', '--label=e2e reviewed' );
		const reopened = list().filter( ( f ) => accKeys.has( key( f.kind, f.lang, f.row_id ) ) );
		record( 'audit: accepted list is listed but never repaired', { protect: prot, accepted_found: accFound.length, open_while_accepted: openAcc.length, repair: accRep, unchanged: stillBad.length, reopened: reopened.length }, {
			all_added: prot.added === 4 && prot.by_original === 1,
			listed_as_accepted: accFound.length === 4 && openAcc.length === 0,
			repair_refused: accRep.reset === 0 && ( accRep.skipped.accepted || 0 ) === 4,
			text_unchanged: stillBad.length === 4,
			reopened_after_removal: reopened.length === 4,
		} );

		// 6. Import of a candidate list.
		seedc( 'import-file' );
		wp( 'eval', 'global $wpdb; $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_audit"); echo 1;' );
		const imp = a( 'import', '/var/www/html/wp-content/e2e-state/import.json' );
		record( 'audit: import keeps only candidates that still match', imp, {
			planted_rows_added: imp.added === bad.length - 2, // minus the hand-corrected one and the one edited by someone else
			manual_refused: imp.manual === manualRows.length + 1,
			changed_refused: imp.changed + imp.untranslated >= 2,
			unknown_language_refused: imp.missing === 1,
		} );

		// 7. Scale: 50,000 more rows.
		seedc( 'big', '50000' );
		t0 = Date.now();
		const big = a( 'scan', '--minutes=10' );
		const bigSecs = ( Date.now() - t0 ) / 1000;
		const bigErr = list( '--lang=es_MX', '--severity=error' ).length;
		seedc( 'unbig' );
		record( 'audit: 50,000 extra rows checked', { scanned: big.scanned, secs: bigSecs, es_errors: bigErr }, {
			finished: big.result === 'done',
			under_3_minutes: bigSecs < 180,
			no_false_errors: bigErr === 0,
		} );
		seedc( 'restore-gettext' );
		wp( 'eval', 'delete_option("aitp_audit_settings"); echo 1;' );
	},

	async autofix() {
		// Batch auto repair: off by default, fixes "wrong" page text one batch at a time by
		// visiting only those pages (queue stays paused), leaves everything else alone,
		// stops by itself on failures or engine switches, batches roll back exactly.
		const q = ( ...a ) => wp( 'aitp', 'queue', ...a );
		const a = ( ...x ) => json( wp( 'aitp', 'audit', ...x ) );
		const af = ( ...x ) => json( wp( 'aitp', 'autofix', ...x ) );
		const afTry = ( ...x ) => { try { return wp( 'aitp', 'autofix', ...x ); } catch ( e ) { return 'ERR ' + String( e.stdout || '' ) + String( e.stderr || '' ).split( '\n' ).filter( ( l ) => ! /Container /.test( l ) ).join( ' ' ); } };
		const seedc = ( ...x ) => json( wp( 'eval-file', '/e2e/audit-seed.php', ...x ) );
		const eng = ( v ) => wp( 'eval', `$m = get_option('trp_machine_translation_settings'); $m['translation-engine'] = '${ v }'; update_option('trp_machine_translation_settings', $m); echo 1;` );
		const engine0 = wp( 'eval', '$m = get_option("trp_machine_translation_settings"); echo $m["translation-engine"];' ).trim();
		const key = ( k, l, id ) => `${ k }|${ l }|${ id }`;
		const qstate = () => json( wp( 'eval', 'echo wp_json_encode(AITP_Queue::state());' ) );
		const batches = () => json( wp( 'eval', 'echo wp_json_encode((object) AITP_Audit::batches());' ) );

		await reset();
		wp( 'eval', 'global $wpdb; foreach (array("queue","audit","repair","batches","protect") as $t) $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_$t"); foreach (array("aitp_queue_settings","aitp_queue_state","aitp_queue_lock","aitp_audit_state","aitp_audit_lock","aitp_repair_batches","aitp_audit_settings","aitp_autofix_state","aitp_autofix_settings","aitp_autofix_lock") as $o) delete_option($o); echo 1;' );
		q( 'sync' );
		q( 'start' );
		json( q( 'run', '--ignore-rate', '--minutes=8' ) );
		q( 'pause' );
		seedc( 'seed' );
		const seed = seedc( 'dump' );
		a( 'scan', '--minutes=5' );
		const found = a( 'list', '--limit=5000', '--state=all' ).rows;
		// 0.7.0: the auto repair takes "certainly wrong" (tier a) page text only.
		const tierOf = Object.fromEntries( found.map( ( f ) => [ key( f.kind, f.lang, f.row_id ), f.tier ] ) );
		const errRows = seed.rows.filter( ( r ) => r.kind === 'dictionary' && r.type !== 'manual' && r.type !== 'structured' && tierOf[ key( r.kind, r.lang, r.id ) ] === 'a' );
		const otherRows = seed.rows.filter( ( r ) => r.type !== 'manual' && ! errRows.includes( r ) );
		const batchesBefore = Object.keys( batches() ).length;

		// 1. Off by default.
		const refused = afTry( 'start' );
		af( 'settings', '--enabled=1', '--batch=20', '--max-batches=0' ); // 0.7.0: one batch per start by default.

		// 2. Run until there is nothing left it may repair.
		const started = afTry( 'start' );
		const tp0 = state().tp_counter;
		const t0 = Date.now();
		const run = af( 'run', '--ignore-rate', '--minutes=15' );
		const secs = ( Date.now() - t0 ) / 1000;
		let st = run.state;
		let chk = seedc( 'check' );
		const byKey = ( rows ) => Object.fromEntries( rows.map( ( r ) => [ key( r.kind, r.lang, r.id ), r ] ) );
		let cur = byKey( chk.rows );
		const fixed = errRows.filter( ( r ) => cur[ key( r.kind, r.lang, r.id ) ].is_good );
		const others = otherRows.filter( ( r ) => ! ( cur[ key( r.kind, r.lang, r.id ) ].is_bad && cur[ key( r.kind, r.lang, r.id ) ].status === 1 ) );
		const bAll = batches();
		const autoIds = Object.keys( bAll ).filter( ( id ) => bAll[ id ].auto );
		record( 'autofix: repairs wrong page text batch by batch, leaves the rest', {
			refused_before_switch: refused.slice( 0, 120 ), started: started.slice( 0, 120 ), result: run.result, status: st.status, reason: st.reason, secs,
			wrong_rows: errRows.length, fixed: fixed.length, left: st.left, batches: st.batches, history: st.history.map( ( h ) => [ h.lang, h.reset, h.ok, h.wrong, h.untranslated, h.result ] ),
			other_rows_touched: others.map( ( r ) => r.type + ':' + r.lang ), tp_chars: state().tp_counter - tp0, queue: qstate().status,
			fail_reasons: state().fail_reasons, // Why rows stayed untranslated, if any (failed once in a full run, 2026-11-15, not reproduced).
			left_untranslated: st.history.filter( ( h ) => h.untranslated > 0 ).map( ( h ) => h.lang ),
		}, {
			off_by_default: /disabled/.test( refused ),
			finished: st.status === 'done' || ( st.status === 'stopped' && st.reason === 'no_page' ), // 0.7.0: rows on no known page left -> "no_page", not "done".
			every_batch_ok: st.history.length > 0 && st.history.every( ( h ) => h.result === 'ok' ),
			wrong_rows_fixed_or_reported: fixed.length + st.left.no_page >= errRows.length && fixed.length > 0,
			suspects_gettext_structured_untouched: others.length === 0,
			manual_untouched: chk.manual_sum === seed.manual_sum,
			batches_marked_auto: autoIds.length === st.history.length && Object.keys( bAll ).length === batchesBefore + st.history.length,
			structured_left_for_a_person: seed.rows.filter( ( r ) => r.type === 'structured' ).every( ( r ) => tierOf[ key( r.kind, r.lang, r.id ) ] === 'b' ), // 0.7.0: never picked (tier b).
			queue_stayed_paused: qstate().status === 'stopped',
		} );

		// 3. Roll back one auto batch: exact.
		const frEntry = st.history.find( ( h ) => h.lang === 'fr_FR' ) || st.history[ 0 ];
		if ( ! frEntry ) return;
		const rb = a( 'rollback', String( frEntry.batch ) );
		chk = seedc( 'check' );
		cur = byKey( chk.rows );
		const frErr = errRows.filter( ( r ) => r.lang === frEntry.lang );
		const backBad = frErr.filter( ( r ) => cur[ key( r.kind, r.lang, r.id ) ].is_bad && cur[ key( r.kind, r.lang, r.id ) ].status === 1 );
		record( 'autofix: a batch rolls back exactly', { batch: frEntry.batch, rollback: rb, rows: frErr.length, back_to_old_text: backBad.length }, {
			restored_all: rb.restored === frEntry.reset && frErr.filter( ( r ) => fixed.includes( r ) ).every( ( r ) => backBad.includes( r ) ),
		} );

		// 4. Engine switched to another plugin: refuses to start, and a running repair stops.
		eng( 'hhgfotr_gemini' );
		const refused2 = afTry( 'start' );
		eng( engine0 );
		af( 'settings', '--enabled=1', '--batch=20', `--languages=${ frEntry.lang }` );
		afTry( 'start' );
		eng( 'hhgfotr_gemini' );
		const nb = Object.keys( batches() ).length;
		const run2 = af( 'run', '--ignore-rate', '--minutes=1' );
		const nb2 = Object.keys( batches() ).length;
		eng( engine0 );
		record( 'autofix: stops when TranslatePress uses another engine', { refused: refused2.slice( 0, 120 ), status: run2.state.status, reason: run2.state.reason, new_batches: nb2 - nb }, {
			start_refused: /engine_not_selected/.test( refused2 ),
			running_stopped: run2.state.status === 'stopped' && run2.state.reason === 'engine_not_selected',
			nothing_reset: nb2 === nb,
		} );

		// 5. The provider answers in English: the batch fails and the auto repair stops by itself.
		await mock( { mode: 'english', target: '' } );
		wp( 'eval', 'global $wpdb; $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_cache"); $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_failures"); echo 1;' );
		const tp1 = state().tp_counter;
		afTry( 'start' );
		const run3 = af( 'run', '--ignore-rate', '--minutes=8' );
		await mock( { mode: 'ok' } );
		st = run3.state;
		const b3 = batches();
		const newAuto = Object.keys( b3 ).filter( ( id ) => b3[ id ].auto && ! autoIds.includes( id ) );
		chk = seedc( 'check' );
		cur = byKey( chk.rows );
		const englishSaved = seed.rows.filter( ( r ) => r.lang === frEntry.lang && r.type !== 'manual' && cur[ key( r.kind, r.lang, r.id ) ].status === 1 && ! cur[ key( r.kind, r.lang, r.id ) ].is_bad && ! cur[ key( r.kind, r.lang, r.id ) ].is_good );
		const rb3 = newAuto.length ? a( 'rollback', newAuto[ 0 ] ) : { restored: 0 };
		chk = seedc( 'check' );
		cur = byKey( chk.rows );
		const restored3 = frErr.filter( ( r ) => fixed.includes( r ) && cur[ key( r.kind, r.lang, r.id ) ].is_bad && cur[ key( r.kind, r.lang, r.id ) ].status === 1 );
		record( 'autofix: stops by itself when a batch fails', { status: st.status, reason: st.reason, history: st.history.slice( 0, 1 ).map( ( h ) => [ h.reset, h.ok, h.wrong, h.untranslated, h.result, h.rate ] ), new_batches: newAuto.length, other_saved: englishSaved.length, rollback: rb3, tp_chars: state().tp_counter - tp1 }, {
			stopped_by_itself: st.status === 'stopped' && ( st.reason === 'too_many_failures' || st.reason.startsWith( 'provider_' ) ),
			only_one_batch: newAuto.length === 1,
			no_english_saved: englishSaved.length === 0,
			rolled_back_exactly: rb3.restored > 0 && restored3.length === frErr.filter( ( r ) => fixed.includes( r ) ).length,
		} );

		// 6. Pages deleted since they were mapped (2026-12-22: one of them stopped every repair): the
		//    next known page is tried, nothing is sent there any more; with only deleted pages it stops
		//    before anything is reset.
		const goneRows = frErr.filter( ( r ) => fixed.includes( r ) ).map( ( r ) => r.id );
		wp( 'eval', `global $wpdb; foreach (array("cache","failures") as $t) $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_$t"); delete_option("aitp_breaker"); for ($i = 1; $i <= 6; $i++) { $u = "http://localhost:8088/fr/aitp-deleted-$i/"; $wpdb->insert($wpdb->prefix . "aitp_pagemap", array("ukey" => sha1("${ frEntry.lang }|" . $u), "url" => $u, "source_url" => "http://localhost:8088/aitp-deleted-$i/", "lang" => "${ frEntry.lang }", "object_type" => "url", "object_id" => 0, "http" => 200, "note" => "", "mapped_at" => gmdate("Y-m-d H:i:s", time() + 100 - $i))); $id = $wpdb->insert_id; foreach (array(${ goneRows.join( ',' ) }) as $r) $wpdb->insert($wpdb->prefix . "aitp_pagestr", array("page_id" => $id, "lang" => "${ frEntry.lang }", "row_id" => $r)); } echo 1;` );
		const n6 = Object.keys( batches() ).length;
		afTry( 'start' );
		const run6 = af( 'run', '--ignore-rate', '--minutes=2' );
		const n7 = Object.keys( batches() ).length;
		afTry( 'start' );
		const run7 = af( 'run', '--ignore-rate', '--minutes=8' );
		cur = byKey( seedc( 'check' ).rows );
		const b7 = batches();
		const sent = Object.keys( b7 ).slice( n6 ).flatMap( ( id ) => ( b7[ id ].urls || [] ).map( ( u ) => u.url ) );
		const marks = json( wp( 'eval', 'global $wpdb; echo wp_json_encode(array("http" => array_map("intval", $wpdb->get_col("SELECT http FROM {$wpdb->prefix}aitp_pagemap WHERE url LIKE \'%aitp-deleted-%\' ORDER BY url"))));' ) ).http;
		record( 'autofix: deleted pages do not stop it', { rows: goneRows.length, first: [ run6.state.status, run6.state.reason, n7 - n6 ], then: [ run7.state.status, run7.state.reason ], history: run7.state.history.slice( 0, 2 ).map( ( h ) => [ h.reset, h.ok, h.result ] ), marks, sent }, {
			only_deleted_pages_stops_before_a_reset: run6.state.status === 'stopped' && run6.state.reason === 'visit_check' && n7 === n6,
			next_page_is_tried: run7.state.status === 'done' || run7.state.reason === 'no_page',
			rows_fixed: goneRows.length > 0 && frErr.filter( ( r ) => fixed.includes( r ) ).every( ( r ) => cur[ key( r.kind, r.lang, r.id ) ].is_good ),
			marked_as_gone: marks.length === 6 && marks.every( ( x ) => x === 404 ),
			nothing_sent_there: sent.length > 0 && ! sent.some( ( u ) => /aitp-deleted/.test( u ) ),
		} );
		wp( 'eval', 'global $wpdb; $wpdb->query("DELETE s FROM {$wpdb->prefix}aitp_pagestr s JOIN {$wpdb->prefix}aitp_pagemap m ON m.id = s.page_id WHERE m.url LIKE \'%aitp-deleted-%\'"); $wpdb->query("DELETE FROM {$wpdb->prefix}aitp_pagemap WHERE url LIKE \'%aitp-deleted-%\'"); echo 1;' );

		af( 'settings', '--enabled=0' );
		wp( 'eval', 'foreach (array("aitp_autofix_state","aitp_autofix_settings","aitp_audit_settings") as $o) delete_option($o); echo 1;' );
		seedc( 'restore-gettext' );
	},

	async pagemap() {
		// 0.6.0: page mapping (read-only visits), repairs limited to known pages, test journal.
		const q = ( ...a ) => wp( 'aitp', 'queue', ...a );
		const a = ( ...x ) => json( wp( 'aitp', 'audit', ...x ) );
		const m = ( ...x ) => json( wp( 'aitp', 'map', ...x ) );
		const j = ( ...x ) => json( wp( 'aitp', 'journal', ...x ) );
		const af = ( ...x ) => json( wp( 'aitp', 'autofix', ...x ) );
		const h = ( ...x ) => json( wp( 'eval-file', '/e2e/pagemap-help.php', ...x.map( String ) ) );
		const opt = ( k, v ) => wp( 'eval', `update_option('${ k }', json_decode(base64_decode('${ Buffer.from( JSON.stringify( v ) ).toString( 'base64' ) }'), true)); echo 1;` );
		const batches = () => json( wp( 'eval', 'echo wp_json_encode((object) AITP_Audit::batches());' ) );
		const L = 'fr_FR';
		const FA = 'Free shipping on every order over ninety nine dollars';
		const FB = 'Only on the home page: ask for a free sample today';
		const FC = 'A sentence that nobody has translated before this test';
		const FD = 'Another new footer line that appears during the journal test';

		await reset();
		wp( 'eval', 'global $wpdb; foreach (array("queue","audit","repair","batches","protect","pagemap","pagestr","journal","tasks") as $t) $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_$t"); foreach (array("aitp_queue_state","aitp_queue_lock","aitp_audit_state","aitp_audit_lock","aitp_repair_batches","aitp_audit_settings","aitp_autofix_state","aitp_autofix_settings","aitp_autofix_lock","aitp_map_state","aitp_map_lock","aitp_journal_state") as $o) delete_option($o); echo 1;' );
		opt( 'aitp_e2e_footer', [ [ FA, '' ], [ FB, 'okay-home' ] ] );
		wp( 'eval', `update_option('aitp_queue_settings', array_merge(AITP_Queue::defaults(), array('languages' => array('${ L }'))), false); echo 1;` );
		q( 'sync' );
		q( 'start' );
		json( q( 'run', '--ignore-rate', '--minutes=6' ) );
		q( 'pause' );
		const rowA = h( 'find', L, FA );
		const rowB = h( 'find', L, FB );
		const product = h( 'permalink', 'okay-product' ).url;

		// 1. Map one page: nothing translated or saved, footer text found although TranslatePress links it to no post.
		opt( 'aitp_e2e_footer', [ [ FA, '' ], [ FB, 'okay-home' ], [ FC, 'okay-product' ] ] );
		const metaBefore = h( 'meta', 'okay-product' ).links;
		h( 'meta', 'okay-product', 'clear' );
		const d0 = h( 'dict', L );
		const o0 = h( 'originals' );
		const req0 = ( await mockStats() ).requests;
		const started = wp( 'aitp', 'map', 'start', `--urls=${ product }`, `--languages=${ L }` );
		const run = m( 'run', '--ignore-rate', '--minutes=2' );
		const d1 = h( 'dict', L );
		const o1 = h( 'originals' );
		const req1 = ( await mockStats() ).requests;
		const metaAfter = h( 'meta', 'okay-product' );
		const pages = m( 'list' ).rows;
		const pg = pages[ 0 ] || {};
		const exp = json( wp( 'aitp', 'map', 'export', `--pages=${ pg.id }` ) );
		const expIds = exp.rows.map( ( r ) => Number( r.id ) );
		record( 'pagemap: read-only visit finds the rows a page shows', {
			started: started.slice( 0, 80 ), run, rowA: [ rowA.id, rowA.status, rowA.meta ], page: { found: pg.found, meta: pg.meta, meta_found: pg.meta_found, s1: pg.s1, s2: pg.s2, s0: pg.s0, unknown: pg.unknown, http: pg.http },
			dict_same: d0.sum === d1.sum, originals: [ o0.rows, o1.rows ], tp_links: [ metaBefore, metaAfter.links, metaAfter.markers ], mock_requests: req1 - req0, export_rows: exp.rows.length,
		}, {
			footer_not_linked_by_tp: rowA.status === '1' && rowA.meta === 0,
			one_page_mapped: run.status === 'done' && pages.length === 1 && pg.http === '200',
			found_rows: Number( pg.found ) > 0,
			tp_links_not_written: metaBefore > 0 && metaAfter.links === 0 && metaAfter.markers === 0,
			new_text_counted_not_saved: Number( pg.unknown ) >= 1 && d0.rows === d1.rows && o0.rows === o1.rows,
			nothing_changed: d0.sum === d1.sum,
			no_ai_request: req1 === req0,
			export_has_footer: expIds.includes( Number( rowA.id ) ) && ! expIds.includes( Number( rowB.id ) ),
			export_is_machine_rows: exp.rows.length === Number( pg.s1 ) && exp.rows.every( ( r ) => typeof r.old === 'string' && r.old !== '' ),
		} );
		opt( 'aitp_e2e_footer', [ [ FA, '' ], [ FB, 'okay-home' ] ] );

		// 2. Repair a mixed set: the row on a mapped page is reset and only that page is queued and visited;
		//    the row on no known page stays as it is.
		h( 'set', L, rowA.id, 1, FA );
		h( 'set', L, rowB.id, 1, FB );
		const cand = h( 'cand', L, `${ rowA.id },${ rowB.id }` );
		const imp = a( 'import', cand.file );
		const fnd = a( 'list', '--limit=50', '--source=import' ).rows;
		const fid = ( row ) => ( fnd.find( ( f ) => Number( f.row_id ) === Number( row.id ) ) || {} ).id;
		opt( 'aitp_e2e_visit_log', 1 );
		h( 'visits', 'clear' );
		// TranslatePress keeps a ~50 s "recently translated" lock per string; A was translated moments ago.
		wp( 'eval', 'global $wpdb; $wpdb->query("TRUNCATE {$wpdb->prefix}trp_machine_translation_locks"); echo 1;' );
		const r1 = a( 'repair', `--ids=${ fid( rowA ) },${ fid( rowB ) }` );
		const qrows = h( 'queue' ).rows;
		const pending = qrows.filter( ( r ) => r.status === 'pending' );
		q( 'start' );
		json( q( 'run', '--ignore-rate', '--minutes=2' ) );
		q( 'pause' );
		const visits = h( 'visits' ).visits;
		const nowA = h( 'find', L, FA );
		const nowB = h( 'find', L, FB );
		const prodPath = new URL( r1.urls[ 0 ] ? r1.urls[ 0 ].url : 'http://x/none' ).pathname;
		record( 'pagemap: repair resets only rows on a known page and visits only that page', {
			import: imp, repair: r1, pending: pending.map( ( r ) => r.url ), visits, A: [ nowA.status, nowA.translated ], B: [ nowB.status, nowB.translated ],
		}, {
			imported_both: imp.added === 2,
			reset_linked_only: r1.reset === 1 && r1.skipped.no_page === 1 && r1.no_page.length === 1,
			no_whole_language: r1.all_pages.length === 0,
			one_page_queued: pending.length === 1 && r1.urls.length === 1 && pending[ 0 ].url === r1.urls[ 0 ].url,
			only_whitelisted_visits: visits.length >= 1 && visits.every( ( v ) => v.startsWith( prodPath ) ),
			a_translated_again: nowA.status === '1' && nowA.translated !== FA,
			b_untouched: nowB.status === '1' && nowB.translated === FB,
		} );

		// 3. Opt in: the unlinked row is reset and every page of the language is queued; roll both back exactly.
		const r2 = a( 'repair', `--ids=${ fid( rowB ) }`, '--include-unlinked' );
		const pending2 = h( 'queue' ).rows.filter( ( r ) => r.status === 'pending' );
		const rb2 = a( 'rollback', String( r2.batch ) );
		const rb1 = a( 'rollback', String( r1.batch ) );
		const backA = h( 'find', L, FA );
		const backB = h( 'find', L, FB );
		record( 'pagemap: whole language only when asked; rollbacks exact', { repair: { reset: r2.reset, all_pages: r2.all_pages, pages: r2.pages }, pending: pending2.length, rb1, rb2 }, {
			opt_in_resets: r2.reset === 1 && r2.all_pages.includes( L ),
			whole_language_queued: pending2.length === qrows.length,
			rolled_back: rb1.restored === 1 && rb2.restored === 1 && backA.translated === FA && backB.translated === FB && backA.status === '1' && backB.status === '1',
		} );
		wp( 'eval', 'global $wpdb; $wpdb->query("UPDATE {$wpdb->prefix}aitp_queue SET status = \'done\', note = \'\'"); echo 1;' );

		// 4. Auto repair on the same rows: picks the row on a known page first; for the other one it reads a sample of pages (read only), then repairs it. Translating visits go to batch pages only.
		a( 'scan', '--minutes=3' );
		af( 'settings', '--enabled=1', `--languages=${ L }`, '--batch=20', '--max-batches=0' ); // 0.7.0: one batch per start by default.
		h( 'visits', 'clear' );
		wp( 'aitp', 'autofix', 'start' );
		const afr = af( 'run', '--ignore-rate', '--minutes=4' );
		const bAll = batches();
		const auto = Object.entries( bAll ).filter( ( [ , b ] ) => b.auto );
		const allowed = auto.flatMap( ( [ , b ] ) => ( b.urls || [] ).map( ( u ) => new URL( u.url ).pathname ) );
		const visits2 = h( 'visits' ).visits;
		const afA = h( 'find', L, FA );
		const afB = h( 'find', L, FB );
		record( 'pagemap: auto repair stays on known pages', { result: afr.result, status: afr.state.status, reason: afr.state.reason, left: afr.state.left, batches: auto.length, allowed, visits: visits2 }, {
			finished: afr.state.status === 'done' || ( afr.state.status === 'stopped' && afr.state.reason === 'no_page' ), // 0.7.0: B is left on no known page.
			a_fixed: afA.translated !== FA && afA.status === '1',
			// 0.7.0 (D40): B's page was unknown; a read-only sample of pages found it, then it was repaired.
			b_found_by_sample_and_fixed: afB.translated !== FB && afB.status === '1' && afr.state.left.no_page === 0 && visits2.some( ( v ) => v.includes( 'aitp_map=1' ) ),
			only_batch_pages_translated: visits2.filter( ( v ) => ! v.includes( 'aitp_map=1' ) ).length > 0 && visits2.filter( ( v ) => ! v.includes( 'aitp_map=1' ) ).every( ( v ) => allowed.some( ( p ) => v.startsWith( p ) ) ),
		} );
		for ( const [ id ] of auto ) a( 'rollback', id );
		af( 'settings', '--enabled=0' );

		// 4b. A title TranslatePress links to no post, on a page nobody mapped and the queue does not list:
		//     the auto repair reads the page of that post by itself, then repairs the row there. A text
		//     that is on no page at all is left, and nothing is translated outside those pages.
		const FT = 'Sizing card ninety three';
		const FL = 'A line that is on no page any more';
		wp( 'eval', `foreach (array('lost-card' => '${ FT }', 'lost-line' => 'Gone soon') as $n => $t) { $p = get_page_by_path($n); if ($p) wp_delete_post($p->ID, true); wp_insert_post(array('post_type' => 'page', 'post_status' => 'publish', 'post_name' => $n, 'post_title' => $t, 'post_content' => '')); } echo 1;` );
		opt( 'aitp_e2e_footer', [ [ FT, 'lost-card' ], [ FL, 'lost-line' ] ] );
		await visit( L, 'lost-card' );
		await visit( L, 'lost-line' );
		// No link to any post, not even to the pages of an earlier run.
		const unlink = ( ...texts ) => wp( 'eval', `global $wpdb; foreach (${ '[' + texts.map( ( t ) => `'${ t }'` ).join( ',' ) + ']' } as $x) $wpdb->query($wpdb->prepare("DELETE m FROM {$wpdb->prefix}trp_original_meta m JOIN {$wpdb->prefix}trp_original_strings o ON o.id = m.original_id WHERE o.original = %s", $x)); echo 1;` );
		unlink( FT, FL );
		wp( 'eval', '$p = get_page_by_path("lost-line"); wp_delete_post($p->ID, true); global $wpdb; foreach (array("audit","pagemap","pagestr") as $t) $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_$t"); $wpdb->query("TRUNCATE {$wpdb->prefix}trp_machine_translation_locks"); echo 1;' );
		opt( 'aitp_e2e_footer', [ [ FT, 'lost-card' ] ] );
		const rowT = h( 'find', L, FT );
		const rowL = h( 'find', L, FL );
		h( 'set', L, rowT.id, 1, FT );
		h( 'set', L, rowL.id, 1, FL );
		a( 'import', h( 'cand', L, `${ rowT.id },${ rowL.id }` ).file );
		af( 'settings', '--enabled=1', `--languages=${ L }`, '--batch=20', '--max-batches=0' );
		// First while the site cannot load its own pages: that is why it stops, not "no page shows them".
		opt( 'aitp_e2e_block_visits', '/' );
		wp( 'aitp', 'autofix', 'start' );
		const refusedRun = af( 'run', '--ignore-rate', '--minutes=5' );
		const cardStage = json( wp( 'eval', 'echo wp_json_encode(array("reason" => AITP_Autofix::state()["reason"], "searched" => AITP_Autofix::state()["searched"]));' ) );
		// The request ended by the server between the last page and that check: the next step must not crash on it.
		const cutOff = json( wp( 'eval', '$s = AITP_Autofix::state(); $s["status"] = "running"; $s["reason"] = ""; $s["mapping"] = array("lang" => "fr_FR", "items" => array(array("url" => "x", "source_url" => "x", "lang" => "fr_FR", "object_type" => "post", "object_id" => 1)), "i" => 1, "ok" => 0, "next_at" => 0, "why" => "search"); update_option("aitp_autofix_state", $s, false); AITP_Autofix::step(20); $s = AITP_Autofix::state(); echo wp_json_encode(array("status" => $s["status"], "reason" => $s["reason"]));' ) );
		opt( 'aitp_e2e_block_visits', '' ); // The owner repairs it and starts again: the pages that failed are read again.
		record( 'pagemap: a search while the site cannot load its own pages says so', { status: refusedRun.state.status, reason: refusedRun.state.reason, cardStage, cutOff, T: h( 'find', L, FT ).status }, {
			stopped_for_that: refusedRun.state.status === 'stopped' && refusedRun.state.reason === 'visit_check',
			cut_off_there: cutOff.status === 'stopped' && cutOff.reason === 'visit_check',
			nothing_reset: h( 'find', L, FT ).status === '1' && h( 'find', L, FT ).translated === FT,
		} );
		h( 'visits', 'clear' );
		wp( 'aitp', 'autofix', 'start' );
		const lost = af( 'run', '--ignore-rate', '--minutes=5' );
		const visitsT = h( 'visits' ).visits;
		const nowT = h( 'find', L, FT );
		const nowL = h( 'find', L, FL );
		const again = json( wp( 'eval', `echo wp_json_encode(array("n" => count(AITP_Pagemap::likely_plan("${ L }")), "lost" => AITP_Audit::homeless("${ L }")));` ) );
		record( 'pagemap: the page of a lost title is found by itself', { meta: [ rowT.meta, rowL.meta ], result: lost.result, status: lost.state.status, reason: lost.state.reason, left: lost.state.left, T: [ nowT.status, nowT.translated ], L: [ nowL.status, nowL.translated ], again, visits: visitsT.filter( ( v ) => v.includes( 'lost-card' ) ) }, {
			linked_to_no_post: rowT.meta === 0 && rowL.meta === 0,
			repaired: nowT.status === '1' && nowT.translated !== FT && nowT.translated !== '',
			read_before_reset: visitsT.some( ( v ) => v.includes( 'lost-card' ) && v.includes( 'aitp_map=1' ) ),
			translated_only_there: visitsT.filter( ( v ) => ! v.includes( 'aitp_map=1' ) ).length > 0 && visitsT.filter( ( v ) => ! v.includes( 'aitp_map=1' ) ).every( ( v ) => v.includes( 'lost-card' ) ),
			the_other_untouched: nowL.status === '1' && nowL.translated === FL,
			ends_and_says_so: lost.state.status === 'stopped' && lost.state.reason === 'no_page' && lost.state.left.no_page === 1,
			no_page_twice: again.n === 0 && again.lost.length === 1 && again.lost[ 0 ] === FL,
		} );
		for ( const [ id ] of Object.entries( batches() ).filter( ( [ , b ] ) => b.auto && ! b.rolled_back ) ) a( 'rollback', id );
		af( 'settings', '--enabled=0' );
		wp( 'eval', '$p = get_page_by_path("lost-card"); wp_delete_post($p->ID, true); echo 1;' );
		opt( 'aitp_e2e_footer', [ [ FA, '' ], [ FB, 'okay-home' ] ] );

		// 4c. A title seen on another page by chance only (WooCommerce shows other related products on
		//     every view): not there any more when the batch comes, so the next round goes to its own page.
		const FO = 'Folding case forty one';
		wp( 'eval', `$p = get_page_by_path('lost-own'); if ($p) wp_delete_post($p->ID, true); wp_insert_post(array('post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'lost-own', 'post_title' => '${ FO }', 'post_content' => '')); global $wpdb; foreach (array("audit","pagemap","pagestr") as $t) $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_$t"); echo 1;` );
		opt( 'aitp_e2e_footer', [ [ FO, 'lost-own' ], [ FO, 'okay-product' ] ] );
		await visit( L, 'lost-own' );
		wp( 'aitp', 'map', 'start', `--urls=${ product }`, `--languages=${ L }` );
		m( 'run', '--ignore-rate', '--minutes=2' );
		opt( 'aitp_e2e_footer', [ [ FO, 'lost-own' ] ] );
		unlink( FO );
		wp( 'eval', 'global $wpdb; $wpdb->query("TRUNCATE {$wpdb->prefix}trp_machine_translation_locks"); echo 1;' );
		const rowO = h( 'find', L, FO );
		h( 'set', L, rowO.id, 1, FO );
		a( 'import', h( 'cand', L, `${ rowO.id }` ).file );
		h( 'visits', 'clear' );
		af( 'settings', '--enabled=1', `--languages=${ L }`, '--batch=20', '--max-batches=0' );
		wp( 'aitp', 'autofix', 'start' );
		const chance = af( 'run', '--ignore-rate', '--minutes=6' );
		const nowO = h( 'find', L, FO );
		const went = h( 'visits' ).visits.filter( ( v ) => ! v.includes( 'aitp_map=1' ) ).map( ( v ) => ( v.includes( 'lost-own' ) ? 'own' : 'other' ) );
		const bO = Object.entries( batches() ).filter( ( [ , b ] ) => b.auto && ! b.rolled_back );
		record( 'pagemap: a title seen elsewhere by chance is fixed on its own page', { meta: rowO.meta, result: chance.result, status: chance.state.status, reason: chance.state.reason, history: chance.state.history.slice( 0, 1 ), O: [ nowO.status, nowO.translated ], went, urls: bO.map( ( [ , b ] ) => ( b.urls || [] ).length ) }, {
			linked_to_no_post: rowO.meta === 0,
			other_page_first_then_its_own: went[ 0 ] === 'other' && went.includes( 'own' ),
			repaired: nowO.status === '1' && nowO.translated !== FO && nowO.translated !== '',
			nothing_left: chance.state.status === 'done' && chance.state.history[ 0 ].ok === 1 && chance.state.history[ 0 ].left === 0,
			added_page_is_on_record: bO.length === 1 && bO[ 0 ][ 1 ].urls.length === 2,
		} );
		// Its own page does not load (moved, or behind a login): only a guess, so the run does not stop
		// for it and does not ask again and again; the row is counted as not reached.
		for ( const [ id ] of bO ) a( 'rollback', id );
		wp( 'eval', 'global $wpdb; $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_audit"); $wpdb->query("TRUNCATE {$wpdb->prefix}trp_machine_translation_locks"); echo 1;' );
		a( 'import', h( 'cand', L, `${ rowO.id }` ).file );
		opt( 'aitp_e2e_block_visits', 'lost-own' );
		h( 'visits', 'clear' );
		wp( 'aitp', 'autofix', 'start' );
		const moved = af( 'run', '--ignore-rate', '--minutes=8' );
		opt( 'aitp_e2e_block_visits', '' );
		const asked = h( 'visits' ).visits.filter( ( v ) => ! v.includes( 'aitp_map=1' ) && v.includes( 'lost-own' ) ).length;
		const bM = Object.entries( batches() ).filter( ( [ , b ] ) => b.auto && ! b.rolled_back );
		record( 'pagemap: an own page that does not load does not stop the run', { status: moved.state.status, reason: moved.state.reason, history: moved.state.history.slice( 0, 1 ), asked }, {
			not_visit_failed: moved.state.reason === 'many_left' && moved.state.history[ 0 ].left === 1,
			asked_once: asked === 1,
		} );
		for ( const [ id ] of bM ) a( 'rollback', id );
		af( 'settings', '--enabled=0' );
		wp( 'eval', '$p = get_page_by_path("lost-own"); wp_delete_post($p->ID, true); echo 1;' );
		opt( 'aitp_e2e_footer', [ [ FA, '' ], [ FB, 'okay-home' ] ] );

		// 5. Test journal: rows translated during the test go back to their exact earlier state; new rows are listed.
		const coll = h( 'dict', L );
		const pick = json( wp( 'eval', `global $wpdb; echo wp_json_encode($wpdb->get_col("SELECT d.id FROM {$wpdb->prefix}trp_dictionary_en_us_${ L.toLowerCase() } d JOIN {$wpdb->prefix}trp_original_meta m ON m.original_id = d.original_id AND m.meta_key = 'post_parent_id' JOIN {$wpdb->posts} p ON p.ID = m.meta_value AND p.post_name = 'okay-collection' WHERE d.status = 1 ORDER BY d.id LIMIT 3"));` ).replace( /^\[/, '{"ids":[' ).replace( /\]$/, ']}' ) ).ids.map( Number );
		h( 'set', L, pick[ 0 ], 0, '__NULL__' );
		h( 'set', L, pick[ 1 ], 0, '' );
		h( 'set', L, pick[ 2 ], 0, '__NULL__' );
		opt( 'aitp_e2e_footer', [ [ FA, '' ], [ FB, 'okay-home' ], [ FD, 'okay-collection' ] ] );
		const base = h( 'dict', L );
		const js = wp( 'aitp', 'journal', 'start', '--label=e2e' );
		await visit( L, 'okay-collection' );
		await visit( L, 'okay-collection' );
		wp( 'aitp', 'journal', 'stop' );
		const mid = h( 'dict', L );
		const sumBefore = j( 'status' );
		// 0.6.5: the undo runs only with TranslatePress' automatic translation off.
		const mtAuto = ( v ) => wp( 'eval', `$m = get_option('trp_machine_translation_settings'); $m['machine-translation'] = '${ v }'; update_option('trp_machine_translation_settings', $m); echo 1;` );
		mtAuto( 'no' );
		const undo = j( 'undo' );
		mtAuto( 'yes' );
		const after = h( 'dict', L, base.max );
		const rowsNow = pick.map( ( id ) => json( wp( 'eval', `global $wpdb; echo wp_json_encode($wpdb->get_row("SELECT translated, status FROM {$wpdb->prefix}trp_dictionary_en_us_${ L.toLowerCase() } WHERE id = ${ id }", ARRAY_A));` ) ) );
		const rowD = h( 'find', L, FD );
		record( 'pagemap: test journal undoes translations exactly, lists new rows', { started: js.slice( 0, 60 ), status: sumBefore, undo, rows: rowsNow, D: [ rowD.id, rowD.status ], sums: [ base.sum, mid.sum, after.sum ], max: [ base.max, mid.max ] }, {
			translated_during_test: mid.sum !== base.sum && rowsNow.length === 3,
			undone: undo.restored >= 3,
			exact_baseline: after.sum === base.sum && after.rows === base.rows,
			null_and_empty_kept_apart: rowsNow[ 0 ].translated === null && rowsNow[ 1 ].translated === '' && rowsNow.every( ( r ) => r.status === '0' ),
			new_row_listed_not_deleted: Number( rowD.id ) > base.max && undo.new_rows >= 1 && sumBefore.new_rows.some( ( n ) => n.lang === L && n.rows >= 1 ),
		} );

		wp( 'eval', 'foreach (array("aitp_e2e_footer","aitp_e2e_visit_log","aitp_queue_settings","aitp_autofix_settings","aitp_autofix_state","aitp_journal_state") as $o) delete_option($o); echo 1;' );
		h( 'visits', 'clear' );
	},

	async signature() {
		// 0.6.1: pages with non-ASCII addresses (the HTTP library rewrites percent-encodings before
		// sending) and internal visits whose signature the site refuses.
		const q = ( ...a ) => wp( 'aitp', 'queue', ...a );
		const m = ( ...x ) => json( wp( 'aitp', 'map', ...x ) );
		const h = ( ...x ) => json( wp( 'eval-file', '/e2e/pagemap-help.php', ...x.map( String ) ) );
		const b64 = ( v ) => Buffer.from( JSON.stringify( v ) ).toString( 'base64' );
		const opt = ( k, v ) => wp( 'eval', `update_option('${ k }', json_decode(base64_decode('${ b64( v ) }'), true)); echo 1;` );
		const ev = ( php, v ) => json( wp( 'eval', `$in = json_decode(base64_decode('${ b64( v === undefined ? null : v ) }'), true); ${ php }` ) );
		const SJ = 'Soft TR90 frames for small faces, on a page with a Japanese address';
		const SA = 'Flexible kids glasses, on a page with an Arabic address';

		await reset();
		wp( 'eval', 'global $wpdb; foreach (array("queue","audit","repair","batches","protect","pagemap","pagestr","journal","tasks") as $t) $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_$t"); foreach (array("aitp_queue_state","aitp_queue_lock","aitp_map_state","aitp_map_lock","aitp_journal_state") as $o) delete_option($o); echo 1;' );
		opt( 'aitp_e2e_footer', [] );
		opt( 'aitp_e2e_tamper', '' );
		opt( 'aitp_e2e_visit_log', 1 );
		h( 'visits', 'clear' );
		const pg = ev( `global $wpdb; $o = array();
			foreach ( $in as $k => $d ) {
				$slug = sanitize_title( $d[0] );
				$id   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_type = 'page' AND post_status = 'publish'", $slug ) );
				if ( ! $id ) { $id = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => $d[1], 'post_name' => $d[0], 'post_content' => '<p>' . $d[2] . '</p>' ) ); }
				$src = get_permalink( $id );
				$o[ $k ] = array( 'id' => $id, 'src' => $src, 'url' => AITP_Queue::translated_url( $src, $k ), 'lang' => $k );
			}
			echo wp_json_encode( $o );`, { ja: [ 'キッズ-tr90', 'Kids TR90 (Japanese address)', SJ ], ar: [ 'نظارات-tr90', 'Kids glasses (Arabic address)', SA ] } );
		const enqueue = ( items ) => ev( 'echo wp_json_encode(array("n" => AITP_Queue::requeue_urls(array_map(function ($p) { return array("url" => $p["url"], "source_url" => $p["src"], "lang" => $p["lang"], "object_type" => "post", "object_id" => $p["id"]); }, $in))));', items );
		wp( 'eval', `update_option('aitp_queue_settings', array_merge(AITP_Queue::defaults(), array('languages' => array('ja','ar'))), false); echo 1;` );

		// 1. Queue visits through the real wp_remote_get chain.
		const req0 = ( await mockStats() ).requests;
		enqueue( [ pg.ja, pg.ar ] );
		q( 'start' );
		const qrun = json( q( 'run', '--ignore-rate', '--minutes=3' ) );
		q( 'pause' );
		const qrows = h( 'queue' ).rows;
		const rj = h( 'find', 'ja', SJ );
		const ra = h( 'find', 'ar', SA );
		const req1 = ( await mockStats() ).requests;
		const visits1 = h( 'visits' ).visits;
		record( 'signature: queue translates pages with Japanese and Arabic addresses', {
			urls: [ pg.ja.url, pg.ar.url ], run: qrun, queue: qrows, ja: [ rj.id, rj.status ], ar: [ ra.id, ra.status ], ai_requests: req1 - req0, visits: visits1.slice( 0, 4 ),
		}, {
			addresses_have_lower_case_hex: /%[0-9a-f]*[a-f]/.test( pg.ja.url ) && /%[0-9a-f]*[a-f]/.test( pg.ar.url ),
			library_sends_upper_case: visits1.length > 0 && visits1.every( ( v ) => ! /%[0-9A-F]?[a-f]/.test( v ) ),
			both_pages_done: qrows.length === 2 && qrows.every( ( r ) => r.status === 'done' && r.note === '' ),
			strings_translated: rj.status === '1' && ra.status === '1',
			ai_used: req1 > req0,
		} );

		// 2. Map visits of the same pages: read, nothing translated or saved.
		const dj0 = h( 'dict', 'ja' );
		const da0 = h( 'dict', 'ar' );
		wp( 'aitp', 'map', 'start', `--urls=${ pg.ja.src },${ pg.ar.src }`, '--languages=ja,ar' );
		const mrun = m( 'run', '--ignore-rate', '--minutes=2' );
		const mrows = m( 'list' ).rows;
		const exJ = json( wp( 'aitp', 'map', 'export', `--pages=${ ( mrows.find( ( r ) => r.url === pg.ja.url ) || {} ).id }` ) ).rows.map( ( r ) => Number( r.id ) );
		const exA = json( wp( 'aitp', 'map', 'export', `--pages=${ ( mrows.find( ( r ) => r.url === pg.ar.url ) || {} ).id }` ) ).rows.map( ( r ) => Number( r.id ) );
		const req2 = ( await mockStats() ).requests;
		record( 'signature: map visits read pages with non-ASCII addresses', {
			run: mrun, rows: mrows.map( ( r ) => [ r.lang, r.http, r.found, r.note ] ), ai_requests: req2 - req1,
		}, {
			all_read: mrun.status === 'done' && mrows.length === 4 && mrows.every( ( r ) => r.http === '200' && r.note === '' && Number( r.found ) > 0 ),
			page_rows_found: exJ.includes( Number( rj.id ) ) && exA.includes( Number( ra.id ) ),
			nothing_changed: h( 'dict', 'ja' ).sum === dj0.sum && h( 'dict', 'ar' ).sum === da0.sum,
			no_ai_request: req2 === req1,
		} );

		// 3. Refused signatures: the page is served without translating or saving, and says why.
		h( 'set', 'ja', rj.id, 0, '__NULL__' );
		wp( 'eval', 'global $wpdb; $wpdb->query("TRUNCATE {$wpdb->prefix}trp_machine_translation_locks"); echo 1;' );
		const dj1 = h( 'dict', 'ja' );
		const o1 = h( 'originals' );
		const req3 = ( await mockStats() ).requests;
		h( 'visits', 'clear' );
		const direct = {};
		for ( const t of [ 'signature', 'format', 'expired', 'replay' ] ) {
			opt( 'aitp_e2e_tamper', t );
			const v = ev( 'echo wp_json_encode(AITP_Queue::visit($in, "ja", 20));', pg.ja.url );
			direct[ t ] = { http: v.http, report: v.report, sig: v.sig, translated: v.translated, calls: v.calls };
		}
		opt( 'aitp_e2e_tamper', 'signature' );
		enqueue( [ pg.ja ] );
		q( 'start' );
		json( q( 'run', '--ignore-rate', '--pages=1', '--minutes=1' ) );
		q( 'pause' );
		const qbad = h( 'queue' ).rows.find( ( r ) => r.url === pg.ja.url ) || {};
		wp( 'aitp', 'map', 'start', `--urls=${ pg.ja.src }`, '--languages=ja' );
		m( 'run', '--ignore-rate', '--minutes=1' );
		const mbad = m( 'list' ).rows.find( ( r ) => r.url === pg.ja.url && r.lang === 'ja' ) || {};
		const dj2 = h( 'dict', 'ja' );
		const o2 = h( 'originals' );
		const req4 = ( await mockStats() ).requests;
		const rj2 = h( 'find', 'ja', SJ );
		const reached = h( 'visits' ).visits.length;
		record( 'signature: refused visits translate and save nothing, and say why', {
			direct, queue: [ qbad.status, qbad.note ], map: [ mbad.http, mbad.note ], reached, row: [ rj2.status, rj2.is_null ], ai_requests: req4 - req3,
		}, {
			reasons_reported: Object.entries( direct ).every( ( [ t, v ] ) => v.sig === t && v.http === 200 && v.report === false && v.translated === 0 ),
			requests_reached_the_site: reached >= 6,
			queue_note: qbad.note === 'signature' && qbad.status === 'pending',
			map_note: mbad.note === 'signature',
			dictionary_unchanged: dj2.sum === dj1.sum && rj2.status === '0' && rj2.is_null === true,
			originals_unchanged: o2.rows === o1.rows,
			no_ai_request: req4 === req3,
		} );

		// 4. With a good signature again, the same page is translated.
		opt( 'aitp_e2e_tamper', '' );
		enqueue( [ pg.ja ] );
		q( 'start' );
		json( q( 'run', '--ignore-rate', '--minutes=2' ) );
		q( 'pause' );
		const rj3 = h( 'find', 'ja', SJ );
		const qok = h( 'queue' ).rows.find( ( r ) => r.url === pg.ja.url ) || {};
		// 5. The answer is there before the page is through (a cache, a server that sends the length): its report comes two seconds later.
		h( 'set', 'ja', rj.id, 0, '__NULL__' );
		opt( 'aitp_e2e_late', 2 );
		let late, plain;
		try {
			late = ev( '$t = microtime(true); $v = AITP_Queue::visit($in, "ja", 20); $v["all"] = round(microtime(true) - $t, 1); $v["cache"] = wp_using_ext_object_cache(); unset($v["html"]); echo wp_json_encode($v);', pg.ja.url );
		} finally {
			opt( 'aitp_e2e_late', 0 );
		}
		plain = ev( '$v = AITP_Queue::visit($in, "ja", 20); unset($v["html"]); echo wp_json_encode($v);', pg.ja.url );
		const rj4 = h( 'find', 'ja', SJ );
		record( 'signature: the report of a page that comes after its answer', { late, plain, row: rj4.status }, {
			answer_came_first: late.http === 200 && late.all * 1000 - late.ms >= 1000,
			waited_for_the_report: late.report === true && late.translated === 1 && rj4.status === '1',
			at_once_as_a_rule: plain.report === true && plain.translated === 0,
		} );
		opt( 'aitp_e2e_visit_log', 0 );
		// The other scenarios count the pages of the site, and look for texts on the pages known to
		// show them: remove the two test pages again, and what is noted about them.
		ev( 'global $wpdb; foreach ($in as $id) wp_delete_post((int) $id, true); foreach (array("pagemap","pagestr") as $t) $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_$t"); echo wp_json_encode(array("ok" => 1));', [ pg.ja.id, pg.ar.id ] );
		record( 'signature: valid visits work again afterwards', { row: [ rj3.status ], queue: [ qok.status, qok.note ] }, {
			translated_again: rj3.status === '1',
			queue_done: qok.status === 'done' && qok.note === '',
		} );
	},

	async repairsafe() {
		// 0.6.2: repair batches survive cut-off requests and failing cache plugins; repairs visit
		// mapped pages first and only listed pages when given a list.
		const q = ( ...x ) => wp( 'aitp', 'queue', ...x );
		const a = ( ...x ) => json( wp( 'aitp', 'audit', ...x ) );
		const m = ( ...x ) => json( wp( 'aitp', 'map', ...x ) );
		const h = ( ...x ) => json( wp( 'eval-file', '/e2e/pagemap-help.php', ...x.map( String ) ) );
		const b64 = ( v ) => Buffer.from( JSON.stringify( v ) ).toString( 'base64' );
		const opt = ( k, v ) => wp( 'eval', `update_option('${ k }', json_decode(base64_decode('${ b64( v ) }'), true)); echo 1;` );
		const ev = ( php, v ) => json( wp( 'eval', `$in = json_decode(base64_decode('${ b64( v === undefined ? null : v ) }'), true); ${ php }` ) );
		const tryWp = ( ...x ) => { try { return { ok: true, out: wp( ...x ) }; } catch ( e ) { return { ok: false, code: e.status, err: String( e.stderr || '' ).slice( -200 ) }; } };
		const batches = () => json( wp( 'eval', 'echo wp_json_encode((object) AITP_Audit::batches());' ) );
		const findIds = ( rowIds ) => { const rows = a( 'list', '--limit=5000', '--state=all' ).rows; return rowIds.map( ( id ) => ( rows.find( ( f ) => Number( f.row_id ) === Number( id ) && f.lang === L ) || {} ).id ); };
		const unlock = () => wp( 'eval', 'global $wpdb; $wpdb->query("TRUNCATE {$wpdb->prefix}trp_machine_translation_locks"); echo 1;' );
		const L = 'fr_FR';
		const FA = 'Free shipping on every order over ninety nine dollars';
		const FB = 'Only on the home page: ask for a free sample today';

		await reset();
		wp( 'eval', 'global $wpdb; foreach (array("queue","audit","repair","batches","protect","pagemap","pagestr","journal","tasks") as $t) $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_$t"); foreach (array("aitp_queue_state","aitp_queue_lock","aitp_audit_state","aitp_audit_lock","aitp_repair_batches","aitp_autofix_state","aitp_autofix_lock","aitp_map_state","aitp_map_lock","aitp_journal_state","aitp_purge_list") as $o) delete_option($o); echo 1;' );
		opt( 'aitp_e2e_footer', [ [ FA, '' ], [ FB, 'okay-home' ] ] );
		for ( const o of [ 'aitp_e2e_tamper', 'aitp_e2e_kill_after', 'aitp_e2e_purge_fault' ] ) opt( o, 0 );
		opt( 'aitp_e2e_fake_litespeed', 1 );
		opt( 'aitp_e2e_visit_log', 1 );
		wp( 'eval', '@unlink(WP_CONTENT_DIR . "/e2e-state/litespeed.log"); echo 1;' );
		wp( 'eval', `update_option('aitp_queue_settings', array_merge(AITP_Queue::defaults(), array('languages' => array('${ L }'))), false); echo 1;` );
		q( 'sync' );
		q( 'start' );
		json( q( 'run', '--ignore-rate', '--minutes=6' ) );
		q( 'pause' );
		const rowA = h( 'find', L, FA );
		const rowB = h( 'find', L, FB );
		const pg = ev( 'echo wp_json_encode(array_map(function ($s) { $p = get_page_by_path($s); return array("id" => $p->ID, "src" => get_permalink($p), "url" => AITP_Queue::translated_url(get_permalink($p), "fr_FR")); }, $in));', { home: 'okay-home', article: 'okay-article' } );
		// Like the row in the test site's report: TranslatePress also links the home footer text to the article
		// (marked with meta_id far above the others; removed again at the end, other scenarios rely on it not being there).
		const unlinkB = () => ev( 'global $wpdb; $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}trp_original_meta WHERE meta_key = %s AND original_id = %d AND meta_value = %s", "post_parent_id", (int) $in[0], (string) $in[1])); echo wp_json_encode(array("ok" => 1));', [ rowB.original_id, pg.article.id ] );
		unlinkB();
		ev( 'global $wpdb; $wpdb->insert($wpdb->prefix . "trp_original_meta", array("original_id" => (int) $in[0], "meta_key" => "post_parent_id", "meta_value" => (string) $in[1])); echo wp_json_encode(array("ok" => 1));', [ rowB.original_id, pg.article.id ] );
		wp( 'aitp', 'map', 'start', `--urls=${ pg.home.src }`, `--languages=${ L }` );
		m( 'run', '--ignore-rate', '--minutes=2' );
		const rowX = ev( `global $wpdb; $t = $wpdb->prefix . 'trp_dictionary_en_us_fr_fr'; $m = $wpdb->prefix . 'trp_original_meta';
			echo wp_json_encode($wpdb->get_row($wpdb->prepare("SELECT d.id, d.original, d.original_id FROM $t d JOIN $m m ON m.original_id = d.original_id AND m.meta_key = 'post_parent_id' WHERE m.meta_value = %s AND d.status = 1 AND d.id NOT IN (SELECT row_id FROM {$wpdb->prefix}aitp_pagestr WHERE lang = 'fr_FR') AND LENGTH(d.original) > 20 ORDER BY d.id LIMIT 1", (string) $in), ARRAY_A));`, pg.article.id );
		const d0 = h( 'dict', L );

		// 1. Mapped pages first: B (mapped on the home page, also linked to the article) is visited on the home page.
		a( 'import', h( 'cand', L, `${ rowB.id },${ rowX.id }` ).file );
		let ids = findIds( [ rowB.id, rowX.id ] );
		unlock();
		const r1 = a( 'repair', `--ids=${ ids.join( ',' ) }` );
		const rb1 = a( 'rollback', r1.batch );
		unlinkB(); // Only needed for the first repair.
		// 2. With a list: only the home page; X (shown on no listed page) is skipped and stays open.
		ids = findIds( [ rowB.id, rowX.id ] );
		// A rollback leaves the pages the batch queued: take them off for a clean visit log.
		wp( 'eval', 'global $wpdb; $wpdb->query("UPDATE {$wpdb->prefix}aitp_queue SET status = \'done\', note = \'\' WHERE status = \'pending\'"); echo 1;' );
		h( 'visits', 'clear' );
		unlock();
		const r2 = a( 'repair', `--ids=${ ids.join( ',' ) }`, `--pages=${ pg.home.src }` );
		const xState = ( a( 'list', '--limit=5000', '--state=all' ).rows.find( ( f ) => Number( f.row_id ) === Number( rowX.id ) && f.lang === L ) || {} ).state;
		q( 'start' );
		json( q( 'run', '--ignore-rate', '--minutes=2' ) );
		q( 'pause' );
		const visits = h( 'visits' ).visits;
		const nowB = h( 'find', L, FB );
		const rb2 = a( 'rollback', r2.batch );
		const u1 = r1.urls.map( ( u ) => u.url ).sort();
		const exp2 = ev( 'echo wp_json_encode(AITP_Audit::backup_export((int) $in));', r2.batch ); // 0.6.3: pages kept with the batch.
		record( 'repairsafe: repairs visit mapped pages first, and only listed pages', {
			r1: { reset: r1.reset, urls: u1, pages: r1.pages }, r2: { reset: r2.reset, skipped: r2.skipped, urls: r2.urls.map( ( u ) => u.url ) }, x_state: xState, visits, B: nowB.status, rollbacks: [ rb1.restored, rb2.restored ],
		}, {
			mapped_page_for_mapped_row: u1.includes( pg.home.url ) && u1.includes( pg.article.url ) && r1.reset === 2,
			list_keeps_to_listed_pages: r2.reset === 1 && r2.skipped.outside_pages === 1 && r2.urls.length === 1 && r2.urls[ 0 ].url === pg.home.url && xState === 'open',
			no_visit_outside_list: visits.length > 0 && visits.every( ( v ) => v.split( '?' )[ 0 ] === new URL( pg.home.url ).pathname ),
			retranslated: nowB.status === '1',
			rolled_back: rb1.restored === 2 && rb2.restored === 1 && h( 'dict', L, d0.max ).sum === d0.sum,
		} );

		// Rows of the home page for the fault tests (4 machine-translated rows, not the footer ones).
		const homeMap = m( 'list' ).rows.find( ( r ) => r.url === pg.home.url );
		const four = json( wp( 'aitp', 'map', 'export', `--pages=${ homeMap.id }` ) ).rows.map( ( r ) => Number( r.id ) ).filter( ( id ) => id !== Number( rowA.id ) && id !== Number( rowB.id ) ).slice( 0, 4 );
		a( 'import', h( 'cand', L, four.join( ',' ) ).file );
		opt( 'aitp_e2e_purge_fault', 1 ); // Every cache purge from here on throws.
		const d1 = h( 'dict', L );

		// 3. The repair request dies after 2 of 4 rows: the batch is listed and rolls back exactly.
		opt( 'aitp_e2e_kill_after', 2 );
		const cut = tryWp( 'aitp', 'audit', 'repair', `--ids=${ findIds( four ).join( ',' ) }` );
		opt( 'aitp_e2e_kill_after', 0 );
		let bs = batches();
		const cutId = Object.keys( bs ).find( ( k ) => bs[ k ].incomplete && ! bs[ k ].rolled_back );
		const cutInfo = cutId ? { reset: bs[ cutId ].reset, state: bs[ cutId ].state, langs: bs[ cutId ].langs } : null;
		const changed = h( 'dict', L ).sum !== d1.sum;
		const rb3 = cutId ? a( 'rollback', cutId ) : {};
		const after3 = h( 'dict', L ).sum;
		bs = batches();

		// 4. Batch record lost altogether (as on the test site): found from the backup rows.
		const r4 = a( 'repair', `--ids=${ findIds( four ).join( ',' ) }` );
		ev( 'AITP_Batches::delete((int) $in); echo wp_json_encode(array("ok" => 1));', r4.batch );
		const b4 = batches()[ r4.batch ] || {};
		const rb4 = a( 'rollback', r4.batch );
		const after4 = h( 'dict', L ).sum;
		const b4after = batches()[ r4.batch ] || {};

		// 5. A rollback cut off halfway: running it again finishes it.
		const r5 = a( 'repair', `--ids=${ findIds( four ).join( ',' ) }` );
		opt( 'aitp_e2e_kill_after', 2 );
		const cut5 = tryWp( 'aitp', 'audit', 'rollback', String( r5.batch ) );
		opt( 'aitp_e2e_kill_after', 0 );
		const mid5 = h( 'dict', L ).sum;
		const rb5 = a( 'rollback', r5.batch );
		const after5 = h( 'dict', L ).sum;
		record( 'repairsafe: cut-off repairs and rollbacks, lost batch records', {
			cut: { ok: cut.ok, code: cut.code, info: cutInfo, changed, rb: rb3 }, lost: { reset: b4.reset, incomplete: b4.incomplete, langs: b4.langs, rb: rb4, rolled_back: !! b4after.rolled_back }, cut_rollback: { ok: cut5.ok, code: cut5.code, rb: rb5 },
		}, {
			cut_repair_listed: cut.ok === false && cut.code === 3 && changed && cutInfo && cutInfo.state === 'running' && cutInfo.reset === 3,
			cut_repair_rolled_back_exactly: rb3.restored === 3 && after3 === d1.sum && !! bs[ cutId ].rolled_back,
			lost_record_found: r4.reset === 4 && b4.incomplete === true && b4.reset === 4 && b4.langs === L,
			lost_record_rolled_back_exactly: rb4.restored === 4 && after4 === d1.sum && b4after.rolled_back,
			cut_rollback_finished: cut5.ok === false && mid5 !== d1.sum && rb5.restored === 2 && after5 === d1.sum,
		} );

		// 0.6.3 (F06): rollback counts come from the backup rows, never added up twice.
		const hist = ( id ) => batches()[ id ] || {};
		const h5 = hist( r5.batch );
		const rb5again = a( 'rollback', r5.batch );
		const h5again = hist( r5.batch );
		// A row changed by hand before the rollback is kept and counted apart.
		const r7 = a( 'repair', `--ids=${ findIds( four ).join( ',' ) }` );
		const back7 = ev( 'global $wpdb; echo wp_json_encode($wpdb->get_row($wpdb->prepare("SELECT row_id, translated, status FROM {$wpdb->prefix}aitp_repair WHERE batch = %d AND row_id <> %d ORDER BY id DESC LIMIT 1", (int) $in[0], (int) $in[1]), ARRAY_A));', [ r7.batch, four[ 0 ] ] );
		const setRow = ( v ) => ev( 'global $wpdb; $wpdb->query($wpdb->prepare("UPDATE {$wpdb->prefix}trp_dictionary_en_us_fr_fr SET translated = %s, status = %d WHERE id = %d", (string) $in[0], (int) $in[1], (int) $in[2])); echo wp_json_encode(array("ok" => 1));', v );
		setRow( [ 'fait à la main', 2, back7.row_id ] );
		const rb7 = a( 'rollback', r7.batch );
		const rb7again = a( 'rollback', r7.batch );
		const h7 = hist( r7.batch );
		setRow( [ back7.translated, back7.status, back7.row_id ] );
		const after7 = h( 'dict', L ).sum;
		// A record 0.6.2 stored with the count added twice shows the real count.
		ev( '$i = AITP_Batches::get((int) $in); $i["restored"] = 999; AITP_Batches::save((int) $in, $i); echo wp_json_encode(array("ok" => 1));', r4.batch );
		const h4 = hist( r4.batch );
		record( 'repairsafe: rollback counts are the backup rows, pages kept with the batch', {
			lost: { rb: rb4.restored, hist: b4after.restored }, cut: { rb: rb5.restored, total: rb5.total, hist: h5.restored }, again: { rb: rb5again.restored, hist: h5again.restored, todo: h5again.todo },
			manual: { rb: rb7, again: rb7again.restored, hist: h7.restored, skipped: h7.restore_skipped }, stored_999: h4.restored, export: { urls: exp2.urls, only: exp2.only_pages, rows: exp2.rows.length },
		}, {
			lost_record_counted_once: rb4.restored === 4 && b4after.restored === 4,
			cut_rollback_counted_in_all: rb5.restored === 2 && rb5.total === 4 && h5.restored === 4,
			repeated_rollback_no_growth: rb5again.restored === 0 && h5again.restored === 4 && h5again.todo === 0,
			skipped_counted_apart: rb7.restored === 3 && rb7.skipped.manual === 1 && rb7again.restored === 0 && h7.restored === 3 && h7.restore_skipped && h7.restore_skipped.manual === 1 && after7 === d1.sum,
			stored_wrong_count_corrected: h4.restored === 4,
			export_has_pages: exp2.only_pages.length === 1 && exp2.only_pages[ 0 ] === pg.home.src && exp2.urls.length === 1 && exp2.urls[ 0 ].url === pg.home.url && exp2.rows.length === 1,
		} );

		// 6. Many pages: cache clearing goes to the background list; the cache plugin keeps failing.
		wp( 'aitp', 'map', 'start', `--languages=${ L }` );
		m( 'run', '--ignore-rate', '--minutes=3' );
		const mapped = m( 'list' ).rows.filter( ( r ) => r.http === '200' ).length;
		// 0.6.5: with LiteSpeed, WP-CLI clears nothing itself (LiteSpeed would store the header for the
		// next visitor): the earlier steps left their pages in the list. Start this step with it empty.
		wp( 'eval', 'AITP_Cache_Purge::clear(); @unlink(WP_CONTENT_DIR . "/e2e-state/litespeed.log"); global $wpdb; $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_log"); echo 1;' );
		a( 'import', h( 'cand', L, `${ rowA.id },${ four[ 0 ] }` ).file );
		const t6 = Date.now();
		const r6 = a( 'repair', `--ids=${ findIds( [ rowA.id, four[ 0 ] ] ).join( ',' ) }` );
		const ms6 = Date.now() - t6;
		const b6 = batches()[ r6.batch ] || {};
		// The list is worked through in HTTP requests, as WP-Cron does on a host (at most 30 per request).
		// The background step is run on its own (?aitp_e2e_crontick, as WP-Cron runs it): wp-cron.php
		// would first run whatever else earlier scenarios left due.
		const waiting = () => json( wp( 'eval', 'echo wp_json_encode(AITP_Cache_Purge::status());' ) ).waiting;
		opt( 'aitp_e2e_purge_probe', 1 );
		const ck = ev( '$u = get_users(array("role" => "administrator", "number" => 1))[0]; $e = time() + 3600; echo wp_json_encode(array("c" => LOGGED_IN_COOKIE . "=" . rawurlencode(wp_generate_auth_cookie($u->ID, $e, "logged_in"))));' ).c;
		let left = waiting();
		for ( let i = 0; i < 3 && left > 0; i++ ) {
			const r = await fetchRetry( 'http://localhost:8088/?aitp_e2e_crontick=1', { headers: { cookie: ck, 'user-agent': 'aitp-e2e' } } );
			await r.text();
			left = waiting();
		}
		opt( 'aitp_e2e_purge_probe', 0 );
		const ls = ev( '$f = WP_CONTENT_DIR . "/e2e-state/litespeed.log"; $l = is_readable($f) ? array_filter(explode("\\n", file_get_contents($f))) : array(); echo wp_json_encode(array("n" => count($l), "notice" => count(array_filter($l, function ($x) { return strpos($x, "NOTICE") === 0; }))));' );
		const warn = Number( wp( 'eval', 'global $wpdb; echo (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}aitp_log WHERE event = \'cache_purge\'");' ) );
		const rb6 = a( 'rollback', r6.batch );
		// WP-Cron run by WP-CLI (a server cron job): one "clear everything" for LiteSpeed, list emptied.
		const queuedRb = waiting();
		wp( 'eval', '@unlink(WP_CONTENT_DIR . "/e2e-state/litespeed.log"); echo 1;' );
		wp( 'cron', 'event', 'run', 'aitp_purge_tick' );
		const cliCron = { queued: queuedRb, left: waiting(), log: ev( '$f = WP_CONTENT_DIR . "/e2e-state/litespeed.log"; echo wp_json_encode(array("l" => is_readable($f) ? array_values(array_filter(explode("\\n", file_get_contents($f)))) : array()));' ).l };
		const after6 = h( 'dict', L ).sum;
		opt( 'aitp_e2e_purge_fault', 0 );
		opt( 'aitp_e2e_fake_litespeed', 0 );
		opt( 'aitp_e2e_visit_log', 0 );
		opt( 'aitp_e2e_footer', [] ); // The other scenarios count the strings of the pages.
		record( 'repairsafe: cache clearing in the background, silent, failures do not matter', {
			mapped, r6: { reset: r6.reset, purge: r6.purge, ms: ms6 }, batch_state: b6.state, left, litespeed: ls, warnings: warn, rb6: rb6.restored, cliCron,
		}, {
			many_pages: mapped >= 6,
			purge_deferred: r6.reset === 2 && r6.purge && r6.purge.now === 0 && r6.purge.later >= 6,
			batch_saved_first: b6.state === 'done' && ! b6.incomplete,
			list_worked_through: left === 0 && ls.n >= 6,
			no_litespeed_notices: ls.notice === 0,
			failure_logged_not_fatal: warn >= 1,
			rolled_back_exactly: rb6.restored === 2 && after6 === d1.sum,
			cli_cron_clears_all_once: cliCron.queued >= 1 && cliCron.left === 0 && cliCron.log.length === 1 && cliCron.log[ 0 ] === 'ALL',
		} );
	},

	async bulk() {
		// 0.6.4: one manual action takes up to 1,000 rows. 1,005 synthetic machine-translated rows linked
		// to the article page (removed again at the end: the dictionaries are emptied by reset(), the
		// originals and their page links are not).
		const a = ( ...x ) => json( wp( 'aitp', 'audit', ...x ) );
		const h = ( ...x ) => json( wp( 'eval-file', '/e2e/pagemap-help.php', ...x.map( String ) ) );
		const b64 = ( v ) => Buffer.from( JSON.stringify( v ) ).toString( 'base64' );
		const ev = ( php, v ) => json( wp( 'eval', `$in = json_decode(base64_decode('${ b64( v === undefined ? null : v ) }'), true); ${ php }` ) );
		const tryWp = ( ...x ) => { try { return { ok: true, out: wp( ...x ) }; } catch ( e ) { return { ok: false, code: e.status }; } };
		const L = 'fr_FR';
		const N = 1005;
		const cleanup = () => ev( 'global $wpdb; $o = $wpdb->prefix . "trp_original_strings"; $ids = $wpdb->get_col("SELECT id FROM $o WHERE original LIKE \'AITP bulk row %\'"); if ($ids) { $wpdb->query("DELETE FROM {$wpdb->prefix}trp_original_meta WHERE original_id IN (" . implode(",", array_map("intval", $ids)) . ")"); $wpdb->query("DELETE FROM $o WHERE id IN (" . implode(",", array_map("intval", $ids)) . ")"); $wpdb->query("DELETE FROM {$wpdb->prefix}trp_dictionary_en_us_fr_fr WHERE original LIKE \'AITP bulk row %\'"); } echo wp_json_encode(array("removed" => count($ids)));' );

		await reset();
		wp( 'eval', 'global $wpdb; foreach (array("queue","audit","repair","batches","protect","pagemap","pagestr","journal","tasks") as $t) $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_$t"); foreach (array("aitp_queue_state","aitp_audit_state","aitp_repair_batches","aitp_autofix_state","aitp_map_state","aitp_journal_state","aitp_purge_list") as $o) delete_option($o); update_option("aitp_e2e_kill_after", 0); echo 1;' );
		cleanup();
		const made = ev( `global $wpdb; $art = get_page_by_path('okay-article')->ID; $ids = array();
			for ($i = 1; $i <= (int) $in; $i++) {
				$o = sprintf('AITP bulk row %04d: lightweight frames for every face', $i);
				$wpdb->insert($wpdb->prefix . 'trp_original_strings', array('original' => $o));
				$oid = (int) $wpdb->insert_id;
				$wpdb->insert($wpdb->prefix . 'trp_original_meta', array('original_id' => $oid, 'meta_key' => 'post_parent_id', 'meta_value' => (string) $art));
				$wpdb->insert($wpdb->prefix . 'trp_dictionary_en_us_fr_fr', array('original' => $o, 'translated' => sprintf('Ligne %04d : montures légères pour chaque visage', $i), 'status' => 1, 'block_type' => 0, 'original_id' => $oid));
				$ids[] = (int) $wpdb->insert_id;
			}
			echo wp_json_encode(array('ids' => $ids));`, N ).ids;
		const d0 = h( 'dict', L );
		const imp = a( 'import', h( 'cand', L, made.join( ',' ) ).file );
		wp( 'eval', 'global $wpdb; $wpdb->query("TRUNCATE {$wpdb->prefix}trp_machine_translation_locks"); echo 1;' );

		// 1. One "reset all matching" takes 1,000 rows; timed.
		const t1 = Date.now();
		const r1 = a( 'repair', '--source=import', '--yes' );
		const ms1 = Date.now() - t1;
		const b1 = h( 'dict', L );
		const t2 = Date.now();
		const rb1 = a( 'rollback', r1.batch );
		const ms2 = Date.now() - t2;
		const after1 = h( 'dict', L );

		// 2. A 1,000-row repair cut off after 600 rows: found from its backup rows, rolled back exactly.
		wp( 'eval', 'update_option("aitp_e2e_kill_after", 600); echo 1;' );
		const cut = tryWp( 'aitp', 'audit', 'repair', '--source=import', '--yes' );
		wp( 'eval', 'update_option("aitp_e2e_kill_after", 0); echo 1;' );
		const bs = json( wp( 'eval', 'echo wp_json_encode((object) AITP_Audit::batches());' ) );
		const cutId = Object.keys( bs ).find( ( k ) => Number( k ) !== r1.batch && ! bs[ k ].rolled_back );
		const cutInfo = cutId ? { reset: bs[ cutId ].reset, state: bs[ cutId ].state, incomplete: bs[ cutId ].incomplete } : null;
		const rb2 = cutId ? a( 'rollback', cutId ) : {};
		const after2 = h( 'dict', L );
		const removed = cleanup().removed;
		record( 'bulk: 1,000 rows per action, timed, cut off, rolled back exactly', {
			made: made.length, imported: imp, r1: { reset: r1.reset, skipped: r1.skipped, pages: r1.pages, ms: ms1 }, rollback: { restored: rb1.restored, ms: ms2 }, cut: { ok: cut.ok, code: cut.code, info: cutInfo, rb: rb2.restored }, removed,
		}, {
			cap_1000: r1.reset === 1000 && b1.sum !== d0.sum,
			rolled_back_exactly: rb1.restored === 1000 && after1.sum === d0.sum,
			cut_found_and_rolled_back: cut.ok === false && cut.code === 3 && cutInfo && cutInfo.state === 'running' && cutInfo.reset === 601 && rb2.restored === 601 && after2.sum === d0.sum,
			cleaned_up: removed === N,
		} );
	},

	async journal065() {
		// 0.6.5 findings from the rehearsal: stacked rollbacks (R1), undo after rollbacks (J1, also for
		// batches rolled back before 0.6.5), when an undo may run (J3), the write lock (L1), the other
		// engines' keys in TranslatePress' settings, and address spelling in the page map (F08).
		const a = ( ...x ) => json( wp( 'aitp', 'audit', ...x ) );
		const j = ( ...x ) => json( wp( 'aitp', 'journal', ...x ) );
		const h = ( ...x ) => json( wp( 'eval-file', '/e2e/pagemap-help.php', ...x.map( String ) ) );
		const b64 = ( v ) => Buffer.from( JSON.stringify( v ) ).toString( 'base64' );
		const ev = ( php, v ) => json( wp( 'eval', `$in = json_decode(base64_decode('${ b64( v === undefined ? null : v ) }'), true); ${ php }` ) );
		const L = 'fr_FR';
		const auto = ( on ) => ev( `$m = get_option('trp_machine_translation_settings'); $m['machine-translation'] = '${ on ? 'yes' : 'no' }'; update_option('trp_machine_translation_settings', $m); echo wp_json_encode(array('on' => AITP_Plugin::automatic_translation_on()));` );
		const unlockTp = () => wp( 'eval', 'global $wpdb; $wpdb->query("TRUNCATE {$wpdb->prefix}trp_machine_translation_locks"); echo 1;' );
		const rowsOf = ( ids ) => ev( `global $wpdb; echo wp_json_encode(array('r' => $wpdb->get_results("SELECT id, translated, status, original_id FROM {$wpdb->prefix}trp_dictionary_en_us_fr_fr WHERE id IN (" . implode(',', array_map('intval', $in)) . ") ORDER BY id", ARRAY_A)));`, ids ).r;
		const jcount = () => ev( 'global $wpdb; $s = AITP_Journal::state(); echo wp_json_encode((object) $wpdb->get_results($wpdb->prepare("SELECT undone, COUNT(*) n FROM {$wpdb->prefix}aitp_journal WHERE session = %d GROUP BY undone", $s["session"]), OBJECT_K));' );
		const repairRows = ( ids ) => {
			a( 'import', h( 'cand', L, ids.join( ',' ) ).file );
			return a( 'repair', '--source=import', '--yes' );
		};

		await reset();
		wp( 'eval', 'global $wpdb; foreach (array("queue","audit","repair","batches","protect","pagemap","pagestr","journal","tasks") as $t) $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_$t"); foreach (array("aitp_queue_state","aitp_audit_state","aitp_repair_batches","aitp_autofix_state","aitp_map_state","aitp_journal_state","aitp_purge_list","aitp_write_lock") as $o) delete_option($o); echo 1;' );
		auto( true );
		await visit( L, 'okay-collection' );
		const ids = ev( `global $wpdb; echo wp_json_encode(array('ids' => array_map('intval', $wpdb->get_col("SELECT d.id FROM {$wpdb->prefix}trp_dictionary_en_us_fr_fr d JOIN {$wpdb->prefix}trp_original_meta m ON m.original_id = d.original_id AND m.meta_key = 'post_parent_id' JOIN {$wpdb->posts} p ON p.ID = m.meta_value AND p.post_name = 'okay-collection' WHERE d.status = 1 AND d.original LIKE '% %' ORDER BY d.id LIMIT 2"))));` ).ids;
		const base = h( 'dict', L );
		const baseRows = rowsOf( ids );

		// J3: when an undo may not run.
		const noSession = j( 'undo' );
		wp( 'aitp', 'journal', 'start', '--label=j065' );
		const translating = j( 'undo' );

		// R1: two batches reset the same rows; the older one cannot be rolled back first.
		const r1 = repairRows( ids );
		const r1Rows = rowsOf( ids );
		auto( false );
		const openBatch = j( 'undo' );
		auto( true );
		unlockTp();
		await visit( L, 'okay-collection' );
		const mid = h( 'dict', L, base.max );
		const midRows = rowsOf( ids );
		const r2 = repairRows( ids );
		const afterR2 = h( 'dict', L, base.max );
		const rb1 = a( 'rollback', r1.batch );
		const afterRb1 = h( 'dict', L, base.max );
		const rb2 = a( 'rollback', r2.batch );
		const afterRb2 = h( 'dict', L, base.max );
		const rb1b = a( 'rollback', r1.batch );
		const afterAll = h( 'dict', L, base.max );
		const rowsAfterAll = rowsOf( ids );
		record( 'journal065: stacked batches roll back newest first (R1)', { ids, r: [ r1.batch, r1.reset, r2.batch, r2.reset ], rb1, rb2, rb1b, rows: [ baseRows, midRows, rowsAfterAll ] }, {
			both_reset: r1.reset === 2 && r2.reset === 2,
			// The mock translates deterministically: the new translation equals the old one.
			retranslated_between: r1Rows.every( ( r ) => r.status === '0' ) && midRows.every( ( r ) => r.status === '1' ) && afterR2.sum !== mid.sum,
			older_refused: rb1.restored === 0 && ( rb1.skipped || {} ).newer_batch === 2 && ( rb1.newer || [] ).map( Number ).includes( Number( r2.batch ) ) && afterRb1.sum === afterR2.sum,
			newer_first: rb2.restored === 2 && afterRb2.sum === mid.sum,
			then_older: rb1b.restored === 2 && afterAll.sum === base.sum,
			original_id_back: JSON.stringify( rowsAfterAll ) === JSON.stringify( baseRows ),
		} );

		// J1: the undo after the rollbacks leaves the rows as they are (0.6.4 emptied them).
		auto( false );
		const counts1 = jcount();
		const undo1 = j( 'undo' );
		const afterUndo1 = h( 'dict', L, base.max );
		record( 'journal065: undo after rollbacks keeps the rows (J1, J3)', { noSession, translating, openBatch: { blocked: openBatch.blocked, open: openBatch.open }, counts1, undo1 }, {
			no_session_blocked: noSession.blocked === 'no_session' && noSession.restored === 0,
			translating_blocked: translating.blocked === 'translating',
			open_batch_blocked: openBatch.blocked === 'open_batches' && ( openBatch.open || [] ).map( Number ).includes( Number( r1.batch ) ),
			entries_marked: ( counts1.rolled_back || {} ).n >= 2,
			nothing_wiped: undo1.blocked === '' && undo1.restored === 0 && afterUndo1.sum === base.sum,
		} );

		// J1 for a batch rolled back before 0.6.5 (no journal mark): marked at undo time.
		wp( 'aitp', 'journal', 'stop' );
		wp( 'aitp', 'journal', 'start', '--label=j065-legacy' );
		auto( true );
		const r3 = repairRows( ids );
		unlockTp();
		await visit( L, 'okay-collection' );
		const rb3 = a( 'rollback', r3.batch );
		ev( `global $wpdb; $i = AITP_Batches::get((int) $in); unset($i['journal']); AITP_Batches::save((int) $in, $i); $s = AITP_Journal::state(); $wpdb->query($wpdb->prepare("UPDATE {$wpdb->prefix}aitp_journal SET undone = '' WHERE session = %d", $s['session'])); echo 1;`, String( r3.batch ) );
		auto( false );
		const before3 = jcount();
		const undo3 = j( 'undo' );
		const counts3 = jcount();
		const after3 = h( 'dict', L, base.max );
		record( 'journal065: rollbacks from before 0.6.5 are marked before the undo', { r3: [ r3.batch, r3.reset ], rb3: rb3.restored, before3, undo3, counts3 }, {
			legacy_entries: ( before3[ '' ] || {} ).n >= 2,
			marked_at_undo: ( counts3.rolled_back || {} ).n >= 2,
			nothing_wiped: undo3.restored === 0 && after3.sum === base.sum,
		} );
		wp( 'aitp', 'journal', 'stop' );

		// L1: one repair, rollback or undo at a time; a lock left by a dead request is taken over.
		ev( 'update_option("aitp_write_lock", (time() + 600) . "|e2e|repair|" . time(), false); echo 1;' );
		auto( true ); // 0.7.0: a repair is refused before the lock while automatic translation is off.
		const busyRepair = a( 'repair', '--source=import', '--yes' );
		auto( false );
		const busyRollback = a( 'rollback', r1.batch );
		const busyUndo = j( 'undo' );
		const heldDict = h( 'dict', L, base.max );
		ev( 'update_option("aitp_write_lock", (time() - 1) . "|e2e|repair|" . (time() - 901), false); echo 1;' );
		const takeover = j( 'undo' );
		const lockLeft = ev( 'wp_cache_delete("aitp_write_lock", "options"); echo wp_json_encode(array("v" => get_option("aitp_write_lock", null)));' ).v;
		record( 'journal065: write lock (L1)', { busyRepair, busyRollback, busyUndo: busyUndo.busy, takeover: { busy: takeover.busy, blocked: takeover.blocked }, lockLeft }, {
			repair_waits: busyRepair.busy && busyRepair.busy.who === 'repair' && ! busyRepair.reset,
			rollback_waits: !! busyRollback.busy && busyRollback.restored === 0,
			undo_waits: busyUndo.busy === true,
			nothing_changed: heldDict.sum === base.sum,
			expired_taken_over: takeover.busy === false && lockLeft === null,
		} );

		// TranslatePress' settings form keeps the keys of an engine that is switched off (HHG).
		const keep = ev( `$old = get_option('trp_machine_translation_settings');
			$s = $old; $s['hhgfotr-key'] = 'K-OLD'; $s['hhgfotr-model'] = 'M-OLD'; update_option('trp_machine_translation_settings', $s);
			$tab = TRP_Translate_Press::get_trp_instance()->get_component('machine_translation_tab');
			$form = $old; unset($form['hhgfotr-key'], $form['hhgfotr-model']);
			$x = $tab->sanitize_settings($form);
			$y = $tab->sanitize_settings(array_merge($form, array('hhgfotr-model' => 'M-NEW', 'bad key!' => 'z', 'aitp_x' => 'z')));
			update_option('trp_machine_translation_settings', $old);
			echo wp_json_encode(array('x' => array(isset($x['hhgfotr-key']) ? $x['hhgfotr-key'] : null, isset($x['hhgfotr-model']) ? $x['hhgfotr-model'] : null), 'y' => array(isset($y['hhgfotr-key']) ? $y['hhgfotr-key'] : null, isset($y['hhgfotr-model']) ? $y['hhgfotr-model'] : null), 'bad' => isset($y['bad key!']), 'aitp' => isset($y['aitp_x']), 'engine' => $x['translation-engine']));` );
		record( 'journal065: TranslatePress settings keep HHG keys', keep, {
			kept_when_missing: keep.x[ 0 ] === 'K-OLD' && keep.x[ 1 ] === 'M-OLD',
			form_value_wins: keep.y[ 0 ] === 'K-OLD' && keep.y[ 1 ] === 'M-NEW',
			odd_names_dropped: ! keep.bad && ! keep.aitp,
		} );

		// F08: however an address is typed, the page map uses the site's own spelling, once.
		const f08 = ev( `$id = wp_insert_post(array('post_title' => 'F08 テスト', 'post_name' => 'f08-テスト-ページ', 'post_status' => 'publish', 'post_type' => 'page'));
			$link = get_permalink($id);
			$upper = preg_replace_callback('/%[0-9a-f]{2}/', function ($m) { return strtoupper($m[0]); }, $link);
			$raw = implode("\\r\\n", array($upper, rawurldecode($link), '  ' . untrailingslashit($link) . '  ', $link, '', home_url(), home_url('/'), 'javascript:alert(1)'));
			$lines = AITP_Admin::url_lines($raw);
			$plan = AITP_Pagemap::plan($lines, array('fr_FR'));
			wp_delete_post($id, true);
			echo wp_json_encode(array('link' => $link, 'fr' => AITP_Queue::translated_url($link, 'fr_FR'), 'home_fr' => AITP_Queue::translated_url(home_url('/'), 'fr_FR'), 'lines' => $lines, 'items' => wp_list_pluck($plan['items'], 'url'), 'bad' => $plan['bad']));` );
		record( 'journal065: page map addresses normalised (F08)', f08, {
			encoded_link: /%e3%83%86/.test( f08.link ),
			two_pages: f08.items.length === 2,
			site_spelling: f08.items.includes( f08.fr ) && f08.items.includes( f08.home_fr ),
			no_script_url: ! f08.lines.some( ( u ) => /javascript/i.test( u ) ),
		} );

		auto( true );
		wp( 'eval', 'foreach (array("aitp_journal_state","aitp_write_lock") as $o) delete_option($o); echo 1;' );
	},

	async litespeed() {
		// 0.6.4 (F07): with the real LiteSpeed Cache 7.9.3 (dev/e2e: `./wp.sh plugin install litespeed-cache --version=7.9.3`),
		// no request carries more than 30 purge tags; long lists clear its whole cache once; a form is carried out once.
		const ev = ( php ) => json( wp( 'eval', php ) );
		let have = false;
		try { wp( 'plugin', 'is-installed', 'litespeed-cache' ); have = true; } catch ( e ) {} // Exit code 1 when it is not there.
		if ( ! have ) {
			record( 'litespeed: real LiteSpeed Cache 7.9.3', {}, { installed: false } );
			return;
		}
		wp( 'option', 'update', 'aitp_e2e_fake_litespeed', '0' ); // Left on by another group, the stand-in has the name of the real class.
		wp( 'plugin', 'activate', 'litespeed-cache' );
		wp( 'eval', 'update_option("aitp_e2e_purge_probe", 1); update_option("aitp_e2e_fake_litespeed", 0); update_option("aitp_e2e_purge_fault", 0); AITP_Cache_Purge::clear(); delete_option("aitp_audit_actions"); delete_option("litespeed.purge.queue"); echo 1;' );
		const ck = ev( '$u = get_users(array("role" => "administrator", "number" => 1))[0]; $e = time() + 3600; echo wp_json_encode(array("c" => LOGGED_IN_COOKIE . "=" . rawurlencode(wp_generate_auth_cookie($u->ID, $e, "logged_in")) . "; " . AUTH_COOKIE . "=" . rawurlencode(wp_generate_auth_cookie($u->ID, $e, "auth")), "uid" => $u->ID));' );
		const curl = ( url, ...extra ) => {
			const out = execFileSync( 'curl', [ '-s', '-D', '-', '-o', '/dev/null', '-H', `Cookie: ${ ck.c }`, ...extra, url ], { encoding: 'utf8', maxBuffer: 1 << 24 } );
			const status = Number( ( out.match( /^HTTP\/\S+ (\d+)/m ) || [] )[ 1 ] );
			const h = out.split( /\r?\n/ ).filter( ( l ) => /^x-litespeed-purge:/i.test( l ) );
			const last = h.length ? h[ h.length - 1 ] : '';
			return { status, bytes: last.length, tags: last ? last.split( ',' ).length - 1 : 0, all_bytes: out.length };
		};
		const body = ( url ) => execFileSync( 'curl', [ '-s', '-H', `Cookie: ${ ck.c }`, url ], { encoding: 'utf8', maxBuffer: 1 << 24 } );
		const SITE = 'http://localhost:8088';
		const AUDIT = `${ SITE }/wp-admin/options-general.php?page=aitp&tab=audit`;

		// 1. How 0.6.3 cleared a list: LiteSpeed's purge_url 1,000 times in one request.
		const raw = curl( `${ SITE }/?aitp_e2e_raw=1000` );
		// 2. Now: 1,000 addresses clear the whole LiteSpeed cache once; 150 go to the list.
		const p1000 = JSON.parse( body( `${ SITE }/?aitp_e2e_purge=1000` ) );
		const h1000 = curl( `${ SITE }/?aitp_e2e_purge=1000` );
		wp( 'eval', 'AITP_Cache_Purge::clear(); echo 1;' );
		const p150 = JSON.parse( body( `${ SITE }/?aitp_e2e_purge=150` ) );
		// 3. Viewing the audit page moves the list on by at most 30.
		const page = curl( AUDIT );
		const left1 = ev( 'echo wp_json_encode(AITP_Cache_Purge::status());' ).waiting;
		// 4. WP-Cron: at most 30, and the header LiteSpeed stores for the next request is as small.
		const cron = curl( `${ SITE }/?aitp_e2e_crontick=1` );
		const stored = Number( wp( 'eval', 'echo strlen((string) get_option("litespeed.purge.queue"));' ) );
		const next = curl( `${ SITE }/` );
		const left2 = ev( 'echo wp_json_encode(AITP_Cache_Purge::status());' ).waiting;

		// 5. A rollback form sent twice runs once; the page names the last action.
		const html = body( AUDIT );
		const nonce = ( html.match( /name="_wpnonce" value="([0-9a-f]+)"/ ) || [] )[ 1 ];
		const post = () => curl( `${ SITE }/wp-admin/admin-post.php`, '--data', `action=aitp_audit&do=rollback&batch=1&aitp_form=e2eonce1&_wpnonce=${ nonce }&_wp_http_referer=%2F` );
		const flash = () => ev( `$f = get_transient("aitp_flash_${ ck.uid }"); delete_transient("aitp_flash_${ ck.uid }"); echo wp_json_encode(array("f" => $f));` ).f || {};
		post();
		const f1 = flash();
		post();
		const f2 = flash();
		const shown = body( AUDIT ).includes( 'data-aitp-last="rollback:done"' );
		wp( 'eval', 'AITP_Cache_Purge::clear(); delete_option("aitp_audit_actions"); delete_option("aitp_e2e_purge_probe"); delete_option("litespeed.purge.queue"); echo 1;' );
		wp( 'plugin', 'deactivate', 'litespeed-cache' );
		record( 'litespeed: real LiteSpeed Cache 7.9.3, headers per request, a form runs once', {
			raw_1000: raw, purge_1000: { r: p1000, h: h1000 }, purge_150: p150, audit_page: page, left_after_page: left1, cron, stored_queue_bytes: stored, next_request: next, left_after_cron: left2, form: { first: f1, second: f2, shown },
		}, {
			old_way_huge_header: raw.tags === 1000 && raw.bytes > 30000,
			many_clear_all_once: p1000.all === true && p1000.waiting === 0 && h1000.tags <= 1 && h1000.bytes < 100,
			short_list_waits: p150.later === 150 && p150.all === false,
			page_view_capped: page.status === 200 && page.tags > 0 && page.tags <= 30 && page.bytes < 2000 && left1 === 120,
			cron_capped: cron.tags <= 30 && stored < 2000 && next.tags <= 30 && left2 === 90,
			form_runs_once: f1.type === 'success' && f2.type === 'warning' && ( f2.message || '' ).includes( '#1' ) && shown,
		} );
	},

	async openai() {
		await reset();
		wp( 'eval-file', '/e2e/configure.php', 'openai' );
		const vs = [];
		for ( const l of [ 'fr_FR', 'ja', 'ar' ] ) vs.push( await visit( l, 'okay-home' ) );
		await mock( { mode: 'drop', times: 1 } );
		vs.push( await visit( 'es_MX', 'okay-home' ) );
		const v = verify( [ 'fr_FR', 'ja', 'ar', 'es_MX' ] );
		const s = sum( v );
		const ms = await mockStats();
		wp( 'eval-file', '/e2e/configure.php', 'gemini' );
		record( 'OpenAI-compatible API', { ...s, apis: [ ...new Set( ms.log.map( ( x ) => x.api ) ) ], schema: ms.log[ 0 ] && ms.log[ 0 ].schema }, {
			used_openai_api: ms.log.every( ( x ) => x.api === 'openai' ),
			key_never_in_url: ms.log.every( ( x ) => ! x.key_in_url ),
			no_mismatch: s.mismatch === 0,
			all_translated: s.status1 >= s.rows * 0.99,
		} );

		// A20: requests sent side by side obey the site like the others do — whoever answers
		// requests with pre_http_request is asked, and WP_HTTP_BLOCK_EXTERNAL holds.
		const req = '$mk = function ($n) { $o = array(); for ($i = 0; $i < $n; $i++) $o["r$i"] = array("url" => "http://mock:8080/v1/chat/completions", "headers" => array("Content-Type" => "application/json"), "body" => wp_json_encode(array("messages" => array(array("role" => "user", "content" => wp_json_encode(array("target_language" => "fr_FR", "items" => array())))))), "timeout" => 5); return $o; };';
		const pre = json( wp( 'eval', `${ req } $seen = 0; add_filter("pre_http_request", function ($pre, $args, $url) use (&$seen) { $seen++; return array("headers" => array("x-by" => "filter"), "body" => "answered " . $args["method"], "response" => array("code" => 299, "message" => "OK"), "cookies" => array(), "filename" => null); }, 10, 3); $r = (new AITP_WP_Transport())->send($mk(3), 3); echo wp_json_encode(array("seen" => $seen, "status" => array_values(array_unique(wp_list_pluck($r, "status"))), "body" => array_values(array_unique(wp_list_pluck($r, "body"))), "n" => count($r)));` ) );
		await mockResetOnly();
		const blocked = json( wp( 'eval', `${ req } define("WP_HTTP_BLOCK_EXTERNAL", true); $r = (new AITP_WP_Transport())->send($mk(3), 3); $one = (new AITP_WP_Transport())->send($mk(1), 1); echo wp_json_encode(array("errors" => count(array_filter(wp_list_pluck($r, "error"))), "types" => array_values(array_unique(wp_list_pluck($r, "error_type"))), "single" => (string) $one["r0"]["error"], "n" => count($r)));` ) );
		const through = ( await mockStats() ).requests;
		const open = json( wp( 'eval', `${ req } $r = (new AITP_WP_Transport())->send($mk(3), 3); echo wp_json_encode(array("status" => array_values(array_unique(wp_list_pluck($r, "status"))), "n" => count($r)));` ) );
		record( 'requests side by side obey the site (pre_http_request, WP_HTTP_BLOCK_EXTERNAL)', { pre, blocked, through, open, reached: ( await mockStats() ).requests }, {
			filter_asked_for_each: pre.seen === 3 && pre.n === 3 && pre.status.join() === '299' && pre.body.join() === 'answered POST',
			blocked_site_sends_nothing: blocked.n === 3 && blocked.errors === 3 && blocked.types.join() === 'network' && blocked.single !== '' && through === 0,
			otherwise_sent_as_before: open.n === 3 && ( await mockStats() ).requests === 3,
		} );
	},

	async batch3() {
		// 0.7.0 third part (repair redo): same-original groups, accepted rows kept by a rollback, "only
		// what did not come out well" and "since" rollbacks, rows on very many pages, orphan auto batches,
		// sample mapping, tiers, plural interface text, text TranslatePress keeps as it is, old batch records.
		const q = ( ...x ) => wp( 'aitp', 'queue', ...x );
		const a = ( ...x ) => json( wp( 'aitp', 'audit', ...x ) );
		const m = ( ...x ) => json( wp( 'aitp', 'map', ...x ) );
		const af = ( ...x ) => json( wp( 'aitp', 'autofix', ...x ) );
		const h = ( ...x ) => json( wp( 'eval-file', '/e2e/pagemap-help.php', ...x.map( String ) ) );
		const b64 = ( v ) => Buffer.from( JSON.stringify( v ) ).toString( 'base64' );
		const ev = ( php, v ) => json( wp( 'eval', `$in = json_decode(base64_decode('${ b64( v === undefined ? null : v ) }'), true); ${ php }` ) );
		const batches = () => json( wp( 'eval', 'echo wp_json_encode((object) AITP_Audit::batches());' ) );
		const L = 'fr_FR';
		const D = '{$wpdb->prefix}trp_dictionary_en_us_fr_fr';
		const allFindings = () => a( 'list', '--limit=5000', '--state=all' ).rows;
		const findIds = ( rowIds, kind = 'dictionary' ) => { const rows = allFindings(); return rowIds.map( ( id ) => ( rows.find( ( f ) => f.kind === kind && Number( f.row_id ) === Number( id ) && f.lang === L ) || {} ).id ); };
		const findings = ( rowIds ) => { a( 'import', h( 'cand', L, rowIds.join( ',' ) ).file ); return findIds( rowIds ); };
		const logs = ( e ) => Number( wp( 'eval', `global $wpdb; echo (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}aitp_log WHERE event = '${ e }'");` ) );
		const rowsBy = ( ids ) => ev( `global $wpdb; echo wp_json_encode(array("r" => $wpdb->get_results("SELECT id, original, translated, status, original_id FROM ${ D } WHERE id IN (" . implode(",", array_map("intval", $in)) . ") ORDER BY id", ARRAY_A)));`, ids ).r;
		const row = ( id ) => rowsBy( [ id ] )[ 0 ] || {};
		const check = ( batch ) => ev( 'echo wp_json_encode(AITP_Audit::batch_check((int) $in, true, true, false));', String( batch ) );
		// "Translate just these pages" of a batch, then the queue works them off.
		const visitBatch = ( batch ) => { const v = ev( 'echo wp_json_encode(AITP_Audit::visit_batch((int) $in));', String( batch ) ); json( q( 'run', '--ignore-rate', '--minutes=3' ) ); q( 'pause' ); return v; };
		const lastJson = ( out ) => { const l = out.split( '\n' ).filter( ( x ) => x.startsWith( '{' ) ); return l.length ? JSON.parse( l[ l.length - 1 ] ) : {}; };

		await reset();
		wp( 'eval', 'global $wpdb; foreach (array("queue","audit","repair","batches","protect","pagemap","pagestr","journal","tasks") as $t) $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_$t"); foreach (array("aitp_queue_state","aitp_queue_lock","aitp_audit_state","aitp_audit_lock","aitp_repair_batches","aitp_audit_settings","aitp_autofix_state","aitp_autofix_settings","aitp_autofix_lock","aitp_map_state","aitp_map_lock","aitp_journal_state","aitp_purge_list","aitp_write_lock") as $o) delete_option($o); echo 1;' );
		ev( 'update_option("aitp_e2e_footer", array()); echo wp_json_encode(array("ok" => 1));' );
		wp( 'eval', `update_option('aitp_queue_settings', array_merge(AITP_Queue::defaults(), array('languages' => array('${ L }'))), false); echo 1;` );
		q( 'sync' );
		q( 'start' );
		json( q( 'run', '--ignore-rate', '--minutes=6' ) );
		q( 'pause' );
		const pg = ev( 'echo wp_json_encode(array_map(function ($s) { $p = get_page_by_path($s); return array("id" => $p->ID, "src" => get_permalink($p), "url" => AITP_Queue::translated_url(get_permalink($p), "fr_FR")); }, $in));', { home: 'okay-home', article: 'okay-article' } );
		wp( 'aitp', 'map', 'start', `--urls=${ pg.home.src },${ pg.article.src }`, `--languages=${ L }` );
		m( 'run', '--ignore-rate', '--minutes=2' );
		const maps = m( 'list' ).rows;
		const rowsOf = ( url ) => { const p = maps.find( ( r ) => r.url === url ); return p ? json( wp( 'aitp', 'map', 'export', `--pages=${ p.id }` ) ).rows.map( ( r ) => Number( r.id ) ) : []; };
		const homeIds = rowsOf( pg.home.url );
		const artIds = rowsOf( pg.article.url ).filter( ( id ) => ! homeIds.includes( id ) );
		const usable = ( ids ) => rowsBy( ids ).filter( ( r ) => String( r.status ) === '1' && r.translated && r.original.length > 20 && r.original !== r.translated && r.original_id && ! /[<>{}]/.test( r.original ) );
		const H0 = usable( homeIds ).slice( 0, 8 );
		const X0 = usable( artIds )[ 0 ];
		if ( H0.length < 8 || ! X0 ) {
			record( 'batch3: test pages have enough rows', { home: H0.length, article: !! X0 }, { enough_rows: false } );
			return;
		}
		// Old (HHG-like) text in the rows, different from what the engine gives back now.
		for ( const r of [ ...H0.slice( 0, 5 ), X0 ] ) h( 'set', L, r.id, 1, `Ancien texte faux ${ r.id } : ${ r.translated }` );
		const H = rowsBy( H0.map( ( r ) => r.id ) );
		const X = row( X0.id );
		const d0 = h( 'dict', L );
		const same0 = () => h( 'dict', L, d0.max ).sum === d0.sum;

		// 1. Same original in two rows (C01): the machine-translated sibling is backed up and reset with the row.
		const sib = ev( `global $wpdb; $wpdb->insert("${ D }", array("original" => $in["original"], "translated" => "Copie ancienne : " . $in["translated"], "status" => 1, "block_type" => 0, "original_id" => (int) $in["original_id"])); echo wp_json_encode(array("id" => (int) $wpdb->insert_id));`, H[ 0 ] );
		const dG = h( 'dict', L );
		const r1 = a( 'repair', `--ids=${ findings( [ H[ 0 ].id ] ).join( ',' ) }` );
		const reset1 = rowsBy( [ H[ 0 ].id, sib.id ] );
		const v1 = visitBatch( r1.batch );
		const c1 = check( r1.batch );
		const after1 = rowsBy( [ H[ 0 ].id, sib.id ] );
		const rb1 = a( 'rollback', String( r1.batch ) );
		const back1 = h( 'dict', L, dG.max ).sum === dG.sum;
		ev( `global $wpdb; $wpdb->delete($wpdb->prefix . "trp_dictionary_en_us_fr_fr", array("id" => (int) $in)); echo wp_json_encode(array("ok" => 1));`, sib.id );
		record( 'batch3: rows with the same original are repaired together', {
			r1: { reset: r1.reset, group: r1.group }, reset_rows: reset1.map( ( r ) => [ r.status, r.translated ] ), visit: v1, check: c1, after: after1.map( ( r ) => r.status ), rollback: rb1,
		}, {
			sibling_reset_too: r1.reset === 2 && r1.group === 1 && reset1.every( ( r ) => String( r.status ) === '0' && ! r.translated ),
			visited_batch_pages: v1.queued >= 1,
			counted_as_ok: c1.reset === 2 && c1.ok === 2 && c1.left === 0 && c1.refused === 0 && c1.wrong === 0,
			both_rolled_back_exactly: rb1.restored === 2 && back1 && same0(),
		} );

		// 2. "Roll back only what did not come out well", then the rest; a row people accepted since is kept.
		const ids2 = findings( [ H[ 1 ].id, H[ 2 ].id, H[ 3 ].id ] );
		const r2 = a( 'repair', `--ids=${ ids2.join( ',' ) }` );
		visitBatch( r2.batch );
		const c2 = check( r2.batch );
		const new1 = row( H[ 1 ].id );
		const accB64 = b64( { rows: [ { language: L, id: Number( new1.id ), original: new1.original, new: new1.translated, table: 'dictionary' } ] } );
		wp( 'eval', `file_put_contents(WP_CONTENT_DIR . "/e2e-state/accepted-b3.json", base64_decode("${ accB64 }")); echo 1;` );
		const prot = a( 'protect', '/var/www/html/wp-content/e2e-state/accepted-b3.json', '--label=e2e b3' );
		h( 'set', L, H[ 2 ].id, 0, '__NULL__' ); // This row came out untranslated.
		const ob = a( 'rollback', String( r2.batch ), '--only-bad' );
		const bOb = batches()[ r2.batch ] || {};
		const mid = rowsBy( [ H[ 1 ].id, H[ 2 ].id, H[ 3 ].id ] );
		const full = a( 'rollback', String( r2.batch ) );
		const bFull = batches()[ r2.batch ] || {};
		const end2 = rowsBy( [ H[ 1 ].id, H[ 2 ].id, H[ 3 ].id ] );
		wp( 'aitp', 'audit', 'unprotect', '--label=e2e b3' );
		h( 'set', L, H[ 1 ].id, 1, H[ 1 ].translated ); // Back to the old text for the next steps.
		record( 'batch3: roll back only the bad rows, then the rest; accepted rows are kept', {
			check: c2, protect: prot.added, only_bad: ob, partial: { p: !! bOb.partial_rollback, rb: !! bOb.rolled_back, restored: bOb.restored }, full, done: !! bFull.rolled_back,
		}, {
			all_ok_before: c2.ok === 3,
			only_bad_restores_the_bad_row: ob.only_bad === true && ob.restored === 1 && mid[ 1 ].translated === H[ 2 ].translated && String( mid[ 1 ].status ) === '1' && mid[ 2 ].translated !== H[ 3 ].translated,
			batch_partly_rolled_back: !! bOb.partial_rollback && ! bOb.rolled_back && bOb.restored === 1,
			full_rollback_keeps_accepted: full.restored === 1 && ( full.skipped.accepted || 0 ) === 1 && full.total === 2 && end2[ 0 ].translated === new1.translated && end2[ 2 ].translated === H[ 3 ].translated,
			batch_rolled_back: !! bFull.rolled_back,
			rest_exact: same0(),
		} );

		// 3. Orphan auto batch (its request ended before the auto repair took it on): adopted and judged.
		a( 'scan', '--minutes=5' ); // The auto repair starts only after a finished check.
		const orphan = ev( 'echo wp_json_encode(AITP_Audit::repair($in, array("auto" => true, "site_purge_later" => true)));', findings( [ H[ 2 ].id, H[ 3 ].id ] ) );
		af( 'settings', '--enabled=1', '--batch=20', `--languages=${ L }`, '--max-batches=1' );
		const adopt0 = logs( 'autofix_adopt' );
		wp( 'aitp', 'autofix', 'start' );
		const run3 = af( 'run', '--ignore-rate', '--minutes=5' );
		const st3 = run3.state;
		const b3 = batches();
		const autoIds = Object.keys( b3 ).filter( ( id ) => b3[ id ].auto && ! b3[ id ].rolled_back );
		const rb3 = a( 'rollback', String( orphan.batch ) );
		af( 'settings', '--enabled=0' );
		wp( 'eval', 'foreach (array("aitp_autofix_state","aitp_autofix_settings","aitp_autofix_lock") as $o) delete_option($o); echo 1;' );
		record( 'batch3: an auto batch nobody judged is taken on by the auto repair', {
			orphan: { batch: orphan.batch, reset: orphan.reset }, status: st3.status, reason: st3.reason, history: st3.history.map( ( x ) => [ x.batch, x.result, x.ok, x.untranslated ] ), adopted: logs( 'autofix_adopt' ) - adopt0, result: ( b3[ orphan.batch ] || {} ).auto_result, auto_batches: autoIds.length, rollback: rb3.restored,
		}, {
			adopted_once: logs( 'autofix_adopt' ) - adopt0 === 1,
			judged_ok: st3.history.length === 1 && st3.history[ 0 ].batch === orphan.batch && st3.history[ 0 ].result === 'ok' && ( b3[ orphan.batch ] || {} ).auto_result === 'ok',
			stopped_at_max_batches: st3.status === 'stopped' && st3.reason === 'max_batches' && autoIds.length === 1,
			rolled_back_exactly: rb3.restored === 2 && same0(),
		} );

		// 3b. Later rounds visit only the pages of rows still untranslated: a text the article showed when
		// the pages were read, but does not show any more (like related products picked at random).
		const ghost = ev( `global $wpdb; $wpdb->insert("${ D }", array("original" => "A related product that is not shown any more", "translated" => "Faux.", "status" => 1, "block_type" => 0, "original_id" => 0)); $id = (int) $wpdb->insert_id; $wpdb->insert(AITP_Schema::table("pagestr"), array("page_id" => (int) $in, "lang" => "${ L }", "row_id" => $id)); update_option("aitp_e2e_visit_log", 1); @unlink(WP_CONTENT_DIR . "/e2e-state/visits.log"); echo wp_json_encode(array("id" => $id));`, maps.find( ( r ) => r.url === pg.article.url ).id ).id;
		const onArticle = rowsOf( pg.article.url );
		const homeOnly = usable( homeIds ).filter( ( r ) => ! onArticle.includes( Number( r.id ) ) ).slice( 0, 2 ).map( ( r ) => r.id );
		const later = ev( 'echo wp_json_encode(AITP_Audit::repair($in, array("auto" => true, "site_purge_later" => true)));', findings( [ ...homeOnly, ghost ] ) );
		af( 'settings', '--enabled=1', '--batch=20', `--languages=${ L }`, '--max-batches=1' );
		wp( 'aitp', 'autofix', 'start' );
		const run3b = af( 'run', '--ignore-rate', '--minutes=8' ).state;
		const went = ev( 'echo wp_json_encode(array("v" => array_values(array_filter(array_map("trim", (array) @file(WP_CONTENT_DIR . "/e2e-state/visits.log"))))));' ).v.map( ( v ) => ( v.includes( 'okay-home' ) ? 'home' : v.includes( 'okay-article' ) ? 'article' : v ) );
		const rb3b = a( 'rollback', String( later.batch ) );
		af( 'settings', '--enabled=0' );
		ev( `global $wpdb; $wpdb->delete("${ D }", array("id" => (int) $in)); $wpdb->delete(AITP_Schema::table("pagestr"), array("row_id" => (int) $in)); foreach (array("aitp_autofix_state","aitp_autofix_settings","aitp_autofix_lock","aitp_e2e_visit_log") as $o) delete_option($o); echo "{}";`, ghost );
		record( 'batch3: later rounds visit only the pages of rows still untranslated', { reset: later.reset, went, history: run3b.history.map( ( x ) => [ x.result, x.ok, x.left, x.passes, x.pages ] ), rollback: rb3b.restored }, {
			both_pages_first: went.slice( 0, 2 ).sort().join() === 'article,home',
			then_only_the_article: went.length > 2 && went.slice( 2 ).every( ( x ) => x === 'article' ),
			not_a_failure: run3b.history.length === 1 && run3b.history[ 0 ].result === 'ok' && run3b.history[ 0 ].ok === 2 && run3b.history[ 0 ].left === 1,
			rolled_back_exactly: rb3b.restored === 3 && same0(),
		} );

		// 4. A row on very many pages ("wide"): the whole cache is cleared once; "since" rolls back newest first.
		ev( 'global $wpdb; for ($i = 1; $i <= 25; $i++) $wpdb->insert($wpdb->prefix . "trp_original_meta", array("original_id" => (int) $in, "meta_key" => "post_parent_id", "meta_value" => (string) (990000 + $i))); echo wp_json_encode(array("ok" => 1));', X.original_id );
		const since = Number( wp( 'eval', 'echo time();' ) );
		const ps0 = logs( 'cache_purge_site' );
		const rA = a( 'repair', `--ids=${ findings( [ X.id ] ).join( ',' ) }` );
		const ps1 = logs( 'cache_purge_site' );
		const rB = a( 'repair', `--ids=${ findings( [ H[ 4 ].id ] ).join( ',' ) }` );
		const ps2 = logs( 'cache_purge_site' );
		const bA = batches()[ rA.batch ] || {};
		const rsAuto = lastJson( wp( 'aitp', 'audit', 'rollback', `--since=@${ since }` ) ); // Auto repair batches only (none here).
		const rs = lastJson( wp( 'aitp', 'audit', 'rollback', `--since=@${ since }`, '--all' ) );
		const ps3 = logs( 'cache_purge_site' );
		const rsAgain = lastJson( wp( 'aitp', 'audit', 'rollback', `--since=@${ since }`, '--all' ) );
		ev( 'global $wpdb; $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}trp_original_meta WHERE original_id = %d AND meta_key = %s AND CAST(meta_value AS UNSIGNED) > 990000", (int) $in, "post_parent_id")); echo wp_json_encode(array("ok" => 1));', X.original_id );
		record( 'batch3: rows on many pages clear the cache once; rollback since a time', {
			rA: { reset: rA.reset, wide: rA.wide, site: !! rA.purge_site, urls: rA.urls.length }, rB: { reset: rB.reset, wide: rB.wide }, recorded_wide: bA.wide, purges: [ ps1 - ps0, ps2 - ps1, ps3 - ps2 ], since_auto: rsAuto, since: rs, again: rsAgain,
		}, {
			wide_row_found: rA.reset === 1 && rA.wide === true && !! rA.purge_site && bA.wide === true && rA.urls.length >= 1,
			site_cleared_once_per_repair: ps1 - ps0 === 1 && ps2 - ps1 === 0 && rB.wide === false,
			since_default_auto_only: Array.isArray( rsAuto.batches ) && rsAuto.batches.length === 0 && rsAuto.restored === 0,
			since_newest_first: Array.isArray( rs.batches ) && rs.batches.length === 2 && rs.batches[ 0 ] === rB.batch && rs.batches[ 1 ] === rA.batch && rs.restored === 2 && rs.left.length === 0,
			since_site_cleared_once: !! rs.purge_site && ps3 - ps2 === 1,
			since_again_nothing: Array.isArray( rsAgain.batches ) && rsAgain.batches.length === 0,
			exact: same0(),
		} );

		// 5. Mapping a sample of pages: home and a few pages per kind, pages read in the last 7 days left out.
		const plan0 = ev( 'echo wp_json_encode(array("p" => AITP_Pagemap::sample_plan("fr_FR")));' ).p;
		const startOut = wp( 'aitp', 'map', 'start', '--sample', `--languages=${ L }` );
		const nSample = Number( ( startOut.match( /(\d+) pages to map/ ) || [] )[ 1 ] );
		m( 'run', '--ignore-rate', '--minutes=3' );
		const plan1 = ev( 'echo wp_json_encode(array("p" => AITP_Pagemap::sample_plan("fr_FR")));' ).p;
		const planUrls = plan0.map( ( p ) => p.url );
		record( 'batch3: sample mapping', { planned: plan0.length, started: nSample, urls: planUrls, after: plan1.length }, {
			sample_planned: nSample === plan0.length && nSample >= 1 && nSample <= 24,
			recent_pages_left_out: ! planUrls.includes( pg.home.url ) && ! planUrls.includes( pg.article.url ),
			mapped_pages_not_planned_again: plan1.length < plan0.length,
		} );

		// 6. Check: tiers, plural interface text, text TranslatePress keeps as it is.
		const pl = ev( `global $wpdb; $o = $wpdb->prefix . "trp_gettext_original_strings"; $t = $wpdb->prefix . "trp_gettext_fr_fr";
			$wpdb->insert($o, array("original" => "One aitp sample bag", "domain" => "aitp-e2e", "context" => "", "original_plural" => "%d aitp sample bags", "lookup_hash" => md5("aitp-e2e-bag")));
			$oid = (int) $wpdb->insert_id;
			$wpdb->insert($t, array("original" => "One aitp sample bag", "translated" => "Un sac d’échantillon aitp", "domain" => "aitp-e2e", "status" => 1, "original_id" => $oid, "plural_form" => 0));
			$single = (int) $wpdb->insert_id;
			$wpdb->insert($t, array("original" => "One aitp sample bag", "translated" => "%d sacs d’échantillon aitp", "domain" => "aitp-e2e", "status" => 1, "original_id" => $oid, "plural_form" => 1));
			echo wp_json_encode(array("oid" => $oid, "single" => $single, "plural" => (int) $wpdb->insert_id));` );
		const URLTXT = 'https://example.com/files/aitp-catalog-2026.pdf';
		const ur = ev( 'global $wpdb; $wpdb->insert($wpdb->prefix . "trp_dictionary_en_us_fr_fr", array("original" => $in, "translated" => $in, "status" => 1, "block_type" => 0)); echo wp_json_encode(array("id" => (int) $wpdb->insert_id));', URLTXT );
		for ( const r of H.slice( 5, 7 ) ) h( 'set', L, r.id, 1, r.translated.slice( 0, 4 ) ); // Cut down to a few letters: certainly wrong.
		const scan = a( 'scan', '--minutes=5' );
		a( 'import', h( 'cand', L, String( H[ 7 ].id ) ).file ); // A good row from a candidate list: a person looks.
		const fl = allFindings();
		const tierOf = Object.fromEntries( fl.map( ( f ) => [ f.id, f.tier ] ) );
		const of = ( kind, id ) => fl.find( ( f ) => f.kind === kind && f.lang === L && Number( f.row_id ) === Number( id ) );
		const cnt = ev( 'echo wp_json_encode(AITP_Audit::counts());' );
		const idsA = ev( 'echo wp_json_encode(array("ids" => AITP_Audit::ids_for(array("tier" => "a")), "all" => AITP_Audit::ids_for(array()), "langs" => (object) AITP_Audit::lang_counts(array("tier" => "a"))));' );
		const engA = H.slice( 5, 7 ).map( ( r ) => of( 'dictionary', r.id ) );
		const good7 = of( 'dictionary', H[ 7 ].id );
		const urlF = of( 'dictionary', ur.id );
		const plF = [ of( 'gettext', pl.single ), of( 'gettext', pl.plural ) ];
		// The kept text is listed by nobody, but a candidate list may still name it: a repair leaves it.
		a( 'import', h( 'cand', L, String( ur.id ) ).file );
		const urFid = findIds( [ ur.id ] )[ 0 ];
		const rU = a( 'repair', `--ids=${ urFid }` );
		const urNow = row( ur.id );
		const urGone = ! findIds( [ ur.id ] )[ 0 ];
		const sumA = Object.values( cnt.tiers ).reduce( ( s, t ) => s + ( t.a || 0 ), 0 );
		const sumB = Object.values( cnt.tiers ).reduce( ( s, t ) => s + ( t.b || 0 ), 0 );
		record( 'batch3: tiers, plural interface text, text TranslatePress keeps as is', {
			scanned: scan.scanned, english: engA.map( ( f ) => f && [ f.severity, f.tier, f.codes ] ), good_imported: good7 && [ good7.severity, good7.tier ], url_finding: urlF ? [ urlF.severity, urlF.codes ] : null,
			plural: plF.map( ( f ) => f ? [ f.severity, f.codes ] : null ), counts: { open: cnt.open, ref: cnt.ref, a: sumA, b: sumB }, ids_a: idsA.ids.length, ids_all: idsA.all.length, langs: idsA.langs, url_repair: { reset: rU.reset, skipped: rU.skipped },
		}, {
			cut_is_tier_a: engA.every( ( f ) => f && f.tier === 'a' && f.state === 'open' ),
			imported_good_row_tier_b: !! good7 && good7.tier === 'b' && ! idsA.ids.includes( Number( good7.id ) ) && idsA.all.includes( Number( good7.id ) ),
			tier_filter_only_tier_a: idsA.ids.length >= 2 && idsA.ids.every( ( id ) => tierOf[ id ] === 'a' ) && engA.every( ( f ) => idsA.ids.includes( Number( f.id ) ) ),
			counts_match_filter: sumA === idsA.ids.length && ( idsA.langs[ L ] || 0 ) === idsA.ids.length && cnt.open === sumA + sumB,
			plural_not_flagged: ! plF[ 1 ],
			singular_not_flagged: ! plF[ 0 ],
			kept_text_not_flagged: ! urlF,
			kept_text_not_reset: rU.reset === 0 && ( rU.skipped.tp_keeps || 0 ) === 1 && urNow.translated === URLTXT && String( urNow.status ) === '1',
			kept_text_finding_removed: urGone,
		} );
		ev( 'global $wpdb; $wpdb->delete($wpdb->prefix . "trp_gettext_fr_fr", array("original_id" => (int) $in)); $wpdb->delete($wpdb->prefix . "trp_gettext_original_strings", array("id" => (int) $in)); echo wp_json_encode(array("ok" => 1));', pl.oid );

		// 7. Batch records kept in an option before 0.7.0 (up to 200, here 250) move to their table on update.
		const mig = ev( `global $wpdb; $a = $wpdb->prefix . "aitp_audit"; $bt = $wpdb->prefix . "aitp_batches";
			$old = array(); for ($i = 0; $i < 250; $i++) { $old[1600000000000 + $i * 1000] = array("time" => 1600000000 + $i, "user" => 0, "state" => "done", "reset" => 1, "langs" => "fr_FR", "skipped" => array(), "pages" => 0, "mig" => "option"); }
			AITP_Batches::save(1600000000000, array("time" => 1600000000, "state" => "done", "reset" => 7, "mig" => "table"));
			update_option("aitp_repair_batches", $old, false);
			$before = $wpdb->get_results("SELECT id, tier FROM $a", OBJECT_K);
			$wpdb->query("UPDATE $a SET tier = ''");
			update_option("aitp_db_version", "7", false);
			AITP_Schema::maybe_upgrade();
			$after = $wpdb->get_results("SELECT id, tier FROM $a", OBJECT_K);
			$same = 0; foreach ($before as $id => $r) { if (isset($after[$id]) && $after[$id]->tier === $r->tier) $same++; }
			$keep = AITP_Batches::get(1600000000000);
			$out = array("rows" => (int) $wpdb->get_var("SELECT COUNT(*) FROM $bt WHERE id BETWEEN 1600000000000 AND 1600000249000"), "kept" => $keep["mig"], "kept_reset" => $keep["reset"], "version" => get_option("aitp_db_version"), "option_left" => is_array(get_option("aitp_repair_batches")), "tiers_same" => $same, "tiers" => count($before), "created" => $wpdb->get_var("SELECT created_at FROM $bt WHERE id = 1600000001000"), "auto" => (int) $wpdb->get_var("SELECT COUNT(*) FROM $bt WHERE id BETWEEN 1600000000000 AND 1600000249000 AND auto = 1"));
			$wpdb->query("DELETE FROM $bt WHERE id BETWEEN 1600000000000 AND 1600000249000"); delete_option("aitp_repair_batches");
			echo wp_json_encode($out);` );
		record( 'batch3: old batch records move to their table, tiers filled', mig, {
			all_250_moved: mig.rows === 250 && mig.created === '2020-09-13 12:26:41' && mig.auto === 0,
			existing_record_kept: mig.kept === 'table' && mig.kept_reset === 7,
			option_copied_not_deleted: mig.option_left === true && mig.version === '14',
			tiers_filled_the_same: mig.tiers > 0 && mig.tiers_same === mig.tiers,
		} );

		wp( 'eval', 'global $wpdb; foreach (array("audit","repair","batches","protect") as $t) $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_$t"); foreach (array("aitp_audit_state","aitp_audit_settings","aitp_map_state","aitp_queue_settings","aitp_queue_state") as $o) delete_option($o); echo 1;' ); // Other groups translate every language.
	},

	// Multilingual sitemap sync. Needs Yoast SEO (installed here when missing: wordpress-seo 26.5,
	// the last line for WordPress 6.8) and the test double of TranslatePress SEO Pack
	// (mu-plugins/aitp-e2e-seopack.php). The take-over checks need the stand-alone plugin:
	// AMSS_DIR=/path/to/alan-multilingual-sitemap-sync (without it those two steps are recorded as failed).
	async sitemap() {
		const q = ( ...a ) => wp( 'aitp', 'queue', ...a );
		const a = ( ...x ) => json( wp( 'aitp', 'audit', ...x ) );
		const sm = ( ...x ) => json( wp( 'aitp', 'sitemap', ...x ) );
		const b64 = ( v ) => Buffer.from( JSON.stringify( v ) ).toString( 'base64' );
		const ev = ( php, v ) => json( wp( 'eval', `$in = json_decode(base64_decode('${ b64( v === undefined ? null : v ) }'), true); ${ php }` ) );
		const tryWp = ( ...x ) => { try { return { ok: true, out: wp( ...x ) }; } catch ( e ) { return { ok: false, err: String( e.stderr || e.stdout || '' ).slice( -300 ) }; } };
		const SITE = 'http://localhost:8088';
		const get = async ( path ) => { const r = await fetchRetry( SITE + '/' + path, { headers: { 'user-agent': 'aitp-e2e' } } ); return { status: r.status, body: await r.text() }; };
		const urls = ( xml ) => Object.fromEntries( [ ...xml.matchAll( /<url>([\s\S]*?)<\/url>/g ) ].map( ( m ) => [ ( m[ 1 ].match( /<loc>([^<]+)<\/loc>/ ) || [] )[ 1 ], ( m[ 1 ].match( /<lastmod>([^<]+)<\/lastmod>/ ) || [] )[ 1 ] ] ) );
		const changed = ( x, y ) => { const A = urls( x ), B = urls( y ); return Object.keys( A ).filter( ( k ) => A[ k ] !== B[ k ] ); };
		const tables = () => ev( 'global $wpdb; echo wp_json_encode(array("tables" => $wpdb->get_col("SHOW TABLES LIKE \'%amss%\'"), "schema" => (string) get_option("amss_schema", ""), "hooked" => (bool) array_filter(isset($GLOBALS["wp_filter"]["trp_xml_sitemap_output_for_url"]) ? array_merge(...array_values($GLOBALS["wp_filter"]["trp_xml_sitemap_output_for_url"]->callbacks)) : array(), function ($c) { return is_array($c["function"]) && $c["function"][0] instanceof AITP_Sitemap_Bridge; }), "fn" => function_exists("amss_record_verified_changes"), "fn_file" => function_exists("amss_record_verified_changes") ? basename((new ReflectionFunction("amss_record_verified_changes"))->getFileName()) : "", "state" => AITP_Sitemap::state()));' );
		const wipe = () => wp( 'eval', 'global $wpdb; foreach (array("maps","routes","events","events_bak1") as $t) $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}amss_$t"); foreach (array("amss_schema","aitp_sitemap","aitp_sitemap_sources","aitp_sitemap_scan") as $o) delete_option($o); $wpdb->query("DELETE FROM {$wpdb->prefix}aitp_tasks WHERE job = \'sitemap\'"); delete_transient("aitp_sm_err"); delete_transient("aitp_sm_sweep"); echo 1;' );
		const cookie = () => ev( '$u = get_users(array("role" => "administrator", "number" => 1))[0]; $e = time() + 3600; echo wp_json_encode(array("c" => LOGGED_IN_COOKIE . "=" . rawurlencode(wp_generate_auth_cookie($u->ID, $e, "logged_in")) . "; " . AUTH_COOKIE . "=" . rawurlencode(wp_generate_auth_cookie($u->ID, $e, "auth"))));' ).c;
		const tab = async () => { const r = await fetchRetry( SITE + '/wp-admin/options-general.php?page=aitp&tab=sitemap', { headers: { cookie: cookie() } } ); return { status: r.status, html: await r.text() }; };
		const clean = ( html ) => ! /(Fatal error|Warning|Notice|Deprecated)<\/b>:|wp-die-message/.test( html );

		const dc = ( ...x ) => execFileSync( 'docker', [ 'compose', ...x ], { cwd: DIR, encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'pipe' ] } );
		const P = '/var/www/html/wp-content/plugins/alan-multilingual-sitemap-sync';

		// 0. Without Yoast SEO: nothing is created, nothing is hooked, the tab explains.
		tryWp( 'plugin', 'deactivate', 'wordpress-seo' );
		tryWp( 'plugin', 'deactivate', 'alan-multilingual-sitemap-sync' );
		dc( 'exec', '-T', 'wordpress', 'rm', '-rf', P ); // A copy left behind by a run that stopped half-way.
		wp( 'eval', 'update_option("aitp_e2e_seopack", 1); echo 1;' );
		wipe();
		const st0 = sm( 'status' );
		const t0 = tables();
		const tab0 = await tab();
		record( 'sitemap: without Yoast SEO nothing is created or hooked', { state: st0.state, missing: st0.missing, ...t0, tab: tab0.status }, {
			state_missing: st0.state === 'missing' && st0.missing.includes( 'yoast' ),
			no_tables_no_option: t0.tables.length === 0 && t0.schema === '',
			no_hook_no_function: t0.hooked === false && t0.fn === false,
			tab_explains: tab0.status === 200 && tab0.html.includes( 'aitp-sm-off' ) && ! tab0.html.includes( 'value="on"' ) && clean( tab0.html ),
		} );

		// 1. Yoast SEO on, sitemap sync switched off: the reference output.
		if ( ! /wordpress-seo/.test( wp( 'plugin', 'list', '--field=name' ) ) ) {
			wp( 'plugin', 'install', 'wordpress-seo', '--version=26.5' );
		}
		wp( 'eval', 'AITP_Sitemap::save_settings(array("off" => true)); echo 1;' );
		wp( 'plugin', 'activate', 'wordpress-seo' );
		wp( 'rewrite', 'flush' );
		// A record only counts when it is newer than the page's own date: give the pages an old one
		// (Yoast SEO reads the date from its own table once it has indexed a page).
		await get( 'page-sitemap.xml' );
		wp( 'eval', 'global $wpdb; $wpdb->query("UPDATE {$wpdb->posts} SET post_date = \'2026-11-01 00:00:00\', post_date_gmt = \'2026-11-01 00:00:00\', post_modified = \'2026-11-01 00:00:00\', post_modified_gmt = \'2026-11-01 00:00:00\' WHERE post_status = \'publish\'"); $y = $wpdb->prefix . "yoast_indexable"; if ($wpdb->get_var("SHOW TABLES LIKE \'$y\'")) $wpdb->query("UPDATE $y SET object_last_modified = \'2026-11-01 00:00:00\', object_published_at = \'2026-11-01 00:00:00\' WHERE object_last_modified IS NOT NULL"); wp_cache_flush(); echo 1;' );
		const refPage = ( await get( 'page-sitemap.xml' ) ).body;
		const refIndex = ( await get( 'sitemap_index.xml' ) ).body;
		const tOff = tables();
		const nTranslated = Object.keys( urls( refPage ) ).filter( ( u ) => /\/(fr|es|ja|ar|de|pt)\//.test( u ) ).length;

		// 1b. Yoast SEO on but TranslatePress SEO Pack off: switched on, it still creates and hooks nothing.
		wp( 'eval', 'delete_option("aitp_e2e_seopack"); AITP_Sitemap::save_settings(array("off" => false)); echo 1;' );
		const stP = sm( 'status' );
		const tP = tables();
		const tabP = await tab();
		wp( 'eval', 'update_option("aitp_e2e_seopack", 1); AITP_Sitemap::save_settings(array("off" => true)); echo 1;' );
		record( 'sitemap: without SEO Pack nothing is created or hooked', { state: stP.state, missing: stP.missing, ...tP, tab: tabP.status }, {
			state_missing_seo_pack_only: stP.state === 'missing' && stP.missing.length === 1 && stP.missing[ 0 ] === 'seopack',
			no_tables_no_hook: tP.tables.length === 0 && tP.schema === '' && tP.hooked === false,
			tab_names_seo_pack: tabP.status === 200 && tabP.html.includes( 'aitp-sm-off' ) && /<strong>[^<]*SEO Pack/.test( tabP.html ) && clean( tabP.html ),
		} );

		// 2. Switched on on a site that never had the stand-alone plugin: tables are created, observe mode.
		wp( 'eval', 'AITP_Sitemap::save_settings(array("off" => false)); echo 1;' );
		const st1 = sm( 'status' );
		const read = sm( 'read' );
		const st2 = sm( 'status' );
		const obsPage = ( await get( 'page-sitemap.xml' ) ).body;
		const obsIndex = ( await get( 'sitemap_index.xml' ) ).body;
		const t1 = tables();
		const tab1 = await tab();
		record( 'sitemap: fresh site starts in observe mode and leaves the sitemap byte-identical', { off: tOff.state, off_tables: tOff.tables.length, state: st1.state, mode: st1.mode, read: { status: read.status, ok: read.ok, failed: read.failed }, shards: st2.shards, routes: st2.routes, translated_in_xml: nTranslated, fn_file: t1.fn_file }, {
			switched_off_creates_nothing: tOff.state === 'off' && tOff.tables.length === 0 && tOff.hooked === false,
			tables_created_observe: st1.state === 'ready' && st1.mode === 'observe' && t1.tables.length === 3 && t1.schema === '2',
			all_files_read: read.status === 'done' && read.failed === 0 && st2.shards === read.ok && read.ok >= 2,
			translated_addresses_noted: st2.routes.length === 6 && st2.routes.every( ( r ) => Number( r.n ) > 0 ) && st2.routes.reduce( ( n, r ) => n + Number( r.n ), 0 ) >= nTranslated && nTranslated > 0,
			page_sitemap_identical: obsPage === refPage && refPage.includes( '<url>' ),
			index_identical: obsIndex === refIndex,
			old_function_served_by_this_plugin: t1.fn === true && t1.fn_file === 'aitp-sitemap-compat.php',
			tab_observe: tab1.status === 200 && tab1.html.includes( 'aitp-sm-watch' ) && tab1.html.includes( 'value="on"' ) && clean( tab1.html ),
		} );

		// 3. CSV import: preview, record, sync, undo.
		const pg = ev( 'echo wp_json_encode(array_map(function ($s) { $p = get_page_by_path($s); return AITP_Queue::translated_url(get_permalink($p), "fr_FR"); }, $in));', { home: 'okay-home', article: 'okay-article', product: 'okay-product' } );
		const h = ( c ) => c.repeat( 64 );
		const csv = [ 'url,language,effective_at,before_sha256,after_sha256,evidence,verified', `${ pg.home },fr_FR,2026-12-01,${ h( 'a' ) },${ h( 'b' ) },e2e-csv,YES`, `${ pg.product },fr-FR,2026-12-02T08:30:00Z,${ h( 'c' ) },${ h( 'd' ) },e2e-csv,YES` ].join( '\n' ) + '\n';
		ev( 'wp_mkdir_p(WP_CONTENT_DIR . "/e2e-state"); file_put_contents(WP_CONTENT_DIR . "/e2e-state/sm.csv", $in); file_put_contents(WP_CONTENT_DIR . "/e2e-state/sm-bad.csv", str_replace("okay-product", "no-such-page", $in)); echo 1;', csv );
		const F = '/var/www/html/wp-content/e2e-state/';
		const bad = tryWp( 'aitp', 'sitemap', 'import', F + 'sm-bad.csv', '--apply' );
		const prev = sm( 'import', F + 'sm.csv' );
		const afterPrev = sm( 'status' );
		const done = sm( 'import', F + 'sm.csv', '--apply' );
		const again = sm( 'import', F + 'sm.csv', '--apply' );
		const obs2 = ( await get( 'page-sitemap.xml' ) ).body;
		wp( 'aitp', 'sitemap', 'mode', 'sync', '--yes' );
		const syncPage = ( await get( 'page-sitemap.xml' ) ).body;
		const syncIndex = ( await get( 'sitemap_index.xml' ) ).body;
		const diff = changed( refPage, syncPage );
		const U = urls( syncPage );
		const tab2 = await tab();
		wp( 'aitp', 'sitemap', 'undo', done.batch, '--yes' );
		const undoPage = ( await get( 'page-sitemap.xml' ) ).body;
		const undoIndex = ( await get( 'sitemap_index.xml' ) ).body;
		const undoTwice = tryWp( 'aitp', 'sitemap', 'undo', done.batch, '--yes' );
		wp( 'aitp', 'sitemap', 'mode', 'observe' );
		const backIndex = ( await get( 'sitemap_index.xml' ) ).body;
		record( 'sitemap: import, sync and undo change exactly the recorded addresses', { bad: bad.err, prev, done, again: { saved: again.saved, repeat: again.repeat }, diff, dates: [ U[ pg.home ], U[ pg.product ] ] }, {
			bad_file_refused_whole: bad.ok === false && /2|3/.test( bad.err ),
			preview_writes_nothing: prev.preview === true && prev.add === 2 && prev.day_only === 1 && afterPrev.verified === 0,
			recorded: done.saved === 2 && /^[0-9a-f-]{36}$/.test( done.batch ),
			same_file_again_adds_nothing: again.saved === 0 && again.repeat === 2,
			observe_still_identical: obs2 === refPage,
			sync_changes_only_those_two: diff.length === 2 && diff.includes( pg.home ) && diff.includes( pg.product ),
			dates_as_recorded: U[ pg.home ] === '2026-12-01' && U[ pg.product ] === '2026-12-02T08:30:00Z',
			index_dated: syncIndex !== refIndex && changed( refIndex.replace( /sitemap>/g, 'url>' ), syncIndex.replace( /sitemap>/g, 'url>' ) ).every( ( u ) => /page-sitemap/.test( u ) ),
			tab_sync: tab2.html.includes( 'aitp-sm-ok' ) && tab2.html.includes( 'value="off"' ) && clean( tab2.html ),
			undo_restores_the_file: undoPage === refPage,
			// While syncing, the index says when the file last changed, and taking records back changed it again.
			index_tells_the_file_changed_again: changed( refIndex.replace( /sitemap>/g, 'url>' ), undoIndex.replace( /sitemap>/g, 'url>' ) ).every( ( u ) => /page-sitemap/.test( u ) ),
			observe_restores_the_index: backIndex === refIndex,
			second_undo_refused: undoTwice.ok === false,
		} );

		// 3b. The same through the forms of the tab, as a browser sends them (cookie and nonce of one session).
		const session = () => ev( '$u = get_users(array("role" => "administrator", "number" => 1))[0]; $e = time() + 3600; $li = wp_generate_auth_cookie($u->ID, $e, "logged_in"); $_COOKIE[LOGGED_IN_COOKIE] = $li; wp_set_current_user($u->ID); echo wp_json_encode(array("c" => LOGGED_IN_COOKIE . "=" . rawurlencode($li) . "; " . AUTH_COOKIE . "=" . rawurlencode(wp_generate_auth_cookie($u->ID, $e, "auth")), "form" => wp_create_nonce("aitp_sitemap"), "down" => wp_create_nonce("aitp_sitemap_download"), "ajax" => wp_create_nonce("aitp_sitemap_read")));' );
		const send = async ( fields, file ) => {
			const s = session();
			const all = { action: 'aitp_sitemap', _wpnonce: s.form, ...fields };
			const headers = { cookie: s.c };
			let body;
			if ( file ) {
				body = new FormData();
				for ( const [ k, v ] of Object.entries( all ) ) body.append( k, v );
				body.append( 'csv', new Blob( [ file ], { type: 'text/csv' } ), 'records.csv' );
			} else {
				body = new URLSearchParams( all ).toString();
				headers[ 'content-type' ] = 'application/x-www-form-urlencoded';
			}
			return ( await fetchRetry( SITE + '/wp-admin/admin-post.php', { method: 'POST', redirect: 'manual', headers, body } ) ).status;
		};
		const live = () => sm( 'status' );
		const bogus = await fetchRetry( SITE + '/wp-admin/admin-post.php', { method: 'POST', redirect: 'manual', headers: { cookie: session().c, 'content-type': 'application/x-www-form-urlencoded' }, body: 'action=aitp_sitemap&do=on&confirm=1&_wpnonce=0000000000' } );
		const fManual = await send( { do: 'manual', url: pg.article, language: 'fr_FR', effective_at: '2026-12-10T10:00:00Z', evidence: 'e2e-form', verified: 'YES', before_text: 'Ancien texte de la page', after_text: 'Nouveau texte de la page' } );
		const tabPlan = await tab();
		const beforeCommit = live().verified;
		const fCommit = await send( { do: 'commit' } );
		const tabSaved = await tab();
		const fOnBare = await send( { do: 'on' } );
		const modeBare = live().mode;
		const fOn = await send( { do: 'on', confirm: '1' } );
		const formPage = ( await get( 'page-sitemap.xml' ) ).body;
		const hist = ev( 'echo wp_json_encode(array("h" => AITP_Sitemap::store()->history(1)));' ).h;
		const fUndoBare = await send( { do: 'undo', batch: hist[ 0 ].batch } );
		const stillThere = live().verified;
		const fUndo = await send( { do: 'undo', batch: hist[ 0 ].batch, confirm: '1' } );
		const fOff = await send( { do: 'off' } );
		const formBack = ( await get( 'page-sitemap.xml' ) ).body;
		const fCsv = await send( { do: 'preview' }, csv );
		const tabCsv = await tab();
		const fCancel = await send( { do: 'cancel' } );
		const tabNone = await tab();
		const fBadCsv = await send( { do: 'preview' }, 'url,language\n' + pg.home + ',fr_FR\n' );
		const tabBad = await tab();
		const fBadManual = await send( { do: 'manual', url: SITE + '/fr/no-such-page/', language: 'fr_FR', effective_at: '2026-12-10', evidence: 'e2e-bad', verified: 'YES', before_text: 'a', after_text: 'b' } );
		const tabKept = await tab();
		const tabForgot = await tab();
		const sd = session();
		const down = await fetchRetry( SITE + '/wp-admin/admin-post.php?action=aitp_sitemap_download&what=catalog&_wpnonce=' + sd.down, { headers: { cookie: sd.c } } );
		const downText = await down.text();
		const sa = session();
		const ajax = await fetchRetry( SITE + '/wp-admin/admin-ajax.php', { method: 'POST', headers: { cookie: sa.c, 'content-type': 'application/x-www-form-urlencoded' }, body: 'action=aitp_sitemap_read&_wpnonce=' + sa.ajax } ).then( ( r ) => r.json() );
		const anon = await fetchRetry( SITE + '/wp-admin/admin-post.php', { method: 'POST', redirect: 'manual', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: 'action=aitp_sitemap&do=on&confirm=1' } );
		record( 'sitemap: the forms of the tab record, sync and undo the same way', { bogus: bogus.status, anon: anon.status, statuses: [ fManual, fCommit, fOnBare, fOn, fUndoBare, fUndo, fOff, fCsv, fCancel, fBadCsv ], beforeCommit, modeBare, stillThere, diff: changed( refPage, formPage ), history: hist[ 0 ], download: [ down.status, downText.split( '\n' )[ 0 ] ], ajax: ajax.data }, {
			wrong_nonce_and_visitors_refused: bogus.status === 403 && anon.status !== 302 && live().mode === 'observe',
			every_form_redirects_back: [ fManual, fCommit, fOnBare, fOn, fUndoBare, fUndo, fOff, fCsv, fCancel, fBadCsv ].every( ( x ) => x === 302 ),
			preview_first: beforeCommit === 0 && tabPlan.html.includes( 'id="aitp-sm-plan"' ) && clean( tabPlan.html ),
			commit_records_once: hist.length === 1 && Number( hist[ 0 ].n ) === 1 && tabSaved.html.includes( 'notice-success' ) && ! tabSaved.html.includes( 'id="aitp-sm-plan"' ),
			sync_needs_the_tick: modeBare === 'observe',
			sync_dates_only_that_page: changed( refPage, formPage ).length === 1 && changed( refPage, formPage )[ 0 ] === pg.article && urls( formPage )[ pg.article ] === '2026-12-10T10:00:00Z',
			undo_needs_the_tick: stillThere === 1,
			undo_and_off_restore_bytes: formBack === refPage && live().verified === 0 && live().mode === 'observe',
			csv_upload_previews_and_cancels: tabCsv.html.includes( 'id="aitp-sm-plan"' ) && ! tabNone.html.includes( 'id="aitp-sm-plan"' ) && live().verified === 0,
			bad_csv_explained: tabBad.html.includes( 'notice-error' ) && ! tabBad.html.includes( 'id="aitp-sm-plan"' ) && clean( tabBad.html ),
			refused_entry_keeps_what_was_typed: fBadManual === 302 && tabKept.html.includes( 'notice-error' ) && tabKept.html.includes( 'id="aitp-sm-manual" open' ) && tabKept.html.includes( 'value="' + SITE + '/fr/no-such-page/"' ) && tabKept.html.includes( 'value="e2e-bad"' ) && ! tabForgot.html.includes( 'id="aitp-sm-manual" open' ) && live().verified === 0,
			catalog_downloads: down.status === 200 && /^\uFEFF?url,language/.test( downText ) && downText.includes( pg.article ),
			read_step_answers: ajax.success === true && ajax.data.stop === true,
		} );

		// 4. A repair by hand: after its pages were visited again, the page whose own text was repaired is recorded.
		await reset();
		wp( 'eval', 'global $wpdb; foreach (array("queue","audit","repair","batches") as $t) $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_$t"); foreach (array("aitp_queue_settings","aitp_queue_state","aitp_queue_lock","aitp_audit_state","aitp_audit_lock","aitp_repair_batches","aitp_audit_settings") as $o) delete_option($o); echo 1;' ); // Every language: another group may have left only one.
		q( 'sync' );
		q( 'start' );
		json( q( 'run', '--ignore-rate', '--minutes=8' ) );
		// English left as the translation, in three rows of the article's own content (French).
		const planted = ev( `global $wpdb; $p = get_page_by_path("okay-article"); $d = $wpdb->prefix . "trp_dictionary_en_us_fr_fr"; $m = $wpdb->prefix . "trp_original_meta";
			$ids = $wpdb->get_col($wpdb->prepare("SELECT d.id FROM $d d JOIN $m m ON m.original_id = d.original_id AND m.meta_key = 'post_parent_id' AND m.meta_value = %s WHERE d.status = 1 AND CHAR_LENGTH(d.original) > 60 AND d.original NOT LIKE '%%<%%' GROUP BY d.id HAVING (SELECT COUNT(*) FROM $m x WHERE x.original_id = MIN(d.original_id) AND x.meta_key = 'post_parent_id') = 1 ORDER BY d.id LIMIT 3", (string) $p->ID));
			foreach ($ids as $id) $wpdb->query($wpdb->prepare("UPDATE $d SET translated = original WHERE id = %d", $id));
			echo wp_json_encode(array("ids" => array_map("intval", $ids)));` );
		// The page map knows the article too (a site where the pages were mapped before the repair, as the
		// instructions say): the article still counts as the page whose own content was repaired.
		const articleSrc = ev( 'echo wp_json_encode(array("u" => get_permalink(get_page_by_path("okay-article"))));' ).u;
		wp( 'aitp', 'map', 'start', `--urls=${ articleSrc }`, '--languages=fr_FR' );
		const mapped = json( wp( 'aitp', 'map', 'run', '--ignore-rate', '--minutes=2' ) );
		const inMap = ev( 'global $wpdb; echo wp_json_encode(array("n" => (int) $wpdb->get_var("SELECT COUNT(DISTINCT row_id) FROM {$wpdb->prefix}aitp_pagestr WHERE lang = \'fr_FR\' AND row_id IN (" . implode(",", array_map("intval", $in)) . ")")));', planted.ids ).n;
		a( 'scan', '--minutes=3' );
		const rep = a( 'repair', '--lang=fr_FR', '--severity=error', '--yes' );
		const early = ev( 'echo wp_json_encode(array("n" => AITP_Sitemap_Feed::sweep(), "tag" => isset(AITP_Batches::get((int) $in)["sitemap"])));', rep.batch );
		json( q( 'run', '--ignore-rate', '--minutes=5' ) );
		const swept = ev( 'echo wp_json_encode(array("n" => AITP_Sitemap_Feed::sweep(), "sm" => AITP_Batches::get((int) $in)["sitemap"]));', rep.batch );
		const ev4 = ev( 'global $wpdb; echo wp_json_encode(array("rows" => $wpdb->get_results($wpdb->prepare("SELECT url, lang, evidence, day_only, revoked, batch FROM {$wpdb->prefix}amss_events WHERE evidence = %s", "aitp-batch-" . $in), ARRAY_A)));', rep.batch ).rows;
		const obs4 = ( await get( 'page-sitemap.xml' ) ).body;
		wp( 'aitp', 'sitemap', 'mode', 'sync', '--yes' );
		const sync4 = ( await get( 'page-sitemap.xml' ) ).body;
		const diff4 = changed( refPage, sync4 );
		const twice = sm( 'feed', String( rep.batch ) );
		const hooked = ev( 'AITP_Audit::tag_batch((int) $in, array("sitemap" => null)); $i = AITP_Batches::get((int) $in); unset($i["sitemap"]); AITP_Batches::save((int) $in, $i); do_action("aitp_repair_checked", (int) $in, "ok"); echo wp_json_encode(AITP_Batches::get((int) $in)["sitemap"]);', rep.batch );
		const cell = ( await fetchRetry( SITE + '/wp-admin/options-general.php?page=aitp&tab=audit', { headers: { cookie: cookie() } } ).then( ( r ) => r.text() ) );
		record( 'sitemap: a repaired page is recorded by itself once its new translation is checked', { planted: planted.ids, mapped: inMap, repair: { batch: rep.batch, reset: rep.reset, pages: rep.pages }, early, swept, events: ev4, diff4, twice: { state: twice.state, saved: twice.saved, repeat: twice.repeat } }, {
			three_rows_planted_and_reset: planted.ids.length === 3 && rep.reset === 3,
			page_map_knows_them_too: inMap === 3,
			not_before_pages_are_visited: early.n === 0 && early.tag === false,
			recorded_after_visit: swept.n === 1 && swept.sm.state === 'recorded' && swept.sm.saved === 1 && swept.sm.failed === 0,
			one_record_for_the_article: ev4.length === 1 && ev4[ 0 ].url === pg.article && ev4[ 0 ].lang === 'fr-fr' && ev4[ 0 ].day_only === '0' && ev4[ 0 ].revoked === '0',
			observe_unchanged: obs4 === refPage,
			sync_dates_only_the_article: diff4.length === 1 && diff4[ 0 ] === pg.article,
			checking_again_adds_nothing: twice.state === 'recorded' && twice.saved === 0 && twice.repeat === 1,
			auto_repair_hook_wired: hooked && hooked.state === 'recorded' && hooked.repeat === 1,
			audit_tab_shows_it: cell.includes( 'id="aitp-repairs"' ) && /<th>[^<]*<\/th><th><\/th><\/tr>/.test( cell ) && clean( cell ),
		} );

		// 5. Rolling the repair back takes its record back; the sitemap is as before.
		const rb = a( 'rollback', String( rep.batch ) );
		const after5 = ev( 'global $wpdb; echo wp_json_encode(array("sm" => AITP_Batches::get((int) $in)["sitemap"], "live" => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}amss_events WHERE evidence = %s AND revoked = 0", "aitp-batch-" . $in))));', rep.batch );
		const back5 = ( await get( 'page-sitemap.xml' ) ).body;
		record( 'sitemap: rolling a repair back takes its records back', { rollback: { restored: rb.restored }, sitemap: after5.sm.state, undone: after5.sm.undone, live: after5.live }, {
			rolled_back: rb.restored === 3,
			records_taken_back: after5.sm.state === 'undone' && after5.sm.undone === 1 && after5.live === 0,
			sitemap_as_before: back5 === refPage,
		} );

		// 6. A page that is not in the sitemap: listed with the reason, nothing recorded.
		const miss = ev( `global $wpdb; $wpdb->query("DELETE FROM {$wpdb->prefix}amss_routes WHERE url LIKE '%/fr/okay-article/'"); $wpdb->query("UPDATE {$wpdb->prefix}amss_maps SET catalog = '' WHERE map_id <> 'control'");
			$i = AITP_Batches::get((int) $in); unset($i["sitemap"], $i["rolled_back"]); AITP_Batches::save((int) $in, $i);
			$d = $wpdb->prefix . "trp_dictionary_en_us_fr_fr"; $wpdb->query("UPDATE $d d JOIN {$wpdb->prefix}aitp_repair r ON r.row_id = d.id AND r.batch = " . (int) $in . " SET d.translated = CONCAT('Texte corrigé et vérifié à la main pour le test numéro ', d.id, ' du plan de site')");
			$r = AITP_Sitemap_Feed::feed((int) $in); echo wp_json_encode(array("r" => $r, "pending" => array_values(AITP_Sitemap_Feed::pending())));`, rep.batch );
		const tab6 = await tab();
		sm( 'read' );
		const retry = ev( 'echo wp_json_encode(AITP_Sitemap_Feed::retry());' );
		record( 'sitemap: a page that is not in the sitemap is listed with the reason and can be retried', { feed: { state: miss.r.state, failed: miss.r.failed }, pending: miss.pending.map( ( p ) => [ p.url, p.reason ] ), retry }, {
			nothing_recorded: miss.r.state === 'failed' && miss.r.saved === 0 && miss.r.failed === 1,
			listed_with_reason: miss.pending.length === 1 && miss.pending[ 0 ].url === pg.article && miss.pending[ 0 ].reason === 'no_route',
			tab_lists_it: tab6.html.includes( 'id="aitp-sm-pending"' ) && clean( tab6.html ),
			retry_after_reading_again: retry.saved === 1 && retry.left === 0,
		} );
		wp( 'aitp', 'sitemap', 'mode', 'observe' );

		// 7. The stand-alone plugin: never both at once; its data is taken over as it is.
		const AMSS = process.env.AMSS_DIR || ''; // The stand-alone plugin is not in this repository.
		let have = false;
		try { have = readFileSync( AMSS + '/alan-multilingual-sitemap-sync.php', 'utf8' ).includes( 'Plugin Name' ); } catch ( e ) {}
		if ( ! have ) {
			record( 'sitemap: take-over from the stand-alone plugin (SKIPPED: set AMSS_DIR)', { dir: AMSS }, { stand_alone_plugin_available: false } );
		} else {
			dc( 'exec', '-T', 'wordpress', 'rm', '-rf', P );
			dc( 'cp', AMSS, 'wordpress:' + P ); // A copy inside the test container; the source folder is only read.
			dc( 'exec', '-T', 'wordpress', 'chown', '-R', 'www-data:www-data', P );
			dc( 'exec', '-T', 'wordpress', 'chmod', '-R', 'u+rwX,go+rX', P );
			// 7a. The stand-alone plugin alone creates the tables and records. This plugin's sync is switched off in
			// the same step that removes its data: it would create the tables again on the next request.
			wp( 'eval', 'global $wpdb; foreach (array("maps","routes","events","events_bak1") as $t) $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}amss_$t"); foreach (array("amss_schema","aitp_sitemap_sources","aitp_sitemap_scan") as $o) delete_option($o); update_option("aitp_sitemap", array("off" => true), false); echo 1;' );
			wp( 'plugin', 'activate', 'alan-multilingual-sitemap-sync' );
			await get( 'page-sitemap.xml' );
			await get( 'post-sitemap.xml' );
			const recS = ev( '$r = amss_record_verified_changes($in); echo wp_json_encode(is_wp_error($r) ? array("error" => $r->get_error_message()) : $r);', [ { url: pg.home, language: 'fr_FR', effective_at: '2026-12-05', evidence: 'amss-e2e', verified: 'YES', before_text: 'Ancien texte de la page', after_text: 'Nouveau texte de la page' } ] );
			wp( 'eval', '(new Alan\\MLSync\\Store())->mode(true); echo 1;' );
			const sPage = ( await get( 'page-sitemap.xml' ) ).body;
			const sIndex = ( await get( 'sitemap_index.xml' ) ).body;
			// 7b. Both active: this plugin stays out.
			wp( 'eval', 'AITP_Sitemap::save_settings(array("off" => false)); echo 1;' );
			const both = ev( 'global $wp_filter; $cb = array(); foreach (array("wpseo_sitemap_urlset", "trp_xml_sitemap_output_for_url", "wpseo_sitemap_index_links") as $h) { foreach (isset($wp_filter[$h]) ? $wp_filter[$h]->callbacks : array() as $pr) foreach ($pr as $c) { $f = $c["function"]; $cb[] = is_array($f) && is_object($f[0]) ? get_class($f[0]) : "other"; } } echo wp_json_encode(array("state" => AITP_Sitemap::state(), "classes" => array_values(array_unique($cb)), "fn_file" => basename((new ReflectionFunction("amss_record_verified_changes"))->getFileName()), "r" => is_wp_error($r = aitp_sitemap_record(array())) ? $r->get_error_code() : "ok"));' );
			const bPage = ( await get( 'page-sitemap.xml' ) ).body;
			const tabB = await tab();
			const refused = { status: await send( { do: 'off' } ) };
			const tabRefused = await tab();
			const stillSync = ev( 'echo wp_json_encode(array("sync" => (new Alan\\MLSync\\Store())->active()));' ).sync;
			record( 'sitemap: with the stand-alone plugin active this plugin stays out', { recorded: recS, both, post: refused.status, still_sync: stillSync }, {
				stand_alone_recorded: recS.saved === 1,
				state_standalone: both.state === 'standalone' && both.r === 'aitp_sitemap_inactive',
				only_its_hooks: both.classes.includes( 'Alan\\MLSync\\Bridge' ) && ! both.classes.includes( 'AITP_Sitemap_Bridge' ),
				function_is_its_own: both.fn_file === 'alan-multilingual-sitemap-sync.php',
				sitemap_same_as_alone: bPage === sPage && changed( refPage, sPage ).length === 1,
				tab_read_only: tabB.status === 200 && tabB.html.includes( 'notice-warning' ) && ! tabB.html.includes( 'value="off"' ) && ! tabB.html.includes( 'value="undo"' ) && clean( tabB.html ),
				form_refused_with_a_reason: refused.status === 302 && stillSync === true && tabRefused.html.includes( 'notice-error' ),
			} );
			// 7c. Stand-alone plugin off: this plugin takes over, in the same mode, same bytes.
			wp( 'plugin', 'deactivate', 'alan-multilingual-sitemap-sync' );
			const st7 = sm( 'status' );
			const tPage = ( await get( 'page-sitemap.xml' ) ).body;
			const tIndex = ( await get( 'sitemap_index.xml' ) ).body;
			const t7 = tables();
			const set7 = ev( 'echo wp_json_encode(AITP_Sitemap::settings());' );
			const tabT = await tab();
			const amss7 = tryWp( 'amss', 'status' ); // The old command, while the stand-alone plugin's files are still there.
			const act = tryWp( 'plugin', 'activate', 'alan-multilingual-sitemap-sync' ); // Its files are still there: turning it on again must not fail.
			const t7b = tables();
			wp( 'plugin', 'deactivate', 'alan-multilingual-sitemap-sync' );
			dc( 'exec', '-T', 'wordpress', 'rm', '-rf', P );
			const t7c = tables();
			const oldUrl = await fetchRetry( SITE + '/wp-admin/tools.php?page=alan-ml-sync', { redirect: 'manual', headers: { cookie: cookie() } } );
			record( 'sitemap: the stand-alone plugin\'s data is taken over as it is', { status: { state: st7.state, mode: st7.mode, verified: st7.verified }, origin: set7.origin, fn_while_files_there: t7.fn, old_command: amss7.ok ? 'ok' : amss7.err, reactivate: act.ok, fn_after_delete: t7c.fn_file, old_url: [ oldUrl.status, oldUrl.headers.get( 'location' ) ] }, {
				ready_in_the_same_mode: st7.state === 'ready' && st7.mode === 'sync' && st7.verified === 1,
				same_bytes_as_before: tPage === sPage && tIndex === sIndex,
				take_over_noted: set7.origin === 'standalone' && set7.taken > 0 && tabT.html.includes( 'notice-success' ) && clean( tabT.html ),
				old_function_left_alone_while_files_exist: t7.fn === false,
				old_command_works_while_files_exist: amss7.ok === true,
				stand_alone_can_be_turned_on_again: act.ok === true && t7b.state === 'standalone',
				old_function_served_after_delete: t7c.fn === true && t7c.fn_file === 'aitp-sitemap-compat.php',
				old_address_leads_to_the_tab: oldUrl.status === 302 && /page=aitp&tab=sitemap/.test( oldUrl.headers.get( 'location' ) || '' ),
			} );
		}

		// 8. Tables of the stand-alone plugin 1.0: nothing happens until "Back up and upgrade".
		const up = ev( `global $wpdb; AITP_Sitemap::set_mode(false); $e = $wpdb->prefix . "amss_events"; $n = (int) $wpdb->get_var("SELECT COUNT(*) FROM $e");
			$wpdb->query("ALTER TABLE $e DROP COLUMN day_only"); update_option("amss_schema", "1", false); AITP_Sitemap::save_settings(array());
			$s1 = AITP_Sitemap::state(); $r1 = aitp_sitemap_record(array()); $e1 = AITP_Sitemap::ensure(); $col1 = count($wpdb->get_results("SHOW COLUMNS FROM $e LIKE 'day\\\\_only'"));
			$u = AITP_Sitemap::upgrade();
			echo wp_json_encode(array("n" => $n, "before" => $s1, "refused" => is_wp_error($r1), "ensure" => $e1, "col_before" => $col1, "up" => $u === true, "after" => AITP_Sitemap::state(), "schema" => get_option("amss_schema"),
				"col_after" => count($wpdb->get_results("SHOW COLUMNS FROM $e LIKE 'day\\\\_only'")), "copy" => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$e}_bak1"), "kept" => (int) $wpdb->get_var("SELECT COUNT(*) FROM $e")));` );
		const tab8 = await tab();
		record( 'sitemap: older tables are upgraded only on request, after a copy', up, {
			waits: up.before === 'upgrade' && up.refused === true && up.ensure === 'upgrade' && up.col_before === 0,
			upgraded_with_copy: up.up === true && up.after === 'ready' && up.schema === '2' && up.col_after === 1 && up.copy === up.n && up.kept === up.n && up.n > 0,
			tab_ok: tab8.status === 200 && clean( tab8.html ),
		} );

		// 9. Cost of the bridge on a large file: 1,000 addresses × 6 languages in one sitemap file.
		const perf = ev( `$settings = get_option("trp_settings"); $n = 1000; $one = ""; $langs = array("fr" => "fr-FR", "es" => "es-MX", "ja" => "ja", "ar" => "ar", "de" => "de-DE", "pt" => "pt-BR");
			$frag = function ($i) use ($langs) { $alt = '<xhtml:link rel="alternate" hreflang="en-US" href="http://localhost:8088/p' . $i . '/"/>'; foreach ($langs as $s => $h) $alt .= '<xhtml:link rel="alternate" hreflang="' . $h . '" href="http://localhost:8088/' . $s . '/p' . $i . '/"/>';
				$x = '<url><loc>http://localhost:8088/p' . $i . '/</loc><lastmod>2026-11-01T00:00:00+00:00</lastmod>' . $alt . '</url>'; foreach ($langs as $s => $h) $x .= '<url><loc>http://localhost:8088/' . $s . '/p' . $i . '/</loc><lastmod>2026-11-01T00:00:00+00:00</lastmod>' . $alt . '</url>'; return $x; };
			$events = array(); $m0 = memory_get_peak_usage(); $t0 = microtime(true); $routes = array();
			for ($i = 0; $i < $n; $i++) { list($xml, $r) = AITP_Sitemap_Logic::fragment($frag($i), $settings, $events, time()); $routes += $r; }
			$t1 = microtime(true); AITP_Sitemap::store()->observe("http://localhost:8088/perf-sitemap.xml", $routes); $t2 = microtime(true);
			AITP_Sitemap::store()->observe("http://localhost:8088/perf-sitemap.xml", $routes); $t3 = microtime(true);
			global $wpdb; $id = hash("sha256", "http://localhost:8088/perf-sitemap.xml"); $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}amss_routes WHERE map_id = %s", $id)); $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}amss_maps WHERE map_id = %s", $id));
			echo wp_json_encode(array("routes" => count($routes), "parse_ms" => round(($t1 - $t0) * 1000), "first_store_ms" => round(($t2 - $t1) * 1000), "repeat_store_ms" => round(($t3 - $t2) * 1000), "mem_mb" => round((memory_get_peak_usage() - $m0) / 1048576, 1)));` );
		record( 'sitemap: cost on a file of 1,000 addresses × 6 languages', perf, {
			all_noted: perf.routes === 6000,
			every_request_within_150_ms: perf.parse_ms + perf.repeat_store_ms <= 150,
			memory_within_16_mb: perf.mem_mb <= 16,
		} );

		// Leave the site as the other scenarios expect it: no Yoast SEO, no sitemap data.
		tryWp( 'plugin', 'deactivate', 'wordpress-seo' ); // First: with Yoast SEO on, the next request would create the tables again.
		wipe();
		wp( 'eval', 'global $wpdb; delete_option("aitp_e2e_seopack"); foreach (array("queue","audit","repair","batches") as $t) $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_$t"); foreach (array("aitp_queue_state","aitp_queue_lock","aitp_audit_state","aitp_audit_settings") as $o) delete_option($o); echo 1;' );
	},

	// 0.7.0 home page: a new site goes through the three steps, starts using this plugin over an
	// old engine plugin, switches back, and pauses automatic translation while deactivated (B15).
	// The old engine is a stand-in (dev/e2e/demo-old-engine): page code plus dir="rtl" for Arabic.
	async home() {
		const b64 = ( v ) => Buffer.from( JSON.stringify( v ) ).toString( 'base64' );
		const ev = ( php, v ) => json( wp( 'eval', `$in = json_decode(base64_decode('${ b64( v === undefined ? null : v ) }'), true); ${ php }` ) );
		const tryWp = ( ...x ) => { try { return wp( ...x ); } catch ( e ) { return ''; } };
		const SITE = 'http://localhost:8088';
		const ADMIN = SITE + '/wp-admin/';
		const cookie = ev( '$u = get_users(array("role" => "administrator", "number" => 1))[0]; $e = time() + 3600; echo wp_json_encode(array("c" => LOGGED_IN_COOKIE . "=" . rawurlencode(wp_generate_auth_cookie($u->ID, $e, "logged_in")) . "; " . AUTH_COOKIE . "=" . rawurlencode(wp_generate_auth_cookie($u->ID, $e, "auth"))));' ).c;
		const clean = ( html ) => ! /(Fatal error|Warning|Notice|Deprecated)<\/b>:|wp-die-message/.test( html );
		const page = async ( q = '' ) => { const r = await fetchRetry( ADMIN + 'options-general.php?page=aitp' + q, { headers: { cookie } } ); return { status: r.status, html: await r.text() }; };
		const ajax = async ( nonce, fields ) => ( await fetchRetry( ADMIN + 'admin-ajax.php', { method: 'POST', headers: { cookie }, body: new URLSearchParams( { action: 'aitp_home', _ajax_nonce: nonce, ...fields } ) } ) ).json();
		const post = async ( nonce, fields ) => ( await fetchRetry( ADMIN + 'admin-post.php', { method: 'POST', redirect: 'manual', headers: { cookie, referer: ADMIN + 'options-general.php?page=aitp' }, body: new URLSearchParams( { action: 'aitp_home', _wpnonce: nonce, ...fields } ) } ) ).status;
		const ajaxNonce = ( html ) => ( html.match( /window\.aitpHome = \{[^;]*"nonce":"([a-z0-9]+)"/ ) || [] )[ 1 ] || '';
		const formNonce = ( html ) => ( html.match( /name="_wpnonce" value="([a-z0-9]+)"/ ) || [] )[ 1 ] || '';
		const unesc = ( t ) => t.replace( /&quot;/g, '"' ).replace( /&#0?39;/g, "'" ).replace( /&lt;/g, '<' ).replace( /&gt;/g, '>' ).replace( /&amp;/g, '&' );
		// The page carries its styles and scripts itself: they name the same classes, so they go first.
		const plain = ( html ) => html.replace( /<(style|script)\b[\s\S]*?<\/\1>/g, ' ' );
		const visible = ( page ) => { const html = plain( page ); const i = html.indexOf( 'aitp-home' ); const m = html.slice( i, html.indexOf( 'aitp-home-footer', i ) + 2000 ); return unesc( m.replace( /<script[\s\S]*?<\/script>/g, ' ' ).replace( /<[^>]+>/g, ' ' ) ).replace( /\s+/g, ' ' ); };
		const jargon = ( text ) => ev( 'echo wp_json_encode(array("found" => AITP_Home_Logic::jargon($in)));', text ).found;
		const tp = () => ev( '$m = get_option("trp_machine_translation_settings"); echo wp_json_encode(array("engine" => $m["translation-engine"], "mt" => $m["machine-translation"], "onboarding" => get_option("aitp_onboarding"), "switched" => (bool) get_option("aitp_switched"), "backups" => count(AITP_Switch::backups()), "paused" => (bool) get_option("aitp_mt_paused")));' );
		const setEngine = ( engine ) => ev( '$m = get_option("trp_machine_translation_settings"); $m["translation-engine"] = $in; $m["machine-translation"] = "yes"; AITP_Admin_Home::write_tp_settings($m); echo "{}";', engine );
		const htmlDir = async ( path ) => { const r = await fetchRetry( SITE + path, { headers: { 'user-agent': 'aitp-e2e' } } ); return ( ( await r.text() ).match( /<html[^>]*>/ ) || [ '' ] )[ 0 ]; };

		await reset();
		// A site on another engine plugin that has never seen the home page.
		ev( 'foreach (array("demo-old-engine.php", "engine.php") as $f) { wp_mkdir_p(WP_PLUGIN_DIR . "/demo-old-engine"); copy(WP_PLUGIN_DIR . "/ai-translator-for-translatepress/dev/e2e/demo-old-engine/" . $f, WP_PLUGIN_DIR . "/demo-old-engine/" . $f); } echo "{}";' );
		wp( 'plugin', 'activate', 'demo-old-engine' );
		setEngine( 'demo_old' );
		ev( 'foreach (array("aitp_fixall", "aitp_onboarding", "aitp_switched", "aitp_switch_backup", "aitp_selfcheck", "aitp_home_test", "aitp_mt_paused") as $o) delete_option($o); $s = get_option("aitp_settings"); $s["rtl_fallback"] = 0; update_option("aitp_settings", $s); echo "{}";' );

		// 1. Step 1 is the one to do; nothing on the page is a technical word or a language code.
		const p1 = await page();
		const t1 = visible( p1.html );
		const j1 = jargon( t1 );
		record( 'home: a new site starts at step 1, in plain words', { status: p1.status, jargon: j1 }, {
			page_ok: p1.status === 200 && clean( p1.html ),
			step1_current: /id="aitp-step-1"/.test( p1.html ) && /aitp-step is-current" id="aitp-step-1"/.test( p1.html ),
			step2_locked: /aitp-step is-locked" id="aitp-step-2"/.test( p1.html ),
			plain_words: j1.length === 0,
		} );

		// 2. Save and test: one request per language.
		const n1 = ajaxNonce( p1.html );
		const saved = await ajax( n1, { do: 'save', service: 'gemini', key: '' } );
		const langs = saved.success ? saved.data.languages : [];
		const tests = [];
		for ( let i = 0; i < langs.length; i++ ) tests.push( await ajax( n1, { do: 'test', lang: langs[ i ].code, first: i === 0 ? '1' : '' } ) );
		const p2 = await page();
		record( 'home: save and test, every language', { languages: langs.map( ( l ) => l.name ), ok: tests.filter( ( r ) => r.success && r.data.ok ).length }, {
			saved: saved.success === true && langs.length === LANGS.length,
			names_not_codes: langs.every( ( l ) => l.name && ! /^[a-z]{2,3}(_[A-Z]{2})?$/.test( l.name ) ),
			all_translated: tests.length === LANGS.length && tests.every( ( r ) => r.success && r.data.ok ),
			step1_done: /aitp-step is-done" id="aitp-step-1"/.test( p2.html ),
			step2_current: /aitp-step is-current" id="aitp-step-2"/.test( p2.html ),
		} );

		// 3. Pre-launch check, one request per item: the old plugin's page code and its dir="rtl"
		//    are found, and what deactivating it would change.
		const items = JSON.parse( unesc( ( p2.html.match( /data-items="([^"]*)"/ ) || [ '', '[]' ] )[ 1 ] ) );
		const n2 = ajaxNonce( p2.html );
		const checks = {};
		const t0 = Date.now();
		for ( let i = 0; i < items.length; i++ ) {
			const r = await ajax( n2, { do: 'check', item: items[ i ].id, first: i === 0 ? '1' : '' } );
			checks[ items[ i ].id ] = r.success ? { level: r.data.level, text: visible( 'aitp-home' + r.data.html + 'aitp-home-footer' ).slice( 0, 160 ) } : { level: 'error' };
		}
		const checkMs = Date.now() - t0;
		record( 'home: pre-launch check finds what the old plugin still does', { ms: checkMs, levels: Object.fromEntries( Object.entries( checks ).map( ( [ k, v ] ) => [ k, v.level ] ) ), old: checks.old_engine, rtl: checks.rtl }, {
			every_item: items.length >= 8 && Object.values( checks ).every( ( c ) => c.level !== 'error' ),
			no_red: ! Object.values( checks ).some( ( c ) => c.level === 'red' ),
			old_plugin_listed: checks.old_engine && checks.old_engine.level === 'warn' && /Demo Old Translator/.test( checks.old_engine.text ),
			rtl_after_deactivation: checks.rtl && checks.rtl.level === 'warn' && /Demo Old Translator/.test( checks.rtl.text ),
			within_60_s: checkMs <= 60000,
			plain_words: jargon( Object.values( checks ).map( ( c ) => c.text ).join( ' ' ) ).length === 0,
		} );

		// 3b. The monthly limit can be set before the switch: the site still uses its old service.
		const goto = async ( html, fields ) => ( await fetchRetry( ADMIN + 'admin-post.php', { method: 'POST', redirect: 'manual', headers: { cookie, referer: ADMIN + 'options-general.php?page=aitp' }, body: new URLSearchParams( { action: 'aitp_home', _wpnonce: formNonce( html ), ...fields } ) } ) ).headers.get( 'location' ) || '';
		const capNow = () => ev( 'AITP_Settings::flush(); echo wp_json_encode(array("cap" => (string) AITP_Settings::get()["month_cap"]));' ).cap;
		const inStep = ( html, n ) => { const h = plain( html ); const i = h.indexOf( `id="aitp-step-${ n }"` ); const j = h.indexOf( '<li class="aitp-step ', i ); return i < 0 ? '' : h.slice( i, j < 0 ? h.indexOf( 'aitp-home-footer', i ) : j ); };
		const boxes = ( html ) => ( plain( html ).match( /id="aitp-cap"/g ) || [] ).length;
		const capKeep = capNow();
		await goto( p2.html, { do: 'cap', month_cap: '' } );
		const c0 = await page();
		await goto( c0.html, { do: 'cap', month_cap: '20' } );
		const c1 = await page();
		const v1 = capNow();
		const bad = await goto( c1.html, { do: 'cap', month_cap: 'abc' } );
		const c2 = await page( '&edit=cap' );
		const v2 = capNow();
		await goto( c2.html, { do: 'cap', month_cap: '' } );
		const v3 = capNow();
		record( 'home: the monthly limit can be set in step 2, before the switch', { v1, v2, v3, engine: tp().engine }, {
			offered_once_in_step2: boxes( c0.html ) === 1 && inStep( c0.html, 2 ).includes( '没设每月上限（去设）' ) && inStep( c0.html, 2 ).includes( '想控制花费，可以先设每月上限。' ) && ! /id="aitp-cap" open/.test( c0.html ),
			not_in_the_other_steps: ! inStep( c0.html, 1 ).includes( 'aitp-cap' ) && ! inStep( c0.html, 3 ).includes( 'aitp-cap' ),
			saved_and_shown: v1 === '20' && c1.html.includes( '已保存：每月最多花 20 美元。' ) && inStep( c1.html, 2 ).includes( '上限：每月 20 美元（改）' ) && ! inStep( c1.html, 2 ).includes( '想控制花费' ),
			nonsense_refused_and_form_open: v2 === '20' && /edit=cap/.test( bad ) && /id="aitp-cap-error" role="alert">每月上限要填美元数字/.test( inStep( c2.html, 2 ) ) && /aria-invalid="true"/.test( inStep( c2.html, 2 ) ) && /name="month_cap" value="abc"/.test( inStep( c2.html, 2 ) ) && inStep( c2.html, 2 ).includes( '上限：每月 20 美元（改）' ) && /id="aitp-cap" open/.test( inStep( c2.html, 2 ) ),
			error_said_once: ( c2.html.match( /每月上限要填美元数字/g ) || [] ).length === 1,
			empty_removes_it: v3 === '',
			nothing_else_changed: tp().engine === 'demo_old' && /aitp-step is-current" id="aitp-step-2"/.test( c2.html ),
			plain_words: jargon( visible( c0.html ) + ' ' + visible( c2.html ) ).length === 0,
		} );

		// 3c. A limit typed in but not saved comes along with "Start using it": nonsense stops the start.
		const l5 = await goto( p2.html, { do: 'start', month_cap: 'abc' } );
		const c5 = await page( '&edit=cap' );
		record( 'home: a limit that is not a number stops "Start using it"', { engine: tp().engine, cap: capNow() }, {
			not_started: tp().engine === 'demo_old' && /edit=cap/.test( l5 ) && capNow() === '',
			said_at_the_field: /id="aitp-cap-error" role="alert">每月上限要填美元数字/.test( inStep( c5.html, 2 ) ) && /name="month_cap" value="abc"[^>]* data-saved=""/.test( inStep( c5.html, 2 ) ),
		} );

		// 4. Start using it: snapshot, then the switch. The limit that came along is saved first.
		const st = await post( formNonce( p2.html ), { do: 'start', month_cap: '15' } );
		const s4 = tp();
		const p4 = await page();
		const cap4 = capNow();
		ev( '$s = get_option("aitp_settings"); $s["month_cap"] = ""; update_option("aitp_settings", $s); echo "{}";' );
		record( 'home: start using it', { http: st, ...s4 }, {
			redirected: st === 302,
			switched: s4.engine === 'aitp' && s4.mt === 'yes',
			limit_came_along: cap4 === '15',
			snapshot_kept: s4.backups === 1,
			step3_shown: s4.onboarding === 'done' && /id="aitp-step-3"/.test( p4.html ) && /value="onboarding_done"/.test( p4.html ),
			switch_back_offered: /value="switch_back"/.test( p4.html ) && /data-confirm="[^"]*Demo Old Translator/.test( p4.html ),
			plain_words: jargon( visible( p4.html ) ).length === 0,
		} );

		// 4b. Step 3 offers to translate the whole site, so the limit is there too; once it is
		//     reached, the banner's button leads to a form that is on the page.
		const usageKeep = ev( '$u = array("usage" => get_option("aitp_usage", array())); $s = get_option("aitp_settings"); $s["month_cap"] = "5"; update_option("aitp_settings", $s); update_option("aitp_usage", array(gmdate("Y-m-d") => array("fr_FR" => array("input" => 0, "output" => 0, "thinking" => 0, "requests" => 1, "usd" => 6, "pin" => 0, "pout" => 0)))); echo wp_json_encode($u);' );
		const r3 = await page( '&edit=cap' );
		record( 'home: the monthly limit is in step 3 as well', { boxes: boxes( p4.html ), reached: boxes( r3.html ) }, {
			offered_once_in_step3: boxes( p4.html ) === 1 && inStep( p4.html, 3 ).includes( '上限：每月 15 美元（改）' ),
			banner_leads_to_the_form: /data-banner="month_cap"/.test( r3.html ) && /edit=cap#aitp-cap/.test( r3.html ) && boxes( r3.html ) === 1 && /id="aitp-cap" open/.test( inStep( r3.html, 3 ) ),
		} );
		const keyKeep = ev( '$s = get_option("aitp_settings"); $k = array("enc" => $s["api_key_enc"], "onb" => get_option("aitp_onboarding")); $s["api_key_enc"] = ""; update_option("aitp_settings", $s); delete_option("aitp_onboarding"); echo wp_json_encode($k);' );
		const r4 = await page();
		const b4 = ( plain( r4.html ).match( /data-banner="month_cap">[\s\S]*?<\/div>/ ) || [ '' ] )[ 0 ];
		const d4 = await ( await fetchRetry( ADMIN + 'index.php', { headers: { cookie } } ) ).text();
		record( 'home: where the limit form is not on the page, the banner leads to the settings', { boxes: boxes( r4.html ) }, {
			step1_again_without_form: /aitp-step is-current" id="aitp-step-1"/.test( r4.html ) && boxes( r4.html ) === 0,
			button_goes_to_all_settings: /tab=settings#aitp_month_cap/.test( b4 ) && ! /edit=cap/.test( b4 ),
			dashboard_notice_too: /本月花费到了你设的上限[^<]*<a href="[^"]*tab=settings#aitp_month_cap"/.test( d4 ),
		} );
		ev( '$s = get_option("aitp_settings"); $s["api_key_enc"] = $in["enc"]; update_option("aitp_settings", $s); if ($in["onb"]) update_option("aitp_onboarding", $in["onb"], false); echo "{}";', keyKeep );
		ev( 'update_option("aitp_usage", $in["usage"]); $s = get_option("aitp_settings"); $s["month_cap"] = $in["cap"]; update_option("aitp_settings", $s); echo "{}";', { usage: usageKeep.usage, cap: capKeep } );

		// 5. Switch back: the snapshot is written back and read again key by key.
		const sb = await post( formNonce( p4.html ), { do: 'switch_back' } );
		const s5 = tp();
		const p5 = await page();
		record( 'home: switch back to the old engine', { http: sb, ...s5 }, {
			back: s5.engine === 'demo_old' && s5.mt === 'yes',
			no_banner_after_own_switch_back: ! s5.switched && ! /aitp-banner/.test( plain( p5.html ) ),
			said_so: /notice-success[^>]*>\s*<p>[^<]*Demo Old Translator/.test( p5.html ),
			step2_again: /aitp-step is-current" id="aitp-step-2"/.test( p5.html ),
		} );

		// 6. Again, then the old plugin is deactivated: switching back asks to activate it first.
		await post( formNonce( p5.html ), { do: 'start' } );
		wp( 'plugin', 'deactivate', 'demo-old-engine' );
		const p6 = await page();
		const sb2 = await post( formNonce( p6.html ), { do: 'switch_back' } );
		const s6 = tp();
		record( 'home: switch back while the old plugin is off', { http: sb2, ...s6 }, {
			second_snapshot: s6.backups === 2,
			asks_to_activate: /plugins\.php"[^>]*>[^<]*Demo Old Translator/.test( p6.html ),
			not_switched: s6.engine === 'aitp' && s6.mt === 'yes',
		} );

		// 7. Right-to-left fix: without the old plugin Arabic is left to right; the fix makes it right to left.
		const dirOff = await htmlDir( '/ar/' );
		ev( '$s = get_option("aitp_settings"); $s["rtl_fallback"] = 1; update_option("aitp_settings", $s); echo "{}";' );
		const dirOn = await htmlDir( '/ar/' );
		const frOn = await htmlDir( '/fr/' );
		const enOn = await htmlDir( '/' );
		ev( '$s = get_option("aitp_settings"); $s["rtl_fallback"] = 0; update_option("aitp_settings", $s); echo "{}";' );
		record( 'home: right-to-left fix', { dirOff, dirOn, frOn, enOn }, {
			wrong_without: ! /dir="rtl"/.test( dirOff ),
			right_with: /dir="rtl"/.test( dirOn ),
			others_untouched: ! /dir=/.test( frOn ) && ! /dir=/.test( enOn ),
		} );

		// 8. B15: deactivated while in use, automatic translation is paused; back on when activated.
		wp( 'plugin', 'deactivate', 'ai-translator-for-translatepress' );
		const mtOff = json( wp( 'eval', '$m = get_option("trp_machine_translation_settings"); echo json_encode(array("engine" => $m["translation-engine"], "mt" => $m["machine-translation"], "paused" => (bool) get_option("aitp_mt_paused")));' ) );
		wp( 'plugin', 'activate', 'ai-translator-for-translatepress' );
		const s8 = tp();
		record( 'home: deactivating pauses automatic translation, activating resumes it', { off: mtOff, on: s8 }, {
			paused: mtOff.engine === 'aitp' && mtOff.mt === 'no' && mtOff.paused === true,
			resumed: s8.engine === 'aitp' && s8.mt === 'yes' && ! s8.paused,
		} );

		// 9. The seven tabs of 0.6 open at their old addresses, as pro tools.
		const tabs = {};
		for ( const t of [ 'settings', 'status', 'queue', 'review', 'audit', 'sitemap', 'pages' ] ) {
			const r = await page( '&tab=' + t );
			tabs[ t ] = r.status === 200 && clean( r.html ) && /aitp-tabs|nav-tab-wrapper/.test( r.html ) && /page=aitp"[^>]*>[^<]*←/.test( r.html );
		}
		const bogus = await page( '&tab=nope' );
		record( 'home: old tab addresses still open', { tabs }, {
			all_open: Object.values( tabs ).every( Boolean ),
			unknown_tab_is_home: bogus.status === 200 && /aitp-home/.test( bogus.html ),
		} );

		// 10. The normal home page: what was translated today, what this month cost, what is left;
		//     count the pages, finish them, pause; a model without a price; plain words; fast.
		setEngine( 'aitp' );
		{
		const keep = ev( 'echo wp_json_encode(array("usage" => get_option("aitp_usage", array()), "settings" => get_option("aitp_settings")));' );
		ev( 'global $wpdb; foreach (array("queue", "review") as $t) $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_$t"); foreach (array("aitp_queue_state", "aitp_queue_sync", "aitp_queue_settings") as $o) delete_option($o); update_option("aitp_onboarding", "done"); $s = get_option("aitp_settings"); $s["model"] = "gemini-3.5-flash"; $s["prices"] = AITP_Home_Logic::default_prices(); update_option("aitp_settings", $s); update_option("aitp_usage", array(gmdate("Y-m-d") => array("fr_FR" => array("input" => 1000000, "output" => 100000, "thinking" => 0, "requests" => 3)))); $wpdb->insert(AITP_Schema::table("log"), array("created_at" => current_time("mysql", true), "level" => "info", "event" => "call", "target_locale" => "fr_FR", "data" => wp_json_encode(array("translated" => 7777)))); echo "{}";' );
		const n0 = await page(); // Step 3 offers to translate the whole site now; then the home page.
		const offer = /class="aitp-optional"/.test( n0.html ) && /name="do" value="fill"/.test( n0.html );
		await post( formNonce( n0.html ), { do: 'onboarding_done' } );
		await page(); // Warm up.
		const t10 = Date.now();
		const n1 = await page();
		const ms = Date.now() - t10;
		const want = ev( '$n = AITP_Admin_Home::numbers(); echo wp_json_encode(array("today" => $n["today"], "month" => $n["month"], "usd" => AITP_Home_Logic::usd($n["month"])));' );
		const v1 = visible( n1.html );
		const j10 = jargon( v1 );
		await post( formNonce( n1.html ), { do: 'count' } );
		const n2 = await page();
		const left = ev( 'echo wp_json_encode(AITP_Queue::estimate());' ).left;
		await post( formNonce( n2.html ), { do: 'fill' } );
		const q1 = ev( 'echo wp_json_encode(AITP_Queue::state());' ).status;
		const n3 = await page();
		await post( formNonce( n3.html ), { do: 'pause_fill' } );
		const q2 = ev( 'echo wp_json_encode(AITP_Queue::state());' ).status;
		const n4 = await page();
		ev( '$s = get_option("aitp_settings"); $s["model"] = "mystery-model-9"; update_option("aitp_settings", $s); echo "{}";' );
		const n5 = await page();
		record( 'home: the normal home page shows today, this month and what is left', { ms, want, left, q1, q2, jargon: j10, offer }, {
			step3_offers_the_whole_site: offer,
			page_ok: [ n1, n2, n3, n4, n5 ].every( ( r ) => r.status === 200 && clean( r.html ) ) && ( n1.html.match( /class="aitp-tile"/g ) || [] ).length === 3,
			fast: ms < 1000,
			plain_words: j10.length === 0,
			today_counts_the_log: want.today >= 7777 && v1.includes( want.today.toLocaleString( 'en-US' ) ),
			month_cost_from_usage_and_price: Math.abs( want.month - 2.4 ) < 1e-9 && v1.includes( '约 ' + want.usd + ' 美元' ),
			counted: left === 54 && /清点完了：9 个页面，54 个外语页面/.test( unesc( n2.html ) ),
			fill_starts_and_pause_stops: q1 === 'running' && /暂停/.test( visible( n3.html ) ) && q2 === 'stopped' && /已暂停/.test( unesc( n4.html ) ),
			unknown_price_asks_for_it: /tab=settings#aitp-prices/.test( n5.html ) && /不知道这个模型的价格/.test( unesc( n5.html ) ),
		} );
		ev( 'global $wpdb; update_option("aitp_usage", $in["usage"]); update_option("aitp_settings", $in["settings"]); $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_queue"); foreach (array("aitp_queue_state", "aitp_queue_sync") as $o) delete_option($o); echo "{}";', keep );
		}

		// 11. Fixing old translations from the home page: check, fix them all (a trial of 50,
		//     then batches of 200 until nothing is left), the list of what the AI could not
		//     fix, and undo as one.
		{
			const seedc = ( ...x ) => json( wp( 'eval-file', '/e2e/audit-seed.php', ...x ) );
			setEngine( 'aitp' );
			ev( 'global $wpdb; foreach (array("queue", "audit", "repair", "batches", "protect") as $t) $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_$t"); foreach (array("aitp_queue_settings", "aitp_queue_state", "aitp_audit_state", "aitp_audit_settings", "aitp_autofix_state", "aitp_autofix_settings", "aitp_fixall", "aitp_onboarding") as $o) delete_option($o); echo "{}";' );
			wp( 'aitp', 'queue', 'sync' );
			wp( 'aitp', 'queue', 'start' );
			wp( 'aitp', 'queue', 'run', '--ignore-rate', '--minutes=8' );
			wp( 'aitp', 'queue', 'pause' );
			seedc( 'seed' );
			const chk0 = seedc( 'check' );
			const f0 = await page();
			const unchecked = /id="aitp-fix"/.test( f0.html ) && /name="do" value="scan"/.test( f0.html );
			await post( formNonce( f0.html ), { do: 'scan' } );
			const nonce = ajaxNonce( ( await page() ).html );
			let live = true;
			let steps = 0;
			while ( live && steps < 60 ) {
				const r = await ajax( nonce, { do: 'fix_step' } );
				steps++;
				live = !! ( r.success && /data-live="1"/.test( r.data.html ) );
			}
			const f1 = await page();
			const v1 = visible( f1.html );
			const wrong = ev( 'echo wp_json_encode(array("by" => (object) AITP_Fixall::wrong_by_lang()));' ).by;
			const nWrong = Object.values( wrong ).reduce( ( x, y ) => x + y, 0 );
			await post( formNonce( f1.html ), { do: 'fixall' } );
			const st = 'echo wp_json_encode(array("fx" => AITP_Fixall::get(), "set" => AITP_Autofix::settings(), "status" => AITP_Autofix::state()["status"], "stage" => AITP_Fixall::stage(), "batches" => AITP_Fixall::get() ? count(AITP_Batches::since(AITP_Fixall::get()["since"], true)) : 0));';
			const s0 = ev( st );
			const r1 = await ajax( nonce, { do: 'fix_step' } ); // One step from the open page …
			json( wp( 'aitp', 'autofix', 'run', '--ignore-rate', '--minutes=15' ) ); // … the rest as cron would.
			const s1 = ev( st );
			const chk1 = seedc( 'check' );
			const f2 = await page();
			const v2 = visible( f2.html );
			const lr = await fetchRetry( ADMIN + 'admin-post.php', { method: 'POST', headers: { cookie, referer: ADMIN + 'options-general.php?page=aitp' }, body: new URLSearchParams( { action: 'aitp_home', _wpnonce: formNonce( f2.html ), do: 'fix_list' } ) } );
			const csv = ( await lr.text() ).replace( /^\uFEFF/, '' );
			await post( formNonce( f2.html ), { do: 'fix_undo' } );
			const s2 = ev( st );
			const chk2 = seedc( 'check' );
			const f3 = await page();
			const v3 = visible( f3.html );
			const k = ( r ) => r.kind + '|' + r.lang + '|' + r.id;
			const before = Object.fromEntries( chk0.rows.map( ( r ) => [ k( r ), r ] ) );
			const after = Object.fromEntries( chk2.rows.map( ( r ) => [ k( r ), r ] ) );
			const fixedRows = chk1.rows.filter( ( r ) => r.type !== 'manual' && r.is_good && before[ k( r ) ] && before[ k( r ) ].is_bad );
			record( 'home: fix old translations: check, fix them all, undo', { steps, wrong, s0: { phase: s0.fx && s0.fx.phase, batch: s0.set.batch, max: s0.set.max_batches, status: s0.status }, s1: { stage: s1.stage, phase: s1.fx && s1.fx.phase, batch: s1.set.batch, max: s1.set.max_batches, fixed: s1.fx && s1.fx.fixed, still: s1.fx && s1.fx.still, batches: s1.batches }, fixed_rows: fixedRows.length, s2: { stage: s2.stage, batches: s2.batches }, csv: csv.slice( 0, 60 ) }, {
				card_offers_a_check: unchecked,
				result_counts_wrong_rows: nWrong > 0 && /确定翻错的有/.test( v1 ) && /name="do" value="fixall"/.test( f1.html ),
				trial_of_50_first: !! s0.fx && s0.fx.phase === 'trial' && s0.set.batch === 50 && s0.set.max_batches === 1 && s0.status === 'running' && r1.success === true,
				then_200_until_done: s1.stage === 'done' && s1.fx.phase === 'rest' && s1.set.batch === 200 && s1.set.max_batches === 0 && s1.fx.fixed > 0 && s1.batches >= 1,
				rows_really_fixed: fixedRows.length > 0,
				fixed_card: /修好了 [\d,]+ 段译文/.test( v2 ) && /撤销这次修复/.test( v2 ),
				list_is_a_spreadsheet: ( lr.headers.get( 'content-type' ) || '' ).includes( 'text/csv' ) && csv.startsWith( 'language,original,translation,reason' ),
				undo_as_one: s2.stage === 'undone' && s2.batches === 0 && fixedRows.every( ( r ) => after[ k( r ) ].is_bad ) && /上一次修复已撤销/.test( v3 ),
				plain_words: jargon( v1 + ' ' + v2 + ' ' + v3 ).length === 0,
			} );

			// 11b. Found on the hosted test site: a pause between writing a batch and judging it
			//      showed "fixed 0"; a stop for too many failures left no way to go on.
			{
				const f4 = await page();
				await post( formNonce( f4.html ), { do: 'scan' } );
				let live2 = true;
				let steps2 = 0;
				while ( live2 && steps2 < 60 ) {
					const r = await ajax( nonce, { do: 'fix_step' } );
					steps2++;
					live2 = !! ( r.success && /data-live="1"/.test( r.data.html ) );
				}
				await post( formNonce( ( await page() ).html ), { do: 'fixall' } );
				json( wp( 'aitp', 'autofix', 'run', '--ignore-rate', '--minutes=15' ) );
				const s7 = ev( 'echo wp_json_encode(array("stage" => AITP_Fixall::stage(), "fixed" => (int) AITP_Fixall::get()["fixed"], "ok" => array_sum(array_map(function ($e) { return (int) $e["ok"]; }, array_filter((array) AITP_Autofix::state()["history"], function ($e) { return (int) floor((int) $e["batch"] / 1000) >= (int) AITP_Fixall::get()["since"]; })))));' );
				// Put the last batch back to "written, not yet judged", as a pause at the wrong moment left it.
				const open = ev( '$s = get_option("aitp_autofix_state"); $f = get_option("aitp_fixall"); $e = array_shift($s["history"]); $f["fixed"] -= (int) $e["ok"]; $f["still"] -= (int) $e["wrong"] + (int) $e["english"] + (int) $e["refused"]; $s["batch"] = array("id" => (int) $e["batch"]); $s["status"] = "stopped"; $s["reason"] = "manual"; update_option("aitp_autofix_state", $s); update_option("aitp_fixall", $f); echo wp_json_encode(array("open" => 1, "ok" => (int) $e["ok"], "stored" => (int) $f["fixed"]));' );
				const p6 = await page();
				const v6 = visible( p6.html );
				const shown = ev( 'echo wp_json_encode(array("shown" => (int) AITP_Fixall::shown()["fixed"], "stored" => (int) AITP_Fixall::get()["fixed"], "stage" => AITP_Fixall::stage()));' );
				// A stop for too many failures (as 3 of 50 would be): the card offers to go on.
				ev( '$s = get_option("aitp_autofix_state"); $s["status"] = "stopped"; $s["reason"] = "too_many_failures"; update_option("aitp_autofix_state", $s); echo "{}";' );
				const p8 = await page();
				const v8 = visible( p8.html );
				ev( '$s = get_option("aitp_autofix_state"); $s["status"] = "stopped"; $s["reason"] = "english_saved"; update_option("aitp_autofix_state", $s); echo "{}";' );
				const p9 = await page();
				// Stopped by the site: go on, and where to see how to repair it. Not only a reason.
				ev( '$s = get_option("aitp_autofix_state"); $s["status"] = "stopped"; $s["reason"] = "visit_check"; update_option("aitp_autofix_state", $s); echo "{}";' );
				const p10 = await page();
				const v10 = visible( p10.html );
				ev( '$s = get_option("aitp_autofix_state"); $s["status"] = "done"; $s["reason"] = ""; update_option("aitp_autofix_state", $s); echo "{}";' );
				await post( formNonce( p9.html ), { do: 'fix_undo' } );
				ev( 'foreach (array("aitp_autofix_state", "aitp_autofix_settings", "aitp_fixall") as $o) delete_option($o); echo "{}";' ); // The batch record above is made up.
				const m = v6.match( /修好了 ([\d,]+) \/ ([\d,]+) 段/ );
				record( 'home: fix old translations: a pause counts what was already fixed; going on after a stop', { open, shown, s7, paused_text: m ? m[0] : v6.slice( 0, 120 ) }, {
					run_counts_each_batch_once: s7.stage === 'done' && s7.fixed === s7.ok && s7.fixed > 0,
					paused_card_counts_the_unjudged_batch: shown.stage === 'paused' && open.ok > 0 && shown.stored === s7.fixed - open.ok && shown.shown === s7.fixed && !! m && +m[1].replace( /,/g, '' ) === shown.shown,
					go_on_after_too_many: /name="do" value="fix_resume"/.test( p8.html ) && /先看看这些/.test( v8 ),
					no_going_on_after_english_saved: ! /name="do" value="fix_resume"/.test( p9.html ),
					go_on_and_help_after_the_site_did_not_open: /name="do" value="fix_resume"/.test( p10.html ) && /看怎么解决/.test( v10 ) && ! /看怎么解决/.test( v8 ),
					plain_words: jargon( v6 + ' ' + v8 + ' ' + v10 ).length === 0,
				} );
			}
		}

		// 12. The sitemap card: only with Yoast SEO and the SEO Pack of TranslatePress; one switch.
		{
			const smOn = () => ev( 'echo wp_json_encode(array("on" => AITP_Sitemap::owner() && AITP_Sitemap::store()->active()));' ).on;
			const sm0 = await page();
			tryWp( 'plugin', 'activate', 'wordpress-seo' );
			ev( 'update_option("aitp_e2e_seopack", 1); AITP_Sitemap::save_settings(array("off" => false)); echo "{}";' );
			await page(); // The admin page sets up the sitemap records.
			const sm1 = await page();
			await post( formNonce( sm1.html ), { do: 'sitemap_on' } );
			const on = smOn();
			const sm2 = await page();
			await post( formNonce( sm2.html ), { do: 'sitemap_off' } );
			const off = smOn();
			tryWp( 'plugin', 'deactivate', 'wordpress-seo' );
			wp( 'eval', 'global $wpdb; foreach (array("maps","routes","events","events_bak1") as $t) $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}amss_$t"); foreach (array("amss_schema","aitp_sitemap","aitp_sitemap_sources","aitp_sitemap_scan","aitp_e2e_seopack") as $o) delete_option($o); $wpdb->query("DELETE FROM {$wpdb->prefix}aitp_tasks WHERE job = \'sitemap\'"); echo 1;' );
			record( 'home: the sitemap card shows only with Yoast SEO and the SEO Pack', { on, off }, {
				hidden_without_them: sm0.status === 200 && ! /aitp-sitemap-card/.test( sm0.html ),
				shown_with_one_switch: /aitp-sitemap-card/.test( sm1.html ) && /name="do" value="sitemap_on"/.test( sm1.html ) && clean( sm1.html ),
				switch_on_and_off: on === true && /name="do" value="sitemap_off"/.test( sm2.html ) && off === false,
			} );
		}

		// 13. Updates from GitHub land in the folder the site already uses (B16).
		{
			const u = json( wp( 'eval-file', '/e2e/updater-folder.php' ) );
			record( 'home: an update keeps the plugin folder name', u, {
				renamed_to_folder_in_use: u.renamed === true && u.hooked === true,
				other_plugins_untouched: u.other_untouched === true && u.upload_untouched === true,
				not_this_plugin_untouched: u.junk_untouched === true,
				right_name_kept: u.same_kept === true,
			} );
		}

		// 14. Found on the hosted test site (Codex, 2026-12-20): the old red notice told people to
		// deactivate the old plugin, language names came out in English, the scheduler line said
		// more than was checked, and "Save and test" did not say it costs anything.
		{
			setEngine( 'demo_old' );
			const at = async ( path ) => { const r = await fetchRetry( ADMIN + path, { headers: { cookie } } ); return r.text(); };
			const plugins = await at( 'plugins.php' );
			const dash = await at( 'index.php' );
			const other = await at( 'edit.php' );
			const mine = await page( '&edit=service' );
			const pointer = ( h ) => /notice-info[^>]*><p>AI 多语言助手已装好，还没开始用/.test( h ) && h.includes( 'options-general.php?page=aitp"' );
// What the hosted test site showed: after switch_to_locale('zh_CN') TranslatePress keeps
			// get_locale() at the site language. Same here (a fresh switcher that knows zh_CN, and a
			// "locale" filter like TranslatePress'); the page language must still be zh_CN.
			const names = ev( 'add_filter("get_available_languages", function ($l) { $l[] = "zh_CN"; return $l; }); $GLOBALS["wp_locale_switcher"] = new WP_Locale_Switcher(); $GLOBALS["wp_locale_switcher"]->init(); add_filter("locale", function () { return "en_US"; }, PHP_INT_MAX); $ok = switch_to_locale("zh_CN"); echo wp_json_encode(array("ok" => $ok, "page" => AITP_Admin_Home::page_locale(), "get" => get_locale(), "when" => AITP_Admin_Home::when(1797825600)), JSON_UNESCAPED_UNICODE);' );
			const cron = ev( 'wp_clear_scheduled_hook("aitp_daily"); wp_schedule_event(time() + HOUR_IN_SECONDS, "daily", "aitp_daily"); echo wp_json_encode(AITP_Selfcheck::run("cron")); delete_option("aitp_selfcheck");' );
			setEngine( 'aitp' );
			record( 'home: what the hosted test site showed is fixed', { names, cron }, {
				pointer_on_plugins_and_dashboard: pointer( plugins ) && pointer( dash ),
				not_on_other_pages_or_its_own: ! pointer( other ) && ! /notice-info[^>]*><p>AI 多语言助手已装好/.test( mine.html ),
				never_says_deactivate: ! /仍在用|再停用|still translating|then deactivate/.test( plugins + dash + mine.html ),
				page_language_survives_translatepress: names.ok === true && names.get === 'en_US' && names.page === 'zh_CN',
				dates_written_the_chinese_way: /^2026年12月2\d日 \d\d:\d\d$/.test( names.when ),
				names_in_chinese_on_the_page: mine.html.includes( '阿拉伯语' ) && mine.html.includes( '法语' ),
				scheduler_says_next_run: cron.level === 'ok' && /^Background tasks are scheduled; the next one is at .+\.$/.test( cron.text ),
				save_and_test_says_cost: mine.html.includes( '会把一句话翻成每种语言试一下，费用不到 0.01 美元。' ),
			} );
		}

		// 16. Step 1: a "Model" drop-down for each service (Alan, 2026-12-21).
		{
			const keepM = ev( 'echo wp_json_encode(array("settings" => get_option("aitp_settings"), "test" => get_option("aitp_home_test")));' );
			const pm = await page( '&edit=service' );
			const html = unesc( pm.html );
			const picks = pm.html.match( /<select id="aitp-h-pick-[a-z]+" name="model_pick"[^>]*>/g ) || [];
			const enabled = picks.filter( ( x ) => ! / disabled/.test( x ) );
			const ids = ( pm.html.match( / id="([^"]+)"/g ) || [] );
			const nm = ajaxNonce( pm.html );
			const r1 = await ajax( nm, { do: 'save', service: 'gemini', key: '', model_pick: 'gemini-4-neon' } );
			const ln = r1.success ? r1.data.languages : [];
			for ( let i = 0; i < ln.length; i++ ) await ajax( nm, { do: 'test', lang: ln[ i ].code, first: i === 0 ? '1' : '' } );
			const pd = await page();
			const m1 = ev( 'AITP_Settings::flush(); $s = AITP_Settings::get(); echo wp_json_encode(array("model" => $s["model"], "base" => $s["base_url"]));' );
			const r2 = await ajax( nm, { do: 'save', service: 'gemini', key: '', model_pick: 'own', model_own: 'bad name!' } );
			const m2 = ev( 'AITP_Settings::flush(); echo wp_json_encode(array("model" => AITP_Settings::get()["model"]));' );
			const r3 = await ajax( nm, { do: 'save', service: 'deepseek', key: '', model_pick: 'gemini-4-neon' } );
			const m3 = ev( 'AITP_Settings::flush(); echo wp_json_encode(array("model" => AITP_Settings::get()["model"]));' );
			ev( 'update_option("aitp_settings", $in["settings"]); if ($in["test"]) update_option("aitp_home_test", $in["test"]); else delete_option("aitp_home_test"); echo "{}";', keepM );
			record( 'home: step 1 has a model drop-down for each service', { picks: picks.length, enabled: enabled.length, m1, m2, m3, r2: r2.data && r2.data.message }, {
				one_per_service_only_the_chosen_one_sent: picks.length === 6 && enabled.length === 1 && /aitp-h-pick-gemini/.test( enabled[ 0 ] || '' ),
				no_duplicate_ids: new Set( ids ).size === ids.length,
				labels_short_prices_in_a_line_below: html.includes( '>gemini-3.8-flash（推荐）<' ) && html.includes( '>gemini-3.5-flash-lite（最便宜）<' ) && html.includes( '>gemini-4-neon（更准）<' ) && html.includes( '>deepseek-v4.1-flash（最便宜）<' ) && html.includes( 'gemini-3.5-flash-lite 的价格约为它的 1/3。 gemini-4-neon 的价格约为它的 2 倍。' ) && html.includes( 'glm-5.4 的价格约为它的 10 倍。' ),
				line_belongs_to_the_drop_down: picks.every( ( x ) => pm.html.includes( `<p class="aitp-muted" id="${ ( x.match( /aria-describedby="([^"]+)"/ ) || [] )[ 1 ] }">` ) ),
				script_and_style_are_in_the_page: ! /admin\/assets\/admin\.(js|css)/.test( pm.html ) && /<script id="aitp-admin-js-after"/.test( pm.html.replace( / type="text\/javascript"/g, '' ) ) && /<style id=['"]aitp-admin-inline-css['"]/.test( pm.html ),
				model_not_in_list_kept_as_typed: /<option value="own" selected/.test( ( pm.html.split( 'id="aitp-h-pick-gemini"' )[ 1 ] || '' ).split( '</select>' )[ 0 ] ) && /id="aitp-h-own-gemini" name="model_own" value="gemini-3.5-flash"/.test( pm.html ),
				picked_model_saved: r1.success === true && m1.model === 'gemini-4-neon' && m1.base === 'http://mock:8080/v1beta',
				bad_name_refused: r2.success === false && /照 AI 服务网站上的写法/.test( r2.data.message ) && m2.model === 'gemini-4-neon',
				other_service_gets_its_own: r3.success === true && m3.model === 'deepseek-flash',
				home_names_the_model: /AI 服务：Google Gemini，模型 gemini-4-neon/.test( unesc( pd.html ) ) || /模型 gemini-4-neon，试翻过/.test( unesc( pd.html ) ),
				plain_words: jargon( visible( pm.html ) ).length === 0,
			} );
		}

		// Leave the site as the other scenarios expect it.
		tryWp( 'plugin', 'deactivate', 'demo-old-engine' );
		ev( 'require_once ABSPATH . "wp-admin/includes/file.php"; WP_Filesystem(); global $wp_filesystem; $wp_filesystem->rmdir(WP_PLUGIN_DIR . "/demo-old-engine", true); foreach (array("aitp_onboarding", "aitp_switched", "aitp_switch_backup", "aitp_selfcheck", "aitp_mt_paused", "aitp_fixall") as $o) delete_option($o); echo "{}";' );
		setEngine( 'aitp' );
	},

	// Monthly spending limit (0.7.0): set on the home page; visitors, the queue and the auto
	// repair send nothing once it is reached; a repair cut short leaves no page in English.
	// Two groups, so that two benches can share the time: `spend` (setting it, visitors, queue, a repair cut short)
	// and `spend2` (resets by a person, paused repairs, small limits, cost of page views, two processes at once).
	async spend2() {
		await S.spend( 2 );
	},

	async spend( part = 1 ) {
		const b64 = ( v ) => Buffer.from( JSON.stringify( v ) ).toString( 'base64' );
		const ev = ( php, v ) => json( wp( 'eval', `$in = json_decode(base64_decode('${ b64( v === undefined ? null : v ) }'), true); ${ php }` ) );
		const ADMIN = 'http://localhost:8088/wp-admin/';
		const cookie = ev( '$u = get_users(array("role" => "administrator", "number" => 1))[0]; $e = time() + 3600; echo wp_json_encode(array("c" => LOGGED_IN_COOKIE . "=" . rawurlencode(wp_generate_auth_cookie($u->ID, $e, "logged_in")) . "; " . AUTH_COOKIE . "=" . rawurlencode(wp_generate_auth_cookie($u->ID, $e, "auth"))));' ).c;
		const get = async ( path ) => ( await fetchRetry( ADMIN + path, { headers: { cookie } } ) ).text();
		const page = ( q = '' ) => get( 'options-general.php?page=aitp' + q );
		const nonce = ( html ) => ( html.match( /name="_wpnonce" value="([a-z0-9]+)"/ ) || [] )[ 1 ] || '';
		const post = async ( html, fields ) => ( await fetchRetry( ADMIN + 'admin-post.php', { method: 'POST', redirect: 'manual', headers: { cookie, referer: ADMIN + 'options-general.php?page=aitp' }, body: new URLSearchParams( { action: 'aitp_home', _wpnonce: nonce( html ), ...fields } ) } ) ).headers.get( 'location' ) || '';
		const cap = () => ev( 'AITP_Settings::flush(); echo wp_json_encode(array("cap" => AITP_Settings::get()["month_cap"]));' ).cap;
		const spent = ( usd ) => ev( 'update_option("aitp_usage", array(gmdate("Y-m-d") => array("fr_FR" => array("input" => 0, "output" => 0, "thinking" => 0, "requests" => 1, "usd" => $in, "pin" => 0, "pout" => 0)))); echo "{}";', usd );
		const jargon = ( text ) => ev( 'echo wp_json_encode(array("found" => AITP_Home_Logic::jargon($in)));', text ).found;
		const keep = ev( 'echo wp_json_encode(array("usage" => get_option("aitp_usage", array()), "settings" => get_option("aitp_settings"), "onb" => get_option("aitp_onboarding")));' );

		await reset();
		ev( 'global $wpdb; foreach (array("queue","audit","repair","batches","protect") as $t) $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_$t"); foreach (array("aitp_queue_settings","aitp_queue_state","aitp_queue_lock","aitp_queue_sync","aitp_audit_state","aitp_audit_settings","aitp_autofix_state","aitp_autofix_settings","aitp_autofix_lock","aitp_fixall","aitp_onboarding","aitp_usage") as $o) delete_option($o); $m = get_option("trp_machine_translation_settings"); $m["translation-engine"] = "aitp"; $m["machine-translation"] = "yes"; update_option("trp_machine_translation_settings", $m); $s = get_option("aitp_settings"); $s["month_cap"] = ""; $s["prices"] = AITP_Home_Logic::default_prices(); update_option("aitp_settings", $s); echo "{}";' );

		const zero = () => ev( 'global $wpdb; $n = 0; foreach ($wpdb->get_results("SELECT lang, row_id FROM {$wpdb->prefix}aitp_repair WHERE kind = \'dictionary\'", ARRAY_A) as $r) $n += (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}trp_dictionary_en_us_" . strtolower($r["lang"]) . " WHERE id = " . (int) $r["row_id"] . " AND (status = 0 OR translated = \'\')"); echo wp_json_encode(array("n" => $n));' ).n;

		if ( part === 1 ) {
		// 1. Set, refuse nonsense, remove; no limit by default.
		const h0 = await page();
		await post( h0, { do: 'cap', month_cap: 'US$ 12,50' } );
		const h1 = await page();
		const c1 = cap();
		const l2 = await post( h1, { do: 'cap', month_cap: 'about ten' } );
		const h2 = await page( '&edit=cap' );
		const c2 = cap();
		const tab = await page( '&tab=settings' );
		await post( h2, { do: 'cap', month_cap: '' } );
		const c3 = cap();
		record( 'spend: the monthly limit is set on the home page', { c1, c2, c3 }, {
			none_by_default: h0.includes( '没设每月上限（去设）' ) && ! /id="aitp-cap" open/.test( h0 ),
			saved_and_shown: c1 === '12.5' && h1.includes( '已保存：每月最多花 12.5 美元。' ) && h1.includes( '上限：每月 12.5 美元（改）' ),
			nonsense_refused_and_form_open: c2 === '12.5' && /edit=cap/.test( l2 ) && /id="aitp-cap-error" role="alert">每月上限要填美元数字/.test( h2 ) && /name="month_cap" value="about ten"/.test( h2 ) && /id="aitp-cap" open/.test( h2 ),
			also_in_the_settings_tab: /id="aitp_month_cap"[^>]* value="12\.5"/.test( tab ),
			empty_removes_it: c3 === '',
		} );

		// 2. Visitors: below the limit pages are translated; at the limit nothing is sent, what is there stays.
		setOpt( { month_cap: '5' } );
		spent( 1 );
		await visit( 'fr_FR', 'okay-home' );
		const v1 = verify( [ 'fr_FR' ] ).fr_FR;
		const u1 = ev( 'echo wp_json_encode(array("usd" => AITP_Spend::month()));' ).usd;
		spent( 5 );
		const m1 = ( await mockStats() ).requests;
		const x1 = await visit( 'fr_FR', 'okay-product' );
		const x2 = await visit( 'fr_FR', 'okay-home' );
		const m2 = ( await mockStats() ).requests;
		const v2 = verify( [ 'fr_FR' ] ).fr_FR;
		const st2 = state();
		const h3 = await page();
		const dash = await get( 'index.php' );
		record( 'spend: at the limit visitors\' pages send nothing', { u1, m1, m2, status1: [ v1.status1, v2.status1 ], reasons: st2.fail_reasons, breaker: st2.breaker }, {
			below_the_limit_translated_and_counted: v1.status1 > 0 && u1 > 1 && u1 < 5,
			nothing_sent_at_the_limit: m2 === m1 && x1.status === 200 && x2.status === 200,
			earlier_translations_stay: v2.status1 === v1.status1 && v1.status1 > 0,
			not_held_against_the_text: ev( 'global $wpdb; echo wp_json_encode(array("n" => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}aitp_failures")));' ).n === 0 && ( st2.breaker.status || 'closed' ) === 'closed',
			home_says_so_with_a_way_on: /data-banner="month_cap"/.test( h3 ) && h3.includes( '本月花费到了你设的上限（5 美元）' ) && h3.includes( '调高上限' ),
			dashboard_says_so: dash.includes( 'AI 多语言助手：本月花费到了你设的上限（5 美元）' ) && /本月花费到了你设的上限[^<]*<a href="[^"]*edit=cap#aitp-cap"/.test( dash ),
			plain_words: jargon( ( h3.match( /data-banner="month_cap">[\s\S]*?<\/div>/ ) || [ '' ] )[ 0 ].replace( /<[^>]+>/g, ' ' ) + ( h3.match( /<details class="aitp-cap"[\s\S]*?<\/details>/ ) || [ '' ] )[ 0 ].replace( /<[^>]+>/g, ' ' ) ).length === 0,
		} );

		// 3. The queue waits for next month and goes on at once when the limit is raised.
		wp( 'aitp', 'queue', 'sync' );
		await post( await page(), { do: 'fill' } );
		const refused = ev( 'echo wp_json_encode(AITP_Queue::state());' ).status;
		const h4 = await page();
		wp( 'aitp', 'queue', 'start' );
		const r1 = json( wp( 'aitp', 'queue', 'run', '--ignore-rate', '--pages=3' ) );
		const s1 = ev( 'echo wp_json_encode(AITP_Queue::state());' );
		const nextMonth = Date.UTC( new Date().getUTCFullYear(), new Date().getUTCMonth() + 1, 1 ) / 1000;
		const h5 = await page();
		await post( h5, { do: 'cap', month_cap: '50' } );
		const s2 = ev( 'echo wp_json_encode(AITP_Queue::state());' );
		const r2 = json( wp( 'aitp', 'queue', 'run', '--ignore-rate', '--minutes=8' ) );
		wp( 'aitp', 'queue', 'pause' );
		const m3 = ( await mockStats() ).requests;
		record( 'spend: the backfill waits for next month, and goes on when the limit is raised', { refused, r1, s1: { reason: s1.wait_reason, until: s1.wait_until, nextMonth }, s2: { reason: s2.wait_reason }, sent: m3 - m2 }, {
			button_refuses_with_the_reason: refused !== 'running' && h4.includes( '没有开始：本月花费到了上限' ),
			waits_until_next_month: s1.wait_reason === 'month_cap' && s1.wait_until >= nextMonth && s1.wait_until < nextMonth + 300,
			card_says_so: h5.includes( '本月花费到了上限；下月继续翻，调高上限也会马上继续。' ),
			raised_goes_on: s2.wait_reason === '' && m3 > m2,
		} );

		// 4. A repair cut short: rows not translated yet are put back as they were.
		wp( 'eval-file', '/e2e/audit-seed.php', 'seed' );
		json( wp( 'aitp', 'audit', 'scan', '--minutes=5' ) );
		setOpt( { month_cap: '5' } );
		spent( 1 );
		await post( await page(), { do: 'fixall' } );
		let af = {};
		for ( let i = 0; i < 40; i++ ) {
			af = ev( 'AITP_Autofix::step(1); $s = AITP_Autofix::state(); echo wp_json_encode(array("status" => $s["status"], "reason" => $s["reason"], "ui" => $s["batch"] ? (int) $s["batch"]["ui"] : -1, "urls" => $s["batch"] ? count($s["batch"]["urls"]) : 0));' );
			if ( af.ui >= 1 || af.status !== 'running' ) break;
		}
		const open = zero();
		spent( 5 );
		const m4 = ( await mockStats() ).requests;
		const cut = ev( 'AITP_Autofix::step(20); $s = AITP_Autofix::state(); $e = $s["history"] ? $s["history"][0] : array(); echo wp_json_encode(array("status" => $s["status"], "wait" => $s["wait_reason"], "until" => (int) $s["wait_until"], "batch" => $s["batch"], "result" => isset($e["result"]) ? $e["result"] : "", "put_back" => isset($e["put_back"]) ? (int) $e["put_back"] : -1, "ok" => isset($e["ok"]) ? (int) $e["ok"] : -1, "reset" => isset($e["reset"]) ? (int) $e["reset"] : -1, "fixed" => (int) AITP_Fixall::get()["fixed"], "phase" => AITP_Fixall::get()["phase"]));' );
		const m5 = ( await mockStats() ).requests;
		const left = zero();
		const h6 = await page();
		// Raised: it goes on by itself and finishes; the rows put back are repaired too.
		await post( h6, { do: 'cap', month_cap: '50' } );
		json( wp( 'aitp', 'autofix', 'run', '--ignore-rate', '--minutes=15' ) );
		const end = ev( 'echo wp_json_encode(array("stage" => AITP_Fixall::stage(), "fixed" => (int) AITP_Fixall::get()["fixed"], "wrong" => array_sum(AITP_Fixall::wrong_by_lang())));' );
		record( 'spend: a repair cut short leaves no text untranslated, and is finished later', { af, open, cut, left, end, sent: m5 - m4 }, {
			batch_was_open: af.ui >= 1 && open > 0,
			nothing_sent: m5 === m4,
			rows_put_back: left === 0 && cut.put_back > 0 && cut.ok + cut.put_back === cut.reset && cut.batch === null,
			waits_until_next_month: cut.status === 'running' && cut.wait === 'month_cap' && cut.until >= nextMonth && cut.result === 'month_cap',
			card_says_so: h6.includes( '本月上限剩下的钱不够接着修' ),
			counts_only_what_is_fixed: cut.fixed === cut.ok && cut.phase === 'trial',
			finished_after_raising: end.stage === 'done' && end.wrong === 0 && end.fixed > cut.fixed,
		} );

		} else {
		wp( 'aitp', 'queue', 'sync' );
		wp( 'aitp', 'queue', 'start' );
		json( wp( 'aitp', 'queue', 'run', '--ignore-rate', '--minutes=8' ) );
		wp( 'aitp', 'queue', 'pause' );

		// 4b. Resets by a person: refused without room; what was reset before the limit was reached is put back.
		const bad = () => {
			ev( 'global $wpdb; foreach (array("audit","repair","batches") as $t) $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_$t"); foreach (array("aitp_audit_state","aitp_autofix_state","aitp_autofix_settings","aitp_fixall","aitp_month_cut") as $o) delete_option($o); wp_clear_scheduled_hook("aitp_month_cut"); echo "{}";' );
			wp( 'eval-file', '/e2e/audit-seed.php', 'seed' );
			json( wp( 'aitp', 'audit', 'scan', '--minutes=5' ) );
			return ev( 'echo wp_json_encode(array("ids" => AITP_Audit::ids_for(array("state" => "open", "tier" => "a", "kind" => "dictionary"))));' ).ids;
		};
		const ids = bad();
		setOpt( { month_cap: '5' } );
		spent( 5 );
		const no1 = ev( '$r = AITP_Audit::repair($in); echo wp_json_encode(array("reset" => $r["reset"], "blocked" => isset($r["blocked"]) ? $r["blocked"] : ""));', ids );
		spent( 4.9999 );
		const no2 = ev( '$r = AITP_Audit::repair($in); echo wp_json_encode(array("reset" => $r["reset"], "blocked" => isset($r["blocked"]) ? $r["blocked"] : ""));', ids );
		spent( 1 );
		const yes = ev( '$r = AITP_Audit::repair($in); echo wp_json_encode(array("reset" => $r["reset"], "batch" => $r["batch"]));', ids );
		const urls = ev( 'echo wp_json_encode(array("urls" => AITP_Audit::batch_urls($in)));', yes.batch ).urls;
		await fetchRetry( urls[ 0 ].url ); // A visitor opens one of its pages: those rows are translated.
		const some = zero();
		const early = ev( 'AITP_Audit::month_cut(); echo wp_json_encode(array("opt" => get_option("aitp_month_cut", "none")));' ).opt;
		spent( 5 );
		ev( 'global $wpdb; $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_cache"); echo "{}";' ); // Or the page is served from translations made before, without asking for anything.
		await fetchRetry( urls[ urls.length - 1 ].url );
		const planned = ev( 'echo wp_json_encode(array("in" => (int) wp_next_scheduled("aitp_month_cut") - time()));' ).in;
		const cutm = ev( 'AITP_Audit::month_cut(); $i = AITP_Batches::get($in); echo wp_json_encode(array("opt" => get_option("aitp_month_cut"), "partial" => ! empty($i["partial_rollback"]), "open" => array_sum(AITP_Fixall::wrong_by_lang())));', yes.batch );
		const after = zero();
		ev( 'wp_clear_scheduled_hook("aitp_month_cut"); echo "{}";' );
		await fetchRetry( urls[ 0 ].url );
		const again = ev( 'AITP_Spend::cut_later(); echo wp_json_encode(array("in" => (int) wp_next_scheduled("aitp_month_cut")));' ).in;
		setOpt( { month_cap: '6' } );
		const anew = ev( 'echo wp_json_encode(array("done" => AITP_Spend::cut_state()["done"], "opt" => get_option("aitp_month_cut", "none")));' );
		record( 'spend: rows a person reset are put back when the limit is reached, and no new reset is made', { ids: ids.length, no1, no2, yes, some, early, planned, cutm, after, again, anew }, {
			refused_at_the_limit: no1.reset === 0 && no1.blocked === 'month_cap',
			refused_without_room_for_all: no2.reset === 0 && no2.blocked === 'month_cap',
			allowed_with_room: yes.reset > 0,
			some_were_waiting: some > 0 && some < yes.reset,
			nothing_below_the_limit: early === 'none' && some > 0,
			planned_by_itself: planned > -5 && planned <= 35,
			put_back: after === 0 && cutm.partial && cutm.open > 0 && cutm.opt.done === true,
			only_once: again === 0,
			another_limit_counts_anew: anew.done === false && anew.opt === 'none',
		} );

		// 4c. Paused by a person in the middle of a batch; going on near the limit; small limits.
		bad();
		setOpt( { month_cap: '5' } );
		spent( 1 );
		await post( await page(), { do: 'fixall' } );
		const until = ( ui ) => { let x = {}; for ( let i = 0; i < 40; i++ ) { x = ev( 'AITP_Autofix::step(1); $s = AITP_Autofix::state(); echo wp_json_encode(array("status" => $s["status"], "reason" => $s["reason"], "ui" => $s["batch"] ? (int) $s["batch"]["ui"] : -1, "urls" => $s["batch"] ? count($s["batch"]["urls"]) : 0));' ); if ( x.ui >= ui || x.status !== 'running' ) break; } return x; };
		const p1 = until( 1 );
		await post( await page(), { do: 'fix_pause' } );
		spent( 4.99999 ); // No room for a new batch, but the limit is not reached: the open one may go on.
		await post( await page(), { do: 'fix_resume' } );
		const res = ev( 'echo wp_json_encode(array("status" => AITP_Autofix::state()["status"]));' ).status;
		await post( await page(), { do: 'fix_pause' } );
		spent( 5 );
		const hold = zero();
		const pc = ev( 'AITP_Audit::month_cut(); $s = AITP_Autofix::state(); echo wp_json_encode(array("status" => $s["status"], "batch" => $s["batch"], "result" => $s["history"] ? $s["history"][0]["result"] : ""));' );
		const none = zero();
		const small = ev( '$out = array(); $s = AITP_Settings::get(); $one = AITP_Home_Logic::estimate_cost(400, AITP_Spend::counting_price())[1]; foreach (array(0, 5, 19.5, 20.5, 60.5, 500) as $n) { update_option("aitp_usage", array(gmdate("Y-m-d") => array("fr_FR" => array("input" => 0, "output" => 0, "thinking" => 0, "requests" => 1, "usd" => 5 - $n * $one, "pin" => 0, "pout" => 0)))); $out[(string) $n] = array(AITP_Spend::rows(200), AITP_Autofix::month_cap()); } echo wp_json_encode($out);' );
		record( 'spend: a paused repair is put back too; near the limit it goes on in smaller batches', { p1, res, hold, pc, none, small }, {
			paused_in_a_batch: p1.ui >= 1 && hold > 0,
			resume_goes_on_near_the_limit: res === 'running',
			put_back_while_paused: none === 0 && pc.batch === null && pc.result === 'month_cap' && pc.status === 'stopped',
			smaller_batches: small[ '500' ][ 0 ] === 200 && small[ '60.5' ][ 0 ] === 60 && small[ '60.5' ][ 1 ] === false && small[ '20.5' ][ 1 ] === false,
			not_below_twenty_rows: small[ '19.5' ][ 1 ] === true && small[ '5' ][ 1 ] === true && small[ '0' ][ 1 ] === true,
		} );

		// 4d. At the limit for weeks: page views with new text stay cheap and do not fill the log.
		spent( 5 );
		const cheap = ev( `global $wpdb; $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '%aitp_mc_%'"); $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_log");
			$texts = array(); for ($i = 0; $i < 120; $i++) $texts[] = "Never seen text number $i about frames";
			$t = AITP_Plugin::instance()->translator(); $t->translate(array("Warm up text"), "en_US", "ja", microtime(true) + 20);
			$n = $wpdb->num_queries; $r = null; for ($i = 0; $i < 3; $i++) $r = $t->translate($texts, "en_US", "fr_FR", microtime(true) + 20); $q = $wpdb->num_queries - $n;
			echo wp_json_encode(array("queries_each" => $q / 3, "failed" => array_count_values($r["failed"]), "lines" => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}aitp_log WHERE event = 'call'")));` );
		record( 'spend: page views at the limit are cheap', cheap, {
			few_queries: cheap.queries_each <= 12,
			nothing_translated: cheap.failed.month_cap === 120,
			one_log_line_per_language: cheap.lines === 2,
		} );

		// 5. Two processes recording at the same moment: nothing is lost.
		ev( 'delete_option("aitp_usage"); echo "{}";' );
		const at = Date.now() / 1000 + 12;
		const add = ( l ) => new Promise( ( ok, no ) => execFile( DIR + '/wp.sh', [ 'eval', `while (microtime(true) < ${ at }) usleep(1000); $late = microtime(true) - ${ at }; $u = new AITP_WP_Usage(); for ($i = 0; $i < 300; $i++) { $u->add('${ l }', array('input' => 1000, 'output' => 100, 'requests' => 1)); } echo wp_json_encode(array('late' => round($late, 2)));` ], ( e, out ) => e ? no( e ) : ok( json( out ) ) ) );
		const both = await Promise.all( [ add( 'fr_FR' ), add( 'ja' ) ] );
		const rec = ev( '$a = get_option("aitp_usage"); $d = end($a); echo wp_json_encode(array("fr" => $d["fr_FR"]["requests"], "ja" => $d["ja"]["requests"], "usd" => AITP_Spend::month(), "want" => 600 * AITP_Home_Logic::cost(array("input" => 1000, "output" => 100), AITP_Spend::price())));' );
		record( 'spend: two processes recording at once lose nothing', { both, rec }, {
			started_together: both.every( ( b ) => b.late < 0.1 ),
			all_counted: rec.fr === 300 && rec.ja === 300,
			amount_right: Math.abs( rec.usd - rec.want ) < 1e-6,
		} );
		}

		ev( 'global $wpdb; update_option("aitp_usage", $in["usage"]); update_option("aitp_settings", $in["settings"]); foreach (array("queue","audit","repair","batches") as $t) $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_$t"); foreach (array("aitp_queue_state","aitp_queue_sync","aitp_audit_state","aitp_autofix_state","aitp_autofix_settings","aitp_fixall") as $o) delete_option($o); echo "{}";', keep );
	},

	// Pro tools (0.7.0): commands, log filter and download, links in the review list, caches that
	// only clear as a whole, model abilities in words, servers without curl.
	async tools() {
		const b64 = ( v ) => Buffer.from( JSON.stringify( v ) ).toString( 'base64' );
		const ev = ( php, v ) => json( wp( 'eval', `$in = json_decode(base64_decode('${ b64( v === undefined ? null : v ) }'), true); ${ php }` ) );
		const tryWp = ( ...x ) => { try { return { ok: true, out: wp( ...x ) }; } catch ( e ) { return { ok: false, out: String( e.stdout || '' ) + String( e.stderr || '' ).split( '\n' ).filter( ( l ) => ! /Container /.test( l ) ).join( ' ' ) }; } };
		const ADMIN = 'http://localhost:8088/wp-admin/';
		const cookie = ev( '$u = get_users(array("role" => "administrator", "number" => 1))[0]; $e = time() + 3600; echo wp_json_encode(array("c" => LOGGED_IN_COOKIE . "=" . rawurlencode(wp_generate_auth_cookie($u->ID, $e, "logged_in")) . "; " . AUTH_COOKIE . "=" . rawurlencode(wp_generate_auth_cookie($u->ID, $e, "auth"))));' ).c;
		const unesc = ( s ) => s.replace( /&#0?38;|&amp;/g, '&' ).replace( /&#0?39;|&#x27;/g, "'" ).replace( /&quot;/g, '"' );
		const get = async ( path ) => ( await fetchRetry( /^http/.test( path ) ? path : ADMIN + path, { headers: { cookie } } ) ).text();
		const tab = ( t, q = '' ) => get( `options-general.php?page=aitp&tab=${ t }${ q }` );
		const keep = ev( 'echo wp_json_encode(array("settings" => get_option("aitp_settings"), "tz" => get_option("timezone_string"), "mt" => get_option("trp_machine_translation_settings")));' );
		await reset();

		// 1. Commands: a look at everything, clear errors, nothing changed without a yes.
		const st = json( wp( 'aitp', 'status' ) );
		const typo = tryWp( 'aitp', 'queue', 'strat' );
		wp( 'aitp', 'queue', 'sync' );
		const rows = () => ev( 'global $wpdb; echo wp_json_encode(array("n" => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}aitp_queue")));' ).n;
		const n0 = rows();
		const noYes = tryWp( 'aitp', 'queue', 'clear', NO_YES );
		const n1 = rows();
		wp( 'aitp', 'queue', 'clear' );
		const n2 = rows();
		const noYes2 = [ [ 'audit', 'rollback', '123' ], [ 'journal', 'undo' ], [ 'map', 'clear' ] ].map( ( x ) => tryWp( 'aitp', ...x, NO_YES ) );
		const test1 = tryWp( 'aitp', 'test', '--lang=fr_FR' );
		const testBad = tryWp( 'aitp', 'test', '--lang=xx_XX' );
		const doc = tryWp( 'aitp', 'doctor' );
		record( 'tools: commands show everything, refuse typos and ask before changing data', { version: st.version, langs: st.languages.length, typo: typo.out.trim().slice( 0, 90 ), n0, n1, n2, noYes: noYes.out.trim().slice( 0, 90 ), test1: test1.out.slice( 0, 80 ), doctor: doc.out.trim().split( '\n' ).pop() }, {
			status_is_complete: st.engine_selected === true && st.languages.length === 6 && st.today.limit === 1000000 && 'spent' in st.month_usd && st.state.status === 'closed',
			typo_is_an_error: ! typo.ok && /Unknown action "strat"/.test( typo.out ),
			nothing_cleared_without_yes: ! noYes.ok && /--yes/.test( noYes.out ) && n0 > 0 && n1 === n0,
			cleared_with_yes: n2 === 0,
			others_ask_too: noYes2.every( ( r ) => ! r.ok && /--yes/.test( r.out ) ),
			test_translates: test1.ok && /^ok\s+fr_FR/m.test( test1.out ),
			unknown_language_refused: ! testBad.ok && /Not a language of this site/.test( testBad.out ),
			doctor_checks: doc.ok && /^ok\s+tp /m.test( doc.out ) && /0 to fix first/.test( doc.out ),
		} );

		// 2. Switch and switch back from the command line, like the buttons.
		ev( 'foreach (array("demo-old-engine.php", "engine.php") as $f) { wp_mkdir_p(WP_PLUGIN_DIR . "/demo-old-engine"); copy(WP_PLUGIN_DIR . "/ai-translator-for-translatepress/dev/e2e/demo-old-engine/" . $f, WP_PLUGIN_DIR . "/demo-old-engine/" . $f); } echo "{}";' );
		wp( 'plugin', 'activate', 'demo-old-engine' );
		const engine = () => ev( '$m = get_option("trp_machine_translation_settings"); echo wp_json_encode(array("e" => $m["translation-engine"]));' ).e;
		ev( '$m = get_option("trp_machine_translation_settings"); $m["translation-engine"] = "demo_old"; update_option("trp_machine_translation_settings", $m); echo "{}";' );
		const old = ev( 'echo wp_json_encode(get_option("trp_machine_translation_settings"));' );
		wp( 'aitp', 'test' );
		const sw0 = tryWp( 'aitp', 'switch' );
		const e0 = engine();
		const sw1 = tryWp( 'aitp', 'switch', '--yes' );
		const e1 = engine();
		const sw2 = tryWp( 'aitp', 'switch-back', '--yes' );
		const back = ev( 'echo wp_json_encode(get_option("trp_machine_translation_settings"));' );
		record( 'tools: switch and switch back from the command line', { sw0: sw0.out.trim().slice( 0, 120 ), e0, sw1: sw1.out.trim().slice( 0, 90 ), e1, sw2: sw2.out.trim().slice( 0, 120 ) }, {
			asks_first: ! sw0.ok && /--yes/.test( sw0.out ) && e0 === 'demo_old',
			switched: sw1.ok && e1 === 'aitp',
			back_exactly: sw2.ok && JSON.stringify( back ) === JSON.stringify( old ),
		} );
		tryWp( 'plugin', 'deactivate', 'demo-old-engine' );
		ev( 'require_once ABSPATH . "wp-admin/includes/file.php"; WP_Filesystem(); global $wp_filesystem; $wp_filesystem->rmdir(WP_PLUGIN_DIR . "/demo-old-engine", true); update_option("trp_machine_translation_settings", $in); foreach (array("aitp_onboarding", "aitp_switched", "aitp_switch_backup", "aitp_selfcheck", "aitp_mt_paused") as $o) delete_option($o); echo "{}";', keep.mt );

		// 3. The log: filter, site time, download without keys.
		ev( 'global $wpdb; $t = $wpdb->prefix . "aitp_log"; $wpdb->query("TRUNCATE $t"); update_option("timezone_string", "Asia/Shanghai"); $l = new AITP_WP_Log(); $l->log("info", "call", array("target" => "fr_FR", "items" => 3)); $l->log("error", "request", array("target" => "ja", "message" => "=1+1 for " . AITP_Settings::api_key() . " at https://x.example/?aitp_nc=deadbeef&a=1")); $l->log("notice", "sitemap_record", array("n" => 2)); for ($i = 0; $i < 70; $i++) $l->log("notice", "queue_sync", array("i" => $i)); $wpdb->query("UPDATE $t SET created_at = \'2026-12-22 20:00:00\'"); echo "{}";' );
		const s0 = await tab( 'status' );
		const s1 = await tab( 'status', '&log_level=error' );
		const s2 = await tab( 'status', '&log_topic=pages&log_page=2' );
		const s3 = await tab( 'status', '&log_topic=nonsense%27&log_lang=fr_FR' );
		const lines = ( h ) => ( h.match( /<tr class="aitp-level-/g ) || [] ).length;
		const csv = await get( unesc( ( s0.match( /href="([^"]*action=aitp_export_log[^"]*)"/ ) || [] )[ 1 ] || '' ) );
		const csvErr = await get( unesc( ( s1.match( /href="([^"]*action=aitp_export_log[^"]*)"/ ) || [] )[ 1 ] || '' ) );
		const noNonce = await fetchRetry( ADMIN + 'admin-post.php?action=aitp_export_log', { headers: { cookie } } );
		const key = ev( 'echo wp_json_encode(array("k" => AITP_Settings::api_key()));' ).k;
		record( 'tools: the log can be filtered and downloaded without keys', { all: lines( s0 ), errors: lines( s1 ), page2: lines( s2 ), lang: lines( s3 ), csv: csv.split( '\n' ).length, noNonce: noNonce.status }, {
			first_page_and_older: lines( s0 ) === 60 && s0.includes( '较早的' ) && ! s0.includes( '较新的' ),
			filter_by_level: lines( s1 ) === 1 && /<option value="error" selected/.test( s1.replace( /\s+selected='selected'/g, ' selected' ) ),
			filter_and_pages: lines( s2 ) === 10 && s2.includes( '较新的' ),
			unknown_value_ignored: lines( s3 ) === 1,
			site_time: s0.includes( '2026-12-23 04:00:00' ) && s0.includes( '时间（Asia/Shanghai）' ),
			names_of_languages: s1.includes( '日语 (ja)' ),
			download_is_everything: csv.trim().split( '\n' ).length === 74 && csv.includes( '2026-12-23 04:00:00' ),
			download_follows_the_filter: csvErr.trim().split( '\n' ).length === 2,
			no_key_no_signature: ! csv.includes( key ) && ! csv.includes( 'deadbeef' ) && csv.includes( '[redacted]' ),
			needs_the_nonce: noNonce.status === 403,
		} );
		ev( 'update_option("timezone_string", $in); global $wpdb; $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_log"); echo "{}";', keep.tz );

		// 4. The review list leads to the page and the editor; ids are unique and fields have names.
		await visit( 'fr_FR', 'okay-home' );
		const rv = ev( 'global $wpdb; $d = $wpdb->prefix . "trp_dictionary_en_us_fr_fr"; $r = $wpdb->get_row("SELECT d.original, d.translated FROM $d d JOIN {$wpdb->prefix}trp_original_meta m ON m.original_id = d.original_id AND m.meta_key = \'post_parent_id\' WHERE d.translated <> \'\' LIMIT 1"); $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_review"); foreach (array($r->original, "A text on no page at all.") as $i => $o) $wpdb->insert($wpdb->prefix . "aitp_review", array("source_locale" => "en_US", "target_locale" => "fr_FR", "original" => $o, "original_hash" => sha1($o), "translation" => "x$i", "translation_hash" => sha1("x$i"), "flags" => "brand_added", "saved" => 1, "status" => "open", "created_at" => current_time("mysql", true))); echo wp_json_encode(array("o" => $r->original));' );
		// A finding too: the forms of the audit tab only show when there is something to repair.
		ev( 'global $wpdb; $r = $wpdb->get_row("SELECT id, original, translated FROM {$wpdb->prefix}trp_dictionary_en_us_fr_fr WHERE status = 1 AND translated <> \'\' LIMIT 1"); $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_audit"); $wpdb->insert($wpdb->prefix . "aitp_audit", array("kind" => "dictionary", "lang" => "fr_FR", "row_id" => $r->id, "original_hash" => sha1($r->original), "translated_hash" => sha1($r->translated), "severity" => "error", "codes" => "shift", "details" => "", "state" => "open", "tier" => "a", "updated_at" => current_time("mysql", true))); echo "{}";' );
		const r1 = await tab( 'review' );
		const editor = unesc( ( r1.match( /href="([^"]*trp-edit-translation=true[^"]*)"/ ) || [] )[ 1 ] || '' );
		const ed = editor ? await fetchRetry( editor, { headers: { cookie } } ) : { status: 0 };
		const tabs = {};
		for ( const t of [ 'settings', 'status', 'queue', 'review', 'audit', 'pages', 'sitemap' ] ) {
			const h = await tab( t );
			const body = h.slice( h.indexOf( 'class="wrap aitp-wrap' ) );
			const ids = [ ...body.matchAll( / id=["']([^"']+)["']/g ) ].map( ( m ) => m[ 1 ] );
			const fors = [ ...body.matchAll( /<label[^>]* for="([^"]+)"/g ) ].map( ( m ) => m[ 1 ] );
			const bare = body.replace( /<label[\s\S]*?<\/label>/g, '' ).match( /<(?:input|select|textarea)\b[^>]*>/g ) || [];
			tabs[ t ] = {
				fields: [ ...body.matchAll( / name="([a-z_]+)"/g ) ].map( ( m ) => m[ 1 ] ).filter( ( x, i, l ) => l.indexOf( x ) === i ),
				dup: ids.filter( ( x, i ) => ids.indexOf( x ) !== i ),
				unnamed: bare.filter( ( x ) => ! /type=["'](hidden|submit)["']/.test( x ) && ! /aria-label/.test( x ) && ! fors.includes( ( x.match( / id="([^"]+)"/ ) || [] )[ 1 ] ) ).map( ( x ) => x.slice( 0, 90 ) ),
				errors: /Fatal error|wp-die-message|<b>(Warning|Notice|Deprecated)<\/b>/.test( h ),
			};
		}
		record( 'tools: the review list leads to the page; every field has a name', { editor, status: ed.status, tabs }, {
			link_to_the_editor: /\/fr\/[^?]*\?trp-edit-translation=true/.test( editor ) && ed.status === 200,
			page_link_too: r1.includes( '看这一页' ),
			unknown_page_has_a_way: /trp-string-translation=true/.test( r1 ),
			no_duplicate_ids: Object.values( tabs ).every( ( x ) => x.dup.length === 0 ),
			audit_forms_shown: tabs.audit.fields.includes( 'only_pages' ),
			every_field_named: Object.values( tabs ).every( ( x ) => x.unnamed.length === 0 ),
			no_php_errors: Object.values( tabs ).every( ( x ) => ! x.errors ),
		} );
		ev( 'global $wpdb; $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_review"); $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_audit"); echo "{}";' );

		// 5. Caches that only clear as a whole: once, when translations have been quiet for a while.
		const whole = ev( `
			define("BREEZE_VERSION", "0"); $n = 0; add_action("breeze_clear_all_cache", function () use (&$n) { $n++; });
			class WpeCommon { public static $n = 0; public static function purge_varnish_cache() { self::$n++; } }
			define("KINSTA_CACHE_ZONE", "x");
			$cf = 0; define("CLOUDFLARE_PLUGIN_DIR", "/x"); $cfo = get_option("plugin_specific_cache", null); update_option("plugin_specific_cache", array("id" => "plugin_specific_cache", "value" => "off")); foreach (apply_filters("cloudflare_purge_everything_actions", array("switch_theme")) as $a) if ($a !== "switch_theme") add_action($a, function () use (&$cf) { $cf++; });
			AITP_Cache_Purge::clear();
			$out = array("cf_off" => AITP_Cache_Purge::detected());
			update_option("plugin_specific_cache", array("id" => "plugin_specific_cache", "value" => "on"));
			$out["found"] = AITP_Cache_Purge::detected();
			for ($i = 0; $i < 3; $i++) AITP_Cache_Purge::urls(array("http://localhost:8088/fr/p$i/"));
			$out["after_urls"] = $n; $out["planned"] = (int) wp_next_scheduled("aitp_purge_whole") - time();
			wp_clear_scheduled_hook("aitp_purge_whole"); AITP_Cache_Purge::whole_tick();
			$out["too_early"] = $n; $out["again"] = (int) wp_next_scheduled("aitp_purge_whole") - time();
			update_option("aitp_purge_whole", array("first" => time() - 900, "last" => time() - 700)); AITP_Cache_Purge::whole_tick();
			$out["quiet"] = array($n, WpeCommon::$n, $cf); $out["left"] = get_option("aitp_purge_whole", "none"); $out["planned_after"] = wp_next_scheduled("aitp_purge_whole");
			update_option("aitp_purge_whole", array("first" => time() - 7300, "last" => time() - 5)); AITP_Cache_Purge::whole_tick(); $out["busy_for_hours"] = $n;
			$out["site"] = AITP_Cache_Purge::site("test"); $out["after_site"] = $n;
			if ($cfo === null) delete_option("plugin_specific_cache"); else update_option("plugin_specific_cache", $cfo);
			echo wp_json_encode($out);` );
		record( 'tools: caches that only clear as a whole are cleared once translating pauses', whole, {
			cloudflare_only_when_it_listens: whole.cf_off.whole.join() === 'Breeze,WP Engine' && whole.cf_off.whole_only.includes( 'Cloudflare' ),
			told_apart: whole.found.whole.join() === 'Breeze,Cloudflare,WP Engine' && whole.found.whole_only.join() === 'Kinsta',
			not_after_every_page: whole.after_urls === 0 && whole.planned > 500 && whole.planned <= 600,
			waits_until_quiet: whole.too_early === 0 && whole.again > 400,
			cleared_once: whole.quiet.join() === '1,1,1' && whole.left === 'none' && whole.planned_after === false,
			at_the_latest_after_two_hours: whole.busy_for_hours === 2,
			wide_changes_clear_at_once: whole.after_site === 3 && whole.site.manual === true,
		} );
		ev( 'AITP_Cache_Purge::clear(); echo "{}";' );

		// 6. What the connection test found out, in words; an address inside the own network is pointed out.
		const h6 = await tab( 'settings' );
		await fetchRetry( ADMIN + 'admin-post.php', { method: 'POST', redirect: 'manual', headers: { cookie, referer: ADMIN }, body: new URLSearchParams( { action: 'aitp_test', _wpnonce: ( h6.match( /value="aitp_test"><input type="hidden" name="_wpnonce" value="([a-z0-9]+)"/ ) || [] )[ 1 ] || '' } ) } );
		const h7 = await tab( 'settings' );
		const box = ( h7.match( /<ul class="aitp-caps">([\s\S]*?)<\/ul>/ ) || [ '', '' ] )[ 1 ];
		record( 'tools: abilities of the model in words, private address pointed out', { box: box.replace( /<[^>]+>/g, ' ' ).trim() }, {
			three_lines_in_words: ( box.match( /<li>/g ) || [] ).length === 3 && ! /schema|thinking_|json/i.test( box ),
			private_address: h7.includes( '这个地址在你自己的内部网络里' ),
		} );

		// 7. Without curl's parallel mode: one request after the other, each looking at the clock first.
		const php = '$t = new AITP_WP_Transport(); $s = AITP_Settings::get(); $u = AITP_Settings::effective_base_url() . "/models/x:generateContent"; $q = array(); foreach (array("a","b","c") as $k) $q[$k] = array("url" => $u, "headers" => array("Content-Type" => "application/json"), "body" => "{}", "timeout" => 10, "not_after" => microtime(true) + ($k === "a" ? 10 : 0.002)); $r = $t->send($q, 3); echo wp_json_encode(array("multi" => function_exists("curl_multi_init"), "types" => array_map(function ($x) { return (string) $x["error_type"]; }, $r), "n" => count($r)));';
		const noCurl = json( execFileSync( 'docker', [ 'compose', '--profile', 'cli', 'run', '--rm', '-T', '--entrypoint', 'php', 'cli', '-d', 'disable_functions=curl_multi_init', '/usr/local/bin/wp', 'eval', php ], { cwd: DIR, encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] } ) );
		const withCurl = ev( php );
		record( 'tools: without parallel requests nothing is sent after the time is up', { noCurl, withCurl }, {
			one_after_the_other: noCurl.multi === false && noCurl.types.a !== 'skipped' && noCurl.types.b === 'skipped' && noCurl.types.c === 'skipped' && noCurl.n === 3,
			parallel_as_before: withCurl.multi === true && Object.values( withCurl.types ).every( ( x ) => x !== 'skipped' ),
		} );
		ev( 'update_option("aitp_settings", $in["settings"]); update_option("trp_machine_translation_settings", $in["mt"]); echo "{}";', keep );
	},
	// 0.7.0 (2026-12-23): what older engines left behind and a rule repairs — a number cut off at
	// the start of a translation, a full stop added after its own. No AI, nothing to pay, backed
	// up and rolled back like any repair.
	async quickfix() {
		const b64 = ( v ) => Buffer.from( JSON.stringify( v ) ).toString( 'base64' );
		const ev = ( php, v ) => json( wp( 'eval', `$in = json_decode(base64_decode('${ b64( v === undefined ? null : v ) }'), true); ${ php }` ) );
		const ADMIN = 'http://localhost:8088/wp-admin/';
		const cookie = ev( '$u = get_users(array("role" => "administrator", "number" => 1))[0]; $e = time() + 3600; echo wp_json_encode(array("c" => LOGGED_IN_COOKIE . "=" . rawurlencode(wp_generate_auth_cookie($u->ID, $e, "logged_in")) . "; " . AUTH_COOKIE . "=" . rawurlencode(wp_generate_auth_cookie($u->ID, $e, "auth"))));' ).c;
		const page = async () => ( await fetchRetry( ADMIN + 'options-general.php?page=aitp', { headers: { cookie } } ) ).text();
		const tools = async ( tab ) => ( await fetchRetry( ADMIN + 'options-general.php?page=aitp&tab=' + tab, { headers: { cookie } } ) ).text();
		const nonce = ( html ) => ( html.match( /name="_wpnonce" value="([a-z0-9]+)"/ ) || [] )[ 1 ] || '';
		const post = async ( html, fields ) => ( await fetchRetry( ADMIN + 'admin-post.php', { method: 'POST', redirect: 'manual', headers: { cookie, referer: ADMIN + 'options-general.php?page=aitp' }, body: new URLSearchParams( { action: 'aitp_home', _wpnonce: nonce( html ), ...fields } ) } ) ).headers.get( 'location' ) || '';
		const text = ( html ) => html.replace( /<(style|script)\b[\s\S]*?<\/\1>/g, ' ' ).replace( /<[^>]+>/g, ' ' ).replace( /\s+/g, ' ' );
		const a = ( ...x ) => json( wp( 'aitp', 'audit', ...x ) );
		const seedc = ( m ) => json( wp( 'eval-file', '/e2e/quick-seed.php', m ) );
		const CLEAR = 'global $wpdb; foreach (array("queue","audit","repair","batches","protect") as $t) $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_$t"); foreach (array("aitp_queue_settings","aitp_queue_state","aitp_queue_lock","aitp_audit_state","aitp_audit_settings","aitp_autofix_state","aitp_autofix_settings","aitp_autofix_lock","aitp_fixall","aitp_recheck","aitp_usage") as $o) delete_option($o); echo "{}";';
		const keep = ev( 'echo wp_json_encode(array("usage" => get_option("aitp_usage", array()), "settings" => get_option("aitp_settings"), "onb" => get_option("aitp_onboarding")));' );
		const QUICK = [ 'lead', 'decimal', 'thousand', 'period', 'both', 'page1', 'page2', 'page3' ]; // Repaired, nothing wrong left.
		const KEPT = [ 'changed', 'accepted', 'manual', 'good' ]; // Never touched.

		await reset();
		ev( CLEAR );
		ev( 'delete_option("aitp_onboarding"); echo "{}";' );
		for ( const l of [ 'ja', 'fr_FR' ] ) for ( const p of [ 'okay-article', 'okay-home' ] ) await visit( l, p );
		const seed = seedc( 'seed' ).rows;
		// After the check one row is edited by somebody, and one is put on the accepted list.
		const scan1 = a( 'scan', '--minutes=5' );
		ev( 'global $wpdb; $wpdb->update($wpdb->prefix . "trp_dictionary_en_us_ja", array("translated" => "柔軟なフレームは曲げても元に戻ります。."), array("id" => (int) $in["changed"]["id"])); file_put_contents(WP_CONTENT_DIR . "/e2e-state/quick-acc.json", wp_json_encode(array("rows" => array(array("language" => "ja", "id" => (int) $in["accepted"]["id"], "original" => $in["accepted"]["original"], "new" => $in["accepted"]["bad"], "table" => "dictionary"))))); echo "{}";', seed );
		a( 'protect', '/var/www/html/wp-content/e2e-state/quick-acc.json', '--label=quick e2e' );
		let c = seedc( 'check' );
		const sums = () => ev( 'global $wpdb; $o = array(); foreach (array("ja", "fr_fr", "de_de", "ar", "es_mx", "pt_br") as $l) { $t = $wpdb->prefix . "trp_dictionary_en_us_" . $l; $o[$l] = md5(implode("\n", $wpdb->get_col("SELECT CONCAT(id, \'|\', status, \'|\', MD5(translated)) FROM $t ORDER BY id"))); } echo wp_json_encode($o);' );
		const before = sums();
		const found = Object.fromEntries( Object.entries( c.rows ).map( ( [ k, v ] ) => [ k, v.finding ] ) );
		record( 'quick fix: the check finds what a rule repairs, as wrong for sure', { scan: scan1.counts.open, found, quick: c.quick, only: c.quick_only }, {
			number_at_start: [ 'lead', 'decimal', 'thousand' ].every( ( k ) => found[ k ] === 'open:a:number_mismatch,lead_lost' ),
			doubled_full_stop: [ 'period', 'page1', 'page2', 'page3' ].every( ( k ) => found[ k ] === 'open:a:extra_period' ) && found.both === 'open:a:number_mismatch,lead_lost,extra_period',
			with_something_else: found.more === 'open:a:too_long,extra_period',
			manual_and_good_not_listed: found.manual === '' && found.good === '',
			pages_seeded: [ 'page1', 'page2', 'page3', 'ai1', 'ai2' ].every( ( k ) => seed[ k ] ),
			english_is_for_the_ai: /^open:a:/.test( found.ai1 ) && ! /lead_lost|extra_period/.test( found.ai1 ),
			counted: c.quick === 10 && c.quick_only === 9 && found.accepted === 'accepted:a:extra_period', // "changed" is still listed as it was found.
		} );

		// 1. Without --yes nothing is changed; with it, no request goes to the AI.
		await mockResetOnly();
		const dry = a( 'quick-fix' );
		const same = JSON.stringify( sums() ) === JSON.stringify( before );
		const run = a( 'quick-fix', '--yes' );
		c = seedc( 'check' );
		const sent = ( await mockStats() ).requests;
		const info = ev( 'echo wp_json_encode((object) AITP_Audit::batches());' );
		const bid = String( run.batches[ 0 ] );
		const pro = await tools( 'audit' );
		record( 'quick fix: repairs by rule, without the AI', { dry, run, sent, batch: info[ bid ], rows: Object.fromEntries( Object.entries( c.rows ).map( ( [ k, v ] ) => [ k, ( v.is_fixed ? 'fixed ' : v.is_bad ? 'as it was ' : 'other ' ) + v.finding ] ) ) }, {
			count_only_changes_nothing: dry.changed === 0 && dry.repairable_by_rule === 10 && same,
			repaired: QUICK.every( ( k ) => c.rows[ k ].is_fixed && c.rows[ k ].status === 1 && c.rows[ k ].finding.startsWith( 'fixed:' ) && String( c.rows[ k ].batch ) === bid ),
			other_fault_stays_open: c.rows.more.is_fixed && c.rows.more.finding === 'open:a:too_long',
			edited_accepted_manual_good_kept: c.rows.changed.finding.startsWith( 'changed:' ) && c.rows.changed.text.endsWith( '。.' ) && c.rows.accepted.is_bad && c.rows.accepted.finding.startsWith( 'accepted:' ) && c.rows.manual.is_bad && c.rows.manual.status === 2 && c.rows.good.is_bad,
			english_untouched: c.rows.ai1.is_bad && c.rows.ai2.is_bad,
			numbers: run.changed === 9 && run.nothing_wrong_left === 8 && run.skipped.changed === 1 && run.more === false,
			no_ai_request: sent === 0,
			one_batch_recorded: run.batches.length === 1 && info[ bid ].quick === 1 && info[ bid ].reset === 9 && info[ bid ].state === 'done',
			shown_in_the_tools: pro.includes( '#' + bid ) && /repaired by rule, no AI|按规则修的，没用 AI/.test( pro ),
		} );

		// 2. Rolled back: every row is what it was, byte for byte, and listed again.
		const rb = a( 'rollback', bid );
		c = seedc( 'check' );
		const back = sums();
		const again = a( 'quick-fix', '--yes' );
		const c2 = seedc( 'check' );
		const rb2 = a( 'rollback', String( again.batches[ 0 ] ) );
		record( 'quick fix: a rollback puts every row back exactly', { rb, again, rb2 }, {
			restored: rb.restored === 9 && Object.keys( rb.skipped ).length === 0,
			byte_for_byte: [ ...QUICK, 'more' ].every( ( k ) => c.rows[ k ].md5 === c.rows[ k ].bad_md5 ) && back.de_de === before.de_de && back.ar === before.ar && back.es_mx === before.es_mx && back.fr_fr === before.fr_fr,
			listed_again: [ 'period', 'page1' ].every( ( k ) => c.rows[ k ].finding === 'open:a:extra_period' ) && c.rows.lead.finding === 'open:a:number_mismatch,lead_lost' && c.rows.more.finding === 'open:a:too_long,extra_period',
			repaired_again: again.changed === 9 && QUICK.every( ( k ) => c2.rows[ k ].is_fixed ),
			and_back_again: rb2.restored === 9 && JSON.stringify( sums() ) === JSON.stringify( back ),
		} );

		// 3. "Fix them all" on the home page: says what is free, repairs those first, then the AI
		// repairs the rest; one click undoes both.
		setOpt( { month_cap: '' } );
		const h1 = await page();
		const t1 = text( h1 );
		// The good translations of the first visit are still in the cache: without this the AI is
		// not asked at all (on a real site the wrong ones come from another engine).
		ev( 'global $wpdb; $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_cache"); echo "{}";' );
		await mockResetOnly();
		await post( h1, { do: 'fixall' } );
		const first = ev( 'AITP_Autofix::step(20); $s = AITP_Autofix::state(); echo wp_json_encode(array("status" => $s["status"], "quick" => $s["quick"], "batch" => $s["batch"] ? (int) $s["batch"]["id"] : 0, "fx" => AITP_Fixall::get(), "stage" => AITP_Fixall::stage()));' );
		const run2 = json( wp( 'aitp', 'autofix', 'run', '--ignore-rate', '--minutes=10' ) );
		const end = ev( '$s = AITP_Autofix::state(); echo wp_json_encode(array("status" => $s["status"], "reason" => $s["reason"], "fx" => AITP_Fixall::get(), "stage" => AITP_Fixall::stage(), "history" => array_map(function ($e) { return array($e["lang"], (int) $e["reset"], (int) $e["ok"], $e["result"]); }, (array) $s["history"]), "batches" => array_map(function ($b) { return array(empty($b["quick"]) ? "ai" : "rule", (int) $b["auto"], (int) $b["reset"]); }, array_values(AITP_Audit::batches((int) AITP_Fixall::get()["since"])))));' );
		const c3 = seedc( 'check' );
		const sent3 = ( await mockStats() ).requests;
		const h2 = await page();
		const t2 = text( h2 );
		record( 'quick fix: "fix them all" repairs these first and for free, then the AI does the rest', { said: ( t1.match( /确定翻错的有[^。]*。[^。]*。/ ) || [ '' ] )[ 0 ].slice( 0, 200 ), first, end, sent3, said_after: ( t2.match( /其中[^。]*没用 AI[^。]*。/ ) || [ '' ] )[ 0 ] }, {
			card_says_what_is_free: /其中 8 段按固定规则就能修好/.test( t1 ) && /修好费用/.test( t1 ), // The ninth has another fault too: the AI is paid for it.
			rule_repairs_first: first.quick && first.quick.done === 1 && first.quick.fixed === 8 && first.fx.quick === 8 && first.fx.fixed >= 8,
			all_repaired: QUICK.every( ( k ) => c3.rows[ k ].is_fixed ) && c3.rows.ai1.is_fixed && c3.rows.ai2.is_fixed,
			ai_only_for_the_rest: sent3 > 0 && end.batches.some( ( b ) => b[ 0 ] === 'rule' && b[ 1 ] === 1 && b[ 2 ] === 9 ) && end.batches.some( ( b ) => b[ 0 ] === 'ai' ) && end.history.every( ( h ) => h[ 1 ] <= 3 ),
			kept_rows_kept: c3.rows.accepted.is_bad && c3.rows.manual.is_bad && c3.rows.manual.status === 2 && c3.rows.good.is_bad && c3.rows.changed.text.endsWith( '。.' ),
			done: end.stage === 'done' && end.fx.quick === 8 && end.fx.fixed >= 10,
			card_says_so_after: /其中 8 段是按固定规则修好的/.test( t2 ),
		} );

		// 4. One undo for both kinds.
		await post( h2, { do: 'fix_undo' } );
		for ( let i = 0; i < 6 && ev( 'echo wp_json_encode(array("s" => AITP_Fixall::stage()));' ).s !== 'undone'; i++ ) await post( await page(), { do: 'fix_undo' } );
		const c4 = seedc( 'check' );
		const after = sums();
		record( 'quick fix: undoing the repair undoes both kinds', { stage: ev( 'echo wp_json_encode(array("s" => AITP_Fixall::stage()));' ).s, tables_changed: Object.keys( after ).filter( ( l ) => after[ l ] !== back[ l ] ), rows: Object.fromEntries( Object.entries( c4.rows ).map( ( [ k, v ] ) => [ k, v.md5 === v.bad_md5 ] ) ) }, {
			undone: ev( 'echo wp_json_encode(array("s" => AITP_Fixall::stage()));' ).s === 'undone',
			byte_for_byte: [ ...QUICK, 'more', 'ai1', 'ai2' ].every( ( k ) => c4.rows[ k ].md5 === c4.rows[ k ].bad_md5 ),
			// French pages were opened for the AI: other texts on them may have been translated meanwhile.
			other_languages_as_before: [ 'ja', 'de_de', 'ar', 'es_mx', 'pt_br' ].every( ( l ) => after[ l ] === back[ l ] ),
		} );

		// 5. What an independent review found (2026-12-23): a row the AI once tried in vain still
		// counts when a rule repairs it; the count follows --lang; the page cache is cleared as soon
		// as the rule part is done; and rolling the rule repairs back stops the run.
		const WRONG = 'echo wp_json_encode(array("n" => array_sum(AITP_Fixall::wrong_by_lang())));';
		const w0 = ev( WRONG ).n;
		ev( 'global $wpdb; $wpdb->query($wpdb->prepare("UPDATE " . AITP_Schema::table("audit") . " SET codes = CONCAT(codes, \',auto_retried\') WHERE kind = \'dictionary\' AND lang = \'ja\' AND row_id = %d", (int) $in)); echo "{}";', seed.page1.id );
		const w1 = ev( WRONG ).n;
		const dryDe = a( 'quick-fix', '--lang=de_DE' );
		await post( await page(), { do: 'fixall' } );
		const s1 = ev( 'AITP_Autofix::step(5); $s = AITP_Autofix::state(); echo wp_json_encode(array("quick" => $s["quick"], "wide" => ! empty($s["run_wide"])));' );
		const c5a = seedc( 'check' );
		const rbq = a( 'rollback', String( s1.quick.batch ) );
		const s2 = ev( 'AITP_Autofix::step(20); $s = AITP_Autofix::state(); echo wp_json_encode(array("status" => $s["status"], "reason" => $s["reason"]));' );
		const c5 = seedc( 'check' );
		record( 'quick fix: counted although the AI once failed on it, cache cleared at once, a rollback stops the run', { w0, w1, dryDe, s1, rbq, s2 }, {
			counted_although_tried: w0 > 0 && w1 === w0,
			count_follows_the_language: dryDe.repairable_by_rule === 1 && dryDe.changed === 0,
			repaired_and_cache_cleared: s1.quick && s1.quick.done === 1 && s1.wide === false && QUICK.every( ( k ) => c5a.rows[ k ].is_fixed ),
			rolled_back: rbq.restored === 9,
			run_stops: s2.status === 'stopped' && s2.reason === 'rolled_back',
			rows_stay_as_they_were: QUICK.every( ( k ) => c5.rows[ k ].md5 === c5.rows[ k ].bad_md5 ),
		} );
		for ( let i = 0; i < 6 && ev( 'echo wp_json_encode(array("s" => AITP_Fixall::stage()));' ).s !== 'undone'; i++ ) await post( await page(), { do: 'fix_undo' } );

		wp( 'aitp', 'audit', 'unprotect', '--label=quick e2e' );
		ev( CLEAR );
		ev( 'update_option("aitp_usage", $in["usage"]); update_option("aitp_settings", $in["settings"]); if ($in["onb"]) { update_option("aitp_onboarding", $in["onb"], false); } else { delete_option("aitp_onboarding"); } echo "{}";', keep );
	},
	// 0.8.0: the owner's own AI tool takes packs of texts and hands in translations. A pretend
	// tool speaks the protocol; it makes the mistakes real ones make.
	async agent() {
		const { pseudo } = ( await import( '../mock-llm/server.js' ) ).default;
		const b64 = ( v ) => Buffer.from( JSON.stringify( v ) ).toString( 'base64' );
		const ev = ( php, v ) => json( wp( 'eval', `$in = json_decode(base64_decode('${ b64( v === undefined ? null : v ) }'), true); ${ php }` ) );
		const seedc = ( m ) => json( wp( 'eval-file', '/e2e/agent-seed.php', m ) );
		const ADMIN = 'http://localhost:8088/wp-admin/';
		const API = 'http://localhost:8088/wp-json/aitp/v1/mcp';
		const login = ( role ) => ev( `$u = get_users(array("role" => "${ role }", "number" => 1)); $u = $u ? $u[0] : get_user_by("id", wp_insert_user(array("user_login" => "e2e_${ role }", "user_pass" => wp_generate_password(), "role" => "${ role }"))); $e = time() + 7200; echo wp_json_encode(array("c" => LOGGED_IN_COOKIE . "=" . rawurlencode(wp_generate_auth_cookie($u->ID, $e, "logged_in")) . "; " . AUTH_COOKIE . "=" . rawurlencode(wp_generate_auth_cookie($u->ID, $e, "auth"))));` ).c;
		const cookie = login( 'administrator' );
		const page = async () => ( await fetchRetry( ADMIN + 'options-general.php?page=aitp', { headers: { cookie } } ) ).text();
		const text = ( html ) => html.replace( /<(style|script)\b[\s\S]*?<\/\1>/g, ' ' ).replace( /<[^>]+>/g, ' ' ).replace( /&#0?39;|&#8217;/g, "'" ).replace( /&quot;/g, '"' ).replace( /\s+/g, ' ' );
		const card = ( html ) => ( html.match( /<div class="aitp-card aitp-agent" id="aitp-agent"[\s\S]*?<div id="aitp-agent-connect"/ ) || [ '' ] )[ 0 ];
		const stage = ( html ) => ( card( html ).match( /data-stage="(\w*)"/ ) || [] )[ 1 ] || '';
		const nonce = ( html ) => ( html.match( /name="_wpnonce" value="([a-z0-9]+)"/ ) || [] )[ 1 ] || '';
		const post = async ( fields ) => {
			const html = await page();
			const r = await fetchRetry( ADMIN + 'admin-post.php', { method: 'POST', redirect: 'manual', headers: { cookie, referer: ADMIN + 'options-general.php?page=aitp' }, body: new URLSearchParams( { action: 'aitp_home', _wpnonce: nonce( html ), ...fields } ) } );
			return { status: r.status, to: r.headers.get( 'location' ) || '', type: r.headers.get( 'content-type' ) || '', body: r.status === 200 ? await r.text() : '' };
		};
		const ajax = async ( fields, c = cookie, n = null ) => {
			const r = await fetchRetry( ADMIN + 'admin-ajax.php', { method: 'POST', headers: { cookie: c, referer: ADMIN + 'options-general.php?page=aitp' }, body: new URLSearchParams( { action: 'aitp_home', _ajax_nonce: n === null ? nonce( await page() ) : n, ...fields } ) } );
			const t = await r.text();
			try { return { status: r.status, ...JSON.parse( t ) }; } catch ( e ) { return { status: r.status, raw: t.slice( 0, 200 ) }; }
		};
		// The protocol.
		let rid = 0;
		const raw = async ( body, headers = {}, method = 'POST' ) => {
			const r = await fetchRetry( API, { method, headers: { 'content-type': 'application/json', accept: 'application/json, text/event-stream', ...headers }, ...( method === 'POST' ? { body: typeof body === 'string' ? body : JSON.stringify( body ) } : {} ) } );
			const t = await r.text();
			let j = null;
			try { j = JSON.parse( t ); } catch ( e ) { /* no body */ }
			return { status: r.status, text: t, json: j, headers: r.headers };
		};
		const tool = async ( key, name, args = {} ) => {
			const r = await raw( { jsonrpc: '2.0', id: ++rid, method: 'tools/call', params: { name, arguments: args } }, { 'x-aitp-key': key, 'mcp-protocol-version': '2025-06-18' } );
			if ( ! r.json || ! r.json.result ) return { http: r.status, raw: r.text.slice( 0, 300 ) };
			return { ...JSON.parse( r.json.result.content[ 0 ].text ), isError: r.json.result.isError, bytes: r.text.length };
		};
		const good = ( p ) => p.items.map( ( i ) => ( { id: i.id, text: pseudo( i.text, p.language, p.keep || [] ) } ) );
		const st = () => json( wp( 'aitp', 'agent', 'status' ) );
		const T = ( l ) => `$wpdb->prefix . "trp_dictionary_en_us_${ l.toLowerCase() }"`;
		const CLEAR = 'global $wpdb; foreach (array("queue","audit","repair","batches","protect","tasks") as $t) $wpdb->query("TRUNCATE {$wpdb->prefix}aitp_$t"); foreach (array("aitp_queue_settings","aitp_queue_state","aitp_queue_lock","aitp_audit_state","aitp_audit_settings","aitp_autofix_state","aitp_autofix_settings","aitp_autofix_lock","aitp_fixall","aitp_recheck","aitp_usage","aitp_agent","aitp_agent_keys","aitp_agent_old","aitp_agent_todo","aitp_agent_lock","aitp_agent_count") as $o) delete_option($o); delete_transient("aitp_agent_badkey"); wp_clear_scheduled_hook("aitp_agent_purge"); echo "{}";';
		const keep = ev( 'echo wp_json_encode(array("usage" => get_option("aitp_usage", array()), "settings" => get_option("aitp_settings"), "onb" => get_option("aitp_onboarding")));' );

		await reset();
		ev( CLEAR );
		ev( 'delete_option("aitp_onboarding"); echo "{}";' );
		for ( const l of LANGS ) for ( const p of [ 'okay-home', 'okay-article', 'okay-product' ] ) await visit( l, p );
		const seed = seedc( 'seed' );
		wp( 'aitp', 'audit', 'scan', '--minutes=5' );
		const before = seedc( 'sums' );
		const c0 = seedc( 'check' );
		await mockResetOnly();

		// 1. Nobody connected: the address does not exist, the card offers to connect.
		const closed = await raw( { jsonrpc: '2.0', id: 1, method: 'initialize', params: {} } );
		const h0 = await page();
		const s0 = st();
		const h0b = await page();
		record( 'own AI: nothing is open before a tool is connected', { status: closed.status, todo: s0.todo, stage: stage( h0b ), card: text( card( h0b ) ).slice( 0, 260 ) }, {
			address_does_not_exist: closed.status === 404,
			card_offers_it: stage( h0 ) === 'none' && /连接我的 AI|Connect my AI/.test( card( h0 ) ),
			counted: ! s0.todo.counting && Object.values( s0.todo.new ).every( ( n ) => n > 0 ) && Object.values( s0.todo.fix ).reduce( ( a, b ) => a + b, 0 ) >= 15,
			numbers_on_the_card: new RegExp( Object.values( s0.todo.new ).reduce( ( a, b ) => a + b, 0 ).toLocaleString( 'en-US' ) ).test( text( card( h0b ) ) ),
			panel_waits_hidden: /id="aitp-agent-connect"[^>]*hidden/.test( h0 ),
			nothing_changed: JSON.stringify( seedc( 'sums' ) ) === JSON.stringify( before ),
		} );

		// 2. Connecting: only an administrator, with the page's own form.
		const sub = await ajax( { do: 'agent_connect', tool: 'codex' }, login( 'subscriber' ) );
		const bad = await ajax( { do: 'agent_connect', tool: 'codex' }, cookie, 'wrong' );
		const con = await ajax( { do: 'agent_connect', tool: 'claude' } );
		const key = con.data.key;
		const stored = ev( 'echo wp_json_encode(array("k" => get_option("aitp_agent_keys"), "all" => (int) $GLOBALS["wpdb"]->get_var($GLOBALS["wpdb"]->prepare("SELECT COUNT(*) FROM {$GLOBALS["wpdb"]->options} WHERE option_value LIKE %s", "%" . $in . "%"))));', key );
		const h1 = await page();
		record( 'own AI: connecting', { sub: sub.status, bad: bad.status, stage: stage( h1 ), stored: stored.k.map( ( k ) => Object.keys( k ).join() ) }, {
			subscriber_refused: sub.status === 403 && ! sub.success,
			wrong_form_refused: bad.status === 403,
			settings_shown: con.success && con.data.html.includes( 'claude mcp add --transport http --scope user translate-localhost' ) && con.data.html.includes( key ) && con.data.url === API,
			key_not_stored: /^aitp_[\w-]{43}$/.test( key ) && stored.all === 0 && ! JSON.stringify( stored.k ).includes( key ),
			card_waits: stage( h1 ) === 'waiting' && ! h1.includes( key ),
			listed_nowhere: ! ( await ( await fetchRetry( 'http://localhost:8088/wp-json/' ) ).text() ).includes( 'aitp' ),
		} );

		// 3. The protocol.
		const H = { 'x-aitp-key': key };
		const hello = ( v, client ) => ( { jsonrpc: '2.0', id: ++rid, method: 'initialize', params: { protocolVersion: v, capabilities: {}, clientInfo: { name: client, version: '9.9' } } } );
		const self = await raw( hello( '2025-06-18', 'aitp-selftest' ), H );
		const afterSelf = stage( await page() ) + ':' + ev( 'echo wp_json_encode(AITP_Agent::keys()[0]);' ).used;
		const init = await raw( hello( '2025-06-18', 'claude-code' ), H );
		const h2 = await page();
		const newer = await raw( hello( '2099-01-01', 'claude-code' ), H );
		const note = await raw( { jsonrpc: '2.0', method: 'notifications/initialized' }, H );
		const list = await raw( { jsonrpc: '2.0', id: 5, method: 'tools/list' }, H );
		const oldv = await raw( { jsonrpc: '2.0', id: 6, method: 'tools/list' }, { ...H, 'mcp-protocol-version': '2099-01-01' } );
		const get = await raw( null, H, 'GET' );
		const del = await raw( null, H, 'DELETE' );
		const junk = await raw( '{nonsense', H );
		const many = await raw( [ hello( '2025-06-18', 'x' ), hello( '2025-06-18', 'x' ) ], H );
		const unknown = await raw( { jsonrpc: '2.0', id: 7, method: 'resources/list' }, H );
		const notool = await raw( { jsonrpc: '2.0', id: 8, method: 'tools/call', params: { name: 'delete_everything', arguments: {} } }, H );
		const wrong = await tool( 'aitp_' + 'x'.repeat( 43 ), 'next' );
		const none = await tool( '', 'status' );
		const bearer = await raw( { jsonrpc: '2.0', id: 9, method: 'tools/call', params: { name: 'status', arguments: {} } }, { authorization: 'Bearer ' + key } );
		const h3 = await page();
		// A key that was valid once: the owner is told. One a stranger made up is not worth a word.
		const oldKey = ( await ajax( { do: 'agent_connect', tool: 'codex' } ) ).data.key;
		await post( { do: 'agent_off', id: ev( 'echo wp_json_encode(array("id" => array_values(array_filter(AITP_Agent::keys(), function ($k) { return $k["tool"] === "codex"; }))[0]["id"]));' ).id } );
		const ended = await tool( oldKey, 'next' );
		const h3b = await page();
		record( 'own AI: the protocol', { init: init.json && init.json.result && init.json.result.protocolVersion, note: [ note.status, note.text.length ], get: [ get.status, get.headers.get( 'allow' ), get.text.length ], oldv: oldv.json, junk: junk.status, many: many.status, wrong, none, bearer: bearer.text.slice( 0, 200 ) }, {
			handshake: init.status === 200 && init.json.result.protocolVersion === '2025-06-18' && !! init.json.result.instructions && !! init.json.result.capabilities.tools,
			own_test_does_not_count: self.headers.get( 'x-aitp-key-state' ) === 'known' && afterSelf === 'waiting:0',
			card_says_connected: /Claude Code 连上了|Claude Code is connected/.test( text( card( h2 ) ) ),
			unknown_version_gets_ours: newer.json.result.protocolVersion === '2025-06-18',
			notification_empty: note.status === 202 && note.text === '',
			four_tools: list.json.result.tools.map( ( t ) => t.name ).join() === 'status,next,submit,release',
			unsupported_header: oldv.status === 400 && oldv.json.error.code === -32022,
			no_stream_no_session: get.status === 405 && del.status === 405 && /POST/.test( get.headers.get( 'allow' ) || '' ) && get.text === '',
			nonsense: junk.status === 400 && many.status === 400 && unknown.json.error.code === -32601 && notool.json.error.code === -32602,
			wrong_key: wrong.isError === true && wrong.stop === true && none.isError === true && ! wrong.pack,
			bearer_works: bearer.json && bearer.json.result.isError === false,
			card_tells_about_an_old_key: ended.isError === true && ended.stop === true && /钥匙不对|does not know/.test( text( card( h3b ) ) ),
			but_not_about_a_made_up_one: ! /钥匙不对|does not know/.test( text( card( h3 ) ) ),
			not_cached: /no-store/.test( init.headers.get( 'cache-control' ) || '' ),
		} );

		// 4. The first 50: small packs in turn, wrong ones first, then it stops.
		const s1 = await tool( key, 'status' );
		const packs = [];
		let p = await tool( key, 'next' );
		const p1 = p;
		const busy = ev( 'echo wp_json_encode(array("why" => AITP_Fixall::start(), "fx" => AITP_Fixall::get(), "af" => AITP_Autofix::state()["status"]));' );
		let sub1 = null;
		while ( p.pack && packs.length < 20 ) {
			packs.push( p );
			sub1 = await tool( key, 'submit', { pack: p.pack, translations: good( p ) } );
			if ( ! sub1.next ) break;
			p = sub1.next;
		}
		const more = await tool( key, 'next' );
		const late = await tool( key, 'submit', { pack: 'ffffffff', translations: [ { id: '1', text: 'x' } ] } );
		const s2 = st();
		const h4 = await page();
		const c1 = seedc( 'check' );
		record( 'own AI: the first 50 texts, then it waits for the owner', { may: s1, packs: packs.map( ( x ) => x.code + ':' + x.items.length ), end: sub1, more, state: { ...s2, todo: undefined }, first: p1.items && p1.items.slice( 0, 2 ) }, {
			may_start: s1.may_start === true && s1.languages.length === 6 && ! s1.stop,
			trial_is_announced: /trial: after 50 texts/.test( s1.note ),
			small_packs: packs.every( ( x ) => x.items.length <= 10 ),
			languages_in_turn: new Set( packs.map( ( x ) => x.code ) ).size >= 5,
			wrong_ones_first: seed.english[ p1.code ].length === 3 && seed.english[ p1.code ].every( ( id ) => p1.items.some( ( i ) => i.id === id && ! i.note ) ),
			exactly_fifty: s2.leg === 50 && s2.fixed + s2.added === 50,
			stopped: sub1.stop === true && ! sub1.next && more.stop === true && s2.phase === 'look',
			names_as_on_the_page: /"(Go on|继续)"/.test( more.say ) && ! /[{}]/.test( more.say ) && /[\u4e00-\u9fff]/.test( more.say ) === /[\u4e00-\u9fff]/.test( text( card( h4 ) ) ),
			nothing_after_it: late.stop === true && late.saved === 0,
			ten_examples: ( card( h4 ).match( /<tr><td data-label/g ) || [] ).length === 10 && stage( h4 ) === 'look',
			no_rule_repairs_yet: s2.rule === 0 && c1.plant.rule.as_it_was,
			nothing_wrong_saved: ! c1.wrong.some( ( w ) => ! c0.wrong.includes( w ) ),
		} );

		// 5. Go on. Rules repair what they can, packs get larger, and what no AI may get stays.
		await post( { do: 'agent_go' } );
		const hr = await page();
		const q1 = await tool( key, 'next' );
		const hw = await page();
		const s3 = st();
		const q1again = await tool( key, 'submit', { pack: q1.pack, translations: [] } );
		// 6. The mistakes tools make. A shifted pack: nothing of it is saved.
		const g = good( q1 );
		const texts = q1.items.map( ( i ) => i.text );
		const shifted = await tool( key, 'submit', { pack: q1.pack, translations: g.map( ( x, i ) => ( { id: x.id, text: g[ ( i + 1 ) % g.length ].text } ) ) } );
		const s4 = st();
		record( 'own AI: a pack whose texts moved to other ids', { shifted: { ...shifted, next: undefined }, n: q1.items.length, s: { fixed: s4.fixed, added: s4.added, bad: s4.bad, rule: s3.rule } }, {
			told_to_tell_the_ai: stage( hr ) === 'resume' && /现在去跟|Now say "go on" to/.test( text( card( hr ) ) ) && stage( hw ) === 'working',
			larger_packs: q1.items.length > 10 && q1.items.length <= 30,
			rules_first: s3.rule >= 1,
			empty_answer_refused: q1again.isError === true && q1again.saved === 0,
			nothing_saved: shifted.saved === 0 && s4.fixed + s4.added === 50 && s4.bad === 2, // The empty answer counts, too.
			all_come_back: shifted.next && shifted.next.items.length === q1.items.length && shifted.next.items.every( ( i ) => texts.includes( i.text ) && /ids|English|lost|missing|short|long|./.test( i.note || '' ) ) && shifted.next.pack !== q1.pack,
		} );
		// One forgotten, one with a lost link or number, one unknown id, one given twice; and the same call again.
		const q2 = shifted.next;
		const g2 = good( q2 );
		const lostId = g2[ 0 ].id;
		g2.shift();
		const twice = g2[ 0 ].id;
		g2.push( { id: twice, text: g2[ 0 ].text + ' x' }, { id: '99999999', text: 'nobody asked' } );
		const g2map = Object.fromEntries( g2.filter( ( x ) => x.id !== twice ).map( ( x ) => [ x.id, x.text ] ) );
		const part = await tool( key, 'submit', { pack: q2.pack, translations: g2 } );
		const s5 = st();
		const same = await tool( key, 'submit', { pack: q2.pack, translations: g2map } );
		const s6 = st();
		record( 'own AI: forgotten, doubled and unknown entries, and the same call twice', { part: { ...part, next: undefined }, back: part.next && part.next.items.filter( ( i ) => i.note ).map( ( i ) => [ i.id, i.note ] ).slice( 0, 4 ), same: { ...same, next: undefined } }, {
			the_rest_is_saved: part.saved === q2.items.length - 2,
			both_come_back: part.sent_back === 2 && [ lostId, twice ].every( ( id ) => part.next.items.some( ( i ) => i.id === id && /missing/.test( i.note ) ) ),
			told_what_was_not_used: part.not_used && part.not_used.ids_not_in_the_pack.includes( '99999999' ) && part.not_used.ids_given_twice.includes( twice ),
			nothing_saved_twice: s5.fixed + s5.added === 50 + part.saved && s6.fixed + s6.added === s5.fixed + s5.added,
			the_same_next_pack_again: same.next && same.next.pack === part.next.pack && same.next.items.length === part.next.items.length,
		} );

		// 7. While a pack is out: another engine or a person is faster. Theirs stays.
		const q3 = part.next;
		const [ m1, m2 ] = q3.items.filter( ( i ) => ! i.note ).slice( 0, 2 );
		ev( `global $wpdb; $t = ${ T( q3.code ) }; $wpdb->update($t, array("translated" => "from another engine", "status" => 1), array("id" => (int) $in[0])); $wpdb->update($t, array("translated" => "by a person", "status" => 2), array("id" => (int) $in[1])); echo "{}";`, [ m1.id, m2.id ] );
		const third = await tool( key, 'submit', { pack: q3.pack, translations: good( q3 ) } );
		const kept = ev( `global $wpdb; $t = ${ T( q3.code ) }; echo wp_json_encode($wpdb->get_results("SELECT id, translated, status FROM $t WHERE id IN (" . (int) $in[0] . "," . (int) $in[1] . ")", OBJECT_K));`, [ m1.id, m2.id ] );
		record( 'own AI: somebody else was faster', { third: { ...third, next: undefined }, kept }, {
			theirs_stay: kept[ m1.id ].translated === 'from another engine' && kept[ m2.id ].translated === 'by a person' && kept[ m2.id ].status === '2',
			the_others_saved: third.saved === q3.items.length - 2,
			not_sent_back: ! ( third.next.items || [] ).some( ( i ) => i.id === m1.id || i.id === m2.id ),
		} );

		// 8. Too late, a second tool, giving back.
		const q4 = third.next;
		const LATE = 'global $wpdb; $t = AITP_Schema::table("tasks"); foreach ($wpdb->get_results("SELECT id, data FROM $t WHERE job = \'agent\'", ARRAY_A) as $r) { $d = json_decode($r["data"], true); if ($d["p"] === $in) { $d["u"] = time() - 5; $wpdb->update($t, array("data" => wp_json_encode($d)), array("id" => $r["id"])); } } echo "{}";';
		ev( LATE, q4.pack );
		const stillFine = await tool( key, 'submit', { pack: q4.pack, translations: good( q4 ) } );
		const con2 = await ajax( { do: 'agent_connect', tool: 'codex' } );
		const key2 = con2.data.key;
		const q5 = stillFine.next;
		const other = await tool( key2, 'next', { language: q5.code } );
		const back = await tool( key2, 'release', { pack: other.pack } );
		ev( LATE, q5.pack );
		const other2 = await tool( key2, 'next', { language: q5.code } );
		const tooLate = await tool( key, 'submit', { pack: q5.pack, translations: good( q5 ) } );
		const wrongLang = await tool( key2, 'next', { language: 'xx_XX' } );
		record( 'own AI: late packs, two tools at once, giving back', { late: { ...stillFine, next: undefined }, other: other.items && other.items.length, back, other2: other2.items && other2.items.length, tooLate, wrongLang }, {
			late_but_free_is_taken: stillFine.saved === q4.items.length,
			two_tools_never_the_same: other.pack && ! other.items.some( ( i ) => q5.items.some( ( j ) => j.id === i.id ) ),
			given_back: back.given_back === other.items.length && back.stop === true,
			language_kept: other.code === q5.code && other2.code === q5.code,
			after_that_free_for_others: tooLate.isError === true && tooLate.saved === 0,
			unknown_language: wrongLang.isError === true && /fr_FR/.test( wrongLang.say ),
		} );
		await tool( key2, 'release', { pack: other2.pack } );
		// Sessions that end with the same texts in hand again and again: the others get their turn.
		let hold = await tool( key, 'next' );
		const stuck = hold.items.map( ( i ) => i.id );
		const stuckLang = hold.code;
		let times = 1;
		for ( ; times < 6; times++ ) {
			ev( LATE, hold.pack );
			hold = await tool( key, 'next' );
			if ( hold.code !== stuckLang || ! hold.items.some( ( i ) => stuck.includes( i.id ) ) ) break;
		}
		const goesOn = await tool( key, 'submit', { pack: hold.pack, translations: good( hold ) } );
		record( 'own AI: texts at which every session ends do not hold up the others', { times, saved: goesOn.saved, n: hold.items && hold.items.length }, {
			twice_at_most: times <= 2,
			then_others: goesOn.saved === hold.items.length,
		} );

		// 9. The site's own repair and the AI keep out of each other's way.
		ev( '$s = AITP_Autofix::state(); $s["status"] = "running"; update_option("aitp_autofix_state", $s, false); echo "{}";' );
		const wait = await tool( key, 'next' );
		ev( 'delete_option("aitp_autofix_state"); echo "{}";' );
		ev( 'AITP_Lock::acquire("aitp_agent_lock", 60, "test"); echo "{}";' );
		// 10. Three bad packs in a row: it stops. Refused translations are never on the site.
		ev( 'AITP_Lock::release("aitp_agent_lock"); delete_option("aitp_agent_lock"); echo "{}";' );
		let b = await tool( key, 'next' );
		const savedBefore = st();
		const badAnswers = [];
		for ( let i = 0; i < 6 && b && b.pack; i++ ) {
			const r = await tool( key, 'submit', { pack: b.pack, translations: b.items.map( ( x ) => ( { id: x.id, text: 'Oui.' } ) ) } );
			badAnswers.push( { n: b.items.length, saved: r.saved, back: r.sent_back, left: r.kept_as_they_are, stop: r.stop } );
			b = r.next || r; // The same texts again, as a real tool gets them.
		}
		const s7 = st();
		const h5 = await page();
		record( 'own AI: the repairs keep apart; three bad packs in a row stop it', { busy, wait, badAnswers, phase: s7.phase, bad: s7.bad }, {
			repair_does_not_start: busy.why === 'agent_busy' && busy.af !== 'running' && ! ( busy.fx && busy.fx.phase === 'trial' ),
			ai_waits_for_the_repair: wait.stop === true && /repairing/.test( wait.say ),
			stopped: s7.phase === 'stopped' && stage( h5 ) === 'stopped' && b.stop === true && /stronger model/.test( b.say ),
			after_three: badAnswers.length === 3,
			nothing_saved: badAnswers.every( ( x ) => x.saved === 0 ) && s7.fixed + s7.added === savedBefore.fixed + savedBefore.added,
			card_says_why: /没通过检查的译文太多|too many translations did not pass/i.test( text( card( h5 ) ) ),
		} );

		// 11. A limit; pause while a pack is out.
		await post( { do: 'agent_limit', limit: '12' } );
		await post( { do: 'agent_go' } );
		const anew = { gave_up: st().gave_up, tasks: ev( 'echo wp_json_encode(array("n" => AITP_Tasks::count("agent") + AITP_Tasks::count("agent_no")));' ).n };
		await tool( key, 'next', {} );
		let l1 = await tool( key, 'next' );
		let lim = null;
		let got = 0;
		for ( let i = 0; i < 8 && l1.pack; i++ ) {
			lim = await tool( key, 'submit', { pack: l1.pack, translations: good( l1 ) } );
			got += lim.saved;
			l1 = lim.next || {};
		}
		const hl = await page();
		// Raised while it waits there: a new round of that size, and the card says that the tool has to be told.
		await post( { do: 'agent_limit', limit: '14' } );
		const raised = { phase: st().phase, leg: st().leg, stage: stage( await page() ) };
		await post( { do: 'agent_limit', limit: '12' } );
		// One text at a time is left before the next stop: nonsense must not go on for ever there either.
		await post( { do: 'agent_go' } );
		await tool( key, 'submit', { pack: ( l1 = await tool( key, 'next' ) ).pack, translations: good( l1 ).slice( 0, 11 ) } );
		const one = { calls: 0, sizes: new Set(), saved: 0 };
		for ( l1 = await tool( key, 'next' ); l1.pack && one.calls < 60; one.calls++ ) {
			one.sizes.add( l1.items.length );
			const r = await tool( key, 'submit', { pack: l1.pack, translations: l1.items.map( ( i ) => ( { id: i.id, text: '' } ) ) } );
			one.saved += r.saved;
			l1 = r.next || {};
		}
		const s7b = st();
		await post( { do: 'agent_go' } );
		await post( { do: 'agent_limit', limit: '' } );
		const l2 = await tool( key, 'next' );
		await post( { do: 'agent_pause' } );
		const hp = await page();
		const paused = await tool( key, 'submit', { pack: l2.pack, translations: good( l2 ) } );
		const none2 = await tool( key, 'next' );
		record( 'own AI: a limit, and a pause', { got, lim, stage: stage( hl ), raised, one: { ...one, sizes: [ ...one.sizes ] }, phase: s7b.phase, paused, none2 }, {
			nonsense_one_by_one_stops_too: one.sizes.size === 1 && one.sizes.has( 1 ) && one.calls === 30 && one.saved === 0 && s7b.phase === 'stopped',
			all_tries_anew_after_a_stop: anew.gave_up === 0 && anew.tasks === 0,
			stops_at_the_limit: got === 12 && lim.stop === true && stage( hl ) === 'limit',
			raised_means_a_new_round: raised.phase === 'rest' && raised.leg === 0 && raised.stage === 'resume',
			goes_on_without_it: !! l2.pack,
			pack_in_hand_is_taken: paused.saved === l2.items.length && paused.stop === true && ! paused.next,
			nothing_new: none2.stop === true && /paused/.test( none2.say ) && stage( hp ) === 'paused',
		} );

		// 12. To the end. One text ends every session; one translation was called wrong by an AI check, but is right.
		await post( { do: 'agent_go' } );
		let x = await tool( key, 'next' );
		const poison = { id: x.items[ x.items.length - 1 ].id, lang: x.code, sizes: [] };
		const rightLang = x.code === 'es_MX' ? 'fr_FR' : 'es_MX'; // Not in one pack with the other.
		const right = ev( `global $wpdb; $t = ${ T( rightLang ) }; $a = AITP_Schema::table("audit"); $r = $wpdb->get_row("SELECT id, original, translated FROM $t d WHERE status = 1 AND translated <> original AND CHAR_LENGTH(original) > 40 AND original NOT LIKE '%<%' AND NOT EXISTS (SELECT 1 FROM $a x WHERE x.lang = '${ rightLang }' AND x.row_id = d.id) ORDER BY id LIMIT 1", ARRAY_A); $wpdb->insert($a, array("kind" => "dictionary", "lang" => "${ rightLang }", "row_id" => $r["id"], "original_hash" => sha1($r["original"]), "translated_hash" => sha1($r["translated"]), "severity" => "error", "codes" => "ai_mismatch", "tier" => "a", "details" => "{}", "source" => "scan", "scan" => 0, "updated_at" => gmdate("Y-m-d H:i:s"), "state" => "open", "ai" => "")); echo wp_json_encode($r);` );
		let askedAbout = 0;
		let n = 0;
		let maxBytes = 0;
		let end = x;
		let dbl = null; // A row changed twice in batches that are open at the same time.
		const seen = {};
		while ( ( x.pack || x.wait ) && n < 80 ) {
			n++;
			if ( ! dbl && end.saved ) dbl = seedc( 'twice' );
			if ( x.wait ) { x = await tool( key, 'next' ); end = x; continue; }
			maxBytes = Math.max( maxBytes, x.bytes || JSON.stringify( x ).length );
			for ( const i of x.items ) seen[ x.code + ':' + i.id ] = i.text;
			if ( x.code === poison.lang && x.items.some( ( i ) => i.id === poison.id ) ) {
				poison.sizes.push( x.items.length );
				ev( LATE, x.pack );
				end = x = await tool( key, 'next' );
				continue;
			}
			const mine = good( x );
			const r_ = x.code === rightLang && mine.find( ( i ) => i.id === String( right.id ) );
			if ( r_ ) { r_.text = right.translated; askedAbout++; }
			end = await tool( key, 'submit', { pack: x.pack, translations: mine } );
			x = end.next || ( end.wait ? end : {} );
		}
		const s8 = st();
		const c2 = seedc( 'check' );
		const h6 = await page();
		const left = ev( `global $wpdb; echo wp_json_encode(array("no" => array_map(function ($c) { return array($c["l"], (int) $c["r"], $c["c"]); }, AITP_Agent::given_up()), "right" => $wpdb->get_var("SELECT translated FROM " . ${ T( rightLang ) } . " WHERE id = " . (int) $in), "acc" => (bool) AITP_Audit::accepted("dictionary", ${ JSON.stringify( rightLang ) }, array((int) $in))));`, right.id );
		wp( 'aitp', 'audit', 'scan', '--minutes=5' );
		const c3 = ev( 'echo wp_json_encode(array("wrong" => AITP_Fixall::wrong_by_lang()));' );
		const p_ = c2.plant;
		const DBL = `global $wpdb; echo wp_json_encode(array("now" => $wpdb->get_var("SELECT translated FROM " . ${ T( 'ja' ) } . " WHERE id = " . (int) $in), "kept" => $wpdb->get_results("SELECT batch, translated, restored FROM " . AITP_Schema::table("repair") . " WHERE lang = 'ja' AND row_id = " . (int) $in . " ORDER BY id", ARRAY_A)));`;
		const dbl1 = ev( DBL, dbl.id );
		record( 'own AI: to the end', { packs: n, poison, left, askedAbout, maxBytes, end, state: { ...s8, tools: undefined }, open: c2.open, wrong: c2.wrong, plant: Object.fromEntries( Object.entries( p_ ).map( ( [ k, v ] ) => [ k, [ v.status, String( v.text ).slice( 0, 60 ) ] ] ) ) }, {
			finished: end.stop === true && /Everything is done/.test( end.say ) && s8.phase === 'done' && stage( h6 ) === 'done',
			nothing_left: Object.values( s8.todo.new ).every( ( v ) => v === 0 ) && Object.values( s8.todo.fix ).every( ( v ) => v === 0 ),
			what_ends_every_session_is_left: poison.sizes.length === 4 && poison.sizes[ 2 ] <= 5 && poison.sizes[ 3 ] <= 5 && left.no.some( ( l ) => l[ 0 ] === poison.lang && l[ 1 ] === +poison.id && l[ 2 ] === 'no_answer' ),
			// 0.8.5: an AI that translates it anew and comes to the very same words finds it right. It is not left for a person any more.
			old_one_called_right_is_accepted: askedAbout === 1 && left.right === right.translated && ! left.no.some( ( l ) => l[ 0 ] === rightLang && l[ 1 ] === +right.id ) && left.acc === true,
			nothing_else_is_left: left.no.length === poison.sizes[ 3 ] && s8.gave_up === left.no.length,
			nothing_wrong_by_the_same_rules: c2.wrong.length === 0 && Object.keys( c3.wrong ).length === 0,
			never_handed_out: [ 'code', 'json', 'form', 'part', 'long', 'person' ].every( ( k ) => p_[ k ].as_it_was && ! seen[ seed.plant[ k ].lang + ':' + seed.plant[ k ].id ] ),
			wrong_one_repaired: p_.english.status === 1 && p_.english.text !== 'Our testing lab checks every single delivery of lenses.',
			rule_first_then_the_ai: dbl.codes.join() === 'foreign_script,extra_period' && dbl1.kept.length === 2 && dbl1.kept[ 1 ].translated + '.' === dbl1.kept[ 0 ].translated && +dbl1.kept[ 0 ].batch > +dbl1.kept[ 1 ].batch && ! /قطعة/.test( dbl1.now ),
			by_rule: p_.rule.text === '子供には紫外線を遮断するレンズが必要です。' && p_.sku.text === 'OK-A7732',
			address_kept: p_.link.text.includes( 'href="https://example.com/a%20b/care-guide"' ),
			entities_decoded_for_the_ai: Object.values( seen ).concat( packs.flatMap( ( k ) => k.items.map( ( i ) => i.text ) ) ).every( ( t ) => ! /&amp;|&#8217;/.test( t ) ),
			small_answers: maxBytes < 40000,
			no_api_request: ( await mockStats() ).requests === 0,
		} );

		// 13. The list, and undo: everything as before, NULL and empty too.
		const csv = await post( { do: 'agent_csv' } );
		const changed = s8.fixed + s8.added + s8.rule;
		const listed2 = csv.body.split( '\n' ).filter( ( l ) => l.includes( 'The bridge is molded as one flexible piece' ) );
		const { rows: rowsChanged } = ev( 'global $wpdb; $b = implode(",", array_map("intval", get_option("aitp_agent")["batches"])); echo wp_json_encode(array("rows" => (int) $wpdb->get_var("SELECT COUNT(DISTINCT lang, row_id) FROM {$wpdb->prefix}aitp_repair WHERE batch IN ($b)")));' );
		const s8r = rowsChanged - s8.fixed - s8.added;
		await post( { do: 'agent_undo' } );
		const whileUndo = await tool( key, 'next' );
		let u = null;
		for ( let i = 0; i < 30; i++ ) { u = await ajax( { do: 'agent_step' } ); if ( ! /data-stage="undoing"/.test( u.data.html ) ) break; }
		const after = seedc( 'sums' );
		const s9 = st();
		// Two rows were changed by "somebody else" in step 7: put back by hand for the comparison.
		const restoreTheirs = ev( `global $wpdb; $t = ${ T( q3.code ) }; foreach ($in as $id) { $e = ((int) $id) % 3 === 0 ? "NULL" : "''"; $wpdb->query("UPDATE $t SET translated = $e, status = 0 WHERE id = " . (int) $id); } echo "{}";`, [ m1.id, m2.id ] );
		const after2 = seedc( 'sums' );
		const dbl2 = ev( DBL, dbl.id );
		record( 'own AI: the list of changes, and undoing all of it', { csv: [ csv.type, csv.body.split( '\n' ).length, changed ], undo: s9.undo, stage: ( u.data.html.match( /data-stage="(\w+)"/ ) || [] )[ 1 ], differs: Object.keys( before ).filter( ( l ) => after2[ l ] !== before[ l ] ) }, {
			list: /text\/csv/.test( csv.type ) && csv.body.split( '\n' ).length > changed * 0.9,
			listed_once_with_the_first_text: listed2.length === 1 && listed2[ 0 ].includes( dbl1.kept[ 0 ].translated ),
			counted_once: +s8.rule === s8r && s9.undo.restored === rowsChanged,
			nothing_handed_out_meanwhile: whileUndo.stop === true && ! whileUndo.pack,
			undone: s9.phase === 'undone' && s9.undo.restored === changed && s9.undo.kept === 0,
			byte_for_byte: !! restoreTheirs && JSON.stringify( after2 ) === JSON.stringify( before ),
			changed_twice_and_back_to_the_first: dbl2.now === dbl1.kept[ 0 ].translated,
			only_ours: Object.keys( before ).every( ( l ) => l === q3.code || after[ l ] === before[ l ] ),
			counted_again: Object.values( s9.todo.new ).every( ( v ) => v > 0 ),
		} );

		// 14. Switched off, or disconnected: the address is gone.
		await post( { do: 'agent_off', id: '' } );
		const gone = await raw( hello( '2025-06-18', 'claude-code' ), H );
		const con3 = await ajax( { do: 'agent_connect', tool: 'claude' } );
		setOpt( { own_ai: 0 } );
		const off = await raw( hello( '2025-06-18', 'claude-code' ), { 'x-aitp-key': con3.data.key } );
		const h7 = await page();
		const refused = await ajax( { do: 'agent_connect', tool: 'claude' } );
		setOpt( { own_ai: 1 } );
		const on = await raw( hello( '2025-06-18', 'claude-code' ), { 'x-aitp-key': con3.data.key } );
		// The person who connected it may no longer manage the site.
		ev( '$k = get_option("aitp_agent_keys"); $u = get_users(array("role" => "subscriber", "number" => 1))[0]; $k[0]["by"] = $u->ID; update_option("aitp_agent_keys", $k, false); echo "{}";' );
		const fired = await tool( con3.data.key, 'next' );
		const words = ev( 'echo wp_json_encode(array("j" => array_merge(...array_map(array("AITP_Home_Logic", "jargon"), $in))));', [ h0b, h1, h2, h4, h5, hl, hp, h6 ].map( ( h ) => text( card( h ) ) ).concat( text( con.data.html.replace( /<textarea[\s\S]*?<\/textarea>/g, '' ).replace( /\/aitp\/v1\/mcp/g, '' ) ) ) ).j;
		record( 'own AI: switched off, disconnected, no longer an administrator', { gone: gone.status, off: off.status, refused: refused.success, on: on.status, fired, words }, {
			disconnected: gone.status === 404,
			switched_off: off.status === 404 && ! h7.includes( 'id="aitp-agent"' ) && refused.success === false,
			on_again: on.status === 200,
			owner_lost_the_right: fired.isError === true && ! fired.pack,
			plain_words: words.length === 0,
		} );
		// 0.8.4: one button makes a text; the owner pastes it to the own AI, which connects by itself.
		const others = () => ev( 'echo wp_json_encode(array("k" => array_values(array_map(function ($k) { return array("client" => $k["client"], "used" => (int) $k["used"]); }, array_filter(AITP_Agent::keys(), function ($k) { return $k["tool"] === "other"; })))));' ).k;
		const hp0 = await page();
		const first = ( hp0.match( /<div id="aitp-agent-connect"[\s\S]*?<\/details>/ ) || [ '' ] )[ 0 ];
		const t1 = await ajax( { do: 'agent_connect', tool: 'ai' } );
		const t2 = await ajax( { do: 'agent_connect' } );
		const area = ( ( t2.data.html.match( /<textarea[^>]*>([\s\S]*?)<\/textarea>/ ) || [] )[ 1 ] || '' ).replace( /&quot;/g, '"' ).replace( /&lt;/g, '<' ).replace( /&gt;/g, '>' ).replace( /&amp;/g, '&' );
		const o1 = others();
		const gone1 = await tool( t1.data.key, 'status' );
		const hi = await raw( hello( '2025-06-18', 'Codex' ), { 'x-aitp-key': t2.data.key } );
		const st2 = await tool( t2.data.key, 'status' );
		const h8 = await page();
		const t3 = await ajax( { do: 'agent_connect', tool: 'ai' } );
		const o2 = others();
		const split = ev( 'global $wpdb; $t = AITP_Schema::table("audit"); $b = AITP_Agent::todo(); foreach (array(array(990001, "lead_lost"), array(990002, "lead_lost,extra_period"), array(990003, "lead_lost,too_short")) as $r) { $wpdb->insert($t, array("kind" => "dictionary", "lang" => "fr_FR", "row_id" => $r[0], "original_hash" => sha1("o" . $r[0]), "translated_hash" => sha1("t" . $r[0]), "severity" => "error", "codes" => $r[1], "details" => "{}", "source" => "scan", "state" => "open", "tier" => "a", "updated_at" => current_time("mysql", true))); } $a = AITP_Agent::todo(); $m = new ReflectionMethod("AITP_Admin_Agent", "todo_text"); $m->setAccessible(true); $w = $m->invoke(null, array("fix" => array("fr_FR" => 3), "new" => array(), "rule" => 2, "counting" => false)); $n = $m->invoke(null, array("fix" => array("fr_FR" => 3), "new" => array(), "rule" => 0, "counting" => false)); $wpdb->query("DELETE FROM $t WHERE row_id IN (990001, 990002, 990003)"); echo wp_json_encode(array("fix" => array_sum($a["fix"]) - array_sum($b["fix"]), "rule" => $a["rule"] - $b["rule"], "with" => $w, "without" => $n));' );
		record( 'own AI: the text to paste (0.8.4)', { first: text( first ).slice( 0, 200 ), area: area.replace( t2.data.key, '<key>' ).slice( 0, 300 ), o1, o2, gone1: gone1.isError, hi: hi.status, split }, {
			one_button_first: /<input type="hidden" name="tool" value="ai">/.test( first ) && first.indexOf( 'type="radio"' ) > first.indexOf( '<details class="aitp-agent-byhand"' ) && first.indexOf( '<details class="aitp-agent-byhand"' ) > 0,
			text_has_all_it_needs: t2.success && [ API, t2.data.key, 'X-AITP-Key', '"method":"initialize"', '"method":"tools/call"', '[mcp_servers.translate-localhost]', 'claude mcp add --transport http' ].every( ( x ) => area.includes( x ) ),
			key_shown_once: ! h8.includes( t2.data.key ),
			// 0.8.6: the text names the model to work with, and so does the hint next to it.
			text_names_the_model: [ 'GPT-Sol', 'Sonnet', 'high' ].every( ( x ) => area.includes( x ) ) && area.indexOf( 'GPT-Sol' ) < area.indexOf( 'X-AITP-Key' ) && /GPT-Sol[^<]*Sonnet/.test( t2.data.html.replace( /<textarea[\s\S]*?<\/textarea>/, '' ) ),
			text_made_again_old_key_gone: o1.length === 1 && gone1.isError === true && ! gone1.languages,
			ai_named_itself: hi.status === 200 && Array.isArray( st2.languages ) && text( card( h8 ) ).includes( 'Codex' ),
			key_in_use_stays: t3.success && o2.length === 2 && o2.some( ( k ) => k.client.indexOf( 'Codex' ) === 0 && k.used > 0 ),
			rule_repairs_told_apart: split.fix === 3 && split.rule === 2 && /2/.test( split.with.replace( '3', '' ) ) && split.with.length > split.without.length,
		} );
		// 0.8.4: the owner lets the AI look at what the check is not sure about. Headings in a row, as on
		// a real site: two hold the translation of another text, and the check has a doubt about one of them only.
		{
		ev( CLEAR );
		const DE = T( 'de_DE' );
		const put = ( rows, base ) => ev( `global $wpdb; $t = ${ DE }; $a = AITP_Schema::table("audit"); $b = $in[1] ? (int) $in[1] : (int) $wpdb->get_var("SELECT MAX(id) FROM $t") + 1000;
			foreach ($in[0] as $r) {
				$sev = isset($r[5]) ? "error" : "suspect";
				$wpdb->insert($t, array("id" => $b + $r[0], "original" => $r[1], "translated" => $r[2], "status" => $r[4], "block_type" => 0));
				if ($r[3] !== "") { $wpdb->insert($a, array("kind" => "dictionary", "lang" => "de_DE", "row_id" => $b + $r[0], "original_hash" => sha1($r[1]), "translated_hash" => sha1($r[2]), "severity" => $sev, "codes" => $r[3], "tier" => AITP_Audit_Logic::tier($sev, explode(",", $r[3])), "details" => "{}", "source" => "scan", "scan" => 1, "state" => isset($r[5]) ? $r[5] : "open", "updated_at" => current_time("mysql", true))); }
			}
			$s = (array) get_option("aitp_agent", array()); $s["trusted"] = 1; update_option("aitp_agent", $s, false); echo wp_json_encode(array("base" => $b));`, [ rows, base || 0 ] );
		const rv = put( [
			[ 0, 'Plastic Bag Sachets', 'Plastikbeutel-Sachets', '', 1 ],
			[ 1, 'Kraft Paper Bags', 'Farbige Tannenzapfen entdecken', 'near_misaligned', 1 ],
			[ 2, 'Shaker Bottles', 'Wachsfackeln entdecken', '', 1 ],
			[ 3, 'Plastic Cans', 'Plastikdosen', 'near_misaligned', 1 ],
			[ 4, 'Custom Labels', 'Etiketten nach Wunsch', '', 2 ],
			[ 40, 'Gift and Seasonal Retail', 'Geschenk- und Saisonhandel', 'shared_translation', 1 ],
		], 0 );
		const B = rv.base;
		const rk = ( await ajax( { do: 'agent_connect', tool: 'codex' } ) ).data.key;
		const want = { language: 'de_DE', work: 'fix' };
		const pOffSt = await tool( rk, 'status' );
		const pOff = await tool( rk, 'next', want );
		if ( pOff.pack ) await tool( rk, 'release', { pack: pOff.pack } );
		const hOff = text( card( await page() ) );
		const sw = await post( { do: 'agent_review', on: '1' } );
		const hOn = text( card( await page() ) );
		const cur = ( p ) => Object.fromEntries( ( p.items || [] ).map( ( i ) => [ 'r' + ( Number( i.id ) - B ), i.current === undefined ? null : i.current ] ) );
		const answer = ( p, wrong ) => p.items.map( ( i ) => ( { id: i.id, text: wrong.includes( Number( i.id ) - B ) ? pseudo( i.text, p.language, p.keep || [] ) : Number( i.id ) - B === 40 ? '  ' + i.current + ' ' : i.current } ) );
		const stOn = await tool( rk, 'status' );
		const p1 = await tool( rk, 'next', want );
		const r1 = await tool( rk, 'submit', { pack: p1.pack, translations: answer( p1, [ 1 ] ) } );
		const p2 = r1.next || {};
		const r2 = p2.pack ? await tool( rk, 'submit', { pack: p2.pack, translations: answer( p2, [ 2 ] ) } ) : {};
		const p3 = r2.next || ( r2.stop ? r2 : await tool( rk, 'next', want ) );
		const look = () => ev( `global $wpdb; $t = ${ DE }; $a = AITP_Schema::table("audit"); $b = (int) $in; $out = array("rows" => array(), "audit" => array());
			foreach ($wpdb->get_results("SELECT id, translated FROM $t WHERE id >= $b ORDER BY id", ARRAY_A) as $r) { $out["rows"]["r" . ((int) $r["id"] - $b)] = $r["translated"]; }
			foreach ($wpdb->get_results("SELECT row_id, state, codes FROM $a WHERE lang = 'de_DE' AND row_id >= $b ORDER BY row_id", ARRAY_A) as $r) { $out["audit"]["r" . ((int) $r["row_id"] - $b)] = $r["state"] . ":" . $r["codes"]; }
			$out["lists"] = AITP_Audit::protected_lists(); $out["backups"] = array_map("intval", $wpdb->get_col("SELECT row_id - $b FROM " . AITP_Schema::table("repair") . " WHERE lang = 'de_DE' AND row_id >= $b ORDER BY row_id"));
			$s = get_option("aitp_agent"); $out["s"] = array("seen" => (int) $s["seen"], "fixed" => (int) $s["fixed"], "review" => (int) $s["review"]); $out["todo"] = AITP_Agent::todo()["unsure"]; echo wp_json_encode($out);`, B );
		const d1 = look();
		const hDone = await page();
		const taken = d1.lists[ 0 ] ? ev( 'echo wp_json_encode(array("n" => AITP_Audit::unprotect($in)));', d1.lists[ 0 ].label ).n : -1;
		const d2 = look();
		const sw2 = await post( { do: 'agent_review', on: '0' } );
		const pEnd = await tool( rk, 'next', want );
		if ( pEnd.pack ) await tool( rk, 'release', { pack: pEnd.pack } );
		// The check itself: a heading with a whole sentence as its translation, and what stands beside a translation an AI replaced because of its length.
		put( [
			[ 60, 'Color Boxes', 'Farbboxen', 'too_long', 1, 'fixed' ],
			[ 61, 'Kraft Packs', 'Veranstaltungen im Freien', '', 1 ],
			[ 80, 'Sachets', 'und Formate für Verkaufsdisplays für Ihren Markt anpassen.', '', 1 ],
			[ 81, 'Custom Tins', 'Dosen nach Wunsch', '', 1 ],
		], B );
		wp( 'aitp', 'audit', 'scan', '--minutes=5' );
		const d3 = look().audit;
		record( 'own AI: it also looks at what the check is not sure about (0.8.4)', { off: { items: ( pOff.items || [] ).length, say: pOff.say }, hOff: hOff.slice( 0, 400 ), hOn: hOn.slice( -500 ), p1: cur( p1 ), note: p1.items && p1.items[ 0 ].note, r1: { saved: r1.saved, right: r1.found_right }, p2: cur( p2 ), r2: { saved: r2.saved, right: r2.found_right }, p3: { stop: p3.stop, items: cur( p3 ) }, d1, taken, d2: d2.audit, end: cur( pEnd ), d3 }, {
			off_by_default: ! ( pOff.items || [] ).some( ( i ) => 'current' in i ) && /让我的 AI 也看这些|Let my AI look at these too/.test( hOff ) && /\b3\b/.test( hOff.match( /(另有|not sure about)[^。.]*/ )[ 0 ] ),
			the_tool_is_told_there_is_work: stOn.to_look_at && stOn.to_look_at.texts === 3 && ! ( 'to_look_at' in pOffSt ),
			switch_on_the_card: sw.status === 302 && /不用看这些了|Do not look at these any more/.test( hOn ) && ! /让我的 AI 也看这些|Let my AI look at these too/.test( hOn ),
			given_with_the_translation_it_has: JSON.stringify( cur( p1 ) ) === JSON.stringify( { r1: 'Farbige Tannenzapfen entdecken', r3: 'Plastikdosen', r40: 'Geschenk- und Saisonhandel' } ) && /not sure about "current"/.test( p1.items[ 0 ].note ),
			right_stays_wrong_is_replaced: r1.saved === 1 && r1.found_right === 2 && d1.rows.r3 === 'Plastikdosen' && d1.rows.r40 === 'Geschenk- und Saisonhandel' && d1.rows.r1 !== 'Farbige Tannenzapfen entdecken',
			the_neighbours_of_a_wrong_one_next: JSON.stringify( cur( p2 ) ) === JSON.stringify( { r0: 'Plastikbeutel-Sachets', r2: 'Wachsfackeln entdecken' } ) && r2.saved === 1 && r2.found_right === 1 && d1.rows.r2 !== 'Wachsfackeln entdecken' && d1.rows.r0 === 'Plastikbeutel-Sachets',
			not_what_a_person_translated: d1.rows.r4 === 'Etiketten nach Wunsch' && ! ( 'r4' in d1.audit ),
			stops_where_the_translations_are_right: ! Object.values( cur( p3 ) ).some( ( c ) => c !== null ) && d1.todo === 0,
			backup_of_what_was_changed_only: d1.backups.join() === '1,2',
			noted_and_told: d1.s.seen === 3 && d1.s.fixed === 2 && d1.audit.r1.startsWith( 'fixed:' ) && d1.audit.r2.startsWith( 'fixed:' ) && [ 'r0', 'r3', 'r40' ].every( ( r ) => d1.audit[ r ].startsWith( 'accepted:' ) ) && d1.lists.length === 1 && Number( d1.lists[ 0 ].n ) === 3 && /#aitp-accepted/.test( card( hDone ) ) && /看了 3 段|looked at 3 translations/.test( text( card( hDone ) ) ),
			can_be_taken_back: taken === 3 && [ 'r0', 'r3', 'r40' ].every( ( r ) => d2.audit[ r ].startsWith( 'open:' ) ) && d2.todo === 3,
			off_again: sw2.status === 302 && ! Object.values( cur( pEnd ) ).some( ( c ) => c !== null ),
			the_check_marks_a_heading_with_a_sentence: d3.r80 === 'open:near_misaligned' && ! ( 'r81' in d3 ),
			the_check_marks_what_stands_beside: d3.r61 === 'open:near_misaligned' && d3.r0 === 'open:near_misaligned' && d3.r3 === 'open:near_misaligned' && ! ( 'r4' in d3 ),
		} );
		}
		// 0.8.5: a text stored in several rows (the page shows one of them); every short text looked at once;
		// what the AI cannot do is not "left for a person".
		{
		ev( CLEAR );
		const DE = T( 'de_DE' );
		// AITP_UI_DUMP=<folder>: the pages as they are at each point, for a look at them (the walk through the interface).
		const snap = async ( name ) => {
			const html = await page();
			if ( process.env.AITP_UI_DUMP ) {
				mkdirSync( process.env.AITP_UI_DUMP, { recursive: true } );
				writeFileSync( `${ process.env.AITP_UI_DUMP }/home-${ name }.html`, html );
				writeFileSync( `${ process.env.AITP_UI_DUMP }/audit-${ name }.html`, await ( await fetchRetry( ADMIN + 'options-general.php?page=aitp&tab=audit&f_tier=all', { headers: { cookie } } ) ).text() );
			}
			return text( card( html ) );
		};
		const put = ( rows, base ) => ev( `global $wpdb; $t = ${ DE }; $a = AITP_Schema::table("audit"); $b = $in[1] ? (int) $in[1] : (int) $wpdb->get_var("SELECT MAX(id) FROM $t") + 1000;
			foreach ($in[0] as $r) {
				$sev = isset($r[5]) ? "error" : "suspect";
				$wpdb->insert($t, array("id" => $b + $r[0], "original" => $r[1], "translated" => $r[2], "status" => $r[4], "block_type" => 0));
				if ($r[3] !== "") { $wpdb->insert($a, array("kind" => "dictionary", "lang" => "de_DE", "row_id" => $b + $r[0], "original_hash" => sha1($r[1]), "translated_hash" => sha1($r[2]), "severity" => $sev, "codes" => $r[3], "tier" => AITP_Audit_Logic::tier($sev, explode(",", $r[3])), "details" => "{}", "source" => "scan", "scan" => 1, "state" => isset($r[6]) ? $r[6] : "open", "updated_at" => current_time("mysql", true))); }
			}
			$s = (array) get_option("aitp_agent", array()); $s["trusted"] = 1; update_option("aitp_agent", $s, false); echo wp_json_encode(array("base" => $b));`, [ rows, base || 0 ] );
		const LONG = 'This paragraph is far too long to be a heading, a button or a label, so nobody looks at it when only the short texts of the site are gone through.';
		const DATA = '{"@context":"https://schema.org","@type":"Product","name":"Fire powder"}';
		const B = put( [
			[ 1, 'Shaker Jars', 'Streuflaschen', '', 2 ],                       // A person wrote it.
			[ 501, 'Shaker Jars', 'Wachsfackeln entdecken', '', 1 ],            // The same text again, by a machine, wrong.
			[ 2, 'Plastic Tubs', 'Plastikdosen', '', 1 ],
			[ 502, 'Plastic Tubs', 'Plastikdosen', '', 1 ],                        // Stored twice, and they agree.
			[ 3, 'Gift Crates', 'Geschenkboxen', '', 1 ],
			[ 503, 'Gift Crates', 'Wachsfackeln entdecken', '', 1 ],                // Stored twice by machines, and they differ.
			[ 10, 'Sample Approval Step', 'Teilen Sie oben den Produkttyp mit.', '', 1 ], // Short, wrong, and no rule can tell.
			[ 11, 'Outdoor fire goods', 'Feuerwerk für draußen', '', 1 ],
			[ 12, LONG, 'Dieser Absatz ist viel zu lang für eine Überschrift, einen Knopf oder ein Etikett, also sieht ihn niemand an, wenn nur die kurzen Texte durchgegangen werden.', '', 1 ],
			[ 13, 'Custom Canisters', 'Dosen nach Wunsch', '', 2 ],
			[ 14, 'Fire Starter Kit', 'Feuerstarter-Set', '', 1 ],                 // Short and right.
		], 0 ).base;
		// The check, for this table only: what it marks.
		const tw = ev( `$m = new ReflectionMethod("AITP_Audit", "scan_twins"); $m->setAccessible(true); echo wp_json_encode($m->invoke(null, AITP_Audit::table_for("dictionary", "de_DE"), 1, 0, microtime(true) + 30));` );
		const look = () => ev( `global $wpdb; $t = ${ DE }; $a = AITP_Schema::table("audit"); $b = (int) $in; $out = array("rows" => array(), "audit" => array());
			foreach ($wpdb->get_results("SELECT id, translated FROM $t WHERE id >= $b ORDER BY id", ARRAY_A) as $r) { $out["rows"]["r" . ((int) $r["id"] - $b)] = $r["translated"]; }
			foreach ($wpdb->get_results("SELECT row_id, state, codes FROM $a WHERE lang = 'de_DE' AND row_id >= $b ORDER BY row_id", ARRAY_A) as $r) { $out["audit"]["r" . ((int) $r["row_id"] - $b)] = $r["state"] . ":" . $r["codes"]; }
			$out["backups"] = array_map("intval", $wpdb->get_col("SELECT row_id - $b FROM " . AITP_Schema::table("repair") . " WHERE lang = 'de_DE' AND row_id >= $b ORDER BY row_id"));
			$out["short_open"] = (int) $wpdb->get_var("SELECT COUNT(*) FROM $a WHERE state = 'open' AND codes = 'short_unchecked'");
			$s = AITP_Agent::state(); $out["s"] = array_map("intval", array_intersect_key($s, array_flip(array("seen", "fixed", "rule", "twin", "review", "short", "short_end", "gave_up", "short_n", "short_p")))); $out["phase"] = $s["phase"]; $out["sfin"] = array_keys(array_filter((array) $s["sfin"]));
			$t2 = AITP_Agent::todo(); $out["todo"] = array("unsure" => $t2["unsure"], "short" => $t2["short"], "fix" => array_sum($t2["fix"])); $out["aside"] = AITP_Agent::not_for_ai($s); echo wp_json_encode($out);`, B );
		const m0 = look().audit;
		// As on the real site: one row of a text was marked for another reason, the row the page shows was not. And a text an AI cannot do.
		put( [
			[ 0, 'Kraft Paper Pouches', 'Farbige Tannenzapfen entdecken', '', 1 ],
			[ 500, 'Kraft Paper Pouches', 'Kraftpapierbeutel', 'near_misaligned', 1 ],
			[ 20, DATA, DATA.replace( 'Fire powder', 'Feuerpulver' ), 'shared_translation', 1 ],
			[ 50, 'Metal Lids', 'Metalldeckel', 'near_misaligned', 1 ],
			[ 550, 'Metal Lids', 'Deckel aus Metall', 'shared_translation', 1, null, 'dismissed' ], // A person said: not a problem.
			[ 60, 'Glass Jars', 'Glasbehälter', 'near_misaligned', 1 ],
			[ 560, 'Glass Jars', 'Wachsfackeln entdecken', '', 1 ],                // Part of a block that was taken apart: on no page.
		], B );
		ev( `global $wpdb; $wpdb->query("UPDATE " . ${ DE } . " SET block_type = 2 WHERE id = " . ((int) $in + 560)); echo "{}";`, B );
		const rk = ( await ajax( { do: 'agent_connect', tool: 'codex' } ) ).data.key;
		const want = { language: 'de_DE', work: 'fix' };
		await post( { do: 'agent_review', on: '1' } );
		const st0 = await tool( rk, 'status' );
		const d0 = look();
		const cur = ( p ) => Object.fromEntries( ( p.items || [] ).filter( ( i ) => Number( i.id ) >= B ).map( ( i ) => [ 'r' + ( Number( i.id ) - B ), i.current === undefined ? null : i.current ] ) );
		const note = ( p, n ) => ( ( p.items || [] ).find( ( i ) => Number( i.id ) - B === n ) || {} ).note || '';
		// The AI: what it is told to change gets these words; everything else it finds right.
		const answer = ( p, change ) => p.items.map( ( i ) => {
			const n = p.code === 'de_DE' ? Number( i.id ) - B : -1;
			return { id: i.id, text: n in change ? ( change[ n ] === null ? pseudo( i.text, p.language, p.keep || [] ) : change[ n ] ) : ( i.current !== undefined ? i.current : pseudo( i.text, p.language, p.keep || [] ) ) };
		} );
		const p1 = await tool( rk, 'next', want );
		const r1 = await tool( rk, 'submit', { pack: p1.pack, translations: answer( p1, { 503: 'Geschenkboxen' } ) } );
		const p2 = r1.next || {};
		const r2 = p2.pack ? await tool( rk, 'submit', { pack: p2.pack, translations: answer( p2, {} ) } ) : {};
		if ( r2.next && r2.next.pack ) await tool( rk, 'release', { pack: r2.next.pack } );
		const d1 = look();
		const h1 = await snap( 'h1' );
		// Every short text once.
		const sw = await post( { do: 'agent_short', on: '1' } );
		const h2 = await snap( 'h2' );
		const st1 = await tool( rk, 'status' );
		const d2 = look();
		let x = await tool( rk, 'next', want );
		const got = {};
		let packs = 0;
		let endDe = x;
		while ( x && x.pack && packs < 80 ) {
			packs++;
			Object.assign( got, cur( x ) );
			const r = await tool( rk, 'submit', { pack: x.pack, translations: answer( x, { 10: null, 11: null } ) } );
			endDe = r;
			x = r.next || ( r.wait ? await tool( rk, 'next', want ) : {} );
			if ( x.wait ) x = await tool( rk, 'next', want );
		}
		const d3 = look();
		const h3 = await snap( 'h3' );
		// The other languages are through as well (as if): the end.
		ev( '$s = AITP_Agent::state(); foreach (AITP_Queue::tp_languages() as $l) { $s["sfin"][$l] = 1; } update_option("aitp_agent", $s, false); echo "{}";' );
		x = await tool( rk, 'next' );
		let end = x;
		for ( let i = 0; i < 60 && x && ( x.pack || x.wait ); i++ ) {
			end = x.pack ? await tool( rk, 'submit', { pack: x.pack, translations: answer( x, {} ) } ) : await tool( rk, 'next' );
			x = end.next || end;
		}
		const d4 = look();
		const h4 = await snap( 'h4' );
		const sw2 = await post( { do: 'agent_short', on: '1' } );
		const d5 = look();
		const sw3 = await post( { do: 'agent_short', on: '0' } );
		const d6 = look();
		// What the AI tried in vain: the owner lets it try again.
		put( [ [ 30, 'Burns for 45 minutes in every weather, in wind and in rain.', 'Burns for 45 minutes in every weather, in wind and in rain.', 'untranslated', 1, 'a' ] ], B );
		let b = await tool( rk, 'next', want );
		const tries = [];
		for ( let i = 0; i < 5 && b && b.pack; i++ ) {
			const r = await tool( rk, 'submit', { pack: b.pack, translations: b.items.map( ( i ) => ( { id: i.id, text: 'Ja.' } ) ) } );
			tries.push( { ids: b.items.map( ( i ) => Number( i.id ) - B ), saved: r.saved, back: r.sent_back, kept: r.kept_as_they_are } );
			b = r.next || {};
		}
		const d7 = look();
		const h7 = await snap( 'h7' );
		const re = await post( { do: 'agent_retry' } );
		const d8 = look();
		const h8 = await snap( 'h8' );
		const again = await tool( rk, 'next', want );
		const r9 = again.pack ? await tool( rk, 'submit', { pack: again.pack, translations: answer( again, { 30: null } ) } ) : {};
		const d9 = look();
		// The check as a whole: twins are marked, those that agree by now are not.
		put( [ [ 40, 'Wax Candle Sticks', 'Wachsfackeln', '', 1 ], [ 540, 'Wax Candle Sticks', 'Farbige Tannenzapfen entdecken', '', 1 ] ], B );
		wp( 'aitp', 'audit', 'scan', '--minutes=5' );
		const d10 = look().audit;
		record( 'own AI: a text stored twice, every short text once, nothing left for a person (0.8.5)', { m0, tw, st0: st0.to_look_at, p1: cur( p1 ), n3: note( p1, 3 ), n503: note( p1, 503 ), n500: note( p1, 500 ), r1: { saved: r1.saved, right: r1.found_right, twins: r1.same_text_rows_updated }, p2: cur( p2 ), d1, h1: h1.slice( -700 ), h2: h2.slice( -500 ), st1: st1.to_look_at, d2: { s: d2.s, todo: d2.todo }, packs, got, endDe: { stop: endDe.stop, say: endDe.say }, d3: { rows: d3.rows, audit: d3.audit, s: d3.s, sfin: d3.sfin, todo: d3.todo, backups: d3.backups }, end: { stop: end.stop, say: end.say }, d4: { s: d4.s, phase: d4.phase, short_open: d4.short_open }, h4: h4.slice( -600 ), d5: d5.s, d6: d6.s, tries, d7: { s: d7.s, todo: d7.todo }, h7: h7.slice( -700 ), d8: { s: d8.s, todo: d8.todo }, again: cur( again ), r9: r9.saved, d9: d9.rows.r30, d10 }, {
			the_check_marks_twins_that_differ: tw.at === 0 && tw.n === 2 && m0.r3 === 'open:twin_differs' && m0.r503 === 'open:twin_differs' && m0.r501 === 'open:twin_differs',
			not_a_person_s_row_nor_twins_that_agree: ! ( 'r1' in m0 ) && ! ( 'r2' in m0 ) && ! ( 'r502' in m0 ),
			what_no_ai_can_do_is_not_counted: st0.to_look_at && st0.to_look_at.texts === d0.todo.unsure && Object.values( d0.audit ).filter( ( v ) => v.startsWith( 'open:' ) ).length === 7 && d1.todo.unsure === 0 && d1.aside === 1 && d1.audit.r20 === 'open:shared_translation' && d1.rows.r20 === DATA.replace( 'Fire powder', 'Feuerpulver' ),
			// One row of a text in a pack: the other row of "Gift Crates" waits for what is settled here.
			the_ai_is_told_the_other_translation: JSON.stringify( cur( p1 ) ) === JSON.stringify( { r50: 'Metalldeckel', r60: 'Glasbehälter', r500: 'Kraftpapierbeutel', r503: 'Wachsfackeln entdecken' } ) && note( p1, 503 ).includes( '"Geschenkboxen"' ) && /may be the translation of another text/.test( note( p1, 500 ) ),
			a_person_s_words_go_to_the_twin_without_ai: d1.rows.r501 === 'Streuflaschen' && d1.rows.r1 === 'Streuflaschen' && d1.s.rule === 1 && d1.audit.r501.startsWith( 'fixed:' ),
			twins_settled_by_the_ai_agree: r1.saved === 1 && r1.found_right === 3 && d1.rows.r503 === 'Geschenkboxen' && d1.rows.r3 === 'Geschenkboxen' && d1.audit.r503.startsWith( 'fixed:' ) && d1.audit.r3.startsWith( 'accepted:' ),
			the_row_the_page_shows_follows: r1.same_text_rows_updated === 1 && d1.rows.r0 === 'Kraftpapierbeutel' && d1.rows.r500 === 'Kraftpapierbeutel' && d1.audit.r0 === 'fixed:twin_differs' && d1.audit.r500.startsWith( 'accepted:' ),
			each_with_its_backup_and_counted: d1.backups.join() === '0,501,503' && d1.s.fixed === 2 && d1.s.twin === 1 && d1.s.seen === 5 && JSON.stringify( cur( p2 ) ) === JSON.stringify( { r502: 'Plastikdosen' } ),
			// "Not a problem", said a person of the other row: it keeps its translation. So does what is on no page.
			a_person_s_word_and_old_blocks_are_kept: d1.rows.r550 === 'Deckel aus Metall' && d1.audit.r550 === 'dismissed:shared_translation' && d1.rows.r50 === 'Metalldeckel' && d1.rows.r560 === 'Wachsfackeln entdecken' && ! ( 'r560' in d1.audit ) && d1.audit.r60.startsWith( 'accepted:' ),
			told_on_the_card: /重复存的记录|stored more than once/.test( h1 ) && /不交给 AI|not given to an AI/.test( h1 ) && ! /留给你|left for you/.test( h1 ) && /让我的 AI 把短文字全部看一遍|Let my AI go through all short texts/.test( h1 ),
			short_texts_switch: sw.status === 302 && /不用看短文字了|Stop going through short texts/.test( h2 ) && d2.s.short === 1 && d2.s.short_n > 0 && d2.todo.short === d2.s.short_n && st1.to_look_at && st1.to_look_at.texts === d2.s.short_n,
			// Not once more: what has a finding of any kind, what a person wrote, long texts, and the other row of a text the AI found right ("Plastic Tubs").
			every_short_text_is_given_once: [ 'r10', 'r11', 'r14' ].every( ( r ) => r in got ) && ! [ 'r0', 'r1', 'r2', 'r3', 'r12', 'r13', 'r20', 'r50', 'r60', 'r500', 'r501', 'r502', 'r503', 'r550', 'r560' ].some( ( r ) => r in got ) && got.r10 === 'Teilen Sie oben den Produkttyp mit.',
			wrong_ones_replaced_right_ones_noted: d3.rows.r10 !== 'Teilen Sie oben den Produkttyp mit.' && d3.rows.r11 !== 'Feuerwerk für draußen' && d3.rows.r2 === 'Plastikdosen' && d3.rows.r14 === 'Feuerstarter-Set' && d3.audit.r10 === 'fixed:short_unchecked' && d3.audit.r14 === 'accepted:short_unchecked' && ! ( 'r2' in d3.audit ) && ! ( 'r12' in d3.audit ) && ! ( 'r13' in d3.audit ) && d3.backups.join() === '0,10,11,501,503',
			one_language_through: d3.sfin.join() === 'de_DE' && endDe.stop === true && /nothing left of what you asked for/.test( endDe.say ) && d3.s.short === 1 && /不用看短文字了|Stop going through short texts/.test( h3 ),
			the_end_is_told: end.stop === true && /Everything is done/.test( end.say ) && d4.phase === 'done' && d4.s.short === 0 && d4.s.short_end > 0 && d4.short_open === 0 && /把短文字全部看过一遍了|went through every short text/.test( h4 ) && /再全部看一遍|go through all short texts again/.test( h4 ),
			again_from_the_top_and_off: sw2.status === 302 && d5.s.short === 1 && d5.s.short_p === 0 && d5.s.short_end === 0 && sw3.status === 302 && d6.s.short === 0 && d6.s.review === 1,
			tried_in_vain_stays_as_it_is: tries.length === 3 && tries[ 2 ].kept === 1 && d7.s.gave_up === 1 && d7.todo.fix === 0 && /暂时保持原样|stay as they are for now/.test( h7 ) && /让我的 AI 再试一次|Let my AI try these again/.test( h7 ) && ! /留给你|left for you/.test( h7 ),
			the_owner_lets_it_try_again: re.status === 302 && d8.s.gave_up === 0 && d8.todo.fix === 1 && /再说一次|start once more/.test( h8 ) && ( again.items || [] ).some( ( i ) => Number( i.id ) - B === 30 ) && r9.saved === 1 && d9.rows.r30 !== 'Burns for 45 minutes in every weather, in wind and in rain.',
			the_whole_check_marks_twins: d10.r40 === 'open:twin_differs' && d10.r540 === 'open:twin_differs' && ! /open:.*twin_differs/.test( String( d10.r0 ) + d10.r500 + d10.r3 + d10.r503 + d10.r2 + d10.r502 ),
		} );
		}
		ev( 'foreach (get_users(array("search" => "e2e_*")) as $u) { require_once ABSPATH . "wp-admin/includes/user.php"; wp_delete_user($u->ID); } echo "{}";' );
		ev( CLEAR );
		ev( 'update_option("aitp_usage", $in["usage"]); update_option("aitp_settings", $in["settings"]); if ($in["onb"]) { update_option("aitp_onboarding", $in["onb"], false); } else { delete_option("aitp_onboarding"); } echo "{}";', keep );
	},
	// 0.8.0, what may go wrong meanwhile: agent-edge.php makes it happen, one case after the other.
	async agentedge() {
		await reset();
		const own = ( name, ...how ) => json( wp( ...how, 'eval-file', '/e2e/agent-edge.php', name ) )[ name ];
		const e = json( wp( 'eval-file', '/e2e/agent-edge.php' ) );
		const d = e.died;
		record( 'own AI: a request that dies in the middle', { died: d, rule: e.died_rule, next: e.died_next }, {
			did_die: [ d.again, d.pause, d.undo, e.died_rule, e.died_next ].every( ( x ) => x.died ) && d.undo.on_the_site === 16 && e.died_rule.changed > 1,
			the_same_pack_again_saves_the_rest: d.again.again.saved === 4 && d.again.again.next && d.again.now === 20 && d.again.counted === 20,
			counted_afterwards: d.pause.counted === 16,
			undo_puts_everything_back: [ d.again, d.pause, d.undo, e.died_rule ].every( ( x ) => x.as_before && x.not_undone === 0 ) && d.again.restored === 20 && d.pause.restored === 16 && d.undo.restored === 16 && e.died_rule.restored === e.died_rule.changed,
			a_pack_counts_before_the_next_is_looked_for: e.died_next.counted === 10 && e.died_next.saved === 10 && e.died_next.again.known && e.died_next.again.next,
		} );
		const n = e.no_backup;
		record( 'own AI: the database takes nothing', { backup: n, one: e.one_row, list: e.no_list }, {
			stops_at_once: n.first.saved === 0 && n.first.not_saved === 30 && n.first.stop === true && n.phase === 'stopped' && n.more.stop && ! n.more.pack,
			says_why: /database of the website takes no new entries/.test( n.first.say ) && /hand in the same pack again first/.test( n.first.say ) && ! /[{}]/.test( n.first.say ),
			card_says_why: n.card.stage === 'stopped' && /存不进|cannot save/.test( n.card.text ) && ! n.card.buttons.includes( 'agent_go' ),
			goes_on_by_itself_when_it_works_again: n.again.saved === 30 && n.again.next && n.all === 90 && n.end === 'done' && n.gave_up === 0,
			one_text_does_not_hold_up_the_others: e.one_row.saved === 89 && e.one_row.end === 'done' && e.one_row.most === 1 && e.one_row.left.join() === 'not_saved',
			nothing_handed_out_that_cannot_be_noted: e.no_list.stop && ! e.no_list.pack && /takes no new entries/.test( e.no_list.say ) && e.no_list.afterwards === 40 && e.no_list.most === 1,
		} );
		// 0.8.7: the last short texts of one lot and the first of the next in one pack; what the list of handed-out texts does not take.
		const sl = e.short_lots, nt = e.noted_twice;
		record( 'own AI: short texts across two lots of rows, and a text that is noted already (0.8.7)', { lots: sl, noted: nt }, {
			a_pack_takes_from_both_lots: sl.sizes.join() === '30,30,30,30,30,30,30,30,30,30,30,20' && sl.twice_in_a_pack === 0,
			every_text_once_to_the_end: sl.handed_out === 350 && sl.most === 1 && sl.through && sl.open === 0 && sl.tasks === 0 && sl.end.stop && /nothing left of what you asked for/.test( sl.end.say ),
			nothing_stops: sl.phase === 'rest' && sl.halt === '' && sl.weak === 0 && sl.errors_logged === 0,
			noted_for_another_pack_is_left_out: nt.first === 30 && nt.all_noted.wait && ! nt.all_noted.pack && nt.all_noted.phase === 'rest' && nt.all_noted.tasks === 30 && nt.some_noted.texts === 10 && nt.some_noted.the_free_ones && nt.some_noted.found_right === 10 && nt.some_noted.mine_still === 20,
			and_it_is_in_the_log_not_an_error: nt.some_noted.logged === 2 && nt.some_noted.errors === 0 && nt.some_noted.phase === 'rest' && nt.some_noted.weak === 0,
			sorted_right: nt.sorted.kept === '1,2' && nt.sorted.nowhere === null,
			noted_nowhere_still_stops: nt.noted_nowhere.stop && ! nt.noted_nowhere.pack && nt.noted_nowhere.phase === 'stopped' && nt.noted_nowhere.errors === 1 && /takes no new entries/.test( nt.noted_nowhere.say ),
		} );
		const m = e.many;
		record( 'own AI: many packs taken at once', m, {
			not_past_the_trial: m.trial.texts === 50 && m.trial.saved === 50 && m.trial.phase === 'look',
			not_past_the_limit: m.limit.texts === 40 && m.limit.saved === 40 && m.limit.phase === 'limit',
			the_same_pack_again: m.trial.told === 15 && m.limit.told === 8,
			another_tool_is_told: m.limit.another_tool.stop && /with another AI tool/.test( m.limit.another_tool.say ),
			side_by_side_without_a_limit: m.free.packs === 7 && m.free.different,
		} );
		const ot = e.old_titles;
		record( 'own AI: page titles of a Chinese template that is no longer in use', ot, {
			counted_anew_after_the_update: ot.before === true && ot.count === 260,
			not_handed_out_and_left_as_they_were: ot.phase === 'done' && ot.added === 260 && ot.left === 0 && ot.untouched === 454,
			titles_of_today_are: ot.of_today === 2,
			a_template_still_in_use_counts: ot.in_use === 2,
			without_yoast_all_are_old: ot.no_yoast === 0,
		} );
		const sp = e.spellings;
		record( 'own AI: the same text in the spellings WordPress gives it', sp, {
			what_the_site_has_is_taken_not_handed_out: sp.counted === 7 && sp.handed_out === 3 && sp.took_right && sp.state.copied === 4 && sp.state.ai === 3,
			a_person_goes_first_and_a_wrong_one_is_not_taken: sp.took[ 2 ].translated.includes( 'avec soin' ) && ! sp.took[ 4 ].translated.startsWith( 'Our ' ),
			three_spellings_one_translation: sp.of_3 === 1 && sp.one_for_3,
			counted_and_finished: sp.state.phase === 'done' && sp.state.added === 7 && sp.state.left === 0,
			the_card_says_so: sp.card,
			undo_puts_them_back: sp.undo.restored === 7 && sp.undo.as_before && sp.undo.added === 0,
			not_during_the_trial: sp.trial.handed_out === 7 && sp.trial.copied === 0 && ! sp.trial.changed,
			a_table_that_does_not_take_one_for_a_moment: sp.once.phase === 'done' && sp.once.copied === 4 && sp.once.added === 7 && sp.once.gave_up === 0 && sp.once.row === '1' && sp.once.refused > 0,
			one_it_never_takes_is_left_for_a_person: sp.never.phase === 'done' && sp.never.copied === 3 && sp.never.added === 6 && sp.never.gave_up === 1 && sp.never.row === '0' && sp.never.left.join() === 'not_saved',
			a_table_in_old_utf8_is_not_asked_for_an_emoji: sp.old_utf8.phase === 'done' && sp.old_utf8.copied === 4 && sp.old_utf8.took === '1',
			waits_for_the_other_tool: sp.other_tool.first_has_3 === 1 && sp.other_tool.second_got === 0 && sp.other_tool.more_handed_out === 0 && sp.other_tool.one_for_3 && sp.other_tool.phase === 'done' && sp.other_tool.copied === 4,
		} );
		const fd = e.feed_dates;
		record( 'own AI: dates written for programs', fd, {
			a_translated_one_is_found: fd.found.join() === fd.bad + ':a:date_changed',
			not_counted_not_handed_out: fd.counted === 3 && fd.handed_out === 3 && fd.added === 3 && fd.not_touched,
			put_back_by_rule: fd.put_back.translated === 'Thu, 23 Jul 2026 12:29:41 +0000' && fd.rule === 1 && fd.still_open === 0 && fd.phase === 'done',
			undo_brings_the_translation_back: fd.undone === 'jeu., 23 juil. 2026 12:29:41 +0000',
		} );
		const q = e.rule_only;
		record( 'own AI: a small site in one go, and much to repair by rule', { small: e.small, rule: q }, {
			done: /Everything is done/.test( e.small.end ) && e.small.phase === 'done' && e.small.added === 20 && e.small.left === 0 && e.small.by_rule_left === 0 && e.small.card.stage === 'done',
			product_codes_too: e.small.rule === 10 && e.small.codes.join() === 'OK-A7730,OK-A7731,OK-A7732,OK-A7733',
			all_by_rule: q.found === 700 && q.step === 300 && q.rule === 700 && q.left === 0 && q.added === 5 && q.phase === 'done',
			waits_while_somebody_else_writes: q.busy.wait && q.busy.saved === 0,
			examples_are_the_ais: q.examples.join() === 'fr_FR',
			one_batch_back: q.one_back.restored === 300 && q.one_back.rule === 400 && q.one_back.added === 5 && q.one_back.phase === 'paused',
			undone_whole: e.small.as_before && q.as_before,
		} );
		const w = e.twins;
		record( 'own AI: the same text in several rows, and tags', { twins: w, tags: e.tags }, {
			counted_and_handed_out_once: w.counted === 3 && w.handed_out.length === 3 && new Set( w.handed_out ).size === 3,
			visitors_see_what_a_person_wrote: w.visitors_see_the_person && w.saved === 2,
			the_others_are_shown: w.others_shown,
			tags_as_stored_pass: e.tags.counted === 3 && e.tags.saved === 3 && e.tags.most === 1 && e.tags.wrong.length === 0,
			what_cannot_be_stored_stays: e.tags.handed_out.join() === 'style,amp,plain',
		} );
		const b = e.rollback;
		const cut = e.rollback_cut;
		record( 'own AI: somebody rolls back meanwhile, or closes the page during undo', { rollback: b, cut, since: e.since, cron: e.undo_cron }, {
			the_ai_waits: b.restored === 30 && b.phase === 'paused' && b.told && b.is_paused && b.on_the_site === 0 && b.counted === 0,
			the_result_as_before: ! b.keys.includes( 'new' ),
			pack_in_hand_is_taken: b.in_hand === 30,
			the_rest_when_told: b.after_go_on === 90,
			whichever_batch: b.another_batch.restored === 1 && b.another_batch.told && b.another_batch.phase === 'paused' && b.another_batch.stays,
			in_two_goes: e.since.first[ 0 ] === 0 && e.since.second[ 0 ] === 2 && e.since.second[ 1 ].length === 0 && e.since.as_before && e.since.not_undone === 0,
			numbers_right_after_a_rollback_that_died: [ cut.go_on, cut.again ].every( ( x ) => x.died.join() === 'true,true' && x.before.added === 30 && x.before.rule === 40 && x.end.phase === 'done' && x.end.added === 60 && x.end.rule === 40 && x.on_the_site === 60 && x.left === 0 ) && cut.go_on.then.added === 20 && cut.go_on.then.rule === 30 && cut.again.restored.join() === '20,30' && cut.again.then.added === 0 && cut.again.then.rule === 0,
			undo_goes_on_by_itself: e.undo_cron.event && e.undo_cron.phase === 'undone' && e.undo_cron.restored === 60 && e.undo_cron.as_before,
		} );
		const c = e.connect;
		record( 'own AI: connected again, a second tool, and a long list during the trial', { connect: c, credit: e.credit, trial: e.trial }, {
			old_key_ends: c.old_key && c.only_once === 1,
			the_new_one_gets_what_the_old_one_had: c.gets_them === 10,
			told_about_old_keys_only: c.told_about_the_old_key && ! c.told_about_a_made_up_one,
			the_first_tool_is_still_at_work: c.busy.join() === 'true,true' && c.stage === 'waiting',
			disconnected_lets_go: c.packs_out === 0,
			who_did_the_work: e.credit.tool === 'claude' && e.credit.card.stage === 'look' && /Claude Code/.test( e.credit.card.text ),
			not_through_the_whole_list_with_every_pack: e.trial.texts.join() === '10,10,5' && e.trial.queries[ 1 ] < 30 && e.trial.queries[ 2 ] < 30 && e.trial.rule === 0,
		} );
		// Every single query of a call fails once, one after the other.
		const h = e.hiccup;
		const work = [ h.read_next, h.read_submit, h.write_next, h.write_submit ];
		record( 'own AI: the database does not answer one query, whichever it is', h, {
			every_query_had_its_turn: work.concat( h.read_undo, h.write_undo ).every( ( x ) => x.all && x.queries >= 5 ) && h.write_submit.queries > 30,
			never_told_to_stop_for_good: work.concat( h.read_undo, h.write_undo ).every( ( x ) => Object.keys( x.wrong_stop ).length === 0 ),
			nothing_lost_nothing_twice: work.every( ( x ) => x.phase === 'done' && x.missing === 0 && x.counted.join() === '0,30' && x.rule === 40 ),
			nothing_left_for_a_person: work.every( ( x ) => x.gave_up === 0 && x.open === 0 && x.changed === 0 ),
			undone_whole: work.concat( h.read_undo, h.write_undo ).every( ( x ) => x.as_before && x.not_undone === 0 ),
		} );
		const kd = e.key_db;
		record( 'own AI: connecting and disconnecting while the database does not answer one query', kd, {
			every_query_had_its_turn: kd.connect_queries >= 10 && kd.disconnect_queries >= 8,
			the_new_key_or_the_old_one: Object.keys( kd.connect ).every( ( k ) => k === 'new:works,old:ended' || k === 'no:old works' ),
			disconnected_or_not: Object.keys( kd.disconnect ).every( ( k ) => k === 'yes:old ended' || k === 'no:old works' ),
		} );
		const o = e.hiccup_own;
		const t = e.left_out;
		record( 'the check, the repair by rule and the rollback while the database does not always answer', { own: o, left_out: t }, {
			every_query_had_its_turn: o.check_read.all && o.check_read.queries > 40 && o.check_write.all && o.check_write.queries > 20 && o.read.queries >= 5 && o.write.queries > 10,
			the_check_finds_the_same: o.check_read.found > 0 && [ o.check_read, o.check_write ].every( ( x ) => Object.keys( x.wrong ).length === 0 ),
			all_repaired_with_a_backup: [ o.read, o.write ].every( ( x ) => x.left === 0 && x.backups === 300 ),
			rolled_back_whole: [ o.read, o.write ].every( ( x ) => x.as_before && x.not_undone === 0 ),
			ends_without_what_is_never_answered: t.rows.with.status === 'done' && t.rows.with.left.join() === 'dictionary:fr_FR' && t.rows.with.steps[ 'busy:database' ] === 5 && t.shared.with.status === 'done' && t.shared.with.left.join() === 'dictionary:fr_FR:shared',
			what_was_found_there_stays: t.rows.before.fr_FR === 8 && t.rows.then.fr_FR === 8 && t.rows.then.ja === 3 && t.shared.then.fr_FR === 6 && t.shared.then.ja === 3,
			read_again_next_time: [ t.rows, t.shared ].every( ( x ) => x.again.status === 'done' && x.again.left.length === 0 && x.at_last.fr_FR === 6 && x.at_last.ja === 3 ),
		} );
		// TranslatePress switched off, and a language taken off the site, while everything is put back.
		const l1 = own( '_leave' );
		const offA = own( '_undo', '--skip-plugins=translatepress-multilingual' );
		const offB = own( '_undo' );
		const l2 = own( '_leave' );
		const trp = wp( 'option', 'get', 'trp_settings', '--format=json' );
		let gone;
		try {
			wp( 'eval', '$s = get_option("trp_settings"); foreach (array("translation-languages", "publish-languages") as $k) { $s[$k] = array_values(array_diff($s[$k], array("fr_FR"))); } update_option("trp_settings", $s);' );
			gone = own( '_undo' );
		} finally {
			wp( 'option', 'update', 'trp_settings', trp, '--format=json' );
		}
		const u = e.undo_db;
		record( 'own AI: undo while the database or TranslatePress is not there', { db: u, no_tp: [ offA, offB ], language: gone }, {
			tries_again: u.all.phase === 'undoing' && u.all.restored === 0 && u.all.restored_then === 40,
			card_says_so: /数据库/.test( u.all.card ) && /数据库/.test( u.one.card ),
			one_text_does_not_hold_up_the_rest: u.one.restored === 39 && u.one.later.phase === 'undone' && u.one.later.restored === 39 && u.one.later.lost === 1,
			it_can_still_be_put_back: /修复记录/.test( u.one.later.card ) && u.one.by_hand === 1,
			whole_in_the_end: [ u.all, u.one ].every( ( x ) => x.as_before && x.not_undone === 0 ),
			waits_for_translatepress: l1.done === 40 && offA.reach === 'no_tp' && offA.phase === 'undoing' && offA.restored === 0 && offA.lost === 0 && offA.done === 40 && offA.not_undone === 40 && /停用/.test( offA.card ),
			and_goes_on: offB.phase === 'undone' && offB.restored === 40 && offB.now === l1.was && offB.not_undone === 0,
			also_a_language_that_is_not_on_the_site: l2.done === 40 && gone.languages === 5 && gone.phase === 'undone' && gone.restored === 40 && gone.lost === 0 && gone.now === l2.was && gone.not_undone === 0,
			setting_as_before: wp( 'option', 'get', 'trp_settings', '--format=json' ) === trp,
		} );
		const f = e.full;
		const g = e.last_pack;
		record( 'own AI: texts that cannot be saved, or are never answered', { full: f, one: e.one_write, last: g }, {
			the_same_few_are_tried: f.packs.join() === '30,30,30,3,3,3' && f.different === 30 && f.saved === 0 && f.stop && f.gave_up === 0 && f.backups === 0,
			all_of_them_later: f.then === 90 && f.end === 'done' && f.counted === 90 && f.left === 0,
			one_that_never_is: e.one_write.saved === 89 && e.one_write.end === 'done' && e.one_write.sent_back === 0 && e.one_write.most.join() === '3,1' && e.one_write.left.join() === 'not_saved',
			never_answered_is_left_for_a_person: g[ 10 ].packs === 4 && g[ 31 ].packs === 6 && [ g[ 10 ], g[ 31 ] ].every( ( x ) => x.phase === 'done' && x.gave_up === 6 && x.why.join() === 'no_answer' ),
			asked_again_at_once_is_not: g.at_once,
		} );
		const y = e.one_lang;
		const z = e.numbers;
		record( 'own AI: one language only, "go on" pressed too late, and the numbers of the card', { stale: e.stale, language: y, rule: e.rule_hand, numbers: z }, {
			not_forgotten: e.stale.phases.join() === 'done,rest,done' && e.stale.counted.join() === '40,40,40' && e.stale.as_before,
			the_end: y.nothing_elsewhere.saved === 20 && y.nothing_elsewhere.phase === 'done' && /^Everything is done/.test( y.nothing_elsewhere.say ) && y.nothing_elsewhere.rule === 20,
			not_the_end: y.something_elsewhere.saved === 10 && y.something_elsewhere.phase === 'rest' && /nothing left of what you asked for/.test( y.something_elsewhere.say ) && y.french === 5,
			new_texts_are_found: y.new_ones.saved === 10 && y.new_ones.phase === 'rest',
			one_repair_does_not_hold_up_the_others: e.rule_hand.one.rule === 19 && e.rule_hand.one.phase === 'done' && e.rule_hand.one.halt === '',
			what_a_tool_has_in_hand_is_left_alone: e.rule_hand.hand.packs.join() === '30,30' && e.rule_hand.hand.same === 0 && e.rule_hand.hand.saved.join() === '30,30' && e.rule_hand.hand.open === 0,
			texts_not_changes: z.twice.fixed === 20 && z.twice.rule === 0 && z.twice.restored === 15 && z.twice.kept === 5,
			counted_while_the_ai_works: z.count.first === 300 && z.count.meanwhile === 0 && z.count.says === z.count.really && z.count.really === 450,
		} );
		const x = e.old_utf8;
		const few = e.few_rows;
		record( 'the check, the rollback and the repair: trouble with a few texts or one table does not hold up the rest', { old_utf8: x, few, many: e.many_rows, silent: e.no_answer, month: e.month }, {
			an_emoji_leaves_no_language_out: [ x.utf8, x.utf8mb4 ].every( ( v ) => v.status === 'done' && v.left.length === 0 && v.rows.join() === '4,5' ) && x.utf8.found.length === 9 && x.utf8.found.join() === x.utf8mb4.found.join(),
			the_other_texts_are_put_back_at_once: few.rows.goes[ 0 ].join() === '35,5' && few.rows.open[ 0 ] === 5 && few.rows.then === 5,
			texts_are_back_though_the_list_is_not: few.findings.open.join() === '0,0,0' && few.findings.goes.join( '|' ) === '0,40|40,0|0,0',
			also_sixty_in_a_row_or_a_slow_one: e.many_rows.sixty.goes.join() === '40,60' && e.many_rows.slow.goes.join() === '99,1' && [ e.many_rows.sixty, e.many_rows.slow ].every( ( v ) => v.as_before && v.not_undone === 0 ),
			not_the_whole_list_for_nothing: few.all.refused === 66 && few.all.then === 40,
			whole_in_the_end: [ few.rows, few.findings, few.all ].every( ( v ) => v.as_before && v.not_undone === 0 && v.found_again === 40 ),
			backup_stays_when_it_is_not_known: [ e.no_answer.reset, e.no_answer.reset_silent, e.no_answer.rule_silent ].every( ( v ) => v.changed && v.backups === 1 && v.restored === 1 && v.from === 'en_US' && v.as_before ) && e.no_answer.reset.told.reset === 1 && e.no_answer.reset_silent.told.reset === 0 && e.no_answer.rule_silent.told.fixed === 0,
			month_limit_comes_to_an_end: e.month.reached && e.month.reset.join() === '1,1' && e.month.goes.join() === '6,in an hour' && e.month.french === 1 && e.month.auto_goes[ 1 ] === 'in an hour' && e.month.auto_left === null && e.month.then.join() === '1,done' && e.month.japanese === 1,
		} );
		const h2 = e.gone;
		record( 'rollback: texts that are gone, batches in turns, and other plugins', { gone: h2, turns: e.in_turns, undo: e.undo_turns, waits: e.undo_waits, listener: e.listener }, {
			deleted_texts_are_crossed_off: h2.now.restored === 1 && h2.now.skipped.missing === 2 && h2.now.not_undone === 0,
			or_stay_when_it_may_be_another_table: [ h2.before_080, h2.other_main ].every( ( v ) => v.restored === 1 && v.skipped.not_here === 2 && v.not_undone === 2 ),
			the_journal_can_be_undone: [ h2.now, h2.before_080, h2.other_main ].every( ( v ) => v.before === 'open_batches' && v.then === '' ),
			an_empty_table_is_waited_for: h2.empty.skipped.not_here === 5 && h2.empty.not_undone === 5 && h2.empty.then === 5 && h2.empty.as_before,
			also_one_given_up_is_waited_for: e.undo_waits.as_before && e.undo_waits.lost === 0 && e.undo_waits.not_undone === 0,
			as_it_began: Object.values( e.in_turns ).filter( ( v ) => typeof v === 'object' ).every( ( v ) => v.text === 'T0' && v.not_undone === 0 ),
			others_do_not_wait: e.undo_turns.batches === 4 && e.undo_turns.texts === 40 && e.undo_turns.others_first.restored === 20 && e.undo_turns.others_first.left === 2,
			patient_then_goes_on: e.undo_turns.patient.left === 2 && e.undo_turns.gives_one_up.left === 1 && e.undo_turns.gives_one_up.later === 1,
			another_go_when_it_works_again: e.undo_turns.again.phase === 'undone' && e.undo_turns.again.restored === 40 && e.undo_turns.lost === 0 && e.undo_turns.cleared && e.undo_turns.not_undone === 0,
			saved_whatever_others_do: e.listener.key && e.listener.saved === 40 && e.listener.end === 'done' && e.listener.undone && e.listener.left === 0,
		} );
		own( 'credit' ); // Empties the tables again.
	},
	// 0.7.0, last part: results of the old check rules are counted again after the update, and a
	// visitor's page text does not wait for the single texts of the page.
	async oldresults() {
		await reset();
		await mock( { mode: 'ok' } );
		const run = ( code ) => json( wp( 'eval', code ) );
		const T = '$t = $wpdb->prefix . "trp_dictionary_en_us_fr_fr"; $a = AITP_Schema::table("audit");';
		const seed = run( `global $wpdb; ${ T }
			AITP_Audit::start_scan(); while (AITP_Audit::step(20)["result"] === "running"); $wpdb->query("DELETE FROM $a");
			$o = "&lt;trp-post-container data-trp-post-id=&#039;%d&#039;&gt;%s&lt;/trp-post-container&gt;"; $r = '<trp-post-container data-trp-post-id="%d">%s</trp-post-container>';
			$rows = array("title" => array(9001, "Sunglasses Across Age Groups", "Lunettes de soleil selon l’âge"), "code" => array(9002, "OK-NEW08", "OK-NOUVEAU08"), "tried" => array(9003, "OK-NEW09", "OK-NOUVEAU09"), "ai" => array(9004, "Kids frames", "Montures pour enfants"), "ai_too" => array(9005, "3-IN-1", "3-en-1"));
			$codes = array("ai" => "shared_translation,ai_mismatch", "ai_too" => "protected_pattern_missing,ai_mismatch", "tried" => "markup_mismatch,number_mismatch,too_short,auto_retried");
			$ids = array();
			foreach ($rows as $k => $x) {
				$wpdb->insert($t, array("original" => sprintf($o, $x[0], $x[1]), "translated" => sprintf($r, $x[0], $x[2]), "status" => 1, "block_type" => 0));
				$ids[$k] = (int) $wpdb->insert_id;
				$wpdb->insert($a, array("kind" => "dictionary", "lang" => "fr_FR", "row_id" => $ids[$k], "original_hash" => sha1(sprintf($o, $x[0], $x[1])), "translated_hash" => sha1(sprintf($r, $x[0], $x[2])), "severity" => "error", "codes" => isset($codes[$k]) ? $codes[$k] : "markup_mismatch,number_mismatch,too_short", "tier" => "a", "details" => "{}", "source" => "scan", "scan" => AITP_Audit::state()["scan"], "state" => "open", "ai" => "", "updated_at" => current_time("mysql", true)));
			}
			update_option("aitp_fixall", array("since" => time() - 900, "phase" => "trial", "wrong" => 2, "fixed" => 0, "still" => 2, "cdn" => "", "undone" => 0), false);
			update_option("aitp_db_version", "8", false);
			echo wp_json_encode(array("ids" => $ids, "wrong" => AITP_Fixall::wrong_by_lang(), "opt" => AITP_Fixall::OPTION, "stage" => AITP_Fixall::stage()));` );
		const S9 = `global $wpdb; ${ T } echo wp_json_encode(array("db" => get_option("aitp_db_version"), "status" => AITP_Audit::state()["status"], "cron" => (bool) wp_next_scheduled(AITP_Audit::CRON), "stage" => AITP_Fixall::stage(), "wrong" => (object) AITP_Fixall::wrong_by_lang(), "codes" => $wpdb->get_col("SELECT CONCAT(row_id, ':', tier, ':', codes) FROM $a WHERE lang = 'fr_FR' AND state = 'open' AND row_id IN (${ Object.values( seed.ids ).join() })")));`;
		const up = run( S9 ); // The first request after the update.
		const ends = run( 'while (AITP_Audit::step(20)["result"] === "running"); echo "{}";' );
		const s1 = run( S9 );
		record( 'old results: checked again after the update, false alarms go, real ones stay', { seed, up, s1 }, {
			starts_by_itself: up.db === '14' && up.status === 'running' && up.cron === true,
			stopped_repair_can_still_be_undone: seed.stage === 'stopped' && up.stage === 'stopped' && s1.stage === 'stopped',
			given_up_rows_stay_marked: s1.codes.some( ( c ) => c.startsWith( seed.ids.tried + ':a:' ) && c.endsWith( ',auto_retried' ) ) && ! ( s1.wrong.fr_FR > 3 ),
			ai_findings_stay: s1.codes.includes( seed.ids.ai + ':a:shared_translation,ai_mismatch' ) && s1.codes.includes( seed.ids.ai_too + ':a:protected_pattern_missing,ai_mismatch' ),
			finished: !! ends && s1.status === 'done',
			title_is_fine_now: ! s1.codes.some( ( c ) => c.startsWith( seed.ids.title + ':' ) ),
			changed_code_is_wrong: s1.codes.some( ( c ) => c === seed.ids.code + ':a:protected_pattern_missing,code_changed' ),
			once_only: run( S9 ).status === 'done',
		} );
		// From the version right before this one, as a site that always updates.
		run( 'update_option("aitp_db_version", (string) (AITP_Schema::RULES - 1), false); echo "{}";' );
		const prev = run( S9 );
		run( 'while (AITP_Audit::step(20)["result"] === "running"); update_option("aitp_db_version", AITP_Schema::RULES, false); echo "{}";' );
		const same = run( S9 );
		record( 'old results: also after an update from the version right before', { prev, same }, { checked_again: prev.db === '14' && prev.status === 'running' && prev.cron === true, not_for_nothing: same.status === 'done' } );
		// Findings of an older version are looked at again before a row is repaired.
		const picked = run( `global $wpdb; ${ T } $wpdb->update($a, array("codes" => "markup_mismatch,too_short"), array("row_id" => ${ seed.ids.code }, "lang" => "fr_FR", "kind" => "dictionary"));
			$bad = array("kind" => "dictionary", "lang" => "fr_FR", "row_id" => ${ seed.ids.title }, "severity" => "error", "codes" => "markup_mismatch,too_short", "tier" => "a", "details" => "{}", "source" => "scan", "scan" => 1, "state" => "open", "ai" => "", "updated_at" => current_time("mysql", true));
			$wpdb->insert($a, $bad + array("original_hash" => "x", "translated_hash" => "y"));
			$m = new ReflectionMethod("AITP_Audit", "table_for"); $m->setAccessible(true); $tb = $m->invoke(null, "dictionary", "fr_FR"); $m = new ReflectionMethod("AITP_Audit", "still_wrong"); $m->setAccessible(true); $v = new AITP_Validator(AITP_Settings::rules()); $out = array();
			foreach (array("title" => ${ seed.ids.title }, "code" => ${ seed.ids.code }) as $k => $id) { $f = $wpdb->get_row("SELECT id, codes FROM $a WHERE lang = 'fr_FR' AND row_id = $id", ARRAY_A); $r = $wpdb->get_row("SELECT id, original, translated, status FROM $t WHERE id = $id", ARRAY_A); $out[$k] = $m->invoke(null, $f, $r, $v, $tb); }
			$out["left"] = (int) $wpdb->get_var("SELECT COUNT(*) FROM $a WHERE lang = 'fr_FR' AND row_id = ${ seed.ids.title }"); echo wp_json_encode($out);` );
		record( 'old results: a false alarm is not repaired', { picked }, { good_one_left_alone: picked.title === false && picked.left === 0, wrong_one_repaired: picked.code === true } );
		// TranslatePress off during the update: the new check waits for it. A check half done starts over.
		wp( 'plugin', 'deactivate', 'translatepress-multilingual' );
		run( 'delete_option("aitp_fixall"); update_option("aitp_db_version", "8", false); echo "{}";' );
		const off = run( 'echo wp_json_encode(array("db" => get_option("aitp_db_version"), "status" => AITP_Audit::state()["status"], "due" => (bool) get_option("aitp_recheck")));' );
		wp( 'plugin', 'activate', 'translatepress-multilingual' );
		const on = run( 'AITP_Audit::recheck_due(); $s = AITP_Audit::state(); $n = count($s["tables"]); $s["ti"] = 3; $s["phase"] = "rows"; update_option("aitp_audit_state", $s, false); AITP_Audit::recheck(); $r = AITP_Audit::state(); while (AITP_Audit::step(20)["result"] === "running"); echo wp_json_encode(array("status" => $s["status"], "tables" => $n, "due" => (bool) get_option("aitp_recheck"), "again" => $r["ti"], "end" => AITP_Audit::state()["status"]));' );
		record( 'old results: checked as soon as TranslatePress is back', { off, on }, { waits: off.db === '14' && off.status === 'done' && off.due === true, then_checks: on.status === 'running' && on.tables > 0 && on.due === false, half_done_starts_over: on.again === 0 && on.end === 'done' } );
		// Another request in the middle of a step: not started over under its feet, but with the next step.
		const busy = run( 'global $wpdb; $s = AITP_Audit::state(); $s["started"] = 1; $s["status"] = "running"; $s["ti"] = 3; update_option("aitp_audit_state", $s, false); $wpdb->insert($wpdb->options, array("option_name" => "aitp_audit_lock", "option_value" => (time() + 60) . "|other||" . time(), "autoload" => "no")); AITP_Audit::recheck(); $o = array("due" => (bool) get_option("aitp_recheck"), "started" => AITP_Audit::state()["started"], "ti" => AITP_Audit::state()["ti"]); $wpdb->delete($wpdb->options, array("option_name" => "aitp_audit_lock")); AITP_Audit::tick(); while (AITP_Audit::step(20)["result"] === "running"); $o["due_after"] = (bool) get_option("aitp_recheck"); $o["started_after"] = AITP_Audit::state()["started"]; $o["end"] = AITP_Audit::state()["status"]; echo wp_json_encode($o);' );
		record( 'old results: a step of another request is not disturbed', { busy }, { waits: busy.due === true && busy.started === 1 && busy.ti === 3, next_step_starts_over: busy.due_after === false && busy.started_after > 1 && busy.end === 'done' } );
		// A repair that is only paused keeps its rows and its card.
		run( 'update_option("aitp_fixall", array("since" => time() - 900, "phase" => "rest", "wrong" => 2, "fixed" => 1, "still" => 0, "cdn" => "", "undone" => 0), false); $s = AITP_Autofix::state(); $s["status"] = "stopped"; $s["reason"] = "manual"; update_option("aitp_autofix_state", $s, false); update_option("aitp_db_version", "8", false); echo "{}";' );
		const paused = run( S9 );
		record( 'old results: a paused repair is left alone', { paused }, { not_checked_again: paused.db === '14' && paused.status === 'done' && paused.stage === 'paused', checked_later: run( 'echo wp_json_encode(array("due" => (bool) get_option("aitp_recheck")));' ).due === true } );
		run( `global $wpdb; ${ T } delete_option("aitp_fixall"); delete_option("aitp_recheck"); delete_option("aitp_autofix_state"); $wpdb->query("DELETE FROM $t WHERE id IN (${ Object.values( seed.ids ).join() })"); $wpdb->query("DELETE FROM $a"); echo "{}";` );
		// "Out of time" holds a text back for visitors only, and is not a refusal of the AI.
		const late = run( `$k = array(); foreach (array("deferred" => "Text that ran out of time", "too_short" => "Text the AI got wrong") as $why => $x) { $k[$why] = AITP_Translator::failure_key($x, "en_US", "fr_FR"); (new AITP_WP_Failures())->failed($k[$why], array("reason" => $why)); (new AITP_WP_Failures())->failed($k[$why], array("reason" => $why)); }
			update_option("aitp_e2e_few_probe", array_values($k)); $f = new AITP_WP_Failures(); $f->prime(array_values($k)); $m = new ReflectionMethod("AITP_Audit", "refused"); $m->setAccessible(true);
			echo wp_json_encode(array("held" => array_map(array($f, "held"), array_values($k)), "again" => array_map(array($f, "held"), array_values($k)), "refused" => array_keys($m->invoke(null, array(1 => array("original" => "Text that ran out of time"), 2 => array("original" => "Text the AI got wrong")), "en_US", "fr_FR"))));` );

		await mockResetOnly();
		await mock( { mode: 'ok', delay_ms: 1700 } );
		const few = await ( await fetchRetry( `${ WP }/fr/okay-home/?aitp_e2e_few=5`, { headers: { 'user-agent': 'aitp-e2e' } } ) ).json();
		const n = ( await mockStats() ).requests;
		await mock( { mode: 'ok', delay_ms: 0 } );
		run( 'delete_option("aitp_e2e_few_probe"); echo "{}";' );
		record( 'visitor: page text is not kept waiting by single texts', { few, requests: n }, {
			first_ones_translated: few.few[ 0 ] === 1 && few.few[ 1 ] === 3,
			then_the_text_comes_first: few.few.slice( 2 ).join() === '0,0,0' && few.ms.slice( 2 ).every( ( x ) => x < 200 ),
			short_text_translated: few.text === 4,
			single_texts_again_afterwards: few.after === 1,
			four_requests: n === 4,
		} );
		record( 'visitor: out of time holds back visitors only', { late, visitor: few.held }, {
			background_goes_on: late.held.join() === 'false,true' && late.again.join() === 'false,true',
			visitor_waits: few.held.join() === 'true,true',
			not_a_refusal: late.refused.join() === '2',
		} );

		// A real page: ten questions in its structured data, and little text of its own.
		const faq = JSON.stringify( { '@context': 'https://schema.org', '@type': 'FAQPage', mainEntity: Array.from( { length: 10 }, ( _, i ) => ( { '@type': 'Question', name: `How do I care for pair number ${ i + 1 }?`, acceptedAnswer: { '@type': 'Answer', text: `Keep pair number ${ i + 1 } in its case.` } } ) ) } );
		const pid = json( wp( 'eval', '$in = json_decode(stream_get_contents(STDIN), true); kses_remove_filters(); echo wp_json_encode(array("id" => wp_insert_post(wp_slash(array("post_type" => "page", "post_status" => "publish", "post_title" => "Care tips", "post_name" => "aitp-short", "post_content" => $in["c"])))));'.replace( 'stream_get_contents(STDIN)', `base64_decode("${ Buffer.from( JSON.stringify( { c: '<p>Rinse the lenses with clean water first.</p>\n\n<p>Dry them with a soft cloth.</p>\n\n<script type="application/ld+json">' + faq + '</script>' } ) ).toString( 'base64' ) }")` ) ) ).id;
		const get = async ( p ) => ( await ( await fetchRetry( WP + p, { headers: { 'user-agent': 'aitp-e2e' } } ) ).text() );
		await get( '/fr/okay-home/' ); // Header and footer are translated already, as on a site in use.
		await get( '/fr/okay-home/' );
		await mockResetOnly();
		await mock( { mode: 'ok', delay_ms: 1700 } );
		run( 'update_option("aitp_e2e_ldjson", 1); echo "{}";' );
		const html = await get( '/fr/aitp-short/' );
		const asked = ( await mockStats() ).requests;
		await mock( { mode: 'ok', delay_ms: 0 } );
		const bodyText = html.slice( html.indexOf( '<body' ) ).replace( /<script[\s\S]*?<\/script>/g, '' ); // Not the head: with Yoast SEO on, og:description quotes the text, and only SEO Pack translates that.
		const ld = ( html.match( /<script type="application\/ld\+json">[\s\S]*?<\/script>/g ) || [] ).join( '' );
		run( `delete_option("aitp_e2e_ldjson"); wp_delete_post(${ pid }, true); echo "{}";` );
		record( 'visitor: a short page with many questions shows its text translated at once', { pid, asked, len: html.length, questions_left: ( ld.match( /How do I care/g ) || [] ).length }, {
			page_shown: /<html[^>]*lang="fr/.test( html ) && ld !== '',
			text_translated: ! /Rinse the lenses with clean water/.test( bodyText ) && ! /Dry them with a soft cloth/.test( bodyText ),
			single_texts_then_the_text: asked >= 2 && asked <= 4, // Which single texts come first (a title, a question) depends on the other plugins.
			the_others_waited: ( ld.match( /How do I care/g ) || [] ).length > 5,
		} );
	},
};

const only = process.argv.slice( 2 );
for ( const [ name, fn ] of Object.entries( S ) ) {
	if ( only.length && ! only.includes( name ) ) continue;
	await fn();
}
mkdirSync( DIR + '/.state', { recursive: true } );
writeFileSync( DIR + '/.state/report.json', JSON.stringify( results, null, 2 ) );
const failed = results.filter( ( r ) => ! r.pass ).length;
console.log( `\n${ results.length - failed } passed, ${ failed } failed` );
process.exit( failed ? 1 : 0 );
