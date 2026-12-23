/**
 * A waveform the page did not bring with it.
 *
 * Its own chunk: a page whose waveforms are stored prints them in its markup
 * and never asks for this. The site is asked first — the waveform may have
 * been measured since the page was written — and only then is the file itself
 * measured here, by one more chunk, and handed back so that nobody has to do
 * it again.
 */

import { decodePeaks } from './peaks';
import type { RuntimeData } from './types';

/** How long the browser may spend downloading and decoding a file. */
const ANALYZE_TIMEOUT = 30000;

interface Track {
	runtime: RuntimeData;
	/** What the waveform is stored as. */
	key: string;
	/** The grant to store it, when a visitor may. */
	token: string;
	src: string;
	resolution: number;
	/** Whether the site has yet to be asked for it. */
	ask: boolean;
	/** Whether it is still this track that the player holds. */
	current: () => boolean;
	/**
	 * Whether the file is known to have an end. When it is not known yet the
	 * player notes it, and asks again once it is.
	 */
	measurable: () => boolean;
}

/**
 * Loads still in flight, and the ones that came back, by track.
 *
 * Several players can share one track — a track repeated down an archive
 * page — and without this each of them would fetch the waveform, and on a
 * cold cache download and decode the whole file, for a result they all end up
 * with anyway.
 */
const loads = new Map< string, Promise< Float32Array | null > >();

/**
 * The waveform of a track, once, for every player that shows it.
 * @param track
 */
export function find( track: Track ): Promise< Float32Array | null > {
	const known = loads.get( track.key );

	if ( known ) {
		return known;
	}

	const load = look( track )
		.catch( () => null )
		.then( ( peaks ) => {
			if ( ! peaks?.length ) {
				loads.delete( track.key );
			}

			return peaks;
		} );

	loads.set( track.key, load );

	return load;
}

async function look( track: Track ): Promise< Float32Array | null > {
	const { runtime, key, token, src } = track;

	if ( track.ask ) {
		try {
			const response = await fetch(
				`${ runtime.restUrl }/peaks?key=${ encodeURIComponent( key ) }`
			);
			const data = response.ok
				? ( ( await response.json() ) as { peaks?: string | null } )
				: null;

			if ( data?.peaks ) {
				return decodePeaks( data.peaks );
			}
		} catch {
			// Measured here instead.
		}
	}

	if (
		! token ||
		expired( token ) ||
		! track.current() ||
		! track.measurable()
	) {
		return null;
	}

	const compute = await import(
		/* webpackChunkName: "imagina-compute" */ './compute'
	);
	const computed = await compute.computePeaks( src, track.resolution, {
		maxBytes: runtime.maxComputeBytes,
		timeoutMs: ANALYZE_TIMEOUT,
	} );

	if ( typeof computed === 'string' ) {
		// Why, said once in the console, by the chunk that knows.
		compute.explain( computed );

		return null;
	}

	void store( runtime.restUrl, token, computed.peaks, computed.duration );

	return computed.peaks;
}

/**
 * Whether the grant to store a waveform has run out.
 *
 * A page held in a full-page cache outlives the week the grant lasts; past
 * that, measuring the file in the visitor's browser only ends in a refusal
 * when the result is sent. The grant says when it expires in its own
 * payload, so that is checked first and the work is not done.
 * @param token
 */
function expired( token: string ): boolean {
	try {
		const payload = token.split( '.' )[ 0 ] ?? '';
		const claims = JSON.parse(
			atob( payload.replace( /-/g, '+' ).replace( /_/g, '/' ) )
		) as { exp?: number };

		return 'number' === typeof claims.exp && claims.exp * 1000 < Date.now();
	} catch {
		return false;
	}
}

/**
 * Hand computed peaks back to the site. Failure is silent: a waveform that did
 * not persist is a cache miss for the next visitor, not a user-facing error.
 * @param restUrl
 * @param token
 * @param peaks
 * @param duration
 */
async function store(
	restUrl: string,
	token: string,
	peaks: Float32Array,
	duration: number
): Promise< void > {
	if ( ! restUrl ) {
		return;
	}

	try {
		await fetch( `${ restUrl }/peaks`, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify( {
				token,
				duration,
				peaks: Array.from(
					peaks,
					( value ) => Math.round( value * 1000 ) / 1000
				),
			} ),
		} );
	} catch {
		// Ignored on purpose.
	}
}
