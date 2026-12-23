/**
 * Another link to a protected file, when the one the page carries has run out.
 *
 * Its own chunk: only a protected file has links that end, and only a page
 * open for hours, or kept in a cache, sees one do it.
 */

import type { RuntimeData } from './types';

/**
 * @param runtime
 * @param id      The file.
 * @param link    The one that no longer works. It goes with the request: it is
 *                what shows this visitor was given the player. The server no
 *                longer hands a working link to anyone who only knows the file's
 *                number.
 * @return The new address, or a refusal.
 */
export async function freshLink(
	runtime: RuntimeData,
	id: number,
	link: string
): Promise< string > {
	let token = '';

	try {
		token =
			new URL( link, window.location.href ).searchParams.get( 'imgpt' ) ??
			'';
	} catch {
		// No link to prove anything with; the server will say no.
	}

	const ask = ( nonce: boolean ): Promise< Response > =>
		fetch(
			`${
				runtime.restUrl
			}/stream-url?id=${ id }&token=${ encodeURIComponent( token ) }`,
			{
				credentials: 'same-origin',
				// As the visitor, when there is one: without the nonce a
				// logged-in request is treated as anonymous.
				headers:
					nonce && runtime.nonce
						? { 'X-WP-Nonce': runtime.nonce }
						: undefined,
			}
		);

	/*
	 * A nonce lasts a day and a tab can stay open for longer; one that has run
	 * out is refused before anybody looks at the link. Asked again without it,
	 * the server knows the visitor by their cookie, which is all it needs for
	 * this.
	 */
	let response = await ask( true );

	if ( 403 === response.status && runtime.nonce ) {
		response = await ask( false );
	}

	const data = response.ok
		? ( ( await response.json() ) as { url?: string } )
		: null;

	if ( ! data?.url ) {
		throw new Error( 'stream-url unavailable' );
	}

	return data.url;
}

/**
 * The subtitles of a protected video come through a link that runs out, like
 * the video's own. One that has, on a page kept in a cache, is traded for
 * another the first time the browser fails to read it.
 * @param root    The player.
 * @param runtime
 */
export function renewTracks( root: HTMLElement, runtime: RuntimeData ): void {
	root.querySelectorAll< HTMLTrackElement >( 'track[src*="imgpt="]' ).forEach(
		( track ) => {
			const renew = (): void => {
				const id = Number(
					new URL( track.src ).searchParams.get( 'imagina_media' )
				);

				freshLink( runtime, id, track.src )
					.then( ( url ) => {
						track.src = url;
					} )
					.catch( () => undefined );
			};

			// 3: it had already failed before anybody was listening.
			if ( 3 === track.readyState ) {
				renew();
			} else {
				track.addEventListener( 'error', renew, { once: true } );
			}
		}
	);
}
