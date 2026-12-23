/**
 * What is playing, told outside the player.
 *
 * Its own chunk, loaded by a player's first play. Four places it is told:
 *
 * - The phone: the title, the artist and the cover on its locked screen, with
 *   the buttons of a headset, a watch or a keyboard doing what they say.
 *   Without this a phone shows the page's title and a button.
 * - The page: `imagina:play`, `imagina:pause`, `imagina:progress`,
 *   `imagina:complete` and `imagina:song`, from the player's own element and
 *   up through the document, for a site that wants to do something with them.
 * - Google Analytics or a tag manager, when the site has asked for it.
 * - The site's own statistics, which are another chunk; and so are the
 *   lesson it finishes and the television it can be sent to.
 */

import type { Player } from './player';
import type { Audience } from './stats';
import { SONG_CHANGED } from './utils';

type Tell = ( command: 'event', name: string, about: object ) => void;

type Action = MediaSessionAction;

/** Hundredths of the file that are told as they go by. */
const MARKS = [ 25, 50, 75 ];

const ACTIONS: Action[] = [
	'play',
	'pause',
	'seekbackward',
	'seekforward',
	'seekto',
	'previoustrack',
	'nexttrack',
];

/** Whose the locked screen is: the last one that started. */
let shown: Playing | null = null;

export class Playing {
	private readonly host: Player;

	/** The next mark, or none once this viewing is over. */
	private mark = 0;

	private begun = false;

	/** Told to be playing, and not yet to have stopped. */
	private sounding = false;

	/** Counting plays, when the site does. */
	private audience: Audience | null = null;

	private gone = false;

	constructor( host: Player ) {
		const { media, root } = host;
		const on = ( type: string, run: () => void ): void =>
			host.listen( media, type, run );

		this.host = host;

		on( 'play', () => this.started() );
		host.listen( media, 'pause', ( event: Event ) => {
			// The browser says it at the end too, and when a station drops;
			// nobody has paused it.
			if (
				this.sounding &&
				! this.reconnecting &&
				! ( media.ended && event.isTrusted )
			) {
				this.sounding = false;
				this.tell( 'pause' );
			}
		} );
		on( 'timeupdate', () => this.passed() );
		on( 'ended', () => {
			if ( this.begun && ! host.live ) {
				this.tell( 'complete', 100 );
				this.begun = false;
				this.sounding = false;
			}
		} );

		for ( const type of [ 'seeked', 'ratechange', 'durationchange' ] ) {
			on( type, () => this.position() );
		}

		host.listen( root, SONG_CHANGED, () => {
			if ( shown === this ) {
				this.show();
			}
		} );
		host.listen( root, 'imagina:lead', () =>
			this.report( 'generate_lead', {} )
		);

		// Loaded by the first play, which has already happened.
		if ( ! media.paused ) {
			this.started();
		}

		if ( host.config.lesson ) {
			import( /* webpackChunkName: "imagina-lesson" */ './lesson' )
				.then( ( { Lesson } ) => this.gone || new Lesson( host ) )
				// The course plugin's own button is still there.
				.catch( () => undefined );
		}

		const { element } = host;

		if (
			element &&
			host.config.cast &&
			( element.remote || 'webkitShowPlaybackTargetPicker' in element )
		) {
			import( /* webpackChunkName: "imagina-cast" */ './cast' )
				.then( ( { Cast } ) => this.gone || new Cast( host, element ) )
				.catch( () => undefined );
		}

		// Not at all on a site that does not count.
		if ( host.config.stats ) {
			import( /* webpackChunkName: "imagina-stats" */ './stats' )
				.then( ( { Audience: Counter } ) => {
					this.audience = this.gone ? null : new Counter( host );
				} )
				.catch( () => undefined );
		}
	}

	private get reconnecting(): boolean {
		return this.host.root.classList.contains( 'is-reconnecting' );
	}

	/** Another track in the same player. */
	switchTrack(): void {
		this.audience?.switchTrack();
		this.begun = false;
		this.sounding = false;
	}

	private started(): void {
		if ( ! this.begun ) {
			this.begun = true;
			this.mark = 0;
			this.report( 'start', this.about( 0 ) );
		}

		// A station dialled again starts again, as far as the browser knows.
		if ( ! this.sounding ) {
			this.sounding = true;
			this.tell( 'play' );
		}

		shown = this;
		this.show();
		this.position();
	}

	private passed(): void {
		const length = this.host.duration();
		const percent = MARKS[ this.mark ];

		if (
			this.begun &&
			! this.host.live &&
			length > 0 &&
			percent &&
			this.host.media.currentTime / length >= percent / 100
		) {
			this.mark++;
			this.tell( 'progress', percent );
		}
	}

	/**
	 * What is said about it, wherever it is said.
	 * @param percent
	 */
	private about( percent: number ): Record< string, string | number > {
		const { config, media, live } = this.host;

		return {
			player: config.layerKey ?? '',
			medium: config.video ? 'video' : 'audio',
			title: config.title ?? '',
			artist: config.artist ?? '',
			// At the end the player may have gone back to the start already.
			seconds: Math.round(
				100 === percent ? this.host.duration() : media.currentTime
			),
			duration: live ? 0 : Math.round( this.host.duration() ),
			percent,
		};
	}

	/**
	 * To the page, and on to its analytics when it is one of the three that
	 * are counted there.
	 * @param name
	 * @param percent
	 */
	private tell( name: string, percent = 0 ): void {
		const { root, live } = this.host;
		const detail = this.about( percent );
		const length = this.host.duration();

		if ( ! percent && length > 0 && ! live ) {
			detail.percent = Math.floor(
				( this.host.media.currentTime / length ) * 100
			);
		}

		root.dispatchEvent(
			new CustomEvent( `imagina:${ name }`, { bubbles: true, detail } )
		);

		if ( percent ) {
			this.report( name, detail );
		}
	}

	/**
	 * To Google Analytics, under the names it gives a video's events; to a
	 * tag manager's list when that is what the page has. A YouTube video is
	 * left out: Google counts those by itself.
	 * @param name
	 * @param detail
	 */
	private report(
		name: string,
		detail: Partial< Record< string, string | number > >
	): void {
		const { config, runtime } = this.host;

		if ( ! runtime.analytics || 'youtube' === config.video?.provider ) {
			return;
		}

		const page = window as unknown as {
			gtag?: Tell;
			dataLayer?: object[];
		};
		const medium = config.video ? 'video' : 'audio';
		const about: Record< string, string | number > = {
			[ `${ medium }_title` ]: config.title ?? '',
		};
		let event = name;

		if ( undefined !== detail.percent ) {
			event = `${ medium }_${ name }`;
			about[ `${ medium }_percent` ] = detail.percent;
			about[ `${ medium }_current_time` ] = detail.seconds ?? 0;
			about[ `${ medium }_duration` ] = detail.duration ?? 0;
			about[ `${ medium }_provider` ] =
				config.video?.provider ?? 'imagina-player';
		}

		if ( page.gtag ) {
			page.gtag( 'event', event, about );
		} else {
			( page.dataLayer ??= [] ).push( { event, ...about } );
		}
	}

	/** The locked screen's words and its buttons. */
	private show(): void {
		const session = navigator.mediaSession;
		const { host } = this;
		const { config, media, song } = host;

		// A provider's frame has its own.
		if ( ! session || ! host.element ) {
			return;
		}

		session.metadata = new MediaMetadata( {
			title: song?.title || config.title || document.title,
			// A station's own name goes with the song.
			artist: song
				? [ song.artist, config.title ].filter( Boolean ).join( ' · ' )
				: config.artist ?? '',
			artwork: config.art ? [ { src: config.art } ] : [],
		} );

		const step = config.skipSeconds || 10;
		const { skipTrack } = host;
		const does: Partial<
			Record< Action, ( details: MediaSessionActionDetails ) => void >
		> = {
			// Reconnecting, it is paused for the browser and playing for
			// whoever listens.
			play: () => media.paused && ! this.reconnecting && host.toggle(),
			pause: () =>
				( ! media.paused || this.reconnecting ) && host.toggle(),
		};

		if ( skipTrack ) {
			does.previoustrack = () => skipTrack( -1 );
			does.nexttrack = () => skipTrack( 1 );
		}

		if ( ! host.live ) {
			does.seekto = ( { seekTime } ) => host.seekTo( seekTime ?? 0 );

			// A phone has room for one pair of buttons, and in a list the
			// next track is the one that is looked for.
			if ( ! skipTrack ) {
				does.seekbackward = ( { seekOffset } ) =>
					host.seekTo( media.currentTime - ( seekOffset ?? step ) );
				does.seekforward = ( { seekOffset } ) =>
					host.seekTo( media.currentTime + ( seekOffset ?? step ) );
			}
		}

		this.hand( does );
	}

	/**
	 * Take the buttons, or give them back. One the browser has not heard of
	 * is refused with an error.
	 * @param does
	 */
	private hand(
		does: Partial<
			Record< Action, ( details: MediaSessionActionDetails ) => void >
		>
	): void {
		for ( const action of ACTIONS ) {
			try {
				navigator.mediaSession.setActionHandler(
					action,
					does[ action ] ?? null
				);
			} catch {
				// Not on this one.
			}
		}
	}

	/** How far along, which the phone counts on from by itself. */
	private position(): void {
		const { host } = this;
		const { media } = host;
		const session = navigator.mediaSession;

		if ( shown !== this || ! host.element || ! session?.setPositionState ) {
			return;
		}

		const duration = host.live ? 0 : host.duration();

		try {
			session.setPositionState(
				duration > 0
					? {
							duration,
							position: Math.min( media.currentTime, duration ),
							playbackRate: media.playbackRate || 1,
					  }
					: undefined
			);
		} catch {
			// A length and a place that disagree for a moment.
		}
	}

	destroy(): void {
		this.gone = true;
		this.audience?.destroy();

		if ( shown === this && navigator.mediaSession ) {
			shown = null;
			navigator.mediaSession.metadata = null;
			this.hand( {} );
		}
	}
}
