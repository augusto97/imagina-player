/**
 * Playing it on the television, or on a speaker in the room.
 *
 * Its own chunk, loaded by a player's first play: looking for devices is work
 * for the phone's radio, and a page that is only read should not ask for it.
 *
 * Two ways to the same thing. Safari has AirPlay, with a picker of its own;
 * the others have the Remote Playback API, which reaches a Chromecast. The
 * device fetches the file by itself, without the visitor's cookies, which is
 * one reason a protected file is never sent to one.
 */

import type { Player } from './player';

type AppleMedia = HTMLMediaElement & {
	webkitShowPlaybackTargetPicker?: () => void;
	webkitCurrentPlaybackTargetIsWireless?: boolean;
};

export class Cast {
	private readonly host: Player;

	private readonly media: AppleMedia;

	/** On a video's bar; an audio has it in its menu. */
	private readonly button: HTMLButtonElement | null;

	private watching = false;

	/** What was last heard of the room. */
	private found = false;

	constructor( host: Player, media: AppleMedia ) {
		this.host = host;
		this.media = media;
		this.button = host.root.querySelector( '.imgp__vbtn--cast' );

		host.listen( this.button, 'click', () => this.pick() );
		// Another track, which may be one that is not sent anywhere.
		host.listen( media, 'loadstart', () => this.guard() );
		host.onDestroy( () => {
			void media.remote
				?.cancelWatchAvailability()
				.catch( () => undefined );
		} );

		if ( media.webkitShowPlaybackTargetPicker ) {
			host.listen(
				media,
				'webkitplaybacktargetavailabilitychanged',
				( event: Event & { availability?: string } ) =>
					this.near( 'available' === event.availability )
			);
			host.listen(
				media,
				'webkitcurrentplaybacktargetiswirelesschanged',
				() =>
					this.away( !! media.webkitCurrentPlaybackTargetIsWireless )
			);
		} else {
			host.listen( media.remote, 'connect', () => this.away( true ) );
			host.listen( media.remote, 'disconnect', () => this.away( false ) );
		}

		this.guard();
	}

	/**
	 * Whether what is loaded may be sent: not a protected file, and not a
	 * stream this page is putting together itself, which has no address to
	 * give to anybody.
	 */
	private get shut(): boolean {
		return (
			!! this.host.config.protectedId ||
			this.media.currentSrc.startsWith( 'blob:' )
		);
	}

	/** Turned off, one that was on the television comes back. */
	private guard(): void {
		const { media, shut } = this;

		media.disableRemotePlayback = shut;

		this.show();

		if ( shut ) {
			this.watching = false;
		} else if ( ! this.watching ) {
			this.watching = true;

			if ( ! media.webkitShowPlaybackTargetPicker ) {
				media.remote
					.watchAvailability( ( found ) => this.near( found ) )
					// One that cannot keep looking looks when it is asked to.
					.catch( ( error: Error ) =>
						this.near( 'NotSupportedError' === error.name )
					);
			}
		}
	}

	/**
	 * There is something to send it to, or there no longer is.
	 * @param found
	 */
	private near( found: boolean ): void {
		this.found = found;
		this.show();
	}

	private show(): void {
		const open = this.found && ! this.shut;

		if ( this.button ) {
			this.button.hidden = ! open;
		}

		this.host.cast = open ? () => this.pick() : null;
	}

	private pick(): void {
		if ( this.media.webkitShowPlaybackTargetPicker ) {
			this.media.webkitShowPlaybackTargetPicker();

			return;
		}

		this.media.remote.prompt().catch( ( error: Error ) => {
			// Closing the list is an answer; there being nothing in it is not.
			if (
				[ 'NotFoundError', 'NotSupportedError' ].includes( error.name )
			) {
				this.near( false );
			}
		} );
	}

	/**
	 * It plays there and not here.
	 * @param there
	 */
	private away( there: boolean ): void {
		this.host.root.classList.toggle( 'is-casting', there );
		this.button?.classList.toggle( 'is-active', there );
		this.button?.setAttribute( 'aria-pressed', String( there ) );
	}
}
