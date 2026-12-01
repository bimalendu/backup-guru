/**
 * Backup Guru admin screen.
 *
 * No build step: plain ES2017 using wp.apiFetch (REST, cookie nonce handled by
 * core) and admin-ajax for signed job polling.
 */
( function () {
	'use strict';

	const POLL_MS = 2000; // Job status polling interval.
	const STALL_SECONDS = 10; // Tick from the browser when the job has not moved for this long.
	const RELOAD_DELAY_MS = 2500; // Pause before reloading after a restore.
	const DEFAULT_CHUNK = 2 * 1024 * 1024; // Upload chunk when the server sends no limit.
	const UPLOAD_ID_BYTES = 12; // Random bytes in an upload id (24 hex characters).

	const data = window.bguruData || {};
	const apiFetch = window.wp && window.wp.apiFetch;
	const { __, sprintf } = window.wp.i18n;
	const $ = ( sel, root ) => ( root || document ).querySelector( sel );
	const $$ = ( sel, root ) => Array.from( ( root || document ).querySelectorAll( sel ) );

	const el = ( tag, attrs, ...children ) => {
		const node = document.createElement( tag );
		Object.entries( attrs || {} ).forEach( ( [ k, v ] ) => {
			if ( k === 'class' ) {
				node.className = v;
			} else if ( k.startsWith( 'on' ) ) {
				node.addEventListener( k.slice( 2 ), v );
			} else if ( v !== false && v !== null && v !== undefined ) {
				node.setAttribute( k, v === true ? '' : v );
			}
		} );
		children.flat().forEach( ( c ) => node.append( c instanceof Node ? c : document.createTextNode( String( c ) ) ) );
		return node;
	};

	const formatBytes = ( n ) => {
		if ( ! n ) {
			return '0 B';
		}
		const units = [ 'B', 'KB', 'MB', 'GB', 'TB' ];
		const i = Math.min( units.length - 1, Math.floor( Math.log( n ) / Math.log( 1024 ) ) );
		return ( n / Math.pow( 1024, i ) ).toFixed( i ? 1 : 0 ) + ' ' + units[ i ];
	};
	const formatDate = ( ts ) => ( ts ? new Date( ts * 1000 ).toLocaleString() : '—' );
	const errorText = ( err ) => ( err && err.message ) || __( 'Request failed.', 'backup-guru' );

	/* ------------------------------------------------------------------ */
	/* Job progress                                                         */
	/* ------------------------------------------------------------------ */

	const job = {
		current: null,
		sig: null,
		pollTimer: null,
		ticking: false,

		start( payload ) {
			this.current = payload.job;
			this.sig = payload.sig;
			$( '#bguru-progress' ).classList.remove( 'bguru-hidden' );
			$( '#bguru-new' ).classList.add( 'bguru-hidden' );
			$( '#bguru-cancel' ).classList.remove( 'bguru-hidden' );
			$( '#bguru-dismiss' ).classList.add( 'bguru-hidden' );
			this.render();
			this.schedule();
		},

		schedule() {
			clearTimeout( this.pollTimer );
			this.pollTimer = setTimeout( () => this.poll(), POLL_MS );
		},

		async ajax( action ) {
			const body = new URLSearchParams( { action, job: this.current.id, sig: this.sig } );
			const res = await fetch( data.ajaxUrl, { method: 'POST', body, credentials: 'same-origin' } );
			const json = await res.json();
			if ( ! json.success ) {
				throw new Error( ( json.data && json.data.message ) || 'Error' );
			}
			return json.data;
		},

		async poll() {
			try {
				this.current = await this.ajax( 'bguru_status' );
				this.render();
				// Nudge the job forward from the browser if the loopback chain has stalled.
				const idle = Date.now() / 1000 - this.current.updated;
				if ( this.current.status === 'running' && idle > STALL_SECONDS && ! this.ticking ) {
					this.ticking = true;
					this.ajax( 'bguru_tick' )
						.then( ( j ) => {
							this.current = j || this.current;
						} )
						.catch( () => {} )
						.finally( () => {
							this.ticking = false;
						} );
				}
			} catch ( e ) {
				// Temporary errors (e.g. during a database swap) are expected; keep polling.
			}
			if ( this.current.status === 'running' ) {
				this.schedule();
			} else {
				this.finished();
			}
		},

		render() {
			const j = this.current;
			const kind = j.type === 'restore' ? __( 'Restore', 'backup-guru' ) : __( 'Backup', 'backup-guru' );
			const titles = {
				running: sprintf( __( '%s in progress…', 'backup-guru' ), kind ),
				completed: sprintf( __( '%s completed', 'backup-guru' ), kind ),
				failed: sprintf( __( '%s failed', 'backup-guru' ), kind ),
				cancelled: sprintf( __( '%s cancelled', 'backup-guru' ), kind ),
			};
			$( '#bguru-progress-title' ).textContent = titles[ j.status ] || kind;
			$( '#bguru-progress' ).dataset.status = j.status;
			$( '#bguru-bar-fill' ).style.width = j.percent + '%';
			$( '#bguru-step' ).textContent = j.status === 'running' ? j.stepLabel + ' (' + j.percent + '%)' : '';
			$( '#bguru-message' ).textContent = j.status === 'failed' ? j.error : j.message || '';
			const log = $( '#bguru-log' );
			log.replaceChildren(
				...( j.log || [] ).map( ( [ t, level, msg ] ) =>
					el( 'li', { class: 'bguru-log-' + level }, el( 'time', {}, new Date( t * 1000 ).toLocaleTimeString() ), ' ', msg )
				)
			);
			log.scrollTop = log.scrollHeight;
		},

		finished() {
			$( '#bguru-cancel' ).classList.add( 'bguru-hidden' );
			$( '#bguru-dismiss' ).classList.remove( 'bguru-hidden' );
			if ( this.current.type === 'restore' && this.current.status === 'completed' ) {
				$( '#bguru-message' ).textContent = __( 'Reloading…', 'backup-guru' );
				setTimeout( () => window.location.reload(), RELOAD_DELAY_MS );
				return;
			}
			backups.load();
		},

		async cancel() {
			if ( ! window.confirm( __( 'Cancel this job?', 'backup-guru' ) ) ) {
				return;
			}
			try {
				this.current = await apiFetch( { path: '/backup-guru/v1/jobs/' + this.current.id + '/cancel', method: 'POST' } );
				this.render();
			} catch ( e ) {
				window.alert( errorText( e ) );
			}
		},
	};

	/* ------------------------------------------------------------------ */
	/* Backups list                                                         */
	/* ------------------------------------------------------------------ */

	const backups = {
		items: [],
		source: '',

		async load() {
			const tbody = $( '#bguru-table tbody' );
			if ( ! tbody ) {
				return;
			}
			tbody.replaceChildren( el( 'tr', {}, el( 'td', { colspan: 6 }, __( 'Loading…', 'backup-guru' ) ) ) );
			try {
				this.items = this.source
					? await apiFetch( { path: '/backup-guru/v1/backups/remote?destination=' + encodeURIComponent( this.source ) } )
					: await apiFetch( { path: '/backup-guru/v1/backups' } );
				this.render();
			} catch ( e ) {
				tbody.replaceChildren( el( 'tr', {}, el( 'td', { colspan: 6, class: 'bguru-error' }, errorText( e ) ) ) );
			}
		},

		label( id ) {
			return ( data.destinations[ id ] && data.destinations[ id ].label ) || id;
		},

		render() {
			const tbody = $( '#bguru-table tbody' );
			if ( ! this.items.length ) {
				tbody.replaceChildren( el( 'tr', {}, el( 'td', { colspan: 6 }, __( 'No backups yet.', 'backup-guru' ) ) ) );
				return;
			}
			tbody.replaceChildren( ...this.items.map( ( item ) => this.row( item ) ) );
		},

		row( item ) {
			const remote = !! this.source;
			const parts = item.parts ? item.parts.map( ( p ) => data.parts[ p ] || p ).join( ', ' ) : __( 'unknown until restored', 'backup-guru' );
			let where;
			if ( remote ) {
				where = this.label( this.source );
			} else {
				where = [ item.local ? this.label( 'local' ) : null, ...item.destinations.map( ( d ) => this.label( d ) ) ].filter( Boolean ).join( ', ' );
			}
			const actions = el( 'td', { class: 'bguru-actions' } );
			if ( ! remote && item.download ) {
				actions.append( el( 'a', { class: 'button button-small', href: item.download }, __( 'Download', 'backup-guru' ) ) );
			}
			actions.append(
				el( 'button', { type: 'button', class: 'button button-small', onclick: () => restore.open( item, remote ? this.source : null ) }, __( 'Restore', 'backup-guru' ) ),
				el( 'button', { type: 'button', class: 'button button-small button-link-delete', onclick: () => this.remove( item ) }, __( 'Delete', 'backup-guru' ) )
			);
			const warnings = ( item.warnings || [] ).length ? el( 'span', { class: 'bguru-warn', title: item.warnings.join( '\n' ) }, ' ⚠' ) : '';
			return el(
				'tr',
				{},
				el( 'td', {}, formatDate( item.created ), item.trigger === 'schedule' ? el( 'span', { class: 'bguru-tag' }, __( 'scheduled', 'backup-guru' ) ) : '' ),
				el( 'td', {}, parts ),
				el( 'td', {}, item.format ),
				el( 'td', {}, formatBytes( item.size ) ),
				el( 'td', {}, where, warnings ),
				actions
			);
		},

		async remove( item ) {
			const where = this.source ? this.label( this.source ) : __( 'every location it is stored in', 'backup-guru' );
			if ( ! window.confirm( sprintf( __( 'Delete this backup from %s? This cannot be undone.', 'backup-guru' ), where ) ) ) {
				return;
			}
			const query = this.source ? '?destinations[]=' + encodeURIComponent( this.source ) : '';
			try {
				await apiFetch( { path: '/backup-guru/v1/backups/' + encodeURIComponent( item.id ) + query, method: 'DELETE' } );
			} catch ( e ) {
				window.alert( errorText( e ) );
			}
			this.load();
		},
	};

	/* ------------------------------------------------------------------ */
	/* Restore dialog                                                       */
	/* ------------------------------------------------------------------ */

	const restore = {
		item: null,
		source: null,

		open( item, source ) {
			this.item = item;
			this.source = source || ( item.local ? 'local' : item.destinations[ 0 ] );
			const dialog = $( '#bguru-restore-dialog' );
			$( '#bguru-restore-name' ).textContent = sprintf( __( 'Backup from %1$s (%2$s), source: %3$s', 'backup-guru' ), formatDate( item.created ), item.archive, backups.label( this.source ) );
			const parts = item.parts || Object.keys( data.parts );
			const fs = $( '#bguru-restore-parts' );
			$$( 'label', fs ).forEach( ( n ) => n.remove() );
			parts.forEach( ( p ) =>
				fs.append( el( 'label', { class: 'bguru-check' }, el( 'input', { type: 'checkbox', name: 'rparts', value: p, checked: true } ), ' ', data.parts[ p ] || p ) )
			);
			$( '#bguru-restore-confirm' ).value = '';
			$( '#bguru-restore-go' ).disabled = true;
			dialog.showModal();
		},

		async submit() {
			const parts = $$( 'input[name=rparts]:checked' ).map( ( i ) => i.value );
			if ( ! parts.length ) {
				return;
			}
			try {
				const payload = await apiFetch( {
					path: '/backup-guru/v1/restores',
					method: 'POST',
					data: { source: this.source, archive: this.item.archive, parts },
				} );
				job.start( payload );
				window.scrollTo( { top: 0, behavior: 'smooth' } );
			} catch ( e ) {
				window.alert( errorText( e ) );
			}
		},
	};

	/* ------------------------------------------------------------------ */
	/* Chunked upload of a backup file                                      */
	/* ------------------------------------------------------------------ */

	async function upload( file ) {
		const status = $( '#bguru-upload-status' );
		const id = Array.from( crypto.getRandomValues( new Uint8Array( UPLOAD_ID_BYTES ) ), ( b ) => b.toString( 16 ).padStart( 2, '0' ) ).join( '' );
		const chunk = data.maxChunk || DEFAULT_CHUNK;
		let offset = 0;
		try {
			while ( offset < file.size ) {
				const form = new FormData();
				form.append( 'upload_id', id );
				form.append( 'name', file.name );
				form.append( 'offset', String( offset ) );
				form.append( 'total', String( file.size ) );
				form.append( 'chunk', file.slice( offset, offset + chunk ), 'chunk' );
				const res = await apiFetch( { path: '/backup-guru/v1/uploads', method: 'POST', body: form } );
				offset = res.received;
				status.textContent = sprintf( __( 'Uploading… %d%%', 'backup-guru' ), Math.floor( ( 100 * offset ) / file.size ) );
			}
			status.textContent = __( 'Upload complete.', 'backup-guru' );
			backups.source = '';
			$( '#bguru-source' ).value = '';
			backups.load();
		} catch ( e ) {
			status.textContent = errorText( e );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Destination tests                                                    */
	/* ------------------------------------------------------------------ */

	function bindTests() {
		$$( '.bguru-test' ).forEach( ( button ) =>
			button.addEventListener( 'click', async () => {
				const result = button.parentElement.querySelector( '.bguru-test-result' );
				result.className = 'bguru-test-result';
				result.textContent = __( 'Testing… (save first if you changed anything)', 'backup-guru' );
				button.disabled = true;
				try {
					const res = await apiFetch( { path: '/backup-guru/v1/destinations/' + button.dataset.type + '/test', method: 'POST' } );
					result.classList.add( 'bguru-ok' );
					result.textContent = res.message;
				} catch ( e ) {
					result.classList.add( 'bguru-error' );
					result.textContent = errorText( e );
				}
				button.disabled = false;
			} )
		);
	}

	/* ------------------------------------------------------------------ */
	/* Init                                                                 */
	/* ------------------------------------------------------------------ */

	document.addEventListener( 'DOMContentLoaded', () => {
		bindTests();

		const form = $( '#bguru-backup-form' );
		if ( ! form ) {
			return;
		}
		form.addEventListener( 'submit', async ( e ) => {
			e.preventDefault();
			const parts = $$( 'input[name="parts[]"]:checked', form ).map( ( i ) => i.value );
			const destinations = $$( 'input[name="destinations[]"]:checked', form ).map( ( i ) => i.value );
			if ( ! parts.length ) {
				window.alert( __( 'Select at least one thing to back up.', 'backup-guru' ) );
				return;
			}
			const button = $( '#bguru-start' );
			button.disabled = true;
			try {
				const payload = await apiFetch( {
					path: '/backup-guru/v1/backups',
					method: 'POST',
					data: { parts, destinations, format: $( '#bguru-format' ).value },
				} );
				job.start( payload );
			} catch ( err ) {
				window.alert( errorText( err ) );
			}
			button.disabled = false;
		} );

		$( '#bguru-cancel' ).addEventListener( 'click', () => job.cancel() );
		$( '#bguru-dismiss' ).addEventListener( 'click', () => {
			$( '#bguru-progress' ).classList.add( 'bguru-hidden' );
			$( '#bguru-new' ).classList.remove( 'bguru-hidden' );
		} );
		$( '#bguru-source' ).addEventListener( 'change', ( e ) => {
			backups.source = e.target.value;
			backups.load();
		} );
		$( '#bguru-upload-input' ).addEventListener( 'change', ( e ) => {
			if ( e.target.files[ 0 ] ) {
				upload( e.target.files[ 0 ] );
				e.target.value = '';
			}
		} );

		const confirmInput = $( '#bguru-restore-confirm' );
		confirmInput.addEventListener( 'input', () => {
			$( '#bguru-restore-go' ).disabled = confirmInput.value.trim().toLowerCase() !== String( data.siteHost ).toLowerCase();
		} );
		$( '#bguru-restore-dialog' ).addEventListener( 'close', () => {
			if ( $( '#bguru-restore-dialog' ).returnValue === 'restore' ) {
				restore.submit();
			}
		} );

		if ( data.active ) {
			job.start( data.active );
		}
		backups.load();
	} );
} )();
