( function () {
	const { __, _n, sprintf } = wp.i18n;
	const apiFetch = wp.apiFetch;
	const labels =
		( window.perfdbcNetwork && window.perfdbcNetwork.labels ) || {};
	const kinds = Object.keys( labels );
	const CAP = 100000;

	const tbody = document.querySelector( '#perfdbc-network tbody' );
	const notes = document.getElementById( 'perfdbc-network-notes' );
	const pager = document.getElementById( 'perfdbc-network-pages' );
	const columns = kinds.length + 3;
	const byId = ( id ) => document.getElementById( id );
	const countAllButton = byId( 'perfdbc-count-all' );
	const deleteAllButton = byId( 'perfdbc-delete-all' );
	const cancelButton = byId( 'perfdbc-network-cancel' );
	const backupLine = byId( 'perfdbc-network-backup' );
	const backupBox = byId( 'perfdbc-network-backup-box' );
	const backupError = byId( 'perfdbc-network-backup-error' );
	const progress = byId( 'perfdbc-network-progress' );
	const result = byId( 'perfdbc-network-result' );
	const counted = {}; // "site:kind" -> a count made in this page view.
	let current = null; // The last overview.
	let counting = false;
	let stopCounting = false;
	let timer = null;
	let wasRunning = false;

	function el( tag, text ) {
		const node = document.createElement( tag );
		if ( text !== undefined ) {
			node.textContent = text;
		}
		return node;
	}

	function cell( row, content ) {
		const td = el( 'td' );
		if ( typeof content === 'string' ) {
			td.textContent = content;
		} else {
			td.appendChild( content );
		}
		row.appendChild( td );
	}

	function countText( entry ) {
		if ( ! entry ) {
			return __( 'not counted yet', 'performant-database-cleanup' );
		}
		const number = entry.capped ? CAP : entry.number;
		const text = entry.capped
			? sprintf(
					/* translators: %s: a number such as 100,000. */
					__( '%s or more', 'performant-database-cleanup' ),
					number.toLocaleString()
				)
			: number.toLocaleString();
		const wrap = el( 'span', text );
		if ( entry.at ) {
			wrap.appendChild( el( 'br' ) );
			wrap.appendChild(
				el( 'small', new Date( entry.at * 1000 ).toLocaleString() )
			);
		}
		return wrap;
	}

	function button( text, label, onClick, disabled ) {
		const b = el( 'button', text );
		b.type = 'button';
		b.className = 'button button-small';
		b.setAttribute( 'aria-label', label );
		b.disabled = !! disabled;
		b.addEventListener( 'click', onClick );
		return b;
	}

	function countCell( site, key ) {
		const entry = site.counts[ key ];
		const wrap = el( 'div' );
		const running = queueRunning() || site.state === 'running';
		const where = labels[ key ] + ' · ' + site.address;
		const text = countText( entry );
		wrap.appendChild(
			typeof text === 'string' ? document.createTextNode( text ) : text
		);
		wrap.appendChild( el( 'br' ) );
		wrap.appendChild(
			button(
				__( 'Count', 'performant-database-cleanup' ),
				sprintf(
					/* translators: 1: kind of clean-up, 2: site address. */
					__( 'Count %1$s on %2$s', 'performant-database-cleanup' ),
					labels[ key ],
					site.address
				),
				() => countOne( site.id, key ),
				running || counting
			)
		);
		if ( counted[ site.id + ':' + key ] && entry && entry.number > 0 ) {
			wrap.appendChild( document.createTextNode( ' ' ) );
			wrap.appendChild(
				button(
					sprintf(
						/* translators: %s: a number of items. */
						_n(
							'Delete %s item',
							'Delete %s items',
							entry.number,
							'performant-database-cleanup'
						),
						entry.number.toLocaleString()
					),
					sprintf(
						/* translators: 1: number, 2: kind and site. */
						__(
							'Delete %1$s: %2$s',
							'performant-database-cleanup'
						),
						entry.number.toLocaleString(),
						where
					),
					() => runPairs( { site: site.id, kind: key } ),
					running
				)
			);
		}
		return wrap;
	}

	function stateText( site ) {
		const label = labels[ site.kind ] || site.kind;
		if ( site.state === 'running' ) {
			return sprintf(
				/* translators: %s: kind of clean-up. */
				__( 'Running: %s', 'performant-database-cleanup' ),
				label
			);
		}
		if ( site.state === 'failed' ) {
			return sprintf(
				/* translators: %s: kind of clean-up. */
				__( 'Failed: %s', 'performant-database-cleanup' ),
				label
			);
		}
		return __( 'Idle', 'performant-database-cleanup' );
	}

	function message( text ) {
		const p = el( 'p', text );
		notes.appendChild( p );
	}

	function renderRows( data ) {
		current = data;
		tbody.textContent = '';
		data.sites.forEach( ( site ) => {
			const row = el( 'tr' );
			const link = el( 'a', site.address );
			link.href = site.screen_url;
			cell( row, link );
			cell(
				row,
				site.size_mb === null
					? __( 'unknown', 'performant-database-cleanup' )
					: site.size_mb.toLocaleString()
			);
			kinds.forEach( ( key ) => cell( row, countCell( site, key ) ) );
			cell( row, stateText( site ) );
			tbody.appendChild( row );
		} );
		renderControls( data );
	}

	function queueRunning() {
		return !! (
			current &&
			current.queue &&
			current.queue.state === 'running'
		);
	}

	function anyCounted( data ) {
		return (
			Object.keys( counted ).length > 0 ||
			data.sites.some( ( site ) =>
				kinds.some( ( key ) => site.counts[ key ] )
			)
		);
	}

	function renderControls( data ) {
		const running = queueRunning();
		countAllButton.disabled = running || counting;
		deleteAllButton.hidden = ! anyCounted( data );
		deleteAllButton.disabled = running || counting;
		cancelButton.hidden = ! ( running || counting );
		backupLine.hidden = ! data.sites.some(
			( site ) => ! site.reminder_done
		);
	}

	function showError( error ) {
		backupError.textContent = '';
		if ( error && error.code === 'perfdbc_backup_needed' ) {
			backupError.textContent = error.message;
			backupBox.focus();
			return;
		}
		message(
			( error && error.message ) ||
				__( 'That did not work.', 'performant-database-cleanup' )
		);
	}

	function countOne( site, kind ) {
		return apiFetch( {
			path: '/perfdbc/v1/network/count',
			method: 'POST',
			data: { site, kind },
		} )
			.then( ( made ) => {
				const entry = {
					number: made.number,
					capped: made.capped,
					at: made.counted_at,
				};
				counted[ site + ':' + kind ] = entry;
				current.sites.forEach( ( row ) => {
					if ( row.id === site ) {
						row.counts[ kind ] = entry;
					}
				} );
				renderRows( current );
			} )
			.catch( showError );
	}

	function countAll() {
		const pairs = [];
		current.sites.forEach( ( site ) =>
			kinds.forEach( ( kind ) => pairs.push( [ site.id, kind ] ) )
		);
		counting = true;
		stopCounting = false;
		cancelButton.hidden = false;
		let i = 0;
		const next = () => {
			if ( stopCounting || i >= pairs.length ) {
				counting = false;
				renderRows( current );
				return Promise.resolve();
			}
			const text = sprintf(
				/* translators: 1: site number, 2: number of sites. */
				__(
					'Counting site %1$s of %2$s…',
					'performant-database-cleanup'
				),
				Math.floor( i / kinds.length ) + 1,
				current.sites.length
			);
			progress.textContent = text;
			wp.a11y.speak( text );
			const pair = pairs[ i++ ];
			return countOne( pair[ 0 ], pair[ 1 ] ).then( next );
		};
		renderRows( current );
		next().then( () => {
			progress.textContent = '';
		} );
	}

	function runPairs( data ) {
		backupError.textContent = '';
		apiFetch( {
			path: '/perfdbc/v1/network/run',
			method: 'POST',
			data: { ...data, backup_confirmed: backupBox.checked },
		} )
			.then( () => {
				result.textContent = '';
				refresh();
			} )
			.catch( showError );
	}

	function deleteAll() {
		runPairs( { all: true, sites: current.sites.map( ( s ) => s.id ) } );
	}

	function cancel() {
		if ( counting ) {
			stopCounting = true;
			return;
		}
		apiFetch( {
			path: '/perfdbc/v1/network/cancel',
			method: 'POST',
		} )
			.then( refresh )
			.catch( showError );
	}

	function addressOf( id ) {
		const site = current.sites.find( ( s ) => s.id === id );
		return site ? site.address : '#' + id;
	}

	function showProgress( queue ) {
		const at = queue.current;
		progress.textContent =
			queueRunning() && at
				? sprintf(
						/* translators: 1: kind, 2: site, 3: done, 4: number. */
						__(
							'Deleting %1$s on %2$s: %3$s of %4$s',
							'performant-database-cleanup'
						),
						labels[ at.kind ] || at.kind,
						addressOf( at.site ),
						at.done.toLocaleString(),
						at.number.toLocaleString()
					)
				: '';
	}

	function showResult( queue ) {
		result.textContent = '';
		const lines = [];
		queue.done.forEach( ( d ) => {
			let text = d.result;
			if ( d.result === 'failed' ) {
				text += ': ' + [ d.cause, d.fix ].filter( Boolean ).join( ' ' );
			} else {
				text += sprintf(
					/* translators: %s: number of items. */
					__( ', %s removed', 'performant-database-cleanup' ),
					( d.removed || 0 ).toLocaleString()
				);
			}
			lines.push(
				addressOf( d.site ) +
					' · ' +
					( labels[ d.kind ] || d.kind ) +
					': ' +
					text
			);
		} );
		queue.skipped.forEach( ( k ) =>
			lines.push( addressOf( k.site ) + ': ' + k.reason )
		);
		if ( lines.length ) {
			const list = el( 'ul' );
			lines.forEach( ( line ) => list.appendChild( el( 'li', line ) ) );
			result.appendChild( list );
		}
	}

	function load( first ) {
		clearTimeout( timer );
		return apiFetch( {
			path: '/perfdbc/v1/network/overview?page=' + Math.max( 1, paged ),
		} ).then( ( data ) => {
			if ( first ) {
				firstNotes( data );
			}
			renderRows( data );
			renderPager( data );
			showProgress( data.queue );
			if ( queueRunning() ) {
				wasRunning = true;
				timer = setTimeout( refresh, 3000 );
			} else if ( wasRunning || first ) {
				showResult( data.queue );
				wasRunning = false;
			}
		} );
	}

	function refresh() {
		return load( false ).catch( () => {
			timer = setTimeout( refresh, 3000 );
		} );
	}

	function pageUrl( n ) {
		const url = new URL( window.location.href );
		url.searchParams.set( 'paged', String( n ) );
		return url.toString();
	}

	function renderPager( data ) {
		pager.textContent = '';
		if ( data.pages <= 1 ) {
			return;
		}
		pager.appendChild(
			el(
				'span',
				sprintf(
					/* translators: %s: number of sites. */
					__( '%s sites', 'performant-database-cleanup' ),
					data.total.toLocaleString()
				)
			)
		).className = 'displaying-num';
		const links = el( 'span' );
		links.className = 'pagination-links';
		[
			[ '‹', data.page - 1, data.page > 1 ],
			[ '›', data.page + 1, data.page < data.pages ],
		].forEach( ( [ text, n, on ] ) => {
			const node = on ? el( 'a', text ) : el( 'span', text );
			node.className = on
				? 'button'
				: 'tablenav-pages-navspan button disabled';
			if ( on ) {
				node.href = pageUrl( n );
			}
			links.appendChild( node );
		} );
		links.appendChild(
			el(
				'span',
				' ' +
					sprintf(
						/* translators: 1: current page, 2: number of pages. */
						__( '%1$s of %2$s', 'performant-database-cleanup' ),
						data.page,
						data.pages
					)
			)
		);
		pager.appendChild( links );
	}

	function fail( error ) {
		const status = error && error.data && error.data.status;
		const text = status
			? sprintf(
					/* translators: %s: HTTP status code. */
					__(
						'The list could not be loaded (HTTP %s).',
						'performant-database-cleanup'
					),
					status
				)
			: __(
					'The list could not be loaded.',
					'performant-database-cleanup'
				);
		tbody.textContent = '';
		const row = el( 'tr' );
		const td = el( 'td', text );
		td.colSpan = columns;
		row.appendChild( td );
		tbody.appendChild( row );
		wp.a11y.speak( text );
	}

	const paged =
		parseInt(
			new URLSearchParams( window.location.search ).get( 'paged' ),
			10
		) || 1;

	function firstNotes( data ) {
		if ( ! data.has_counts ) {
			message(
				__(
					'No counts yet. Press Count all sites.',
					'performant-database-cleanup'
				)
			);
		}
		if ( ! data.sizes_known ) {
			message(
				__(
					'Table sizes are unknown: the database user cannot read information_schema.',
					'performant-database-cleanup'
				)
			);
		}
	}

	countAllButton.addEventListener( 'click', countAll );
	deleteAllButton.addEventListener( 'click', deleteAll );
	cancelButton.addEventListener( 'click', cancel );
	load( true ).catch( fail );
} )();
