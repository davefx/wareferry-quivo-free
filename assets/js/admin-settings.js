/* global wfquivoSettings */
( function () {
	'use strict';

	var button = document.getElementById( 'wfquivo-test-connection' );
	var result = document.getElementById( 'wfquivo-test-connection-result' );

	if ( ! button || ! result || 'undefined' === typeof wfquivoSettings ) {
		return;
	}

	button.addEventListener( 'click', function () {
		var body = new FormData();
		body.append( 'action', wfquivoSettings.action );
		body.append( 'nonce', wfquivoSettings.nonce );

		button.disabled = true;
		result.textContent = wfquivoSettings.testing;
		result.style.color = '';

		fetch( wfquivoSettings.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				result.textContent = json && json.data && json.data.message ? json.data.message : wfquivoSettings.failed;
				result.style.color = json && json.success ? '#007017' : '#b32d2e';
			} )
			.catch( function () {
				result.textContent = wfquivoSettings.failed;
				result.style.color = '#b32d2e';
			} )
			.finally( function () {
				button.disabled = false;
			} );
	} );
}() );
