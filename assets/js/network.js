( function () {
	const { __, sprintf } = wp.i18n;
	const apiFetch = wp.apiFetch;
	const labels =
		( window.perfdbcNetwork && window.perfdbcNetwork.labels ) || {};
	const kinds = Object.keys( labels );
	const CAP = 100000;

	const tbody = document.querySelector( '#perfdbc-network tbody' );
	const notes = document.getElementById( 'perfdbc-network-notes' );
	const pager = document.getElementById( 'perfdbc-network-pages' );
	const columns = kinds.length + 3;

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

	function countCell( entry ) {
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
			kinds.forEach( ( key ) =>
				cell( row, countCell( site.counts[ key ] ) )
			);
			cell( row, stateText( site ) );
			tbody.appendChild( row );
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

	apiFetch( {
		path: '/perfdbc/v1/network/overview?page=' + Math.max( 1, paged ),
	} )
		.then( ( data ) => {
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
			renderRows( data );
			renderPager( data );
		} )
		.catch( fail );
} )();
