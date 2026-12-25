/* Repostock: detects the changes made in the list and saves them. */
( function () {
	'use strict';

	var text = repostock.text;
	var form = document.getElementById( 'repostock-form' );
	var bar = document.querySelector( '.repostock-bar' );
	if ( ! form || ! bar ) {
		return;
	}
	var barText = bar.querySelector( '.repostock-bar-text' );
	var saveButton = bar.querySelector( '.repostock-save' );
	var discardButton = bar.querySelector( '.repostock-discard' );
	var rows = Array.prototype.slice.call( form.querySelectorAll( 'tr.repostock-row' ) );
	var busy = false;

	function get( row, name ) {
		return row.querySelector( '.repostock-' + name );
	}

	function original( row ) {
		return JSON.parse( row.dataset.original );
	}

	function isChanged( row ) {
		var o = original( row );
		var managed = get( row, 'managed' ).checked;
		if ( managed !== ( 'yes' === o.managed ) ) {
			return true;
		}
		if ( managed ) {
			return get( row, 'quantity' ).value !== o.quantity || get( row, 'quantity' ).validity.badInput;
		}
		return 'no' === o.managed && get( row, 'status' ).value !== o.status;
	}

	function showResult( row, message, type ) {
		var result = get( row, 'result' );
		result.textContent = message;
		result.className = 'repostock-result' + ( type ? ' repostock-result-' + type : '' );
	}

	function refresh() {
		var total = 0;
		rows.forEach( function ( row ) {
			var changed = isChanged( row );
			var managed = get( row, 'managed' ).checked;
			var inherited = 'parent' === original( row ).managed;
			total += changed ? 1 : 0;
			row.classList.toggle( 'repostock-changed', changed );
			get( row, 'quantity' ).disabled = busy || ( ! managed && inherited );
			// With a quantity, WooCommerce works out the status.
			get( row, 'status' ).disabled = busy || managed || inherited;
		} );
		bar.hidden = ! total && ! busy;
		barText.textContent = busy ? text.saving : ( 1 === total ? text.change : text.changes.replace( '%d', total ) );
		saveButton.disabled = busy;
		discardButton.disabled = busy;
	}

	/* Fills a row in with the values sent by the server. */
	function fill( row, data ) {
		row.dataset.original = JSON.stringify( { managed: data.managed, quantity: data.quantity, status: data.status } );
		get( row, 'managed' ).checked = 'yes' === data.managed;
		get( row, 'quantity' ).value = data.quantity;
		get( row, 'status' ).value = data.status;
		row.classList.remove( 'repostock-out', 'repostock-low', 'repostock-backorder', 'repostock-in' );
		row.classList.add( 'outofstock' === data.status ? 'repostock-out' : ( 'onbackorder' === data.status ? 'repostock-backorder' : 'repostock-in' ) );
	}

	function send( batch ) {
		var body = new FormData();
		body.append( 'action', repostock.action );
		body.append( 'nonce', repostock.nonce );
		batch.forEach( function ( row, i ) {
			var o = original( row );
			var key = 'items[' + i + ']';
			body.append( key + '[id]', row.dataset.id );
			body.append( key + '[managed]', get( row, 'managed' ).checked ? '1' : '0' );
			body.append( key + '[quantity]', get( row, 'quantity' ).value );
			body.append( key + '[status]', get( row, 'status' ).value );
			Object.keys( o ).forEach( function ( name ) {
				body.append( key + '[original][' + name + ']', o[ name ] );
			} );
		} );
		return request( body )
			.then( function ( response ) {
				if ( ! response.success ) {
					showAll( batch, response.data.message );
					return;
				}
				response.data.results.forEach( function ( data ) {
					var row = batch.filter( function ( r ) {
						return Number( r.dataset.id ) === data.id;
					} )[ 0 ];
					if ( ! row ) {
						return;
					}
					if ( undefined !== data.status ) {
						fill( row, data );
					}
					showResult( row, data.ok ? text.saved : data.message, data.ok ? 'ok' : 'error' );
				} );
			} )
			.catch( function ( error ) {
				showAll( batch, error.repostock || text.network );
			} );
	}

	/* An error with a message for the user. */
	function failure( message ) {
		var error = new Error( message );
		error.repostock = message;
		return error;
	}

	/* Sends a request and resolves to { status, json }. */
	function post( body ) {
		return fetch( repostock.url, { method: 'POST', body: body, credentials: 'same-origin' } ).then( function ( response ) {
			return response.text().then( function ( raw ) {
				var json = null;
				try {
					json = JSON.parse( raw );
				} catch ( e ) {} // Not JSON: handled as a server error.
				return { status: response.status, json: json };
			} );
		} );
	}

	/* Saves. If the nonce has expired, gets a new one and tries once more. */
	function request( body, retried ) {
		return post( body ).then( function ( answer ) {
			var data = answer.json && answer.json.data;
			if ( data && ( data.results || data.message ) ) {
				return answer.json;
			}
			if ( 0 === answer.json || ( data && 'nonce' === data.code ) ) {
				if ( retried || 0 === answer.json ) {
					throw failure( text.session );
				}
				return renew().then( function () {
					body.set( 'nonce', repostock.nonce );
					return request( body, true );
				} );
			}
			throw failure( text.error.replace( '%d', answer.status ) );
		} );
	}

	function renew() {
		var body = new FormData();
		body.append( 'action', repostock.refresh );
		return post( body ).then( function ( answer ) {
			if ( ! answer.json || ! answer.json.success ) {
				throw failure( text.session );
			}
			repostock.nonce = answer.json.data.nonce;
		} );
	}

	function showAll( batch, message ) {
		batch.forEach( function ( row ) {
			showResult( row, message, 'error' );
		} );
	}

	function save() {
		if ( busy ) {
			return;
		}
		var valid = [];
		rows.filter( isChanged ).forEach( function ( row ) {
			if ( get( row, 'managed' ).checked && ! /^\d{1,6}$/.test( get( row, 'quantity' ).value ) ) {
				showResult( row, text.quantity, 'error' );
				return;
			}
			showResult( row, '', '' );
			valid.push( row );
		} );
		if ( ! valid.length ) {
			return;
		}

		busy = true;
		refresh();
		rows.forEach( function ( row ) {
			get( row, 'managed' ).dataset.locked = get( row, 'managed' ).disabled ? '1' : '';
			get( row, 'managed' ).disabled = true;
		} );

		// One batch at a time, to go easy on the server.
		var chain = Promise.resolve();
		for ( var i = 0; i < valid.length; i += repostock.batch ) {
			chain = chain.then( send.bind( null, valid.slice( i, i + repostock.batch ) ) );
		}
		chain.then( function () {
			busy = false;
			rows.forEach( function ( row ) {
				get( row, 'managed' ).disabled = '1' === get( row, 'managed' ).dataset.locked;
			} );
			refresh();
		} );
	}

	form.addEventListener( 'input', function ( e ) {
		var row = e.target.closest( 'tr.repostock-row' );
		if ( ! row || e.target.classList.contains( 'repostock-select' ) ) {
			return;
		}
		showResult( row, '', '' );
		if ( e.target.classList.contains( 'repostock-quantity' ) ) {
			// Typing a number is enough to start tracking the quantity.
			var empty = '' === e.target.value && ! e.target.validity.badInput;
			get( row, 'managed' ).checked = ! empty || 'yes' === original( row ).managed;
		}
		refresh();
	} );

	form.addEventListener( 'change', function ( e ) {
		if ( ! e.target.classList.contains( 'repostock-managed' ) ) {
			return;
		}
		var row = e.target.closest( 'tr.repostock-row' );
		if ( ! e.target.checked ) {
			get( row, 'quantity' ).value = original( row ).quantity;
		}
		refresh();
		if ( e.target.checked ) {
			get( row, 'quantity' ).focus();
		}
	} );

	// Enter saves, instead of submitting the search form.
	form.addEventListener( 'keydown', function ( e ) {
		if ( 'Enter' === e.key && e.target.closest( 'tr.repostock-row' ) && ! e.target.closest( 'a, button' ) ) {
			e.preventDefault();
			save();
		}
	} );

	// Bulk actions.
	form.addEventListener( 'click', function ( e ) {
		if ( 'doaction' !== e.target.id && 'doaction2' !== e.target.id ) {
			return;
		}
		e.preventDefault();
		e.stopPropagation();
		var action = document.getElementById( 'doaction' === e.target.id ? 'bulk-action-selector-top' : 'bulk-action-selector-bottom' ).value;
		if ( '-1' === action || busy ) {
			return;
		}
		var selected = rows.filter( function ( row ) {
			return get( row, 'select' ).checked;
		} );
		if ( ! selected.length ) {
			window.alert( text.select );
			return;
		}
		selected.forEach( function ( row ) {
			if ( get( row, 'status' ).disabled ) {
				showResult( row, text.managed, 'error' );
				return;
			}
			get( row, 'status' ).value = action;
			showResult( row, '', '' );
		} );
		refresh();
	}, true );

	/*
	 * CSV. The file is created and read in the browser: it is never uploaded to the server,
	 * which only gets the ID or SKU and the new values of each line.
	 */
	var csv = repostock.csv;
	var fileInput = document.querySelector( '.repostock-file' );
	var exportButton = document.querySelector( '.repostock-export' );
	var dialog = document.querySelector( '.repostock-dialog' );
	var dialogText = dialog.querySelector( '.repostock-dialog-text' );
	var dialogErrors = dialog.querySelector( '.repostock-dialog-errors' );
	var dialogTable = dialog.querySelector( 'table' );
	var dialogClose = dialog.querySelector( '.repostock-dialog-close' );
	var dialogSave = dialog.querySelector( '.repostock-dialog-save' );
	var changes = []; // Changes of the file being imported.
	var importing = false;
	var imported = false;

	function format( template ) {
		var values = arguments;
		return template.replace( /%(?:(\d)\$)?s/g, function ( match, n ) {
			return values[ n || 1 ];
		} );
	}

	/* A cell. Text that a spreadsheet would run as a formula is neutralized. */
	function cell( value ) {
		var out = null === value || undefined === value ? '' : String( value );
		if ( 'number' !== typeof value && /^[=+\-@\t\r]/.test( out ) ) {
			out = "'" + out;
		}
		return /["\r\n;,\t]/.test( out ) ? '"' + out.replace( /"/g, '""' ) + '"' : out;
	}

	function exportCsv() {
		var query = new URLSearchParams( window.location.search );
		var body = new FormData();
		body.append( 'action', repostock.export );
		body.append( 'nonce', repostock.nonce );
		[ 'level', 'category', 's', 'orderby', 'order' ].forEach( function ( name ) {
			body.append( name, query.get( name ) || '' );
		} );
		exportButton.disabled = true;
		request( body ).then( function ( response ) {
			if ( ! response.success ) {
				throw failure( response.data.message );
			}
			var lines = [ Object.keys( csv.columns ).map( function ( key ) {
				return csv.columns[ key ];
			} ) ].concat( response.data.results );
			var content = lines.map( function ( line ) {
				return line.map( cell ).join( csv.delimiter );
			} ).join( '\r\n' );
			var link = document.createElement( 'a' );
			// With a BOM, so that spreadsheets read the accents properly.
			link.href = URL.createObjectURL( new Blob( [ '\ufeff' + content + '\r\n' ], { type: 'text/csv;charset=utf-8' } ) );
			link.download = csv.file;
			document.body.appendChild( link );
			link.click();
			link.remove();
			setTimeout( function () {
				URL.revokeObjectURL( link.href );
			}, 1000 );
		} ).catch( function ( error ) {
			window.alert( error.repostock || text.network );
		} ).then( function () {
			exportButton.disabled = false;
		} );
	}

	/* Text of the file: UTF-8 or, if it is not valid, the encoding Excel uses on Windows. */
	function decode( buffer ) {
		try {
			return new TextDecoder( 'utf-8', { fatal: true } ).decode( buffer );
		} catch ( e ) {
			return new TextDecoder( 'windows-1252' ).decode( buffer );
		}
	}

	/* Splits a CSV into [ { number, cells } ]. */
	function parse( source ) {
		var mark = source.match( /^sep=(.)\r?\n/i );
		var first = source.split( /\r\n|\r|\n/ )[ 0 ];
		var delimiter = mark ? mark[ 1 ] : [ ';', '\t', ',' ].reduce( function ( a, b ) {
			return first.split( b ).length > first.split( a ).length ? b : a;
		} );
		var number = 1;
		var start = 1;
		var lines = [];
		var cells = [];
		var value = '';
		var quoted = false;

		function endLine() {
			cells.push( value.trim() );
			if ( cells.join( '' ) ) {
				lines.push( { number: start, cells: cells } );
			}
			cells = [];
			value = '';
			start = number;
		}

		if ( mark ) {
			source = source.slice( mark[ 0 ].length );
			number = start = 2;
		}
		for ( var i = 0; i < source.length; i++ ) {
			var c = source[ i ];
			if ( '\r' === c && '\n' === source[ i + 1 ] ) {
				continue;
			}
			if ( '\n' === c || '\r' === c ) {
				number++;
			}
			if ( quoted ) {
				if ( '"' !== c ) {
					value += c;
				} else if ( '"' === source[ i + 1 ] ) {
					value += '"';
					i++;
				} else {
					quoted = false;
				}
			} else if ( '"' === c && ! value.trim() ) {
				value = '';
				quoted = true;
			} else if ( c === delimiter ) {
				cells.push( value.trim() );
				value = '';
			} else if ( '\n' === c || '\r' === c ) {
				endLine();
			} else {
				value += c;
			}
		}
		endLine();
		return lines;
	}

	/* Position of each column, by its English name or its translation. */
	function findColumns( heading ) {
		var english = { id: 'id', sku: 'sku', status: 'status', quantity: 'quantity' };
		var names = heading.map( function ( name ) {
			return name.toLowerCase();
		} );
		var found = {};
		Object.keys( english ).forEach( function ( key ) {
			var position = names.indexOf( csv.columns[ key ].toLowerCase() );
			found[ key ] = -1 === position ? names.indexOf( english[ key ] ) : position;
		} );
		return ( -1 === found.id && -1 === found.sku ) || ( -1 === found.quantity && -1 === found.status ) ? null : found;
	}

	function addError( title, message ) {
		var item = document.createElement( 'li' );
		item.textContent = title + ': ' + message;
		dialogErrors.appendChild( item );
	}

	function describe( state ) {
		return 'no' === state.managed ? ( csv.statuses[ state.status ] || state.status ) : state.quantity;
	}

	function openDialog( message ) {
		dialogText.textContent = message;
		dialogErrors.textContent = '';
		dialogTable.hidden = true;
		dialogTable.tBodies[ 0 ].textContent = '';
		dialogSave.hidden = true;
		dialogClose.textContent = text.cancel;
		changes = [];
		imported = false;
		if ( ! dialog.open ) {
			dialog.showModal();
		}
	}

	function endDialog( message ) {
		dialogText.textContent = message;
		dialogSave.hidden = true;
		dialogClose.disabled = false;
		dialogClose.textContent = text.close;
	}

	function importCsv( file ) {
		openDialog( text.reading );
		if ( file.size > 2097152 ) {
			endDialog( text.file );
			return;
		}
		file.arrayBuffer().then( function ( buffer ) {
			var source = decode( buffer );
			var lines = -1 === source.indexOf( '\u0000' ) ? parse( source ) : [];
			if ( lines.length < 2 ) {
				throw failure( text.file );
			}
			var columns = findColumns( lines[ 0 ].cells );
			if ( ! columns ) {
				throw failure( text.columns );
			}
			var same = 0;
			var items = [];
			lines.slice( 1 ).forEach( function ( line ) {
				var item = { number: line.number };
				[ 'id', 'sku', 'quantity', 'status' ].forEach( function ( key ) {
					item[ key ] = line.cells[ columns[ key ] ] || '';
				} );
				item.sku = item.sku.replace( /^'(?=[=+\-@])/, '' );
				if ( item.quantity || item.status ) {
					items.push( item );
				} else {
					same++;
				}
			} );
			return preview( items, same );
		} ).catch( function ( error ) {
			endDialog( error.repostock || ( error instanceof TypeError ? text.network : text.file ) );
		} );
	}

	/* Asks the server what would change and shows it. Nothing is saved yet. */
	function preview( items, same ) {
		var seen = {};
		var errors = 0;
		var chain = Promise.resolve();

		function check( batch ) {
			if ( ! dialog.open ) {
				return;
			}
			var body = new FormData();
			body.append( 'action', repostock.preview );
			body.append( 'nonce', repostock.nonce );
			batch.forEach( function ( item, i ) {
				[ 'id', 'sku', 'quantity', 'status' ].forEach( function ( key ) {
					body.append( 'items[' + i + '][' + key + ']', item[ key ] );
				} );
			} );
			return request( body ).then( function ( response ) {
				if ( ! response.success ) {
					throw failure( response.data.message );
				}
				response.data.results.forEach( function ( data, i ) {
					var repeated = data.ok && seen[ data.id ];
					if ( ! data.ok || repeated ) {
						errors++;
						addError( format( text.line, batch[ i ].number ), repeated ? text.repeated : data.message );
						return;
					}
					seen[ data.id ] = true;
					if ( data.changed ) {
						changes.push( data );
					} else {
						same++;
					}
				} );
			} );
		}

		for ( var i = 0; i < items.length; i += repostock.lines ) {
			chain = chain.then( check.bind( null, items.slice( i, i + repostock.lines ) ) );
		}
		return chain.then( function () {
			if ( ! dialog.open ) {
				return;
			}
			changes.slice( 0, 200 ).forEach( function ( data ) {
				addRow( [ data.name, describe( data.original ), describe( data.change ) ] );
			} );
			if ( changes.length > 200 ) {
				addRow( [ format( text.more, changes.length - 200 ), '', '' ] );
			}
			dialogText.textContent = format( text.summary, changes.length, same, errors );
			dialogTable.hidden = ! changes.length;
			dialogSave.hidden = ! changes.length;
			dialogClose.textContent = changes.length ? text.cancel : text.close;
		} );
	}

	function addRow( values ) {
		var row = dialogTable.tBodies[ 0 ].insertRow();
		values.forEach( function ( value ) {
			row.insertCell().textContent = value;
		} );
	}

	/* Saves the changes of the file, the same way as those of the list. */
	function saveImport() {
		if ( importing || ! changes.length ) {
			return;
		}
		var list = changes;
		var saved = 0;
		var total = list.length;
		var chain = Promise.resolve();
		changes = [];
		importing = true;
		imported = true;
		dialogErrors.textContent = '';
		dialogTable.hidden = true;
		dialogSave.hidden = true;
		dialogClose.disabled = true;

		function saveBatch( batch, done ) {
			dialogText.textContent = format( text.progress, done, total );
			var body = new FormData();
			body.append( 'action', repostock.action );
			body.append( 'nonce', repostock.nonce );
			batch.forEach( function ( data, i ) {
				var key = 'items[' + i + ']';
				body.append( key + '[id]', data.id );
				body.append( key + '[managed]', 'no' === data.change.managed ? '0' : '1' );
				body.append( key + '[quantity]', data.change.quantity );
				body.append( key + '[status]', data.change.status );
				Object.keys( data.original ).forEach( function ( name ) {
					body.append( key + '[original][' + name + ']', data.original[ name ] );
				} );
			} );
			return request( body ).then( function ( response ) {
				if ( ! response.success ) {
					throw failure( response.data.message );
				}
				response.data.results.forEach( function ( data, i ) {
					if ( data.ok ) {
						saved++;
					} else {
						addError( batch[ i ].name, data.message );
					}
				} );
			} );
		}

		for ( var i = 0; i < total; i += repostock.batch ) {
			chain = chain.then( saveBatch.bind( null, list.slice( i, i + repostock.batch ), i ) );
		}
		chain.then( function () {
			return '';
		}, function ( error ) {
			return ' ' + ( error.repostock || text.network );
		} ).then( function ( problem ) {
			importing = false;
			endDialog( format( text.done, saved, total - saved ) + problem );
		} );
	}

	exportButton.addEventListener( 'click', exportCsv );

	document.querySelector( '.repostock-import' ).addEventListener( 'click', function () {
		if ( busy || rows.some( isChanged ) ) {
			window.alert( text.pending );
			return;
		}
		fileInput.click();
	} );

	fileInput.addEventListener( 'change', function () {
		if ( fileInput.files.length ) {
			importCsv( fileInput.files[ 0 ] );
		}
		fileInput.value = ''; // So that the same file can be chosen again.
	} );

	dialogSave.addEventListener( 'click', saveImport );

	dialogClose.addEventListener( 'click', function () {
		dialog.close();
	} );

	dialog.addEventListener( 'cancel', function ( e ) {
		if ( importing ) {
			e.preventDefault();
		}
	} );

	dialog.addEventListener( 'close', function () {
		changes = [];
		if ( imported ) {
			window.location.reload(); // Shows the new stock.
		}
	} );

	saveButton.addEventListener( 'click', save );

	discardButton.addEventListener( 'click', function () {
		rows.forEach( function ( row ) {
			var o = original( row );
			get( row, 'managed' ).checked = 'yes' === o.managed;
			get( row, 'quantity' ).value = o.quantity;
			get( row, 'status' ).value = o.status;
			showResult( row, '', '' );
		} );
		refresh();
	} );

	window.addEventListener( 'beforeunload', function ( e ) {
		if ( busy || importing || rows.some( isChanged ) ) {
			e.preventDefault();
			e.returnValue = '';
		}
	} );
}() );
