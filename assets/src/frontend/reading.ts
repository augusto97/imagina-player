/**
 * What there is to read of what is played: the transcript, and an audio
 * player's chapters.
 *
 * Both are in the page already, written by the server. This opens the
 * transcript into lines to press that follow playback, makes the chapters
 * jump, and puts in the next track's when a list moves on. Its own chunk:
 * only a player with either asks for it.
 */

import { type Chapter, paintMarks, TEXT_CHANGED } from './marks';
import type { PlayerMedia } from './types';
import { formatTime } from './utils';

interface Host {
	root: HTMLElement;
	element: HTMLMediaElement;
	media: PlayerMedia;
	i18n: Record< string, string >;
	/** Set when a list had already moved on before this arrived. */
	chapters?: Chapter[];
	seekTo: ( seconds: number ) => void;
}

/**
 * @param host
 * @return A way to stop following.
 */
export function read( host: Host ): () => void {
	const undo = [ readTranscript( host ), readChapters( host ) ];

	return () => undo.forEach( ( off ) => off() );
}

function readTranscript( host: Host ): () => void {
	const { root, element } = host;
	const panel = root.querySelector< HTMLDetailsElement >(
		'.imgp__transcript:not(.imgp__chapters)'
	);

	if ( ! panel ) {
		return () => undefined;
	}

	let gone = false;
	/** Which text is wanted: one asked for by a track since left is dropped. */
	let turn = 0;
	let mounted: ( () => void ) | null = null;
	let asked = false;

	const open = (): void => {
		if ( asked || ! panel.open || panel.hidden ) {
			return;
		}

		const mine = turn;

		asked = true;

		import( /* webpackChunkName: "imagina-transcript" */ './transcript' )
			.then( ( { mount } ) => {
				// Arrived after the player was taken down, or its track was.
				if ( ! gone && mine === turn ) {
					mounted = mount( host, panel );
				}
			} )
			.catch( () => {
				asked = false;
			} );
	};

	const change = (): void => {
		mounted?.();
		mounted = null;
		asked = false;
		turn++;

		for ( const part of panel.querySelectorAll(
			'.imgp__transcript-body, .imgp__transcript-count'
		) ) {
			part.textContent = '';
		}

		panel.hidden = ! element.querySelector(
			'track:not([kind="chapters"])'
		);
		open();
	};

	panel.addEventListener( 'toggle', open );
	root.addEventListener( TEXT_CHANGED, change );

	if ( host.chapters ) {
		change();
	} else {
		open();
	}

	return () => {
		gone = true;
		mounted?.();
		panel.removeEventListener( 'toggle', open );
		root.removeEventListener( TEXT_CHANGED, change );
	};
}

function readChapters( host: Host ): () => void {
	const { root, media } = host;
	const panel = root.querySelector< HTMLDetailsElement >( '.imgp__chapters' );
	const body = panel?.querySelector< HTMLElement >( 'ol' );

	if ( ! panel || ! body ) {
		return () => undefined;
	}

	const doc = root.ownerDocument;
	const now = panel.querySelector< HTMLElement >( '.imgp__chapters-now' );
	const count = panel.querySelector< HTMLElement >(
		'.imgp__transcript-count'
	);
	let rows: HTMLButtonElement[] = [];
	let chapters: Chapter[] = [];
	let current = -1;

	const collect = (): void => {
		rows = Array.from(
			body.querySelectorAll< HTMLButtonElement >( '.imgp__cue' )
		);
		chapters = rows.map( ( row ) => ( {
			start: Number( row.dataset.at ),
			title: row.querySelector( '.imgp__cue-said' )?.textContent ?? '',
		} ) );
		current = -1;
	};

	const paint = (): void => paintMarks( root, media.duration, chapters );

	/** Mark the one playing, and name it where the list is closed. */
	const keepUp = (): void => {
		const at = media.currentTime;
		let index = -1;

		chapters.forEach( ( chapter, i ) => {
			if ( chapter.start <= at + 0.1 ) {
				index = i;
			}
		} );

		if ( index === current ) {
			return;
		}

		current = index;
		rows.forEach( ( row, i ) => {
			row.classList.toggle( 'is-current', i === index );

			if ( i === index ) {
				row.setAttribute( 'aria-current', 'true' );
			} else {
				row.removeAttribute( 'aria-current' );
			}
		} );

		if ( now ) {
			now.textContent = chapters[ index ]?.title ?? '';
		}
	};

	const jump = ( event: Event ): void => {
		const row = ( event.target as HTMLElement ).closest< HTMLElement >(
			'.imgp__cue'
		);

		if ( row ) {
			host.seekTo( Number( row.dataset.at ) );

			if ( media.paused ) {
				void media.play().catch( () => undefined );
			}
		}
	};

	const fill = ( list: Chapter[] ): void => {
		body.textContent = '';

		for ( const chapter of list ) {
			const item = doc.createElement( 'li' );
			const row = doc.createElement( 'button' );

			row.type = 'button';
			row.className = 'imgp__cue';
			row.dataset.at = String( chapter.start );

			for ( const [ name, text ] of [
				[ 'at', formatTime( Math.floor( chapter.start ) ) ],
				[ 'said', chapter.title ],
			] ) {
				const part = doc.createElement( 'span' );

				part.className = `imgp__cue-${ name }`;
				part.textContent = text;
				row.appendChild( part );
			}

			item.appendChild( row );
			body.appendChild( item );
		}

		collect();
		panel.hidden = 0 === rows.length;

		if ( count ) {
			count.textContent = String( rows.length || '' );
		}

		paint();
		keepUp();
	};

	const change = ( event: Event ): void =>
		fill( ( event as CustomEvent< Chapter[] > ).detail );

	const heard: Array< [ EventTarget, string, ( event: Event ) => void ] > = [
		[ body, 'click', jump ],
		[ root, TEXT_CHANGED, change ],
		[ media, 'timeupdate', keepUp ],
		[ media, 'seeked', keepUp ],
		[ media, 'loadedmetadata', paint ],
		[ media, 'durationchange', paint ],
	];

	for ( const [ target, type, run ] of heard ) {
		target.addEventListener( type, run );
	}

	if ( host.chapters ) {
		fill( host.chapters );
	} else {
		collect();
		paint();
		keepUp();
	}

	return () => {
		for ( const [ target, type, run ] of heard ) {
			target.removeEventListener( type, run );
		}
	};
}
