/**
 * Compatwise admin screens. Plain JavaScript on top of wp.apiFetch and wp.i18n.
 *
 * @package Compatwise
 */
( function () {
	'use strict';

	const data = window.compatwiseData;
	const root = document.getElementById( 'compatwise-app' );
	if ( ! data || ! root ) {
		return;
	}
	const { __, _n, sprintf } = wp.i18n;
	const api = wp.apiFetch;
	const NS = '/compatwise/v1';
	const state = { php: data.php, filter: 'all', kind: 'all', running: false, stop: false };

	/* ---------- tiny DOM helper: text is always set with textContent ---------- */
	function h( tag, attrs, ...kids ) {
		const el = document.createElement( tag );
		Object.entries( attrs || {} ).forEach( ( [ k, v ] ) => {
			if ( null === v || undefined === v || false === v ) {
				return;
			}
			if ( k.startsWith( 'on' ) ) {
				el.addEventListener( k.slice( 2 ).toLowerCase(), v );
			} else if ( 'class' === k ) {
				el.className = v;
			} else {
				el.setAttribute( k, true === v ? '' : v );
			}
		} );
		kids.flat().forEach( ( k ) => {
			if ( null === k || undefined === k || false === k ) {
				return;
			}
			el.appendChild( k instanceof Node ? k : document.createTextNode( String( k ) ) );
		} );
		return el;
	}
	function mount( ...nodes ) {
		root.replaceChildren( ...nodes.filter( Boolean ) );
	}
	function errorBox( err ) {
		return h( 'div', { class: 'notice notice-error inline' }, h( 'p', null, ( err && err.message ) || __( 'Something went wrong. Please try again.', 'compatwise' ) ) );
	}

	/* ---------- cached reads: switching PHP versions is instant after the first load ---------- */
	const cache = {};
	function cached( path ) {
		if ( ! cache[ path ] ) {
			cache[ path ] = api( { path } ).catch( ( e ) => {
				delete cache[ path ];
				throw e;
			} );
		}
		return cache[ path ];
	}
	const reportPath = ( php ) => NS + '/report?php=' + encodeURIComponent( php );
	const targetPath = ( id, php ) => NS + '/target?id=' + encodeURIComponent( id ) + '&php=' + encodeURIComponent( php );
	// Data that came with the page.
	Object.entries( data.boot || {} ).forEach( ( [ k, v ] ) => {
		cache[ k ] = Promise.resolve( v );
	} );
	function forget() {
		Object.keys( cache ).forEach( ( k ) => delete cache[ k ] );
	}
	// Load the other versions quietly so a later click needs no request.
	function preload( make ) {
		// After the screen has settled, so it never competes with the first paint.
		setTimeout( () => {
			[ '8.4', '8.5', '8.6' ].filter( ( v ) => v !== state.php ).forEach( ( v ) => cached( make( v ) ).catch( () => {} ) );
		}, 1200 );
	}

	/* ---------- words ---------- */
	const VERDICT = {
		breaks: __( 'Will break', 'compatwise' ),
		attention: __( 'Needs attention', 'compatwise' ),
		ready: __( 'Ready', 'compatwise' ),
		unknown: __( 'Not checked', 'compatwise' ),
	};
	const VERDICT_HELP = {
		breaks: __( 'Some code stops working on this PHP version, or the plugin was closed. Fix or replace it before you upgrade.', 'compatwise' ),
		attention: __( 'Nothing breaks yet, but it uses code PHP will remove later, or it is not kept up to date.', 'compatwise' ),
		ready: __( 'No known problems for this PHP version.', 'compatwise' ),
		unknown: __( 'Not checked yet.', 'compatwise' ),
	};
	function reasonText( code, row ) {
		const hl = row.health || {};
		switch ( code ) {
			case 'breaks':
				/* translators: %d: number of problems. */
				return sprintf( _n( '%d problem breaks it', '%d problems break it', row.breaks, 'compatwise' ), row.breaks );
			case 'already':
				/* translators: %s: PHP version. */
				return sprintf( __( 'Already fails on PHP %s', 'compatwise' ), String( data.serverPhp ).split( '.' ).slice( 0, 2 ).join( '.' ) );
			case 'warnings':
				/* translators: %d: number of deprecated uses. */
				return sprintf( _n( '%d deprecated use', '%d deprecated uses', row.warnings, 'compatwise' ), row.warnings );
			case 'runtime':
				/* translators: %d: number of notices. */
				return sprintf( _n( '%d live notice', '%d live notices', row.runtime, 'compatwise' ), row.runtime );
			case 'closed':
				return __( 'Closed on WordPress.org', 'compatwise' );
			case 'abandoned':
				return __( 'No update in 2+ years', 'compatwise' );
			case 'untested':
				/* translators: %s: WordPress version. */
				return sprintf( __( 'Tested only up to WordPress %s', 'compatwise' ), hl.tested || '?' );
			case 'outdated':
				/* translators: %s: version number. */
				return sprintf( __( 'Update %s available', 'compatwise' ), hl.latest || '' );
			case 'php-too-old':
				/* translators: %s: PHP version. */
				return sprintf( __( 'Needs PHP %s', 'compatwise' ), hl.requires_php || '' );
			case 'not-scanned':
				return __( 'Code not scanned yet', 'compatwise' );
			case 'stale':
				return __( 'Changed since last scan', 'compatwise' );
		}
		return code;
	}
	function chipTone( code ) {
		if ( [ 'breaks', 'closed', 'php-too-old' ].includes( code ) ) {
			return 'bad';
		}
		if ( [ 'warnings', 'runtime', 'abandoned', 'untested', 'already' ].includes( code ) ) {
			return 'warn';
		}
		return 'neutral';
	}
	function ago( ts ) {
		if ( ! ts ) {
			return '';
		}
		const s = Math.max( 0, Date.now() / 1000 - ts );
		if ( s < 90 ) {
			return __( 'just now', 'compatwise' );
		}
		if ( s < 5400 ) {
			/* translators: %d: minutes. */
			return sprintf( _n( '%d minute ago', '%d minutes ago', Math.round( s / 60 ), 'compatwise' ), Math.round( s / 60 ) );
		}
		if ( s < 129600 ) {
			/* translators: %d: hours. */
			return sprintf( _n( '%d hour ago', '%d hours ago', Math.round( s / 3600 ), 'compatwise' ), Math.round( s / 3600 ) );
		}
		/* translators: %d: days. */
		return sprintf( _n( '%d day ago', '%d days ago', Math.round( s / 86400 ), 'compatwise' ), Math.round( s / 86400 ) );
	}
	function pill( status ) {
		return h( 'span', { class: 'compatwise-pill is-' + status }, VERDICT[ status ] );
	}
	function phpSwitch( onChange, recommended ) {
		const wrap = h( 'div', { class: 'compatwise-seg', role: 'group', 'aria-label': __( 'Check against PHP version', 'compatwise' ) } );
		[ '8.4', '8.5', '8.6' ].forEach( ( v ) => {
			wrap.appendChild(
				h( 'button', {
					type: 'button',
					class: 'compatwise-seg__btn' + ( state.php === v ? ' is-on' : '' ) + ( recommended === v ? ' is-rec' : '' ),
					'aria-pressed': state.php === v ? 'true' : 'false',
					title: recommended === v ? __( 'Recommended next version', 'compatwise' ) : null,
					onClick: () => {
						state.php = v;
						onChange();
					},
				}, 'PHP ' + v )
			);
		} );
		return wrap;
	}

	/* ---------- running checks ---------- */
	const fmt = ( n ) => Number( n || 0 ).toLocaleString();
	function announce( msg ) {
		const live = document.getElementById( 'compatwise-status' );
		if ( live ) {
			live.textContent = msg;
		}
	}
	function scanMark() {
		return h( 'div', { class: 'cw-scanmark', 'aria-hidden': 'true' },
			h( 'span', { class: 'cw-scanmark__ring' } ),
			h( 'span', { class: 'cw-scanmark__ring is-2' } ),
			h( 'span', { class: 'cw-scanmark__tile' },
				h( 'img', { src: data.logo, width: 72, height: 72, alt: '' } ),
				h( 'span', { class: 'cw-scanmark__beam' } ) )
		);
	}
	// Small progress card used when one plugin is scanned again from its details page.
	function progressView( title, done, total, detail ) {
		const pct = total ? Math.round( ( done / total ) * 100 ) : 0;
		return h( 'section', { class: 'cw-console is-compact' },
			scanMark(),
			h( 'div', { class: 'cw-console__main' },
				h( 'h2', { class: 'cw-console__title' }, title ),
				h( 'p', { class: 'cw-console__file' }, detail ),
				h( 'div', { class: 'cw-console__bar', role: 'progressbar', 'aria-valuemin': '0', 'aria-valuemax': '100', 'aria-valuenow': String( pct ) },
					h( 'span', { class: 'cw-console__fill', 'data-pct': String( pct ) } ) )
			)
		);
	}
	function setBar() {
		root.querySelectorAll( '[data-pct]' ).forEach( ( el ) => {
			el.style.width = el.getAttribute( 'data-pct' ) + '%';
		} );
	}
	async function scanTarget( id, onTick ) {
		let p = await api( { path: NS + '/scan', method: 'POST', data: { id, restart: true } } );
		onTick( p );
		while ( ! p.done ) {
			if ( state.stop ) {
				return null;
			}
			p = await api( { path: NS + '/scan', method: 'POST', data: { id } } );
			onTick( p );
		}
		return p;
	}

	// The full run screen: a live console on top and every plugin and theme listed below it.
	function runScreen( ids ) {
		const ui = { rows: {}, tally: {}, counts: { breaks: 0, attention: 0, ready: 0 } };
		ui.title = h( 'h2', { class: 'cw-console__title' }, __( 'Getting ready…', 'compatwise' ) );
		ui.file = h( 'p', { class: 'cw-console__file' }, ' ' );
		ui.fill = h( 'span', { class: 'cw-console__fill' } );
		ui.bar = h( 'div', { class: 'cw-console__bar', role: 'progressbar', 'aria-valuemin': '0', 'aria-valuemax': '100', 'aria-valuenow': '0', 'aria-label': __( 'Overall progress', 'compatwise' ) }, ui.fill );
		ui.pct = h( 'span', { class: 'cw-console__pct' }, '0%' );
		ui.eta = h( 'span', { class: 'cw-console__eta' }, '' );
		const tallies = h( 'div', { class: 'cw-tallies' }, [ 'breaks', 'attention', 'ready' ].map( ( k ) => {
			ui.tally[ k ] = h( 'span', { class: 'cw-tally__num' }, '0' );
			return h( 'div', { class: 'cw-tally is-' + k }, ui.tally[ k ], h( 'span', { class: 'cw-tally__label' }, VERDICT[ k ] ) );
		} ) );
		ui.stop = h( 'button', { type: 'button', class: 'cw-btn cw-btn--ghost', onClick: () => {
			state.stop = true;
			ui.stop.disabled = true;
			ui.stop.textContent = __( 'Stopping…', 'compatwise' );
		} }, __( 'Stop', 'compatwise' ) );

		const list = h( 'ol', { class: 'cw-queue' }, ids.map( ( t ) => {
			const r = {
				state: h( 'span', { class: 'cw-queue__state', 'aria-hidden': 'true' } ),
				info: h( 'span', { class: 'cw-queue__info' }, __( 'Waiting', 'compatwise' ) ),
			};
			r.li = h( 'li', { class: 'cw-queue__item is-waiting' }, r.state,
				h( 'span', { class: 'cw-queue__name' }, t.name,
					h( 'small', null, ( 'plugin' === t.type ? __( 'Plugin', 'compatwise' ) : __( 'Theme', 'compatwise' ) ) + ( t.version ? ' ' + t.version : '' ) ) ),
				r.info );
			ui.rows[ t.id ] = r;
			return r.li;
		} ) );

		mount(
			h( 'section', { class: 'cw-console' },
				scanMark(),
				h( 'div', { class: 'cw-console__main' },
					/* translators: 1: number of plugins and themes, 2: PHP version. */
					h( 'p', { class: 'cw-console__eyebrow' }, sprintf( __( '%1$d plugins and themes · PHP %2$s', 'compatwise' ), ids.length, state.php ) ),
					ui.title, ui.file, ui.bar,
					h( 'div', { class: 'cw-console__row' }, ui.pct, ui.eta )
				),
				h( 'div', { class: 'cw-console__side' }, tallies, ui.stop )
			),
			h( 'section', { class: 'cw-panel' },
				h( 'div', { class: 'cw-panel__head' },
					h( 'h2', null, __( 'Your plugins and themes', 'compatwise' ) ),
					h( 'p', { class: 'compatwise-muted' }, __( 'Your site keeps running normally.', 'compatwise' ) ) ),
				list )
		);

		ui.row = ( id, cls, ...info ) => {
			const r = ui.rows[ id ];
			if ( ! r ) {
				return;
			}
			r.li.className = 'cw-queue__item is-' + cls;
			r.info.replaceChildren( ...info );
		};
		ui.progress = ( frac ) => {
			const pct = Math.max( 0, Math.min( 100, Math.round( frac * 100 ) ) );
			ui.fill.style.width = pct + '%';
			ui.bar.setAttribute( 'aria-valuenow', String( pct ) );
			ui.pct.textContent = pct + '%';
			const secs = ( Date.now() - ui.started ) / 1000;
			if ( frac > 0.04 && secs > 5 ) {
				const left = ( secs * ( 1 - frac ) ) / frac;
				ui.eta.textContent = left < 60 ? __( 'Less than a minute left', 'compatwise' )
					/* translators: %d: minutes. */
					: sprintf( _n( 'About %d minute left', 'About %d minutes left', Math.ceil( left / 60 ), 'compatwise' ), Math.ceil( left / 60 ) );
			}
		};
		ui.count = ( status ) => {
			if ( ! ( status in ui.counts ) ) {
				return;
			}
			ui.counts[ status ]++;
			const n = ui.tally[ status ];
			n.textContent = String( ui.counts[ status ] );
			n.classList.remove( 'is-bump' );
			void n.offsetWidth; // Restart the bump animation.
			n.classList.add( 'is-bump' );
		};
		ui.started = Date.now();
		return ui;
	}

	async function checkEverything( ids, fresh ) {
		state.running = true;
		state.stop = false;
		const ui = runScreen( ids );
		const HEALTH = 0.08; // Share of the bar used by the WordPress.org check.
		try {
			ui.title.textContent = __( 'Checking WordPress.org', 'compatwise' );
			ui.file.textContent = __( 'Closed, abandoned or out of date?', 'compatwise' );
			announce( ui.title.textContent );
			let hp = { done: false, checked: 0, total: 1 };
			while ( ! hp.done && ! state.stop ) {
				hp = await api( { path: NS + '/health', method: 'POST', data: { offset: hp.checked, fresh: !! fresh } } );
				ui.progress( HEALTH * ( hp.total ? hp.checked / hp.total : 1 ) );
			}
			for ( let i = 0; i < ids.length && ! state.stop; i++ ) {
				const t = ids[ i ];
				/* translators: %s: plugin or theme name. */
				ui.title.textContent = sprintf( __( 'Reading %s', 'compatwise' ), t.name );
				announce( ui.title.textContent );
				ui.file.textContent = __( 'Listing files…', 'compatwise' );
				ui.row( t.id, 'scanning', __( 'Listing files…', 'compatwise' ) );
				const p = await scanTarget( t.id, ( q ) => {
					const f = q.total ? q.scanned / q.total : 0;
					ui.file.textContent = q.file || __( 'Listing files…', 'compatwise' );
					ui.row( t.id, 'scanning',
						h( 'span', { class: 'cw-mini' }, h( 'span', { style: 'width:' + Math.round( f * 100 ) + '%' } ) ),
						/* translators: 1: files read, 2: total files. */
						sprintf( __( '%1$s of %2$s files', 'compatwise' ), fmt( q.scanned ), fmt( q.total ) ) );
					ui.progress( HEALTH + ( 1 - HEALTH ) * ( ( i + f ) / ids.length ) );
				} );
				if ( ! p ) {
					ui.row( t.id, 'waiting', __( 'Stopped', 'compatwise' ) );
					break;
				}
				forget();
				const rep = await api( { path: reportPath( state.php ) } );
				const row = rep.rows.find( ( r ) => r.id === t.id );
				const status = row ? row.status : 'unknown';
				ui.row( t.id, 'done is-' + status, pill( status ) );
				ui.count( status );
			}
		} catch ( e ) {
			state.running = false;
			root.prepend( errorBox( e ) );
			return;
		}
		state.running = false;
		data.firstRun = false;
		if ( ! state.stop ) {
			ui.progress( 1 );
			ui.title.textContent = __( 'All done', 'compatwise' );
			ui.file.textContent = ' ';
			ui.eta.textContent = '';
			announce( __( 'Check finished. Showing results.', 'compatwise' ) );
			await new Promise( ( r ) => setTimeout( r, 900 ) );
		}
		renderOverview();
	}

	/* ---------- overview ---------- */
	const GROUPS = [
		[ 'breaks', __( 'Fix first', 'compatwise' ) ],
		[ 'attention', __( 'Keep an eye on', 'compatwise' ) ],
		[ 'unknown', __( 'Not checked yet', 'compatwise' ) ],
		[ 'ready', __( 'All good', 'compatwise' ) ],
	];
	function copyText( text, btn ) {
		const done = () => {
			const old = btn.textContent;
			btn.textContent = __( 'Copied', 'compatwise' );
			setTimeout( () => {
				btn.textContent = old;
			}, 1600 );
		};
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( text ).then( done, () => fallbackCopy( text, done ) );
		} else {
			fallbackCopy( text, done );
		}
	}
	function fallbackCopy( text, done ) {
		const ta = h( 'textarea', { class: 'screen-reader-text', 'aria-hidden': 'true' } );
		ta.value = text;
		document.body.appendChild( ta );
		ta.select();
		try {
			document.execCommand( 'copy' );
			done();
		} catch ( e ) {}
		ta.remove();
	}
	function summaryText( rep ) {
		const lines = [];
		/* translators: 1: PHP version, 2: site address. */
		lines.push( sprintf( __( 'Compatwise check for PHP %1$s on %2$s', 'compatwise' ), state.php, data.siteUrl ) );
		/* translators: 1: PHP version, 2: WordPress version. */
		lines.push( sprintf( __( 'The site runs PHP %1$s and WordPress %2$s.', 'compatwise' ), rep.server.php, data.wpVersion ) );
		GROUPS.forEach( ( [ k, label ] ) => {
			const rows = rep.rows.filter( ( r ) => r.status === k );
			if ( rows.length ) {
				lines.push( '' );
				lines.push( label + ' (' + rows.length + ')' );
				rows.forEach( ( r ) => {
					const why = 'ready' === k ? '' : r.reasons.filter( ( c ) => 'not-scanned' !== c ).map( ( c ) => reasonText( c, r ) ).join( ', ' );
					lines.push( '- ' + r.name + ' ' + r.version + ( why ? ': ' + why : '' ) );
				} );
			}
		} );
		return lines.join( '\n' );
	}
	function hostText( rep ) {
		const sv = rep.server;
		const asks = [];
		if ( false === sv.secure || sv.latest ) {
			/* translators: 1: PHP version, 2: newest patch release. */
			asks.push( sprintf( __( 'Please update PHP %1$s to %2$s or newer, for the latest security fixes. This is a routine patch update.', 'compatwise' ), sv.php, sv.latest || sv.branch ) );
		}
		const plan = state.php > sv.branch ? state.php : sv.recommended;
		if ( plan ) {
			/* translators: %s: PHP version. */
			asks.push( sprintf( __( 'I am also planning to move to PHP %s. Can you confirm it is available on my plan and how I switch back if needed?', 'compatwise' ), plan ) );
		}
		if ( ! asks.length ) {
			asks.push( __( 'Can you confirm my site gets PHP security updates, and which newer PHP versions my plan offers?', 'compatwise' ) );
		}
		return [
			__( 'Hello,', 'compatwise' ),
			'',
			/* translators: 1: site address, 2: PHP version. */
			sprintf( __( 'My WordPress site %1$s runs PHP %2$s.', 'compatwise' ), data.siteUrl, sv.php ),
			...asks,
			'',
			__( 'Thank you.', 'compatwise' ),
		].join( '\n' );
	}
	function askHostDialog( rep ) {
		const ta = h( 'textarea', { class: 'cw-dialog__text', rows: '11', 'aria-label': __( 'Message for your host', 'compatwise' ) } );
		ta.value = hostText( rep );
		const copy = h( 'button', { type: 'button', class: 'button button-primary', onClick: () => copyText( ta.value, copy ) }, __( 'Copy message', 'compatwise' ) );
		const dlg = h( 'dialog', { class: 'cw-dialog', 'aria-labelledby': 'cw-dialog-title' },
			h( 'h2', { id: 'cw-dialog-title' }, __( 'Ask your host', 'compatwise' ) ),
			h( 'p', { class: 'compatwise-muted' }, __( 'Send this to your hosting support. You can edit it first.', 'compatwise' ) ),
			ta,
			h( 'div', { class: 'cw-dialog__actions' },
				h( 'button', { type: 'button', class: 'button', onClick: () => dlg.close() }, __( 'Close', 'compatwise' ) ),
				copy )
		);
		dlg.addEventListener( 'close', () => dlg.remove() );
		document.body.appendChild( dlg );
		if ( dlg.showModal ) {
			dlg.showModal();
		} else {
			dlg.setAttribute( 'open', '' );
		}
	}
	function serverStrip( rep ) {
		const sv = rep.server;
		const parts = [];
		if ( false === sv.secure ) {
			/* translators: %s: PHP version. */
			parts.push( sprintf( __( 'PHP %s on this server is missing security fixes.', 'compatwise' ), sv.php ) );
		} else if ( sv.latest ) {
			/* translators: 1: PHP version on the server, 2: newer patch release. */
			parts.push( sprintf( __( 'PHP %1$s is behind %2$s, which has newer security and bug fixes.', 'compatwise' ), sv.php, sv.latest ) );
		}
		if ( null !== sv.eolDays && sv.eolDays < 0 ) {
			/* translators: 1: PHP branch, 2: date. */
			parts.push( sprintf( __( 'PHP %1$s stopped getting security fixes on %2$s.', 'compatwise' ), sv.branch, sv.eol ) );
		} else if ( null !== sv.eolDays && sv.eolDays <= 180 ) {
			/* translators: 1: PHP branch, 2: date. */
			parts.push( sprintf( __( 'PHP %1$s stops getting security fixes on %2$s.', 'compatwise' ), sv.branch, sv.eol ) );
		}
		if ( ! parts.length ) {
			return null;
		}
		const urgent = false === sv.secure || ( null !== sv.eolDays && sv.eolDays < 0 );
		return h( 'div', { class: 'cw-strip' + ( urgent ? ' is-urgent' : '' ) },
			h( 'span', { class: 'cw-strip__icon', 'aria-hidden': 'true' }, '!' ),
			h( 'p', null, parts.join( ' ' ) ),
			h( 'button', { type: 'button', class: 'button', onClick: () => askHostDialog( rep ) }, __( 'Ask your host', 'compatwise' ) )
		);
	}

	async function setWporg( on ) {
		await api( { path: NS + '/settings', method: 'POST', data: { wporg: !! on } } );
		data.wporg = !! on;
		forget();
	}
	const WPORG_NOTE = __( 'WordPress.org gets each plugin folder name and your PHP version number. Nothing else.', 'compatwise' );
	// First visit: one click starts the check, and the user decides about WordPress.org right there.
	function welcome( rows ) {
		const start = async ( on ) => {
			try {
				await setWporg( on );
			} catch ( e ) {
				root.prepend( errorBox( e ) );
				return;
			}
			checkEverything( rows, false );
		};
		const list = h( 'section', { class: 'cw-panel' },
			h( 'ol', { class: 'cw-queue' }, rows.map( ( t ) => h( 'li', { class: 'cw-queue__item is-waiting' },
				h( 'span', { class: 'cw-queue__state', 'aria-hidden': 'true' } ),
				h( 'span', { class: 'cw-queue__name' }, t.name,
					h( 'small', null, ( 'plugin' === t.type ? __( 'Plugin', 'compatwise' ) : __( 'Theme', 'compatwise' ) ) + ( t.version ? ' ' + t.version : '' ) + ( t.active ? ' · ' + __( 'Active', 'compatwise' ) : '' ) ) ),
				h( 'span', { class: 'cw-queue__info' }, '' ) ) ) ) );
		return [ h( 'section', { class: 'cw-console cw-welcome' },
			scanMark(),
			h( 'div', { class: 'cw-console__main' },
				/* translators: %d: number of plugins and themes. */
				h( 'h2', { class: 'cw-hero__title' }, sprintf( _n( 'Check %d plugin or theme', 'Check %d plugins and themes', rows.length, 'compatwise' ), rows.length ) ),
				h( 'p', { class: 'cw-welcome__sub' }, __( 'Files are read on your server, never run. It takes about a minute.', 'compatwise' ) ),
				h( 'div', { class: 'cw-welcome__actions' },
					h( 'button', { type: 'button', class: 'cw-btn cw-btn--primary', onClick: () => start( true ) }, __( 'Check code and WordPress.org status', 'compatwise' ) ),
					h( 'button', { type: 'button', class: 'cw-btn cw-btn--ghost', onClick: () => start( false ) }, __( 'Code only', 'compatwise' ) ) ),
				h( 'p', { class: 'cw-welcome__note' }, __( 'WordPress.org status shows closed, abandoned and outdated plugins.', 'compatwise' ) + ' ' + WPORG_NOTE )
			)
		), list ];
	}
	function consentStrip() {
		if ( null !== data.wporg && undefined !== data.wporg ) {
			return null;
		}
		const strip = h( 'div', { class: 'cw-strip is-info' },
			h( 'span', { class: 'cw-strip__icon', 'aria-hidden': 'true' }, 'i' ),
			h( 'p', null, __( 'Also check which plugins are closed, abandoned or outdated on WordPress.org?', 'compatwise' ), h( 'small', null, WPORG_NOTE ) ),
			h( 'button', { type: 'button', class: 'button button-primary', onClick: async () => {
				await setWporg( true );
				renderOverview();
			} }, __( 'Yes, check', 'compatwise' ) ),
			h( 'button', { type: 'button', class: 'button', onClick: async () => {
				await setWporg( false );
				strip.remove();
			} }, __( 'No', 'compatwise' ) )
		);
		return strip;
	}

	async function renderOverview() {
		let rep;
		try {
			rep = await cached( reportPath( state.php ) );
		} catch ( e ) {
			mount( errorBox( e ) );
			return;
		}
		if ( data.firstRun ) {
			mount( ...welcome( rep.rows ) );
			return;
		}
		const s = rep.summary;
		const sv = rep.server;
		const n = rep.rows.length;
		const last = rep.rows.reduce( ( m, r ) => Math.max( m, r.scanned || 0 ), 0 );
		let headline;
		if ( s.breaks ) {
			/* translators: 1: number that break, 2: total, 3: PHP version. */
			headline = sprintf( _n( '%1$d of %2$d will break on PHP %3$s', '%1$d of %2$d will break on PHP %3$s', s.breaks, 'compatwise' ), s.breaks, n, state.php );
		} else if ( s.attention ) {
			/* translators: %s: PHP version. */
			headline = sprintf( __( 'Nothing breaks on PHP %s', 'compatwise' ), state.php );
		} else if ( s.unknown && s.ready ) {
			/* translators: 1: number not checked, 2: total. */
			headline = sprintf( _n( '%1$d of %2$d is not checked yet', '%1$d of %2$d are not checked yet', s.unknown, 'compatwise' ), s.unknown, n );
		} else if ( s.ready ) {
			/* translators: 1: total, 2: PHP version. */
			headline = sprintf( _n( '%1$d is ready for PHP %2$s', 'All %1$d are ready for PHP %2$s', n, 'compatwise' ), n, state.php );
		} else {
			headline = __( 'Not checked yet', 'compatwise' );
		}
		const tone = s.breaks ? 'breaks' : ( s.attention ? 'attention' : ( s.ready ? 'ready' : 'unknown' ) );
		const meter = h( 'div', { class: 'cw-meter', 'aria-hidden': 'true' },
			[ 'breaks', 'attention', 'ready', 'unknown' ].filter( ( k ) => s[ k ] ).map( ( k ) =>
				h( 'span', { class: 'cw-meter__seg is-' + k, style: 'flex-grow:' + s[ k ] } ) ) );
		const legend = h( 'p', { class: 'cw-legend' },
			[ 'breaks', 'attention', 'ready', 'unknown' ].filter( ( k ) => s[ k ] ).map( ( k ) =>
				h( 'span', { class: 'cw-legend__item is-' + k }, h( 'b', null, String( s[ k ] ) ), ' ', VERDICT[ k ] ) ) );

		const eol = sv.versions[ state.php ];
		const copyBtn = h( 'button', { type: 'button', class: 'cw-link', onClick: () => copyText( summaryText( rep ), copyBtn ) }, __( 'Copy summary', 'compatwise' ) );
		const hero = h( 'section', { class: 'cw-console cw-hero is-' + tone },
			h( 'div', { class: 'cw-console__main' },
				h( 'h2', { class: 'cw-hero__title' }, headline ),
				legend,
				meter
			),
			h( 'div', { class: 'cw-console__side cw-hero__side' },
				phpSwitch( renderOverview, sv.recommended ),
				h( 'p', { class: 'cw-hero__note' },
					/* translators: %s: date. */
					eol ? sprintf( __( 'Supported until %s', 'compatwise' ), eol ) : '',
					state.php === sv.recommended ? h( 'span', { class: 'cw-rec' }, __( 'Recommended', 'compatwise' ) ) : null ),
				h( 'button', { type: 'button', class: 'cw-btn cw-btn--primary', onClick: () => checkEverything( rep.rows, true ) }, __( 'Check again', 'compatwise' ) ),
				h( 'div', { class: 'cw-hero__links' },
					copyBtn,
					h( 'button', { type: 'button', class: 'cw-link', onClick: () => askHostDialog( rep ) }, __( 'Ask your host', 'compatwise' ) ),
					h( 'a', { class: 'cw-link', href: data.export + '&php=' + encodeURIComponent( state.php ) }, 'CSV' ) ),
				/* translators: %s: time ago. */
				last ? h( 'p', { class: 'cw-hero__when' }, sprintf( __( 'Checked %s', 'compatwise' ), ago( last ) ) ) : null
			)
		);

		const groups = GROUPS.map( ( [ k, label ] ) => {
			const rows = rep.rows.filter( ( r ) => r.status === k );
			if ( ! rows.length ) {
				return null;
			}
			const list = h( 'ul', { class: 'cw-rows' }, rows.map( rowView ) );
			const head = [ h( 'span', { class: 'cw-group__dot is-' + k, 'aria-hidden': 'true' } ), label, h( 'span', { class: 'cw-group__count' }, String( rows.length ) ) ];
			// Long "all good" lists start folded when something else needs a look.
			if ( 'ready' === k && ( s.breaks || s.attention ) ) {
				return h( 'details', { class: 'cw-group is-' + k }, h( 'summary', { class: 'cw-group__head' }, ...head ), list );
			}
			return h( 'section', { class: 'cw-group is-' + k }, h( 'h3', { class: 'cw-group__head' }, ...head ), list );
		} );

		const checklist = h( 'details', { class: 'cw-checklist' },
			/* translators: %s: PHP version. */
			h( 'summary', null, sprintf( __( 'Before you switch to PHP %s', 'compatwise' ), state.php ) ),
			h( 'ol', null,
				h( 'li', null, h( 'b', null, __( 'Back up', 'compatwise' ) ), ' ', __( 'files and database.', 'compatwise' ) ),
				h( 'li', null, h( 'b', null, __( 'Test on staging', 'compatwise' ) ), ' ', __( 'first: checkout, forms, logins.', 'compatwise' ) ),
				h( 'li', null, h( 'b', null, __( 'Know the way back:', 'compatwise' ) ), ' ', __( 'most hosts let you pick the old PHP version again.', 'compatwise' ) ) ) );

		mount( consentStrip(), serverStrip( rep ), hero, ...groups.filter( Boolean ), checklist,
			h( 'p', { class: 'compatwise-muted compatwise-foot' }, __( 'Files are read, never run. Only plugin names are sent to WordPress.org.', 'compatwise' ) ) );
		preload( reportPath );
	}
	function rowView( r ) {
		const detail = data.overview + '&target=' + encodeURIComponent( r.id );
		const chips = r.reasons.filter( ( c ) => 'not-scanned' !== c || 'unknown' === r.status ).map( ( c ) => h( 'span', { class: 'compatwise-chip is-' + chipTone( c ) }, reasonText( c, r ) ) );
		if ( r.health && 'elsewhere' === r.health.source && 'ready' !== r.status ) {
			chips.push( h( 'span', { class: 'compatwise-chip is-neutral' }, __( 'Not on WordPress.org', 'compatwise' ) ) );
		}
		return h( 'li', { class: 'cw-row' },
			h( 'a', { class: 'cw-row__link', href: detail },
				h( 'span', { class: 'cw-row__name' }, r.name,
					h( 'small', null, ( 'plugin' === r.type ? __( 'Plugin', 'compatwise' ) : __( 'Theme', 'compatwise' ) ) + ' ' + r.version + ( r.active ? ' · ' + __( 'Active', 'compatwise' ) : '' ) ) ),
				chips.length ? h( 'span', { class: 'compatwise-chips' }, chips ) : h( 'span', { class: 'compatwise-muted cw-row__ok' }, __( 'No problems found', 'compatwise' ) ),
				h( 'span', { class: 'cw-row__go', 'aria-hidden': 'true' }, '›' ) )
		);
	}

	/* ---------- one plugin or theme ---------- */
	async function renderTarget() {
		let d;
		try {
			d = await cached( targetPath( data.target, state.php ) );
		} catch ( e ) {
			mount( errorBox( e ) );
			return;
		}
		const t = d.target;
		const hl = d.health;
		const rep = await cached( reportPath( state.php ) );
		const row = rep.rows.find( ( r ) => r.id === t.id ) || { status: 'unknown', reasons: [] };

		const rescan = async () => {
			try {
				await scanTarget( t.id, ( p ) => {
					/* translators: 1: files scanned, 2: total files. */
					mount( progressView( __( 'Scanning…', 'compatwise' ), p.scanned, p.total, sprintf( __( '%1$d of %2$d files read.', 'compatwise' ), p.scanned, p.total ) ) );
					setBar();
				} );
			} catch ( e ) {
				mount( errorBox( e ) );
				return;
			}
			forget();
			renderTarget();
		};

		const facts = [];
		const fact = ( k, v ) => facts.push( h( 'div', { class: 'compatwise-fact' }, h( 'dt', null, k ), h( 'dd', null, v ) ) );
		fact( __( 'Version', 'compatwise' ), t.version || '?' );
		fact( __( 'Status', 'compatwise' ), t.active ? __( 'Active', 'compatwise' ) : __( 'Inactive', 'compatwise' ) );
		if ( hl ) {
			let src = __( 'Listed', 'compatwise' );
			if ( hl.closed ) {
				src = __( 'Closed', 'compatwise' );
			} else if ( 'elsewhere' === hl.source ) {
				src = __( 'Not listed (premium or custom)', 'compatwise' );
			} else if ( 'unknown' === hl.source ) {
				src = __( 'Could not reach WordPress.org', 'compatwise' );
			}
			fact( __( 'WordPress.org', 'compatwise' ), src );
			if ( hl.last_updated ) {
				/* translators: %d: days. */
				fact( __( 'Last updated', 'compatwise' ), sprintf( _n( '%d day ago', '%d days ago', hl.days, 'compatwise' ), hl.days ) );
			}
			if ( hl.tested ) {
				fact( __( 'Tested up to', 'compatwise' ), 'WordPress ' + hl.tested );
			}
		}
		fact( __( 'Requires PHP', 'compatwise' ), ( hl && hl.requires_php ) || t.requires_php || __( 'Not stated', 'compatwise' ) );
		if ( d.result ) {
			/* translators: 1: number of files, 2: time ago. */
			fact( __( 'Last scan', 'compatwise' ), sprintf( _n( '%1$d file, %2$s', '%1$d files, %2$s', d.result.files, 'compatwise' ), d.result.files, ago( d.result.scanned ) ) );
		}

		const banner = h( 'div', { class: 'compatwise-verdict is-' + row.status },
			pill( row.status ),
			h( 'p', null, VERDICT_HELP[ row.status ] ),
			h( 'div', { class: 'compatwise-verdict__actions' },
				phpSwitch( renderTarget ),
				h( 'button', { type: 'button', class: 'button button-primary', onClick: rescan }, d.result ? __( 'Scan again', 'compatwise' ) : __( 'Scan now', 'compatwise' ) )
			)
		);

		const parts = [ banner, h( 'dl', { class: 'compatwise-facts' }, facts ) ];

		if ( hl && ( hl.closed || ( hl.flags || [] ).includes( 'abandoned' ) ) ) {
			parts.push( h( 'div', { class: 'notice notice-warning inline compatwise-alt' },
				h( 'p', null, hl.closed ? __( 'This plugin was closed on WordPress.org, so it gets no more fixes. Plan to replace it.', 'compatwise' ) : __( 'This plugin has had no update for more than two years. Consider a maintained alternative.', 'compatwise' ) ),
				h( 'p', null, h( 'a', { class: 'button', href: data.install + '?tab=search&type=term&s=' + encodeURIComponent( t.name ) }, __( 'Find a maintained alternative', 'compatwise' ) ) )
			) );
		}

		// Findings grouped by file.
		const findings = d.findings;
		parts.push( h( 'h2', { class: 'compatwise-h2' },
			/* translators: %s: PHP version. */
			sprintf( __( 'Code checks for PHP %s', 'compatwise' ), state.php ) ) );
		if ( ! d.result ) {
			parts.push( h( 'p', { class: 'compatwise-muted' }, __( 'This code has not been scanned yet.', 'compatwise' ) ) );
		} else if ( ! findings.length ) {
			parts.push( h( 'p', { class: 'compatwise-ok' }, __( 'No problems found in the code for this PHP version.', 'compatwise' ) ) );
		} else {
			const byFile = {};
			findings.forEach( ( f ) => {
				( byFile[ f.file ] = byFile[ f.file ] || [] ).push( f );
			} );
			Object.keys( byFile ).forEach( ( file ) => {
				parts.push( h( 'div', { class: 'compatwise-file' },
					h( 'h3', { class: 'compatwise-file__name' }, h( 'code', null, file ) ),
					h( 'ul', { class: 'compatwise-findings' }, byFile[ file ].map( findingView ) )
				) );
			} );
			if ( d.result.truncated ) {
				/* translators: %d: number of findings. */
				parts.push( h( 'p', { class: 'compatwise-muted' }, sprintf( __( 'Showing the first findings only. %d were found in total; download the CSV for the full list.', 'compatwise' ), d.result.total ) ) );
			}
		}

		parts.push( h( 'h2', { class: 'compatwise-h2' }, __( 'Live warnings from this site', 'compatwise' ) ) );
		if ( d.runtime.length ) {
			parts.push( h( 'ul', { class: 'compatwise-findings' }, d.runtime.map( ( r ) => h( 'li', { class: 'compatwise-finding' },
				h( 'span', { class: 'compatwise-chip is-warn' }, 'PHP ' + r.php ),
				h( 'div', { class: 'compatwise-finding__body' }, h( 'p', null, r.message ),
					/* translators: 1: file and line, 2: how many times. */
					h( 'p', { class: 'compatwise-muted' }, sprintf( _n( '%1$s · seen %2$d time', '%1$s · seen %2$d times', r.count, 'compatwise' ), r.file + ':' + r.line, r.count ) ) )
			) ) ) );
		} else {
			parts.push( h( 'p', { class: 'compatwise-muted' }, data.runtime ? __( 'No PHP warnings noted for this one yet.', 'compatwise' ) : h( 'span', null, __( 'Live warnings are off. ', 'compatwise' ), h( 'a', { href: data.settings }, __( 'Turn them on in Settings', 'compatwise' ) ) ) ) );
		}
		mount( ...parts );
		preload( ( v ) => targetPath( data.target, v ) );
		preload( reportPath );
	}
	function findingView( f ) {
		let tone = 'removed' === f.level ? 'bad' : 'warn';
		/* translators: %s: PHP version. */
		let label = 'removed' === f.level ? sprintf( __( 'Breaks on PHP %s', 'compatwise' ), f.php ) : sprintf( __( 'Deprecated in PHP %s', 'compatwise' ), f.php );
		let note = '';
		if ( f.guarded ) {
			tone = 'neutral';
			label = __( 'Safely guarded', 'compatwise' );
			note = __( 'The code checks first that this exists, or ships its own copy.', 'compatwise' );
		} else if ( f.suppressed ) {
			tone = 'neutral';
			label = __( 'Marked safe by author', 'compatwise' );
			note = __( 'The plugin authors marked this line as intentional. Not verified by Compatwise.', 'compatwise' );
		} else if ( f.already ) {
			/* translators: %s: PHP version. */
			label = sprintf( __( 'Already fails on PHP %s', 'compatwise' ), String( data.serverPhp ).split( '.' ).slice( 0, 2 ).join( '.' ) );
			note = __( 'Your site runs this PHP now, so this code is not running today. It fails if it ever does.', 'compatwise' );
		}
		const li = h( 'li', { class: 'compatwise-finding' + ( f.dismissed ? ' is-dismissed' : '' ) },
			h( 'span', { class: 'compatwise-chip is-' + tone }, label ),
			h( 'div', { class: 'compatwise-finding__body' },
				h( 'p', null, h( 'code', null, f.symbol ), ' ', f.message ),
				h( 'p', { class: 'compatwise-muted' },
					/* translators: %d: line number. */
					sprintf( __( 'Line %d', 'compatwise' ), f.line ), f.fix ? ' · ' + f.fix : '',
					note ? ' · ' + note : '' )
			),
			h( 'button', { type: 'button', class: 'button-link compatwise-dismiss', onClick: async () => {
				await api( { path: NS + '/dismiss', method: 'POST', data: { key: f.key, undo: !! f.dismissed } } );
				forget();
				renderTarget();
			} }, f.dismissed ? __( 'Undo', 'compatwise' ) : __( 'Not a problem', 'compatwise' ) )
		);
		return li;
	}

	/* ---------- settings ---------- */
	function toast( msg ) {
		document.querySelectorAll( '.cw-toast' ).forEach( ( t ) => t.remove() );
		const t = h( 'div', { class: 'cw-toast', role: 'status' }, msg );
		document.body.appendChild( t );
		setTimeout( () => t.classList.add( 'is-out' ), 2200 );
		setTimeout( () => t.remove(), 2600 );
	}
	async function renderSettings() {
		let s;
		try {
			s = await cached( NS + '/settings' );
		} catch ( e ) {
			mount( errorBox( e ) );
			return;
		}
		const save = async ( patch, msg ) => {
			try {
				s = await api( { path: NS + '/settings', method: 'POST', data: patch } );
				forget();
				cache[ NS + '/settings' ] = Promise.resolve( s );
				data.php = state.php = s.target_php;
				data.runtime = s.runtime;
				data.wporg = s.wporg;
				renderSettings();
				toast( msg );
			} catch ( e ) {
				root.prepend( errorBox( e ) );
			}
		};
		const toggle = ( label, on, patch, msgOn, msgOff ) => h( 'label', { class: 'cw-switch' },
			h( 'input', { type: 'checkbox', role: 'switch', checked: !! on, onChange: ( e ) => save( { [ patch ]: e.target.checked }, e.target.checked ? msgOn : msgOff ) } ),
			h( 'span', { class: 'cw-switch__state', 'aria-hidden': 'true' }, on ? __( 'On', 'compatwise' ) : __( 'Off', 'compatwise' ) ),
			h( 'span', { class: 'screen-reader-text' }, label ) );
		const seg = h( 'div', { class: 'compatwise-seg', role: 'group', 'aria-label': __( 'Default PHP version', 'compatwise' ) },
			[ '8.4', '8.5', '8.6' ].map( ( v ) => h( 'button', {
				type: 'button',
				class: 'compatwise-seg__btn' + ( s.target_php === v ? ' is-on' : '' ),
				'aria-pressed': s.target_php === v ? 'true' : 'false',
				onClick: () => save( { target_php: v }, sprintf( /* translators: %s: PHP version. */ __( 'Results now open on PHP %s.', 'compatwise' ), v ) ),
			}, 'PHP ' + v ) ) );
		const row = ( title, hint, control ) => h( 'div', { class: 'cw-set' },
			h( 'div', { class: 'cw-set__text' }, h( 'h3', null, title ), hint ? h( 'p', null, hint ) : null ),
			h( 'div', { class: 'cw-set__control' }, control ) );
		const btn = ( label, patch, msg, danger ) => h( 'button', { type: 'button', class: 'button' + ( danger ? ' cw-danger' : '' ), onClick: () => save( patch, msg ) }, label );

		mount(
			h( 'h2', { class: 'cw-settings__title' }, __( 'How checks work', 'compatwise' ) ),
			h( 'div', { class: 'cw-settings' },
				row( __( 'Default PHP version', 'compatwise' ), __( 'Results open on this version. You can switch any time on the results page.', 'compatwise' ), seg ),
				row( __( 'Check plugins on WordPress.org', 'compatwise' ), __( 'Finds closed, abandoned and outdated plugins. Sends only plugin folder names and your PHP version.', 'compatwise' ),
					toggle( __( 'Check plugins on WordPress.org', 'compatwise' ), true === s.wporg, 'wporg', __( 'On. The next check includes WordPress.org status.', 'compatwise' ), __( 'Off. WordPress.org data was deleted.', 'compatwise' ) ) ),
				row( __( 'Live warnings', 'compatwise' ),
					( s.runtime && data.runtimeEnd )
						/* translators: %s: date. */
						? sprintf( __( 'Noting PHP warnings while your site runs, until %s.', 'compatwise' ), data.runtimeEnd )
						: __( 'Notes PHP warnings while your site runs, to catch what a file scan can miss. Turns itself off after 7 days.', 'compatwise' ),
					toggle( __( 'Live warnings', 'compatwise' ), s.runtime, 'runtime', __( 'Live warnings on for 7 days.', 'compatwise' ), __( 'Live warnings off.', 'compatwise' ) ) )
			),
			h( 'h2', { class: 'cw-settings__title' }, __( 'Your data', 'compatwise' ) ),
			h( 'div', { class: 'cw-settings' },
				row( __( 'Download report', 'compatwise' ), __( 'Every plugin and finding as a CSV file.', 'compatwise' ),
					h( 'a', { class: 'button', href: data.export + '&php=' + encodeURIComponent( s.target_php ) }, __( 'Download CSV', 'compatwise' ) ) ),
				row( __( 'Hidden findings', 'compatwise' ), __( 'Findings you marked as "Not a problem".', 'compatwise' ),
					btn( __( 'Show them again', 'compatwise' ), { clear: 'dismissed' }, __( 'Hidden findings are back.', 'compatwise' ) ) ),
				row( __( 'Saved live warnings', 'compatwise' ), __( 'Warnings noted while Live warnings was on.', 'compatwise' ),
					btn( __( 'Delete', 'compatwise' ), { clear: 'runtime' }, __( 'Saved warnings deleted.', 'compatwise' ) ) ),
				row( __( 'All results', 'compatwise' ), __( 'Start fresh. Your next visit runs a new check.', 'compatwise' ),
					btn( __( 'Delete all', 'compatwise' ), { clear: 'results' }, __( 'All results deleted.', 'compatwise' ), true ) )
			)
		);
	}

	if ( 'settings' === data.page ) {
		renderSettings();
	} else if ( 'target' === data.page ) {
		renderTarget();
	} else {
		renderOverview();
	}
}() );
