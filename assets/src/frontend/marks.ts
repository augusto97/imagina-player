/**
 * Where each chapter begins, on the seek bar.
 *
 * Shared by the video's chrome and by the chapter list of an audio player,
 * each in its own chunk.
 */

export interface Chapter {
	start: number;
	title: string;
}

/**
 * Sent to a player when the list it plays for puts in another item, with that
 * item's chapters: its subtitles are in the element by then.
 */
export const TEXT_CHANGED = 'imagina:text';

/**
 * Ticks at each chapter boundary.
 *
 * Percentages, so they stay put when the player is resized, and skipped
 * entirely until the duration is known — placing a marker against a duration
 * of NaN puts every one of them at the left edge.
 *
 * @param root     The player.
 * @param duration How long the file is.
 * @param chapters In order.
 */
export function paintMarks(
	root: HTMLElement,
	duration: number,
	chapters: Chapter[]
): void {
	const scrubber = root.querySelector< HTMLElement >( '.imgp__scrubber' );

	scrubber?.querySelector( '.imgp__marks' )?.remove();

	if ( ! scrubber || ! chapters.length || ! Number.isFinite( duration ) ) {
		return;
	}

	const doc = root.ownerDocument;
	const marks = doc.createElement( 'div' );

	marks.className = 'imgp__marks';
	marks.setAttribute( 'aria-hidden', 'true' );

	for ( const chapter of chapters ) {
		if ( chapter.start <= 0 || chapter.start >= duration ) {
			continue;
		}

		const mark = doc.createElement( 'span' );

		mark.className = 'imgp__mark';
		mark.style.left = ( chapter.start / duration ) * 100 + '%';
		mark.title = chapter.title;
		marks.appendChild( mark );
	}

	scrubber.appendChild( marks );
}
