/**
 * A broadcast: kept playing, and what it is playing.
 *
 * Its own chunk, for the players that turn out to be a radio station.
 *
 * A station's connection does not last. The server restarts, the phone goes
 * from the wifi to the street, and the sound stops for good: a file is asked
 * for again from where it was, and a broadcast nobody was asking for again.
 * So it is dialled back, sooner at first and then with patience, at the
 * station's other address when it has one, and the listener is told only that
 * it is reconnecting.
 *
 * What is playing the site finds out — a browser has no way to — and leaves in
 * a small file. That is read here every so often, and only whoever finds it
 * old asks the site to look again.
 */

import type { Player } from './player';
import type { Song } from './types';
import { SONG_CHANGED } from './utils';

/** Seconds before each new attempt, once it has been heard. */
const WAITS = [ 1, 2, 4, 8, 15, 30, 30, 30, 30, 30 ];

/** Silence for this long, in milliseconds, is a connection that has gone. */
const SILENCE = 12000;

/** Seconds of sound after which the next loss starts counting afresh. */
const STEADY = 10;

/** How often to read what is playing, in seconds: listening, and not. */
const EVERY = 20;
const EVERY_IDLE = 60;

/** The small window's name, and what it says once it sounds. */
const WINDOW = 'imagina-radio';
const HERE = 'imagina:radio';

interface Said {
	song: Song | null;
	/** When it was heard, by the site's clock. */
	at: number;
	next?: number;
	file?: string;
}

/**
 * What an address says is playing and the time it is there, or null when it
 * does not answer: a file on a network of its own may well not.
 * @param url
 */
async function get(
	url: string
): Promise< { said: Said; now: number } | null > {
	try {
		const response = await fetch( url );

		return response.ok
			? {
					said: ( await response.json() ) as Said,
					now:
						Date.parse( response.headers.get( 'date' ) ?? '' ) /
						1000,
			  }
			: null;
	} catch {
		return null;
	}
}

export class Radio {
	private readonly host: Player;

	/** Where it is broadcast: its address, and the other one. */
	private readonly places: string[];

	private place = 0;

	/** Attempts since it was last heard for a while. */
	private tries = 0;

	private heard = false;

	/** The next attempt, and the end of the listener's patience. */
	private redial = 0;

	private silent = 0;

	/** The next look at what is playing. */
	private look = 0;

	private file: string;

	/** When what is shown was heard, so that the same is known for old. */
	private at = 0;

	private song = '';

	/** The list has moved on to something else. */
	private gone = false;

	private opened: Window | null = null;

	private readonly status: HTMLElement;

	private readonly badge: HTMLElement | null;

	/** What the badge says when all is well. */
	private readonly live: string;

	constructor( host: Player ) {
		const { root, config, media, element } = host;
		const { station } = config;

		this.host = host;
		this.places = [ host.signedSrc, station?.backup ?? '' ].filter(
			Boolean
		);
		this.file = station?.file ?? '';
		this.badge = root.querySelector( '.imgp__live-state' );
		this.live = this.badge?.textContent ?? '';

		// Said to whoever cannot see the button turning.
		this.status = document.createElement( 'span' );
		this.status.className = 'imgp__sr';
		this.status.setAttribute( 'role', 'status' );
		root.append( this.status );

		const listen = (
			target: EventTarget | null,
			type: string,
			run: ( event: never ) => void
		): void =>
			host.listen(
				target,
				type,
				( event: never ) => this.gone || run( event )
			);
		const on = ( type: string, run: () => void ): void =>
			listen( media, type, run );

		on( 'playing', () => {
			this.heard = true;

			if ( window.opener && WINDOW === window.name ) {
				( window.opener as Window ).postMessage(
					HERE,
					window.location.origin
				);
			}

			this.waiting( false );
			this.quiet( false );
		} );
		on( 'timeupdate', () => {
			this.quiet( false );

			if ( media.currentTime > STEADY ) {
				this.tries = 0;
			}
		} );

		/*
		 * By itself, when the browser lets it: now, and not when it has put
		 * enough of the broadcast by, which takes it seconds. Where it does
		 * not, the station is let go of until somebody presses play.
		 */
		if ( element?.autoplay && media.paused ) {
			media.play().catch( () => {
				element.autoplay = false;
				element.src = host.signedSrc;
			} );
		}

		on( 'waiting', () => this.quiet( true ) );
		on( 'stalled', () => this.quiet( true ) );
		on( 'pause', () => {
			this.quiet( false );

			// The browser says it after an error as well, when nobody has
			// pressed anything: it is still wanted, and still on its way.
			if ( this.reconnecting ) {
				host.wanted = true;
				this.waiting( true );

				return;
			}

			// The next press starts at the station's own address.
			host.signedSrc = this.places[ 0 ];
			this.place = 0;
		} );

		if ( station?.token ) {
			on( 'play', () => this.ask() );
			listen( document, 'visibilitychange', () => {
				if ( ! document.hidden ) {
					this.ask();
				}
			} );
			this.ask();
		}

		const popout =
			root.querySelector< HTMLButtonElement >( '.imgp__popout' );

		listen( popout, 'click', () => {
			const opened = window.open(
				popout?.dataset.url,
				WINDOW,
				'popup,width=440,height=240'
			);

			opened?.focus();
			this.opened = opened;
		} );

		/*
		 * It goes on here until it sounds there: a browser may well want a
		 * press of its own in the new window, or not open one at all.
		 */
		listen(
			window,
			'message',
			( { source, origin, data }: MessageEvent ) => {
				if (
					source &&
					source === this.opened &&
					origin === window.location.origin &&
					HERE === data
				) {
					media.pause();
				}
			}
		);
	}

	/**
	 * It has stopped by itself. True when it is being seen to.
	 *
	 * One that has never been heard gets a try at each of its addresses and
	 * no more: an address that is wrong is wrong half a minute later too.
	 */
	lost(): boolean {
		if ( this.redial ) {
			return true;
		}

		const most = this.heard ? WAITS.length : this.places.length;

		// Without a network, the player says so and waits for it.
		if ( false === navigator.onLine || this.tries >= most ) {
			this.tries = 0;
			this.waiting( false );

			return false;
		}

		// The same address first, which has probably only hiccuped; then
		// each in turn.
		if ( ! this.heard || this.tries > 0 ) {
			this.place = ( this.place + 1 ) % this.places.length;
		}

		const wait =
			! this.heard && this.places.length > 1 ? 0 : WAITS[ this.tries ];

		this.tries++;
		this.quiet( false );
		this.waiting( true );
		this.redial = window.setTimeout( () => {
			this.redial = 0;
			this.host.reload( this.places[ this.place ], 0, true );
			this.quiet( true );
		}, wait * 1000 );

		return true;
	}

	/** Pressed while it was reconnecting: that is "stop". */
	hold(): boolean {
		if ( ! this.reconnecting ) {
			return false;
		}

		this.quiet( false );
		this.waiting( false );
		this.tries = 0;
		// The browser takes it for paused already, and would not say so.
		this.host.media.dispatchEvent( new Event( 'pause' ) );
		this.host.media.pause();

		return true;
	}

	private get root(): HTMLElement {
		return this.host.root;
	}

	private get reconnecting(): boolean {
		return this.root.classList.contains( 'is-reconnecting' );
	}

	/**
	 * Count the silence, or stop counting it.
	 * @param on
	 */
	private quiet( on: boolean ): void {
		if ( ! on ) {
			window.clearTimeout( this.silent );
			this.silent = 0;
		} else if ( ! this.silent && this.host.wanted ) {
			this.silent = window.setTimeout( () => {
				this.silent = 0;
				this.host.fail();
			}, SILENCE );
		}
	}

	/**
	 * Show that it is reconnecting, or that it no longer is.
	 * @param on
	 */
	private waiting( on: boolean ): void {
		const words = on
			? this.host.runtime.i18n.reconnecting ?? 'Reconnecting…'
			: '';

		if ( ! on ) {
			window.clearTimeout( this.redial );
			this.redial = 0;
		}

		this.root.classList.toggle( 'is-reconnecting', on );

		if ( on ) {
			this.root.classList.add( 'is-playing', 'is-buffering' );
			this.host.pressed( true );
		}

		if ( this.status.textContent !== words ) {
			this.status.textContent = words;
		}

		if ( this.badge ) {
			this.badge.textContent = words || this.live;
		}
	}

	/** Look at what is playing now, and again in a while. */
	private ask(): void {
		window.clearTimeout( this.look );
		this.look = 0;

		void this.said().then( ( { song, next } ) => {
			if ( this.gone ) {
				return;
			}

			this.show( song );

			window.clearTimeout( this.look );
			this.look = window.setTimeout(
				() => {
					// Nobody listening and nobody looking.
					if ( ! document.hidden || ! this.host.media.paused ) {
						this.ask();
					}
				},
				1000 *
					Math.max(
						this.host.media.paused ? EVERY_IDLE : EVERY,
						next ?? 0
					)
			);
		} );
	}

	private async said(): Promise< Said > {
		// A new name now and then, for caches that keep files.
		const read = this.file
			? await get(
					`${ this.file }?${ Math.floor( Date.now() / 10000 ) }`
			  )
			: null;

		// The one seen the last time is old by now; the first time, the
		// server's own clock says.
		if (
			read &&
			read.said.at !== this.at &&
			! ( read.now - read.said.at > EVERY )
		) {
			this.at = read.said.at;

			return { ...read.said, next: 0 };
		}

		const { restUrl } = this.host.runtime;
		const told = await get(
			`${ restUrl }/station${
				restUrl.includes( '?' ) ? '&' : '?'
			}station=${ encodeURIComponent(
				this.host.config.station?.token ?? ''
			) }`
		);

		if ( ! told ) {
			return { song: null, at: 0, next: 300 };
		}

		this.at = told.said.at;
		this.file = told.said.file || this.file;

		return told.said;
	}

	private show( song: Song | null ): void {
		const words = song
			? [ song.artist, song.title ].filter( Boolean ).join( ' – ' )
			: '';

		if ( words === this.song ) {
			return;
		}

		this.song = words;
		this.host.song = song;

		const line = this.root.querySelector( '.imgp__song' );
		const button = this.root.querySelector( '.imgp__play' );

		if ( line ) {
			line.textContent = words;
			line.setAttribute( 'title', words );
		} else if ( button ) {
			// A button alone says it as its tooltip.
			button.setAttribute(
				'title',
				[ this.host.config.title, words ]
					.filter( Boolean )
					.join( ' · ' )
			);
		}

		this.root.dispatchEvent(
			new CustomEvent( SONG_CHANGED, { bubbles: true, detail: song } )
		);
	}

	destroy(): void {
		this.gone = true;
		this.quiet( false );
		this.waiting( false );
		window.clearTimeout( this.look );
		// The next station of a list has a song of its own.
		this.show( null );
		this.status.remove();
	}
}
