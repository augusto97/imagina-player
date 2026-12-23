/**
 * Waveform data: decoding what the server stored, and fitting it to a width.
 * Finding one the page did not bring is in `waveless.ts`.
 */

const decodeCache = new Map< string, Float32Array >();

/**
 * Server peaks arrive as base64-encoded bytes — one byte per bar.
 * @param encoded
 */
export function decodePeaks( encoded: string ): Float32Array {
	const cached = decodeCache.get( encoded );

	if ( cached ) {
		return cached;
	}

	let binary: string;

	try {
		binary = window.atob( encoded );
	} catch {
		return new Float32Array( 0 );
	}

	const out = new Float32Array( binary.length );

	for ( let i = 0; i < binary.length; i++ ) {
		out[ i ] = binary.charCodeAt( i ) / 255;
	}

	decodeCache.set( encoded, out );

	return out;
}

/**
 * Resample to an arbitrary bar count.
 *
 * By loudness across the bucket, the same measure the server and the editor
 * use. This kept each bucket's loudest value, which on a long recording
 * saturates — every few seconds of speech holds a syllable at full volume —
 * and quietly re-introduced, for any player narrower than the stored
 * resolution, the flat comb that changing the measure had removed.
 * @param peaks
 * @param bars
 */
export function resample( peaks: Float32Array, bars: number ): Float32Array {
	if ( bars < 1 || peaks.length === 0 ) {
		return new Float32Array( 0 );
	}

	if ( peaks.length === bars ) {
		return peaks;
	}

	const out = new Float32Array( bars );
	const bucket = peaks.length / bars;

	for ( let i = 0; i < bars; i++ ) {
		const start = Math.floor( i * bucket );
		const end = Math.min(
			peaks.length,
			Math.max( start + 1, Math.ceil( ( i + 1 ) * bucket ) )
		);
		let energy = 0;

		for ( let j = start; j < end; j++ ) {
			energy += peaks[ j ] * peaks[ j ];
		}

		out[ i ] = Math.sqrt( energy / Math.max( 1, end - start ) );
	}

	return out;
}
