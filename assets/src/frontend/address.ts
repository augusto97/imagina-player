/**
 * Links to a moment.
 *
 * Apart from the other helpers, which every page carries: only somebody who
 * copies a link needs this.
 */

/**
 * This page's address at a moment of this player, or at a clip of it.
 *
 * Whole seconds, the start rounded down and the end up, so that a clip never
 * loses the edge of what was chosen. The player is named by the block's HTML
 * anchor when it has one, and in a list so is the track: a link copied from
 * the third one opened the first.
 * @param root
 * @param start
 * @param end
 */
export function momentUrl( root: HTMLElement, start: number, end = 0 ): string {
	const win = root.ownerDocument.defaultView ?? window;
	const url = new URL( win.location.href );
	const named: Record< string, string > = {
		t: String( Math.floor( start || 0 ) ),
		end: end > 0 ? String( Math.ceil( end ) ) : '',
		player: root.closest< HTMLElement >( '.imgp-block' )?.id ?? '',
		track: root.dataset.track ?? '',
	};

	url.hash = '';

	for ( const [ name, value ] of Object.entries( named ) ) {
		if ( value ) {
			url.searchParams.set( name, value );
		} else {
			url.searchParams.delete( name );
		}
	}

	return url.toString();
}
