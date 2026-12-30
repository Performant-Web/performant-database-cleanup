( function () {
	const { __, sprintf } = wp.i18n;
	const apiFetch = wp.apiFetch;

	function format( number, capped, cap ) {
		const text = ( capped ? cap : number ).toLocaleString();
		return capped
			? sprintf(
					/* translators: %s: a number such as 100,000. */
					__( '%s or more', 'performant-database-cleanup' ),
					text
				)
			: text;
	}

	function show( row, text ) {
		row.querySelector( '.perfdbc-result' ).textContent = text;
	}

	function clearExtras( row ) {
		row.querySelectorAll( '.perfdbc-extra' ).forEach( ( el ) =>
			el.remove()
		);
	}

	function addExtra( row, tag, text, attrs ) {
		const el = document.createElement( tag );
		el.className = 'perfdbc-extra';
		el.textContent = text;
		Object.keys( attrs || {} ).forEach( ( name ) =>
			el.setAttribute( name, attrs[ name ] )
		);
		row.querySelector( '.perfdbc-result' ).appendChild( el );
		return el;
	}

	function showKind( row, data ) {
		let text = format( data.number, data.capped, 100000 );
		if ( ! data.capped ) {
			text += ' ' + __( 'items', 'performant-database-cleanup' );
		}
		if ( data.bytes > 0 ) {
			text +=
				' ' +
				sprintf(
					/* translators: %s: size in KB. */
					__(
						'(%s KB of text in these rows)',
						'performant-database-cleanup'
					),
					( data.bytes / 1024 ).toFixed( 1 )
				);
		}
		show( row, text );
		if ( data.notice ) {
			addExtra( row, 'p', data.notice );
		}
		if ( data.examples && data.examples.length ) {
			const list = addExtra( row, 'ul' );
			data.examples.slice( 0, 5 ).forEach( ( ex ) => {
				const item = document.createElement( 'li' );
				if ( ex.date ) {
					item.textContent = sprintf(
						/* translators: 1: title, 2: type, 3: date. */
						__(
							'%1$s (%2$s, %3$s)',
							'performant-database-cleanup'
						),
						ex.title,
						ex.type,
						ex.date
					);
				} else {
					// Some kinds have no date; an empty slot would print as "()" or a trailing comma.
					item.textContent = sprintf(
						/* translators: 1: title (a meta key), 2: type, e.g. Post meta. */
						__( '%1$s (%2$s)', 'performant-database-cleanup' ),
						ex.title,
						ex.type
					);
				}
				list.appendChild( item );
			} );
		}
		wp.a11y.speak( text );
		if ( data.number > 0 ) {
			addDelete( row, data );
		}
	}

	function showOrphans( table, data ) {
		[ 'postmeta', 'commentmeta', 'termmeta' ].forEach( ( name ) => {
			const row = table.querySelector( '[data-orphan="' + name + '"]' );
			show( row, format( data[ name ], data.capped[ name ], 10000 ) );
		} );
		wp.a11y.speak(
			__( 'Orphaned data counted.', 'performant-database-cleanup' )
		);
	}

	function params( kind, row ) {
		const data = { kind };
		if ( 'revisions' === kind ) {
			row.querySelectorAll( 'input' ).forEach( ( input ) => {
				data[ input.name ] = parseInt( input.value, 10 );
			} );
		}
		return data;
	}

	function onCount( table, button ) {
		const kind = button.dataset.kind;
		const row = button.closest( 'tr' );
		const label = button.textContent;
		const holder = row.querySelector( '.perfdbc-result' );
		clearExtras( row );
		removeDelete( row );
		button.disabled = true;
		button.textContent = __( 'Counting…', 'performant-database-cleanup' );
		apiFetch( {
			path: '/perfdbc/v1/count',
			method: 'POST',
			data: params( kind, row ),
		} )
			.then( ( data ) =>
				'orphans' === kind
					? showOrphans( table, data )
					: showKind( row, data )
			)
			.catch( ( error ) => {
				const notice = document.createElement( 'div' );
				notice.className = 'notice notice-error inline perfdbc-extra';
				notice.setAttribute( 'role', 'alert' );
				const p = document.createElement( 'p' );
				p.textContent =
					error && error.message
						? error.message
						: __(
								'The count failed.',
								'performant-database-cleanup'
							);
				notice.appendChild( p );
				holder.appendChild( notice );
			} )
			.finally( () => {
				button.disabled = false;
				button.textContent = label;
			} );
	}

	function removeDelete( row ) {
		const old = row.querySelector( '.perfdbc-delete' );
		if ( old ) {
			old.remove();
		}
	}

	function addDelete( row, data ) {
		const button = document.createElement( 'button' );
		button.type = 'button';
		button.className = 'button button-primary perfdbc-delete';
		button.dataset.kind = row.dataset.kind;
		button.textContent = sprintf(
			/* translators: %s: number of items, such as 100,000. */
			__( 'Delete %s items', 'performant-database-cleanup' ),
			data.number.toLocaleString()
		);
		row.lastElementChild.appendChild( button );
	}

	function errorNotice( row, message ) {
		const notice = document.createElement( 'div' );
		notice.className = 'notice notice-error inline perfdbc-extra';
		notice.setAttribute( 'role', 'alert' );
		const p = document.createElement( 'p' );
		p.textContent = message;
		notice.appendChild( p );
		row.querySelector( '.perfdbc-result' ).appendChild( notice );
	}

	function progressText( done, total ) {
		if ( ! total ) {
			return __( 'Starting…', 'performant-database-cleanup' );
		}
		return sprintf(
			/* translators: 1: rows removed so far, 2: rows to remove. */
			__( 'Removing… %1$s of %2$s', 'performant-database-cleanup' ),
			done.toLocaleString(),
			total.toLocaleString()
		);
	}

	function showProgress( row, run ) {
		const holder = row.querySelector( '.perfdbc-result' );
		let box = holder.querySelector( '.perfdbc-run' );
		if ( ! box ) {
			removeDelete( row );
			box = document.createElement( 'div' );
			box.className = 'perfdbc-run';
			box.innerHTML = '<span></span> <progress></progress>';
			holder.textContent = '';
			holder.appendChild( box );
		}
		const text = progressText( run.done, run.total );
		box.querySelector( 'span' ).textContent = text;
		const bar = box.querySelector( 'progress' );
		if ( run.total ) {
			bar.max = run.total;
			bar.value = run.done;
		} else {
			bar.removeAttribute( 'max' );
			bar.removeAttribute( 'value' );
		}
		bar.setAttribute( 'aria-label', text );
		let cancel = row.querySelector( '.perfdbc-cancel' );
		if ( ! cancel ) {
			cancel = document.createElement( 'button' );
			cancel.type = 'button';
			cancel.className = 'button perfdbc-cancel';
			cancel.dataset.kind = row.dataset.kind;
			cancel.textContent = __( 'Cancel', 'performant-database-cleanup' );
			row.lastElementChild.appendChild( cancel );
		}
		cancel.hidden = false;
		if ( run.stopping ) {
			cancel.disabled = true;
			cancel.textContent = __(
				'Stopping after this batch…',
				'performant-database-cleanup'
			);
		}
	}

	function resultText( entry, run ) {
		const n = entry.removed.toLocaleString();
		let text;
		if ( 'done' === entry.result ) {
			text = sprintf(
				/* translators: %s: number of items. */
				__( 'Removed %s items.', 'performant-database-cleanup' ),
				n
			);
		} else if ( 'cancelled' === entry.result ) {
			text = sprintf(
				/* translators: %s: number of items. */
				__(
					'Cancelled. Removed %s items.',
					'performant-database-cleanup'
				),
				n
			);
		} else {
			text = sprintf(
				/* translators: %s: number of items. */
				__(
					'Stopped. Removed %s items.',
					'performant-database-cleanup'
				),
				n
			);
			if ( run && run.last_error ) {
				text += ' ' + run.last_error;
			}
		}
		if ( entry.removed >= 100000 ) {
			text +=
				' ' +
				__(
					'There may be more. Count again to continue.',
					'performant-database-cleanup'
				);
		}
		return text;
	}

	function showResult( row, entry, run ) {
		const cancel = row.querySelector( '.perfdbc-cancel' );
		if ( cancel ) {
			cancel.remove();
		}
		const holder = row.querySelector( '.perfdbc-result' );
		holder.textContent = __(
			'Not counted yet',
			'performant-database-cleanup'
		);
		if ( ! entry ) {
			return;
		}
		const text = resultText( entry, run );
		if ( 'failed' === entry.result ) {
			errorNotice( row, text );
		} else {
			holder.appendChild( document.createElement( 'br' ) );
			holder.appendChild( document.createTextNode( text ) );
		}
		wp.a11y.speak( text );
	}

	function endings() {
		return {
			done: __( 'Done', 'performant-database-cleanup' ),
			cancelled: __( 'Cancelled', 'performant-database-cleanup' ),
			failed: __( 'Failed', 'performant-database-cleanup' ),
		};
	}

	function refreshLog( table, log ) {
		const body = document.querySelector( '#perfdbc-log tbody' );
		if ( ! body ) {
			return;
		}
		const words = endings();
		body.textContent = '';
		log.forEach( ( line ) => {
			const label = table.querySelector(
				'tr[data-kind="' + line.kind + '"] strong'
			);
			const cells = [
				line.date,
				label ? label.textContent : line.kind,
				line.removed.toLocaleString(),
				words[ line.result ] || words.failed,
			];
			const tr = body.insertRow();
			cells.forEach( ( text ) => {
				tr.insertCell().textContent = text;
			} );
		} );
		document.getElementById( 'perfdbc-log' ).hidden = ! log.length;
		document.getElementById( 'perfdbc-log-empty' ).hidden = !! log.length;
	}

	const watching = new Set();
	let timer = null;

	function onStatus( table, status ) {
		let running = false;
		table.querySelectorAll( 'tr[data-kind]' ).forEach( ( row ) => {
			const key = row.dataset.kind;
			const run = status.runs[ key ];
			if ( ! run ) {
				return;
			}
			if ( run.running ) {
				running = true;
				watching.add( key );
				showProgress( row, run );
			} else if ( watching.has( key ) ) {
				watching.delete( key );
				const entry = status.log.find( ( l ) => l.kind === key );
				showResult( row, entry, run );
				refreshLog( table, status.log );
			}
		} );
		return running;
	}

	function poll( table ) {
		clearTimeout( timer );
		timer = null;
		if ( 'hidden' === document.visibilityState ) {
			return;
		}
		apiFetch( { path: '/perfdbc/v1/status' } )
			.then( ( status ) => onStatus( table, status ) )
			.catch( () => true )
			.then( ( running ) => {
				if ( running ) {
					timer = setTimeout( () => poll( table ), 3000 );
				}
			} );
	}

	function onDeleteError( table, row, button, backup, error ) {
		clearExtras( row );
		if ( error && 'perfdbc_count_first' === error.code ) {
			button.remove();
			errorNotice(
				row,
				__( 'Count first', 'performant-database-cleanup' )
			);
			return;
		}
		button.disabled = false;
		if ( backup && error && 'perfdbc_backup_needed' === error.code ) {
			backup.focus();
		}
		errorNotice(
			row,
			error && error.message
				? error.message
				: __( 'The clean-up failed.', 'performant-database-cleanup' )
		);
		if ( error && 'perfdbc_already_running' === error.code ) {
			watching.add( button.dataset.kind );
			poll( table );
		}
	}

	function onDelete( table, button ) {
		const row = button.closest( 'tr' );
		const backup = document.getElementById( 'perfdbc-backup' );
		button.disabled = true;
		apiFetch( {
			path: '/perfdbc/v1/run',
			method: 'POST',
			data: {
				kind: button.dataset.kind,
				backup_confirmed: backup ? backup.checked : true,
			},
		} )
			.then( () => {
				const label = document.getElementById( 'perfdbc-backup-label' );
				if ( label ) {
					label.remove();
				}
				watching.add( button.dataset.kind );
				poll( table );
			} )
			.catch( ( error ) =>
				onDeleteError( table, row, button, backup, error )
			);
	}

	function onCancel( table, button ) {
		button.disabled = true;
		button.textContent = __(
			'Stopping after this batch…',
			'performant-database-cleanup'
		);
		apiFetch( {
			path: '/perfdbc/v1/cancel',
			method: 'POST',
			data: { kind: button.dataset.kind },
		} ).catch( () => poll( table ) );
	}

	document.addEventListener( 'DOMContentLoaded', () => {
		const table = document.getElementById( 'perfdbc-cleanup' );
		if ( ! table ) {
			return;
		}
		table
			.querySelectorAll( '[hidden]' )
			.forEach( ( el ) => el.removeAttribute( 'hidden' ) );
		table.addEventListener( 'click', ( event ) => {
			const button = event.target.closest( '.perfdbc-count' );
			if ( button ) {
				onCount( table, button );
			}
			const del = event.target.closest( '.perfdbc-delete' );
			if ( del ) {
				onDelete( table, del );
			}
			const cancel = event.target.closest( '.perfdbc-cancel' );
			if ( cancel ) {
				onCancel( table, cancel );
			}
		} );
		document.addEventListener( 'visibilitychange', () => {
			if ( 'visible' === document.visibilityState && watching.size ) {
				poll( table );
			}
		} );
		const boxes = table.querySelectorAll( '.perfdbc-run' );
		if ( boxes.length ) {
			boxes.forEach( ( box ) =>
				watching.add( box.closest( 'tr' ).dataset.kind )
			);
			poll( table );
		}
	} );
	const copy = document.getElementById( 'perfdbc-copy' );
	const box = document.getElementById( 'perfdbc-diagnostics' );
	if ( copy && box && navigator.clipboard ) {
		copy.hidden = false;
		copy.addEventListener( 'click', () => {
			navigator.clipboard
				.writeText( box.value )
				.then( () =>
					wp.a11y.speak(
						__( 'Copied.', 'performant-database-cleanup' )
					)
				);
		} );
	}
} )();
