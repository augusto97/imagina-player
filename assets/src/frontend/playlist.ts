/**
 * A list of tracks feeding one player.
 *
 * Its own chunk, loaded only by a page that has a playlist on it.
 *
 * The list is rendered by the server as links to the files themselves, so
 * before any of this runs, clicking a track plays it — which is what a person
 * clicking a track in a list is asking for. All this does is catch the click
 * and hand it to the player that is already on the page, so the listener keeps
 * their volume, their speed and their place in the page.
 */

import { TEXT_CHANGED } from './marks';
import type { Player } from './player';
import type { TrackChange } from './types';
import { glide, twice } from './utils';

/** Where the last track played is remembered, per playlist. */
const RESUME_KEY = 'imagina-player-playlist';

export class Playlist {
	private readonly root: HTMLElement;

	private readonly player: Player;

	private readonly tracks: TrackChange[];

	private readonly links: HTMLAnchorElement[];

	/** The list itself, which the sideways layouts scroll. */
	private readonly list: HTMLElement | null;

	/** Where what starts by itself is said. */
	private readonly now: HTMLElement | null;

	private current = 0;

	private readonly cleanup: Array< () => void > = [];

	/**
	 * Whether an item may be played now; a course that goes one lesson at a
	 * time says no to the ones further on.
	 */
	gate: ( ( index: number ) => boolean ) | null = null;

	/** Told whenever another item is loaded. */
	onPlay: ( ( index: number ) => void ) | null = null;

	/** The course, when the list is one: loaded on demand, like this. */
	private course: { destroy: () => void } | null = null;

	/**
	 * Settled once the list is where it opens: a course goes back to its own
	 * lesson after it has loaded, and a link to a moment has the last word.
	 */
	readonly settled: Promise< void > = Promise.resolve();

	private destroyed = false;

	constructor( root: HTMLElement, player: Player, tracks: TrackChange[] ) {
		this.root = root;
		this.player = player;
		this.tracks = tracks;
		this.links = Array.from(
			// In a closed list that plays a piece of each, one that could not
			// be cut has its title and no link, and is not among the tracks.
			root.querySelectorAll< HTMLAnchorElement >(
				'a.imgp-playlist__link'
			)
		);
		this.list = root.querySelector< HTMLElement >(
			'.imgp-playlist__items'
		);

		this.now = root.querySelector< HTMLElement >( '.imgp-playlist__now' );

		this.bindClicks();
		this.bindAdvance();
		this.bindArrows();
		this.name( 0 );
		this.restore();

		if ( root.dataset.imaginaCourse ) {
			this.settled = this.setupCourse( root.dataset.imaginaCourse );
		}
	}

	/** Which item is loaded. */
	get index(): number {
		return this.current;
	}

	get length(): number {
		return this.tracks.length;
	}

	destroy(): void {
		this.destroyed = true;
		this.course?.destroy();

		for ( const off of this.cleanup ) {
			off();
		}

		this.cleanup.length = 0;
	}

	private async setupCourse( data: string ): Promise< void > {
		try {
			const { Course } = await twice(
				() =>
					import(
						/* webpackChunkName: "imagina-course" */ './course'
					)
			);

			if ( ! this.destroyed ) {
				this.course = new Course( this.root, this, this.player, data );
			}
		} catch {
			// The list still plays; it just does not keep count.
		}
	}

	private bindClicks(): void {
		this.links.forEach( ( link, index ) => {
			const click = ( event: MouseEvent ): void => {
				// A modified click is a request to open the file somewhere else,
				// and taking that over would be rude. Let the link be a link.
				if (
					event.metaKey ||
					event.ctrlKey ||
					event.shiftKey ||
					event.altKey ||
					0 !== event.button
				) {
					return;
				}

				/*
				 * A video the player cannot take — YouTube into a file
				 * player, a file into YouTube's frame — is left to the
				 * link, which opens it. Better an honest page change than
				 * a click that does nothing.
				 */
				const track = this.tracks[ index ];

				// A lesson further on than the student has got to.
				if ( this.gate && ! this.gate( index ) ) {
					event.preventDefault();

					return;
				}

				if ( ! track || ! this.takes( track ) ) {
					return;
				}

				event.preventDefault();
				this.play( index );
			};

			link.addEventListener( 'click', click );
			this.cleanup.push( () =>
				link.removeEventListener( 'click', click )
			);
		} );
	}

	/**
	 * When one finishes, the next begins.
	 *
	 * Except at the end of the list, where stopping is the right answer: looping
	 * an album back to track one because nobody was there to stop it is how a
	 * player ends up playing to an empty room all night.
	 */
	private bindAdvance(): void {
		/*
		 * The list decides what happens at the end of each track. The player's
		 * own end setting now speaks for the whole list: "loop" starts it
		 * again from the top, "reset" goes back to the first track without
		 * playing, "stop" leaves the last one where it finished.
		 */
		this.player.endHandledElsewhere = true;
		this.player.skipTrack = ( step ) => {
			const index = this.current + step;

			if ( ! this.gate || this.gate( index ) ) {
				this.play( index );
			}
		};

		const ended = (): void => {
			// The sleep timer said "at the end of this one".
			if ( this.player.holdAtEnd ) {
				this.player.holdAtEnd = false;

				return;
			}

			if ( this.current + 1 < this.tracks.length ) {
				// Into the next lesson only if the course allows it; the one
				// that just ended counts as watched by now.
				if ( ! this.gate || this.gate( this.current + 1 ) ) {
					this.play( this.current + 1 );
					this.announce();
				}

				return;
			}

			const behaviour = this.player.endBehaviour;

			if ( 'loop' === behaviour ) {
				this.play( 0 );
				this.announce();
			} else if ( 'reset' === behaviour ) {
				this.play( 0, false );
			}
		};

		this.player.media.addEventListener( 'ended', ended );
		this.cleanup.push( () =>
			this.player.media.removeEventListener( 'ended', ended )
		);
	}

	play( index: number, autoplay = true ): void {
		const track = this.tracks[ index ];

		if ( ! track ) {
			return;
		}

		this.current = index;

		this.links.forEach(
			( link, i ) =>
				link.parentElement?.classList.toggle(
					'is-current',
					i === index
				)
		);

		// Announced, because for someone using a screen reader the only sign
		// that anything happened is that the audio changed.
		this.links[ index ]?.setAttribute( 'aria-current', 'true' );
		this.links.forEach( ( link, i ) => {
			if ( i !== index ) {
				link.removeAttribute( 'aria-current' );
			}
		} );

		this.name( index );
		this.write( track );
		this.player.loadTrack( track, autoplay );
		this.retext( track );

		this.remember( index );
		this.reveal( index );
		this.onPlay?.( index );
	}

	/**
	 * Whether the player can take the track without leaving the page.
	 *
	 * A file into a file player, or a provider's video into that provider's
	 * frame. A YouTube video cannot be poured into a `<video>` element, nor
	 * a file into YouTube's frame; for those the list's own link is the
	 * honest answer, and the click is left to it.
	 * @param track
	 */
	private takes( track: TrackChange ): boolean {
		return (
			( track.provider ?? '' ) ===
			( this.player.config.video?.provider ?? '' )
		);
	}

	/**
	 * What the player says about the track: its name, its pictures, and the
	 * file its download button hands over, which was always the first one's.
	 * @param track
	 */
	private write( track: TrackChange ): void {
		const { root } = this.player;
		const said = {
			'.imgp__title': track.title,
			'.imgp__artist': track.artist ?? '',
		};
		const shown = {
			'.imgp__thumb img': track.thumbnail,
			// A video's still comes back up for the new one.
			'.imgp__poster img': track.poster,
		};

		for ( const [ where, text ] of Object.entries( said ) ) {
			const node = root.querySelector( where );

			if ( node ) {
				node.textContent = text;
			}
		}

		for ( const [ where, src ] of Object.entries( shown ) ) {
			const image = root.querySelector< HTMLImageElement >( where );

			if ( image && src ) {
				image.src = src;
			}
		}

		const download =
			root.querySelector< HTMLAnchorElement >( '.imgp__download' );

		if ( download ) {
			download.href = track.src;
		}
	}

	/**
	 * Say what has started by itself, for whoever cannot see it: until then
	 * all that had changed was the sound. What somebody presses, they know.
	 */
	private announce(): void {
		if ( this.now ) {
			this.now.textContent = (
				window.imaginaPlayer?.i18n.nowPlaying ?? 'Now playing: %s'
			).replace( '%s', this.tracks[ this.current ]?.title ?? '' );
		}
	}

	/**
	 * Its subtitles in place of the last one's, and its chapters.
	 *
	 * Lessons two and on had neither: a list handed the player a file and a
	 * title, and the subtitles somebody had written stayed with nobody.
	 * @param track
	 */
	private retext( track: TrackChange ): void {
		const { root, media, config } = this.player;
		const chapters = track.chapters ?? [];

		// Kept as well as told: what shows them may still be on its way.
		config.chapters = chapters;

		if ( config.video ) {
			config.video.chapters = chapters;
		}

		if ( media instanceof HTMLMediaElement ) {
			media
				.querySelectorAll( 'track' )
				.forEach( ( old ) => old.remove() );

			for ( const one of track.tracks ?? [] ) {
				const node = document.createElement( 'track' );

				Object.assign( node, one );
				media.appendChild( node );

				if ( one.default ) {
					node.track.mode = 'showing';
				}
			}
		}

		root.dispatchEvent(
			new CustomEvent( TEXT_CHANGED, { detail: chapters } )
		);
	}

	/**
	 * Which track the player holds, counted from one, for a link to a moment
	 * of it.
	 * @param index
	 */
	private name( index: number ): void {
		this.player.root.dataset.track = String( index + 1 );
	}

	/**
	 * Bring the current item into view along a sideways list.
	 *
	 * The list's own scroll only: `scrollIntoView` would also move the page
	 * to the item, and a track advancing while the reader is elsewhere on
	 * the page must not drag them back.
	 * @param index
	 */
	private reveal( index: number ): void {
		const list = this.list;
		const link = this.links[ index ];

		if (
			! list ||
			! link ||
			( list.scrollWidth <= list.clientWidth &&
				list.scrollHeight <= list.clientHeight )
		) {
			return;
		}

		const item = link.parentElement ?? link;

		// A list beside the picture scrolls down; a rail or slider along.
		// Measured on screen rather than from `offsetTop`, which counts from
		// further up than the list, or `offsetLeft`, which reads the wrong
		// way round in a right-to-left one.
		const box = list.getBoundingClientRect();
		const rect = item.getBoundingClientRect();

		if ( list.scrollHeight > list.clientHeight + 1 ) {
			list.scrollBy( {
				top: rect.top + rect.height / 2 - ( box.top + box.height / 2 ),
				behavior: glide(),
			} );

			return;
		}

		const centre =
			rect.left + rect.width / 2 - ( box.left + box.width / 2 );

		list.scrollBy( { left: centre, behavior: glide() } );
	}

	/**
	 * The slider's arrows: shown once the cards overflow, and each moves the
	 * row most of a width, so the last card seen becomes the first.
	 */
	private bindArrows(): void {
		const list = this.list;
		const prev = this.root.querySelector< HTMLButtonElement >(
			'.imgp-playlist__nav--prev'
		);
		const next = this.root.querySelector< HTMLButtonElement >(
			'.imgp-playlist__nav--next'
		);

		if ( ! list || ! prev || ! next ) {
			return;
		}

		/*
		 * Right to left, `scrollLeft` starts at zero and goes negative, so the
		 * distance travelled is its size and "forward" is towards the left.
		 * Read as left to right, the back arrow was disabled for good and the
		 * forward one scrolled the wrong way into nothing.
		 */
		const rtl = (): boolean =>
			'rtl' === window.getComputedStyle( list ).direction;

		const review = (): void => {
			const overflow = list.scrollWidth > list.clientWidth + 1;
			const travelled = Math.abs( list.scrollLeft );

			prev.hidden = ! overflow;
			next.hidden = ! overflow;
			prev.disabled = travelled <= 1;
			next.disabled =
				travelled + list.clientWidth >= list.scrollWidth - 1;
		};

		/*
		 * By whole cards: the first card not wholly in view becomes the first
		 * one shown. Most of a width at a time left a card cut in half at the
		 * leading edge after every press.
		 */
		const by = ( direction: number ): void => {
			const items = Array.from(
				list.querySelectorAll< HTMLElement >( '.imgp-playlist__item' )
			);
			const box = list.getBoundingClientRect();
			const sign = rtl() ? -1 : 1;
			const ahead = ( item: HTMLElement ): number => {
				const rect = item.getBoundingClientRect();

				return rtl() ? box.right - rect.right : rect.left - box.left;
			};

			let target: HTMLElement | undefined;

			if ( direction > 0 ) {
				target = items.find(
					( item ) =>
						ahead( item ) + item.offsetWidth > list.clientWidth + 1
				);
			} else {
				const visible = items.findIndex(
					( item ) => ahead( item ) >= -1
				);
				const perView = Math.max(
					1,
					Math.floor(
						list.clientWidth /
							Math.max( 1, items[ 0 ]?.offsetWidth ?? 1 )
					)
				);

				target = items[ Math.max( 0, visible - perView ) ];
			}

			if ( ! target ) {
				return;
			}

			list.scrollBy( {
				left: sign * ahead( target ),
				behavior: glide(),
			} );
		};

		const back = (): void => by( -1 );
		const forward = (): void => by( 1 );

		prev.addEventListener( 'click', back );
		next.addEventListener( 'click', forward );
		list.addEventListener( 'scroll', review, { passive: true } );
		window.addEventListener( 'resize', review );

		this.cleanup.push( () => {
			prev.removeEventListener( 'click', back );
			next.removeEventListener( 'click', forward );
			list.removeEventListener( 'scroll', review );
			window.removeEventListener( 'resize', review );
		} );

		review();
	}

	/**
	 * Come back to the track the listener left off on.
	 *
	 * Loaded, not played: arriving on a page and having audio start by itself is
	 * the single most disliked thing a media player does.
	 */
	private restore(): void {
		const index = this.remembered();

		if ( index > 0 && index < this.tracks.length ) {
			this.play( index, false );
		}
	}

	private key(): string {
		// Stable across page loads; the element's id is not.
		return (
			this.root.dataset.imaginaPlaylistKey || this.root.id || 'playlist'
		);
	}

	private remembered(): number {
		try {
			const store = JSON.parse(
				window.localStorage.getItem( RESUME_KEY ) ?? '{}'
			) as Record< string, number >;

			return Number( store[ this.key() ] ?? 0 );
		} catch {
			return 0;
		}
	}

	private remember( index: number ): void {
		try {
			const store = JSON.parse(
				window.localStorage.getItem( RESUME_KEY ) ?? '{}'
			) as Record< string, number >;

			store[ this.key() ] = index;
			window.localStorage.setItem( RESUME_KEY, JSON.stringify( store ) );
		} catch {
			// Storage off. The list starts at the top next time.
		}
	}
}
