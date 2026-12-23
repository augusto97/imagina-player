/**
 * A lesson of a course plugin, finished by watching it.
 *
 * Its own chunk, loaded only on such a page, by the first play. What counts is
 * what has gone by, not where the clock is: dragging to the end of a class is
 * not attending it. The parts already seen are kept in the browser, so half of
 * it today and half tomorrow is all of it.
 *
 * Whether the lesson is finished by that is for the course plugin to say. One
 * with a quiz to pass answers no, and then nothing is said here either.
 */

import type { Player } from './player';

/** The file is counted in hundredths, and this many of them are enough. */
const PARTS = 100;
const ENOUGH = 90;

/** A jump bigger than this between two ticks is a seek, not watching. */
const MAX_TICK = 2;

/** After an answer that did not come. */
const AGAIN = 20000;

const STORE = 'imagina-player:lesson:';

export class Lesson {
	private readonly host: Player;

	private seen: string[];

	/** Where the clock was at the last tick, or -1 after a seek. */
	private last: number;

	/** Not before this moment; for ever once it has been answered. */
	private wait = 0;

	constructor( host: Player ) {
		const { media } = host;

		this.host = host;
		this.seen = this.kept();
		// Loaded by the first play, a moment after it began.
		this.last = media.currentTime < MAX_TICK ? 0 : media.currentTime;

		host.listen( media, 'timeupdate', () => this.tick() );
		host.listen( media, 'seeking', () => {
			this.last = -1;
		} );
		host.listen( media, 'ended', () => {
			const length = host.duration();

			// The last stretch, which has no tick after it.
			if ( this.last >= 0 && length - this.last < MAX_TICK * 2 ) {
				this.mark( this.last, length );
			}
		} );
	}

	private tick(): void {
		const { media } = this.host;
		const now = media.currentTime;
		const step = now - this.last;

		if (
			! media.paused &&
			this.last >= 0 &&
			step > 0 &&
			step < MAX_TICK * Math.max( 1, media.playbackRate )
		) {
			this.mark( this.last, now );
		}

		this.last = now;
	}

	private mark( from: number, to: number ): void {
		const length = this.host.duration();
		let fresh = false;

		if ( length <= 0 ) {
			return;
		}

		const until = Math.min( PARTS - 1, ( to / length ) * PARTS );

		for (
			let part = Math.floor( ( from / length ) * PARTS );
			part <= until;
			part++
		) {
			fresh = fresh || '1' !== this.seen[ part ];
			this.seen[ part ] = '1';
		}

		if ( fresh ) {
			this.keep();
		}

		if (
			Date.now() > this.wait &&
			this.seen.filter( ( part ) => '1' === part ).length >= ENOUGH
		) {
			this.wait = Infinity;
			finish( this.host.root, this.host.config.lesson ?? '' ).catch(
				() => {
					this.wait = Date.now() + AGAIN;
				}
			);
		}
	}

	private kept(): string[] {
		let kept = '';

		try {
			kept = window.localStorage.getItem( this.name() ) ?? '';
		} catch {
			// Counted from here, then.
		}

		return kept.padEnd( PARTS, '0' ).slice( 0, PARTS ).split( '' );
	}

	private keep(): void {
		try {
			window.localStorage.setItem( this.name(), this.seen.join( '' ) );
		} catch {
			// As above.
		}
	}

	private name(): string {
		return STORE + ( this.host.config.layerKey ?? '' );
	}
}

/**
 * Tell the course plugin, and the student when it agrees.
 *
 * @param root  The player, or the list whose last lesson this was.
 * @param claim What the page was given to say it with.
 * @throws When there was no answer, so it can be tried again.
 */
export async function finish(
	root: HTMLElement,
	claim: string
): Promise< void > {
	const runtime = window.imaginaPlayer;

	if ( ! claim || ! runtime?.restUrl || ! runtime.nonce ) {
		return;
	}

	const response = await fetch(
		`${ runtime.restUrl.replace( /\/$/, '' ) }/lesson`,
		{
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': runtime.nonce,
			},
			body: JSON.stringify( { claim } ),
		}
	);

	if ( ! response.ok ) {
		throw new Error( String( response.status ) );
	}

	const answer: { done: boolean; next: string } = await response.json();

	if ( ! answer.done ) {
		return;
	}

	root.dispatchEvent(
		new CustomEvent( 'imagina:lesson', {
			bubbles: true,
			detail: { next: answer.next },
		} )
	);
	say( root, answer.next, runtime.i18n );
}

function say(
	root: HTMLElement,
	next: string,
	i18n: Record< string, string >
): void {
	const place = root.closest< HTMLElement >( '.imgp-playlist' ) ?? root;
	const colours = window.getComputedStyle( root );
	const note = document.createElement( 'div' );

	note.className = 'imgp-lesson';
	// There before its words are, or a screen reader has nothing to notice.
	note.setAttribute( 'role', 'status' );

	for ( const name of [ '--imgp-accent', '--imgp-on-accent' ] ) {
		note.style.setProperty( name, colours.getPropertyValue( name ) );
	}

	place.after( note );

	window.setTimeout( () => {
		const words = document.createElement( 'span' );

		words.className = 'imgp-lesson__text';
		words.textContent = i18n.lessonDone ?? 'Lesson complete';
		note.append( words );

		if ( next ) {
			const link = document.createElement( 'a' );

			link.className = 'imgp-lesson__next';
			link.href = next;
			link.textContent = i18n.lessonNext ?? 'Go on to the next one';
			note.append( link );
		}
	}, 100 );
}
