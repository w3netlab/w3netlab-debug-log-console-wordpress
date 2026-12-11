( function () {
	'use strict';

	const { _n, sprintf } = window.wp.i18n;

	function ready( callback ) {
		if ( document.readyState !== 'loading' ) {
			callback();
			return;
		}

		document.addEventListener( 'DOMContentLoaded', callback );
	}

	ready( function () {
		const search = document.getElementById( 'wdlc-log-search' );
		const level = document.getElementById( 'wdlc-level-filter' );
		const count = document.getElementById( 'wdlc-visible-count' );
		const entries = Array.from( document.querySelectorAll( '.wdlc-log-entry' ) ).map(
			function ( entry ) {
				const lines = Array.from( entry.querySelectorAll( '.wdlc-log-line' ) );
				const text = lines.map( function ( line ) {
					const code = line.querySelector( 'code' );

					return code ? code.textContent : '';
				} ).join( '\n' ).toLowerCase();

				return {
					element: entry,
					lineCount: lines.length,
					text: text
				};
			}
		);
		const shutoffTime = document.querySelector( '.wdlc-auto-shutoff-time' );
		const countdown = document.querySelector( '.wdlc-auto-shutoff-countdown' );
		const successNotice = document.querySelector(
			'.wdlc-action-notice.notice-success.is-dismissible'
		);

		function filterEntries() {
			if ( ! search || ! level ) {
				return;
			}

			const term = search.value.trim().toLowerCase();
			const selectedLevel = level.value;
			let visible = 0;

			entries.forEach( function ( entry ) {
				const matchesText = ! term || entry.text.includes( term );
				const matchesLevel = 'all' === selectedLevel
					|| entry.element.dataset.level === selectedLevel;
				const show = matchesText && matchesLevel;

				entry.element.hidden = ! show;

				if ( show ) {
					visible += entry.lineCount;
				}
			} );

			if ( count ) {
				count.textContent = sprintf(
					/* translators: %d: number of visible debug log lines. */
					_n( '%d visible line', '%d visible lines', visible, 'w3netlab-debug-log-console' ),
					visible
				);
			}
		}

		if ( search ) {
			search.addEventListener( 'input', filterEntries );
		}

		if ( level ) {
			level.addEventListener( 'change', filterEntries );
		}

		if ( shutoffTime ) {
			const expiresAt = Number.parseInt( shutoffTime.dataset.expiresAt, 10 );

			if ( Number.isFinite( expiresAt ) ) {
				const expiresDate = new Date( expiresAt * 1000 );

				try {
					shutoffTime.textContent = new Intl.DateTimeFormat(
						undefined,
						{
							year: 'numeric',
							month: 'short',
							day: 'numeric',
							hour: '2-digit',
							minute: '2-digit',
							second: '2-digit',
							timeZoneName: 'short'
						}
					).format( expiresDate );
				} catch ( error ) {
					shutoffTime.textContent = expiresDate.toLocaleString();
				}
			}
		}

		if ( countdown ) {
			const expiresAt = Number.parseInt( countdown.dataset.expiresAt, 10 );
			let countdownInterval;

			function updateCountdown() {
				const remaining = Math.max( 0, Math.ceil( expiresAt - ( Date.now() / 1000 ) ) );
				const hours = Math.floor( remaining / 3600 );
				const minutes = Math.floor( ( remaining % 3600 ) / 60 );
				const seconds = remaining % 60;

				countdown.textContent = [
					String( hours ).padStart( 2, '0' ),
					String( minutes ).padStart( 2, '0' ),
					String( seconds ).padStart( 2, '0' )
				].join( ':' );

				if ( 0 === remaining && countdownInterval ) {
					window.clearInterval( countdownInterval );
				}
			}

			if ( Number.isFinite( expiresAt ) ) {
				updateCountdown();
				countdownInterval = window.setInterval( updateCountdown, 1000 );
			}
		}

		if ( successNotice ) {
			window.setTimeout( function () {
				if ( ! successNotice.isConnected ) {
					return;
				}

				successNotice.classList.add( 'is-wdlc-hiding' );

				window.setTimeout( function () {
					successNotice.remove();
				}, 250 );
			}, 5000 );
		}

		filterEntries();
	} );
}() );
