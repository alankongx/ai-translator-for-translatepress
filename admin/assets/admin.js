( function () {
	'use strict';
	var form = document.querySelector( '.aitp-form' );
	if ( ! form ) {
		return;
	}
	var radios = form.querySelectorAll( '.aitp-provider' );
	var preset = form.querySelector( '#aitp-preset' );
	var base = form.querySelector( '#aitp-base' );
	var model = form.querySelector( '#aitp-model' );
	var presets = window.aitpPresets || {};

	function provider() {
		var v = 'gemini';
		radios.forEach( function ( r ) {
			if ( r.checked ) {
				v = r.value;
			}
		} );
		return v;
	}

	function update( fromUser ) {
		var p = provider();
		form.querySelectorAll( '.aitp-openai-only' ).forEach( function ( el ) {
			el.classList.toggle( 'aitp-hidden', p !== 'openai' );
		} );
		// Another service: the address typed for the previous one must not get the new key.
		if ( fromUser && base.value && ( p === 'gemini' || ( preset && presets[ preset.value ] && presets[ preset.value ].base_url ) ) ) {
			base.value = '';
		}
		if ( p === 'gemini' ) {
			base.placeholder = 'https://generativelanguage.googleapis.com/v1beta';
			if ( fromUser && ( ! model.value || model.value.indexOf( 'gemini' ) === -1 ) ) {
				model.value = 'gemini-3.8-flash';
			}
		} else if ( preset && presets[ preset.value ] ) {
			base.placeholder = presets[ preset.value ].base_url || 'https://';
			if ( fromUser && presets[ preset.value ].model ) {
				model.value = presets[ preset.value ].model;
			}
		}
	}

	radios.forEach( function ( r ) {
		r.addEventListener( 'change', function () {
			update( true );
		} );
	} );
	if ( preset ) {
		preset.addEventListener( 'change', function () {
			update( true );
		} );
	}
	update( false );

	// The connection test uses the saved settings: with changes not saved yet it would test the
	// old key or address and say "works" (or "fails") about something else.
	var test = document.getElementById( 'aitp-run-test' );
	var note = document.getElementById( 'aitp-test-unsaved' );
	if ( test && note ) {
		var dirty = function () {
			test.disabled = true;
			note.hidden = false;
		};
		form.addEventListener( 'input', dirty );
		form.addEventListener( 'change', dirty );
	}
} )();

/* Live loops: advance the backfill queue or the audit from the open admin page. */
( function () {
	'use strict';
	function loop( btnId, outId, action, cfg ) {
		var btn = document.getElementById( btnId );
		var out = document.getElementById( outId );
		if ( ! btn || ! out || ! cfg ) {
			return;
		}
		var label = btn.textContent;
		var on = false;
		var timer = null;

		function stop() {
			on = false;
			clearTimeout( timer );
			btn.textContent = label;
		}

		function step() {
			if ( ! on ) {
				return;
			}
			var body = new FormData();
			body.append( 'action', action );
			body.append( '_ajax_nonce', cfg.nonce );
			fetch( cfg.ajax, { method: 'POST', body: body, credentials: 'same-origin' } )
				.then( function ( r ) {
					return r.json();
				} )
				.then( function ( j ) {
					if ( ! j || ! j.success ) {
						throw new Error( 'bad response' );
					}
					out.textContent = j.data.text;
					if ( j.data.stop ) {
						stop();
						if ( j.data.reload ) {
							window.location.reload();
						}
						return;
					}
					var fast = [ 'pages', 'time', 'running' ].indexOf( j.data.result ) !== -1;
					var wait = fast ? 1 : Math.min( 60, Math.max( 2, j.data.wait || 5 ) );
					timer = setTimeout( step, wait * 1000 );
				} )
				.catch( function () {
					out.textContent = cfg.error;
					timer = setTimeout( step, 15000 );
				} );
		}

		btn.addEventListener( 'click', function () {
			if ( on ) {
				stop();
				return;
			}
			on = true;
			btn.textContent = btn.getAttribute( 'data-label-stop' );
			step();
		} );
	}
	loop( 'aitp-queue-live', 'aitp-queue-live-status', 'aitp_queue_step', window.aitpQueue );
	loop( 'aitp-audit-live', 'aitp-audit-live-status', 'aitp_audit_step', window.aitpAudit );
	loop( 'aitp-autofix-live', 'aitp-autofix-live-status', 'aitp_autofix_step', window.aitpAutofix );
	loop( 'aitp-map-live', 'aitp-map-live-status', 'aitp_map_step', window.aitpMap );
	loop( 'aitp-sm-live', 'aitp-sm-live-status', 'aitp_sitemap_read', window.aitpSitemap );
	// Reading the sitemap files goes on by itself once started.
	var auto = document.querySelector( '#aitp-sm-live[data-auto]' );
	if ( auto ) {
		auto.click();
	}
} )();

// Home page: buttons say "Working…" and cannot be pressed twice; forms with data-confirm ask first.
( function () {
	'use strict';
	// A monthly limit typed in but not saved goes along with "Start using it" and "Translate the
	// whole site now", so that neither starts without it.
	document.addEventListener( 'submit', function ( e ) {
		var f = e.target;
		var cap = document.getElementById( 'aitp-cap-usd' );
		var d = f.elements && f.elements.do ? f.elements.do.value : '';
		if ( ! cap || cap.form === f || ( d !== 'start' && d !== 'fill' ) ) {
			return;
		}
		var h = f.querySelector( 'input[name=month_cap]' );
		if ( cap.value === ( cap.getAttribute( 'data-saved' ) || '' ) ) { // Not defaultValue: after a mistake the field shows what was typed.
			if ( h ) {
				f.removeChild( h );
			}
			return;
		}
		if ( ! h ) {
			h = document.createElement( 'input' );
			h.type = 'hidden';
			h.name = 'month_cap';
			f.appendChild( h );
		}
		h.value = cap.value;
	}, true );
	// Delegated: the repair card is redrawn while it runs.
	document.addEventListener( 'submit', function ( e ) {
		var f = e.target;
		if ( ! f.matches || ! f.matches( '.aitp-home form.aitp-inline-form' ) ) {
			return;
		}
		var msg = f.getAttribute( 'data-confirm' );
		if ( msg && ! window.confirm( msg ) ) {
			e.preventDefault();
			return;
		}
		var b = f.querySelector( 'button[type=submit]' );
		if ( ! b || ( f.elements.do && [ 'fix_list', 'agent_csv' ].indexOf( f.elements.do.value ) !== -1 ) ) {
			return; // A download: the page stays as it is.
		}
		if ( b.disabled ) {
			e.preventDefault();
			return;
		}
		b.disabled = true;
		b.textContent = b.getAttribute( 'data-busy' ) || b.textContent;
	} );

	// Repair card: move the check or the repair on while the page is open, then redraw it.
	var cfg = window.aitpHome;
	var say = document.getElementById( 'aitp-fix-say' );
	function tick() {
		var card = document.getElementById( 'aitp-fix' );
		if ( ! cfg || ! card || card.getAttribute( 'data-live' ) !== '1' ) {
			return;
		}
		var body = new FormData();
		body.append( 'action', 'aitp_home' );
		body.append( '_ajax_nonce', cfg.nonce );
		body.append( 'do', 'fix_step' );
		fetch( cfg.ajax, { method: 'POST', body: body, credentials: 'same-origin' } )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( j ) {
				if ( ! j || ! j.success ) {
					throw new Error( 'bad response' );
				}
				var box = document.createElement( 'div' );
				box.innerHTML = j.data.html;
				var next = box.firstElementChild;
				var had = document.activeElement;
				var key = card.contains( had ) && had.form && had.form.elements.do ? had.form.elements.do.value : '';
				card.parentNode.replaceChild( next, card );
				var again = key ? next.querySelector( 'input[name="do"][value="' + key + '"]' ) : null;
				if ( again ) {
					again.form.querySelector( 'button' ).focus();
				}
				if ( say && next.getAttribute( 'data-say' ) !== say.textContent ) {
					say.textContent = next.getAttribute( 'data-say' );
				}
				setTimeout( tick, 1000 );
			} )
			.catch( function () {
				setTimeout( tick, 15000 );
			} );
	}
	setTimeout( tick, 1000 );

	// "Copy these addresses" (for a CDN cache).
	document.addEventListener( 'click', function ( e ) {
		var b = e.target.closest ? e.target.closest( '.aitp-copy' ) : null;
		var t = b ? ( b.closest( '.aitp-copy-box' ) || b.closest( '.aitp-card' ) ).querySelector( 'textarea' ) : null;
		if ( ! t ) {
			return;
		}
		var done = function () {
			b.textContent = b.getAttribute( 'data-done' );
		};
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( t.value ).then( done );
		} else {
			t.select();
			document.execCommand( 'copy' );
			done();
		}
	} );
} )();

// Home page, step 1: save the service, then try one sentence per language, one request each.
( function () {
	'use strict';
	var cfg = window.aitpHome;
	var form = document.querySelector( '.aitp-service-form' );
	if ( ! cfg || ! form ) {
		return;
	}
	var select = form.querySelector( '#aitp-h-service' );
	var out = form.querySelector( '.aitp-test-out' );
	var button = form.querySelector( '.aitp-save-test' );

	function sync() {
		var v = select.value;
		form.querySelectorAll( '.aitp-custom-only' ).forEach( function ( el ) {
			el.hidden = v !== 'custom';
		} );
		form.querySelectorAll( '.aitp-help-one' ).forEach( function ( el ) {
			el.hidden = el.getAttribute( 'data-service' ) !== v;
		} );
		// One "Model" drop-down per service: only the chosen service's is shown and sent.
		form.querySelectorAll( '.aitp-model-one' ).forEach( function ( el ) {
			var on = el.getAttribute( 'data-service' ) === v;
			var pick = el.querySelector( 'select' );
			var own = el.querySelector( '.aitp-model-own' );
			el.hidden = ! on;
			pick.disabled = ! on;
			own.disabled = ! on;
			own.hidden = pick.value !== 'own';
		} );
	}
	select.addEventListener( 'change', sync );
	form.addEventListener( 'change', function ( e ) {
		if ( e.target.name === 'model_pick' ) {
			sync();
			if ( e.target.value === 'own' ) {
				e.target.parentNode.querySelector( '.aitp-model-own' ).focus();
			}
		}
	} );
	sync();

	function post( data ) {
		data.append( 'action', 'aitp_home' );
		data.append( '_ajax_nonce', cfg.nonce );
		return fetch( cfg.ajax, { method: 'POST', credentials: 'same-origin', body: data } ).then( function ( r ) {
			return r.json();
		} );
	}
	function line( kind, label, text ) {
		var li = document.createElement( 'li' );
		var tag = document.createElement( 'span' );
		tag.className = 'aitp-tag aitp-tag-' + kind;
		tag.textContent = kind === 'ok' ? cfg.passed : ( kind === 'red' ? cfg.fix : '…' );
		var b = document.createElement( 'strong' );
		b.textContent = label;
		li.appendChild( tag );
		li.appendChild( b );
		if ( text ) {
			// A translation keeps its own direction (Arabic, Hebrew …) inside the Chinese/English line.
			var t = document.createElement( 'bdi' );
			t.textContent = text;
			li.appendChild( document.createTextNode( ': ' ) );
			li.appendChild( t );
		}
		return li;
	}
	function say( text ) {
		var p = document.createElement( 'p' );
		p.textContent = text;
		out.appendChild( p );
	}
	function done( label ) {
		button.disabled = false;
		button.textContent = label;
	}

	form.addEventListener( 'submit', function ( e ) {
		e.preventDefault();
		if ( button.disabled ) {
			return;
		}
		var label = button.textContent;
		button.disabled = true;
		button.textContent = cfg.saving;
		out.textContent = '';
		var data = new FormData( form );
		data.set( 'do', 'save' );
		data.delete( 'action' );
		data.delete( '_wpnonce' );
		post( data ).then( function ( r ) {
			if ( ! r || ! r.success ) {
				say( r && r.data && r.data.message ? r.data.message : cfg.failed );
				done( label );
				return;
			}
			var list = document.createElement( 'ul' );
			list.className = 'aitp-checklist';
			out.appendChild( list );
			var langs = r.data.languages;
			var allOk = true;
			var i = 0;
			function next() {
				if ( i >= langs.length ) {
					if ( allOk ) {
						say( cfg.allOk );
						window.location.href = cfg.home;
					} else {
						say( cfg.someBad );
						done( label );
					}
					return;
				}
				var l = langs[ i ];
				var row = line( 'wait', l.name, cfg.testing.replace( '%s', l.name ) );
				list.appendChild( row );
				var d = new FormData();
				d.append( 'do', 'test' );
				d.append( 'lang', l.code );
				if ( i === 0 ) {
					d.append( 'first', '1' );
				}
				i++;
				post( d ).then( function ( t ) {
					var ok = t && t.success && t.data.ok;
					allOk = allOk && ok;
					list.replaceChild( line( ok ? 'ok' : 'red', l.name, t && t.data ? t.data.text || t.data.message : cfg.failed ), row );
					next();
				}, function () {
					allOk = false;
					list.replaceChild( line( 'red', l.name, cfg.failed ), row );
					next();
				} );
			}
			next();
		}, function () {
			say( cfg.failed );
			done( label );
		} );
	} );
} )();

// Home page: pre-launch check, one item per request; then (step 2) the switch.
( function () {
	'use strict';
	var cfg = window.aitpHome;
	if ( ! cfg ) {
		return;
	}
	document.querySelectorAll( '.aitp-check-form' ).forEach( function ( form ) {
		var button = form.querySelector( '.aitp-check-go' );
		var out = form.parentNode.querySelector( '.aitp-check-out' );
		var items = JSON.parse( form.getAttribute( 'data-items' ) || '[]' );
		var then = form.getAttribute( 'data-then' );
		var going = false;
		form.addEventListener( 'submit', function ( e ) {
			if ( going === 'submit' ) {
				return; // The check passed: let the form post (the switch).
			}
			e.preventDefault();
			if ( going ) {
				return;
			}
			going = true;
			var label = button.textContent;
			var capForm = document.querySelector( '#aitp-cap form' );
			var lock = function ( on ) {
				if ( capForm ) {
					capForm.querySelector( 'button' ).disabled = on;
					capForm.querySelector( 'input[name=month_cap]' ).readOnly = on;
				}
			};
			lock( true );
			button.disabled = true;
			button.textContent = cfg.checking;
			out.textContent = '';
			var list = document.createElement( 'ul' );
			list.className = 'aitp-checklist';
			out.appendChild( list );
			var red = false;
			var i = 0;
			function say( text ) {
				var p = document.createElement( 'p' );
				p.textContent = text;
				out.appendChild( p );
			}
			function next() {
				if ( i >= items.length ) {
					if ( red ) {
						say( cfg.checkRed );
						lock( false );
						button.disabled = false;
						button.textContent = label;
						going = false;
					} else if ( then === 'start' ) {
						say( cfg.switching );
						going = 'submit';
						form.submit();
					} else {
						say( cfg.checkDone );
						window.location.href = cfg.home + '&check=1#aitp-check';
					}
					return;
				}
				var it = items[ i ];
				var row = document.createElement( 'li' );
				row.textContent = cfg.checkingOne.replace( '%s', it.name );
				list.appendChild( row );
				var d = new FormData();
				d.append( 'action', 'aitp_home' );
				d.append( '_ajax_nonce', cfg.nonce );
				d.append( 'do', 'check' );
				d.append( 'item', it.id );
				if ( i === 0 ) {
					d.append( 'first', '1' );
				}
				i++;
				fetch( cfg.ajax, { method: 'POST', credentials: 'same-origin', body: d } ).then( function ( r ) {
					return r.json();
				} ).then( function ( r ) {
					if ( r && r.success ) {
						red = red || r.data.level === 'red';
						var tmp = document.createElement( 'ul' );
						tmp.innerHTML = r.data.html; // Built and escaped on the server.
						list.replaceChild( tmp.firstChild, row );
					} else {
						row.textContent = it.name + ': ' + cfg.failed;
					}
					next();
				}, function () {
					row.textContent = it.name + ': ' + cfg.failed;
					next();
				} );
			}
			next();
		} );
	} );
} )();

// Home page, "Let my own AI translate": redraw the card while something goes on; connect a tool.
( function () {
	'use strict';
	var cfg = window.aitpHome;
	var panel = document.getElementById( 'aitp-agent-connect' );
	if ( ! cfg || ! panel ) {
		return;
	}
	var say = document.getElementById( 'aitp-agent-say' );
	var first = panel.innerHTML; // Step 1, for "Connect again".
	var timer = null;

	function card() {
		return document.getElementById( 'aitp-agent' );
	}
	function post( what, more ) {
		var d = new FormData();
		d.append( 'action', 'aitp_home' );
		d.append( '_ajax_nonce', cfg.nonce );
		d.append( 'do', what );
		Object.keys( more || {} ).forEach( function ( k ) {
			d.append( k, more[ k ] );
		} );
		return fetch( cfg.ajax, { method: 'POST', body: d, credentials: 'same-origin' } ).then( function ( r ) {
			return r.json();
		} );
	}
	function plan( now ) {
		clearTimeout( timer );
		var wait = parseInt( card().getAttribute( 'data-live' ), 10 );
		if ( now || wait ) {
			timer = setTimeout( tick, now ? 0 : wait );
		}
	}
	// Somebody is typing or selecting: leave the card alone.
	function in_use( c ) {
		var a = document.activeElement;
		return c.contains( a ) && ( a.tagName === 'INPUT' || ( a.tagName === 'TEXTAREA' && document.hasFocus() ) );
	}
	// What was open, typed or focused stays so in the new card.
	function keep( c, next ) {
		var a = document.activeElement;
		[ 'details', 'input[type=number]' ].forEach( function ( q ) {
			var x = c.querySelector( q ), y = next.querySelector( q );
			if ( x && y ) {
				y.open = x.open;
				if ( x.value !== x.defaultValue ) {
					y.value = x.value;
				}
			}
		} );
		if ( c.contains( a ) ) {
			next.querySelectorAll( a.tagName ).forEach( function ( y ) {
				if ( y.textContent === a.textContent && y.className === a.className ) {
					y.focus();
				}
			} );
		}
	}
	function tick() {
		var c = card();
		if ( document.hidden || ( in_use( c ) && c.getAttribute( 'data-stage' ) !== 'undoing' ) ) {
			timer = setTimeout( tick, 3000 );
			return;
		}
		post( 'agent_step' ).then( function ( j ) {
			if ( ! j || ! j.success ) {
				throw new Error( 'bad response' );
			}
			var box = document.createElement( 'div' );
			box.innerHTML = j.data.html; // Built and escaped on the server.
			var next = box.firstElementChild;
			c = card();
			c.parentNode.insertBefore( next, c );
			keep( c, next );
			c.remove();
			// Only what changed for good is read out, not every count.
			if ( say && next.getAttribute( 'data-stage' ) !== c.getAttribute( 'data-stage' ) ) {
				say.textContent = next.getAttribute( 'data-say' );
			}
			next.querySelectorAll( '.aitp-agent-open' ).forEach( function ( b ) {
				b.setAttribute( 'aria-expanded', panel.hidden ? 'false' : 'true' );
			} );
			plan();
		} ).catch( function () {
			timer = setTimeout( tick, 15000 );
		} );
	}
	function open( on ) {
		panel.hidden = ! on;
		document.querySelectorAll( '.aitp-agent-open' ).forEach( function ( b ) {
			b.setAttribute( 'aria-expanded', on ? 'true' : 'false' );
		} );
		if ( on ) {
			panel.focus();
		} else {
			panel.innerHTML = first; // The key goes from the page.
			var b = document.querySelector( '.aitp-agent-open' );
			if ( b ) {
				b.focus();
			}
		}
	}
	// Can a tool reach the site? The call it makes first, without the login of this browser.
	function test( url, key, out ) {
		out.textContent = cfg.agentTest;
		fetch( url, {
			method: 'POST',
			credentials: 'omit',
			headers: { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', 'X-AITP-Key': key },
			body: JSON.stringify( { jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: '2025-06-18', capabilities: {}, clientInfo: { name: 'aitp-selftest', version: '1' } } } )
		} ).then( function ( r ) {
			return r.text().then( function ( t ) {
				var ok = r.status === 200 && t.indexOf( 'protocolVersion' ) !== -1 && r.headers.get( 'X-AITP-Key-State' ) === 'known';
				out.textContent = ok ? cfg.agentOk : cfg.agentBad.replace( '%s', r.status );
				out.className = 'aitp-agent-test ' + ( ok ? 'aitp-ok' : 'aitp-field-error' );
			} );
		} ).catch( function () {
			out.textContent = cfg.agentBad.replace( '%s', '0' );
			out.className = 'aitp-agent-test aitp-field-error';
		} );
	}
	document.addEventListener( 'click', function ( e ) {
		if ( ! e.target.closest ) {
			return;
		}
		if ( e.target.closest( '.aitp-agent-open' ) ) {
			open( true );
		} else if ( e.target.closest( '.aitp-agent-close' ) ) {
			open( false );
		}
	} );
	panel.addEventListener( 'submit', function ( e ) {
		e.preventDefault();
		var form = e.target;
		var b = form.querySelector( 'button[type=submit]' );
		var err = form.querySelector( '.aitp-agent-error' );
		if ( b.disabled ) {
			return;
		}
		b.disabled = true;
		err.textContent = '';
		post( 'agent_connect', { tool: form.elements.tool.value } ).then( function ( j ) {
			if ( ! j || ! j.success ) {
				err.textContent = j && j.data && j.data.message ? j.data.message : cfg.failed;
				b.disabled = false;
				return;
			}
			panel.innerHTML = j.data.html; // Built and escaped on the server.
			panel.focus();
			test( j.data.url, j.data.key, panel.querySelector( '.aitp-agent-test' ) );
			plan( true );
		} ).catch( function () {
			err.textContent = cfg.failed;
			b.disabled = false;
		} );
	} );
	plan();
} )();
