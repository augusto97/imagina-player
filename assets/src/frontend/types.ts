export interface PlayerConfig {
	id: string;
	skin: string;
	/** Waveform mirrored around the centre line. */
	centered: boolean;
	bars: number;
	gap: number;
	reflection: number;
	resolution: number;
	startTime: number;
	skipSeconds: number;
	remember: boolean;
	/** What happens when the track finishes: reset, loop or stop. */
	onEnd: string;
	sticky: boolean;
	duration: number;
	/** What plays, for a locked phone's screen and for whoever listens in. */
	title?: string;
	artist?: string;
	art?: string;
	/** Present only for a broadcast its author says is one. */
	station?: StationConfig;
	peaksKey: string;
	/** A name for this player that is stable across page loads. */
	layerKey?: string;
	peaksToken: string;
	canCompute: boolean;
	/** Attachment ID when the file is served through a signed, expiring link. */
	protectedId: number;
	/** What finishes the lesson this is in, when it is in one. */
	lesson?: string;
	/** May be sent to a television. */
	cast?: boolean;
	/** Those of another item, once a list has put one in. */
	chapters?: Array< { start: number; title: string } >;
	/** Present only for video. Its absence is what keeps the video chunk unloaded. */
	video?: VideoConfig;
	/** Present only when the site counts plays. */
	stats?: StatsConfig;
	/** Present only when a player carries one, for the same reason. */
	layers?: Array< {
		type: 'cta' | 'bar' | 'email';
		/** Percentage of the track at which it appears. */
		at: number;
		skip: boolean;
		list: string;
	} >;
}

/** A radio station: what is known of it besides its address. */
export interface StationConfig {
	/** Leave to ask the site what it is playing; absent when not shown. */
	token?: string;
	/** Where that is written down, once somebody has asked. */
	file?: string;
	/** The same broadcast somewhere else. */
	backup?: string;
}

/** What a station says it is playing. */
export interface Song {
	artist: string;
	title: string;
}

/** What a player reports its plays as, signed by the page. */
export interface StatsConfig {
	key: string;
	post: number;
	/** Signs the rest, which comes back with every report. */
	token: string;
	title: string;
	/** What the site knows of the file's length, 0 when nothing. */
	length: number;
}

/**
 * What the player core needs from whatever is playing.
 *
 * `HTMLMediaElement` satisfies this by simply being itself, which is the point:
 * for a file on this site nothing is adapted and nothing costs anything. A
 * video on YouTube or Vimeo cannot be an element — it is a frame this page is
 * not allowed to reach into — so it is driven through the provider's own API
 * and presented here as the same handful of members.
 *
 * Deliberately the members the core actually uses and no more. Widening this
 * means writing more of somebody else's player, and every one of them behaves
 * slightly differently.
 */
export interface PlayerMedia extends EventTarget {
	currentTime: number;
	readonly duration: number;
	readonly paused: boolean;
	readonly ended: boolean;
	volume: number;
	muted: boolean;
	playbackRate: number;
	/** What a newly loaded file starts at; an element's own, absent on a stand-in. */
	defaultPlaybackRate?: number;
	/** Round again at the end; a provider's frame has its own way. */
	loop?: boolean;
	src: string;
	readonly currentSrc: string;
	play: () => Promise< void >;
	pause: () => void;
	/** Only ever used to take the native controls off; a stand-in ignores it. */
	removeAttribute: ( name: string ) => void;
	setAttribute: ( name: string, value: string ) => void;
	/**
	 * Subtitles a provider draws inside its own frame, when it offers any.
	 *
	 * A provider will not hand the text over, so these cannot be drawn with
	 * this player's size and backing — but they can be turned on and off and
	 * a language chosen, which with the provider's own interface hidden is
	 * the only way a viewer has to reach them at all.
	 */
	captionTracks?: () => Promise< ProviderCaptionTrack[] >;
	/** The language showing, as its code, or an empty string for none. */
	captionTrack?: string;
	setCaptionTrack?: ( code: string ) => void;
}

/** One subtitle language a provider can draw. */
export interface ProviderCaptionTrack {
	/** The language code the provider knows it by. */
	code: string;
	label: string;
}

/** What a provider stand-in can do beyond the transport, if anything. */
export interface MediaCapabilities {
	/** Text tracks belong to us, rather than to somebody else's player. */
	captions: boolean;
	pictureInPicture: boolean;
	/** Full screen goes to the element itself rather than to the stage around it. */
	elementFullscreen: boolean;
}

export interface VideoConfig {
	/** As `w:h`, already validated server-side. */
	ratio: string;
	poster: string;
	/** Milliseconds of stillness before the controls fade out during playback. */
	hideAfter: number;
	/**
	 * Chapter starts, so markers can be drawn without re-parsing the VTT the
	 * browser was already given.
	 */
	chapters: Array< { start: number; title: string } >;
	/** The source is an HLS manifest, so adaptive streaming may be needed. */
	hls: boolean;
	/** A WebVTT storyboard, for the still that follows the pointer on the bar. */
	storyboard?: string;
	/** Stop when the tab is hidden or the picture leaves the screen. */
	focus?: boolean;
	/** Turn subtitles on from the first frame. */
	captionsOn?: boolean;
	/** `youtube`, `vimeo`, or absent when the file is served from here. */
	provider?: string;
	/** The provider's identifier for the video. */
	providerId?: string;
	/** Vimeo's unlisted hash, which the embed will not load without. */
	providerHash?: string;
	/** The frame address, built by the server so the privacy setting applies. */
	embedUrl?: string;
	/** The video's own page there, offered when its frame does not play. */
	watchUrl?: string;
	/* A provider has no element to carry these as attributes, so it is told. */
	autoplay?: boolean;
	muted?: boolean;
	loop?: boolean;
	/**
	 * Hide the provider's own interface, so the video looks like any other.
	 *
	 * Their control bar is already off — this player draws its own — but the
	 * title bar, the channel avatar, the "Watch on YouTube" button and the grid
	 * of suggested videos at the end answer to no embed parameter.
	 */
	providerBare?: boolean;
	/**
	 * The same video in other files, a quality each, the main one first.
	 * Absent unless there are two to choose between.
	 */
	qualities?: SourceChoice[];
	/**
	 * Other soundtracks, played in step with the picture; the video's own
	 * sound first, with no address. Absent unless there are two.
	 */
	dubs?: SourceChoice[];
}

/** Soundtracks to choose between: a stream's own, or files beside it. */
export interface AudioChoices {
	labels: () => string[];
	current: () => number;
	pick: ( index: number ) => void;
}

export interface SourceChoice {
	src: string;
	label: string;
	/** The library file a signed address is refreshed from; 0 when none. */
	protectedId: number;
	srclang?: string;
}

/** One item of a playlist, as the server hands it over. */
export interface TrackChange {
	src: string;
	title: string;
	artist?: string;
	thumbnail?: string;
	duration?: number;
	peaksKey?: string;
	/** Base64 peaks, when the server already had them measured. */
	peaks?: string;
	/** The grant to store them, when it had not and a visitor may. */
	peaksToken?: string;
	protectedId?: number;
	/** A video's still, shown until it starts. */
	poster?: string;
	/** What it says, and its parts, when the list gives it any. */
	tracks?: Array< {
		src: string;
		srclang: string;
		label: string;
		kind: string;
		default: boolean;
	} >;
	chapters?: Array< { start: number; title: string } >;
	/** What this track's remembered state is keyed on; stable across loads. */
	layerKey?: string;
	/** How this track's plays are reported, when the site counts them. */
	stats?: StatsConfig;
	/** One of a list of radio stations. */
	station?: StationConfig;
	/** Set for a video a provider serves, which is switched by name. */
	provider?: string;
	providerId?: string;
	providerHash?: string;
}

export interface RuntimeData {
	restUrl: string;
	lazyInit: boolean;
	/** Largest file the browser may download and decode to build a waveform. */
	maxComputeBytes: number;
	/** Where the built files live, so lazily-loaded chunks can be found. */
	assetUrl?: string;
	/**
	 * A REST nonce, present only for a logged-in visitor. Without it a request
	 * from a logged-in browser is treated as anonymous, so a protected stream
	 * bound to that user could never be refreshed after it expired.
	 */
	nonce?: string;
	/** Present when plays are told to the page's own analytics. */
	analytics?: boolean;
	i18n: Record< string, string >;
}

declare global {
	interface Window {
		imaginaPlayer?: RuntimeData;
	}

	/** Webpack's chunk base URL, writable at runtime. Its name, not ours. */
	// eslint-disable-next-line no-var, camelcase, @typescript-eslint/naming-convention
	var __webpack_public_path__: string;
}
