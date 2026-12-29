( async () => {
	async function postData( url = '', data = {} ) {
		// Default options are marked with *
		const response = await fetch( url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json'
			},
			body: JSON.stringify( { ...data } )
		} );
		if ( ! response.ok ) {
			throw new Error( 'Page cache purge request failed' );
		}

		return response.json();
	}

	// Indicates whether there's a purge request happening
	let purgeInProgress = false;
	// Stores the ref to the DOM node
	let btn;

	/**
	 * Grab all the necessary URLs (incl. scripts and CSS) for the purge.
	 */
	const getURLsToPurge = ( maxUrls ) => {
		const fullUrl = document.location.toString();
		const ampURL = ( document.location.origin + document.location.pathname ).replace( /\/$/, '' ) + '/amp/';
		const urls = new Set( [ fullUrl ] );

		if ( urls.size < maxUrls ) {
			urls.add( ampURL );
		}

		for ( const asset of document.querySelectorAll( 'script[src], link[rel=stylesheet]' ) ) {
			if ( urls.size >= maxUrls ) {
				break;
			}

			let url;
			try {
				url = new URL( asset.src || asset.href, document.baseURI );
			} catch {
				continue;
			}
			if ( url.hostname === document.location.hostname && [ 'http:', 'https:' ].includes( url.protocol ) ) {
				urls.add( url.href );
			}
		}

		return Array.from( urls );
	};

	/**
	 * Cache purge click handler.
	 * 
	 * @param {Event} e
	 */
	async function onClickHandler( e ) {
		e.preventDefault();

		if ( purgeInProgress ) {
			return;
		}

		const { nonce = '', ajaxurl = '', maxUrls = 100 } = window.VIPPagePurge || {};

		if ( ! ( nonce && ajaxurl ) ) {
			alert( 'VIP Cache Manager: page cache purging disabled' );
			return;
		}

		purgeInProgress = true;

		try {
			const urls = getURLsToPurge( maxUrls );
			const { success, data } = await postData( ajaxurl, { nonce, urls } );
			if ( success !== true || ! data?.result ) {
				throw new Error( 'Page cache purge was not accepted' );
			}

			btn.textContent = data.result;
			btn.disabled = true;
			btn.removeEventListener( 'click', onClickHandler );
		} catch {
			purgeInProgress = false;
			btn.textContent = '❌ Cache Purge Failed';
		}
	}

	document.addEventListener( 'DOMContentLoaded', () => {
		btn = document.querySelector( '#wp-admin-bar-vip-purge-page > .ab-item' )
		if ( btn ) {
			btn.addEventListener( 'click', onClickHandler );
		}
	} );

} )();
