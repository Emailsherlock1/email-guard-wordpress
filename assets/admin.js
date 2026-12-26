/**
 * Settings screen helper: the connection test button, the account card it
 * refreshes, and the copy button on the "Your domain" tab.
 */
( function () {
	'use strict';

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-hostsherlock-email-guard-copy]' );
		if ( ! button ) {
			return;
		}
		var source = document.getElementById( button.getAttribute( 'data-hostsherlock-email-guard-copy' ) );
		var config = window.hostsherlockEmailGuard;

		// Without HTTPS the browser offers no clipboard: select the text instead.
		function select() {
			window.getSelection().selectAllChildren( source );
			button.textContent = config.copyKey;
		}

		if ( ! navigator.clipboard ) {
			select();
			return;
		}
		navigator.clipboard.writeText( source.textContent ).then( function () {
			button.textContent = config.copied;
		}, select );
	} );

	document.addEventListener( 'DOMContentLoaded', function () {
		var button = document.getElementById( 'hostsherlock-email-guard-test-button' );
		var result = document.getElementById( 'hostsherlock-email-guard-test-result' );
		if ( ! button || ! result || 'undefined' === typeof window.hostsherlockEmailGuard ) {
			return;
		}

		function showAccount( account ) {
			var card = document.getElementById( 'hostsherlock-email-guard-account' );
			if ( ! card ) {
				return;
			}
			card.querySelectorAll( '[data-field]' ).forEach( function ( field ) {
				field.textContent = account[ field.getAttribute( 'data-field' ) ] || '';
			} );
			card.hidden = false;
		}

		button.addEventListener( 'click', function () {
			var config = window.hostsherlockEmailGuard;
			var apiKey = document.getElementById( 'hostsherlock-email-guard-api-key' );
			var siteKey = document.getElementById( 'hostsherlock-email-guard-site-key' );
			var clientId = document.getElementById( 'hostsherlock-email-guard-client-id' );

			button.disabled = true;
			result.textContent = config.testing;
			result.style.color = '';

			var body = new URLSearchParams();
			body.append( 'action', config.action );
			body.append( 'nonce', config.nonce );
			body.append( 'api_key', apiKey ? apiKey.value : '' );
			body.append( 'site_key', siteKey ? siteKey.value : '' );
			body.append( 'client_id', clientId ? clientId.value : '' );

			fetch( config.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: body.toString()
			} )
				.then( function ( response ) {
					return response.json();
				} )
				.then( function ( payload ) {
					var ok = payload && payload.success;
					var message = payload && payload.data && payload.data.message ? payload.data.message : config.failed;
					result.textContent = message;
					result.style.color = ok ? '#00a32a' : '#d63638';
					if ( ok && payload.data.account ) {
						showAccount( payload.data.account );
					}
				} )
				.catch( function () {
					result.textContent = config.failed;
					result.style.color = '#d63638';
				} )
				.finally( function () {
					button.disabled = false;
				} );
		} );
	} );
}() );
