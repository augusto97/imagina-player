<?php
/**
 * Turns player attributes into markup.
 *
 * The player is rendered on the server as a real `<audio controls>` element
 * wrapped in the visual shell. JavaScript then takes the controls off and
 * enhances the shell, so a page whose script fails to load still plays audio
 * with native controls instead of showing a dead widget.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Render;

use ImaginaPlayer\Assets;
use ImaginaPlayer\Media\Captions;
use ImaginaPlayer\Media\DynamicSource;
use ImaginaPlayer\Integrations\Lessons;
use ImaginaPlayer\Media\Track;
use ImaginaPlayer\Rest\CaptionController;
use ImaginaPlayer\Peaks\PeaksRepository;
use ImaginaPlayer\Peaks\PeaksToken;
use ImaginaPlayer\Player\Access;
use ImaginaPlayer\Player\Attributes;
use ImaginaPlayer\Player\Layers;
use ImaginaPlayer\Protection\Vault;
use ImaginaPlayer\Player\Config;
use ImaginaPlayer\Player\Skins;
use ImaginaPlayer\Player\Video;
use ImaginaPlayer\Protection\ProtectedMedia;
use ImaginaPlayer\Protection\Sample;
use ImaginaPlayer\Radio\Popup;
use ImaginaPlayer\Radio\Station;
use ImaginaPlayer\Settings;
use ImaginaPlayer\Share\Clip;
use ImaginaPlayer\Share\Sighting;
use ImaginaPlayer\Stats\Stats;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PlayerRenderer {

	private static int $instance_count = 0;

	private PeaksRepository $peaks;

	public function __construct( ?PeaksRepository $peaks = null ) {
		$this->peaks = $peaks ?? new PeaksRepository();
	}

	/**
	 * @param array<string, mixed> $raw_atts Unsanitised attributes.
	 * @param int|null             $post_id  The post the player is shown on,
	 *                                       for a block that takes its file
	 *                                       from that post's custom field.
	 *                                       Null means the post being
	 *                                       rendered right now.
	 */
	public function render( array $raw_atts, ?int $post_id = null ): string {
		$mark = Sighting::mark( $raw_atts );

		if ( null !== $mark ) {
			return $mark;
		}

		$atts    = self::resolve( $raw_atts, $post_id );
		$allowed = Access::allows( $atts, $post_id );

		$this->anchor = Clip::name( (string) ( $raw_atts['anchor'] ?? '' ) );

		// From here to the end, the address of a protected file is a link
		// that plays — for a visitor this player opens for.
		ProtectedMedia::draw( $allowed, $allowed ? ProtectedMedia::claims( $atts, $post_id ?? (int) get_the_ID() ) : array() );

		try {
			$html = $this->draw( $atts, $allowed );
		} finally {
			ProtectedMedia::finish();
		}

		// Whoever can edit the page sees the player whatever its rule says,
		// so a rule that locks out everybody else has to be said.
		if ( $allowed && Access::UNKNOWN === $atts['accessRule'] && '' !== $html ) {
			$html .= $this->unknown_rule( (string) ( $raw_atts['accessRule'] ?? '' ) );
		}

		return $html;
	}

	/** To the author: the rule they wrote is not one, and nobody else gets in. */
	private function unknown_rule( string $rule ): string {
		return sprintf(
			'<div class="imgp imgp--empty"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: 1: what was typed as the rule, 2: the rules there are, separated by commas. */
					__( 'Imagina Player: “%1$s” is not a rule for who can play it, so this player is locked for everyone who cannot edit this page. The rules are: %2$s.', 'imagina-player' ),
					$rule,
					implode( ', ', array_keys( Access::rules() ) )
				)
			)
		);
	}

	/**
	 * @param array<string, mixed> $atts    Sanitised attributes, with their file.
	 * @param bool                 $allowed Whether this visitor may play it.
	 */
	private function draw( array $atts, bool $allowed ): string {
		$config = Config::resolve( $atts );
		$track  = Track::from_attributes( $atts );

		if ( ! $track->is_playable() ) {
			return $this->render_placeholder( DynamicSource::key( $atts ) );
		}

		Assets::enqueue_frontend();

		/*
		 * Who may play it. A player that will not play for this visitor is
		 * drawn without its file — no address, no subtitles, no download —
		 * and with the offer where the picture would be; or with a piece of
		 * it and the offer beside it, when there is one to give.
		 */
		if ( ! $allowed ) {
			return $this->render_sample( $track, $atts, $config ) ?? $this->render_locked( $track, $atts, $config );
		}

		// Opened for this visitor in particular: not a page to hand to the
		// next one from a cache.
		if ( Access::ANYONE !== (string) $atts['accessRule'] ) {
			Access::do_not_cache();
		}

		++self::$instance_count;
		$id = 'imgp-' . self::$instance_count . '-' . wp_rand( 1000, 9999 );

		/*
		 * A skin belongs to a medium. The saved one is used when it is one of
		 * this medium's own and replaced by that medium's default when it is
		 * not — an author who swaps an audio file for a video is otherwise left
		 * with "card with cover" on a picture that has no cover.
		 */
		$skin = Skins::resolve( (string) $config['skin'], $track->is_video() );

		/*
		 * A button and nothing else: there is no bar to float along the
		 * page, no cover to show, and no position to come back to — a radio
		 * station is wherever the broadcast is now, and a button cannot offer
		 * "carry on from 12:40" anyway.
		 */
		if ( 'button' === $skin ) {
			$config['sticky']            = false;
			$config['remember_position'] = false;
			$config['show_thumbnail']    = false;

			// Nothing on the page needs the length, and a station asked for
			// it is a connection opened — and a listener counted — for every
			// visitor who never presses play.
			$config['preload'] = 'none';
		}

		// A station's likewise, whatever is drawn; and there is no going
		// back to a moment of it.
		if ( $track->is_station() ) {
			$config['preload']           = 'none';
			$config['remember_position'] = false;
			$config['show_skip']         = false;
			$config['show_speed']        = false;
			$config['show_download']     = false;
			$config['show_more']         = false;
			$atts['startTime']           = 0.0;
			$atts['loop']                = false;
		}

		// Given the resolved skin, so that whether a waveform is measured and
		// whether one is drawn are decided from the same answer.
		$peaks_payload = $this->peaks_payload( $track, $config, $skin );

		/*
		 * Whether this player draws a waveform at all. A video never does, nor
		 * does a skin without a scrubber — and a player that does not draw one
		 * must not be told where to ask for one, because it asks: every video
		 * page view carried a request for a waveform that could not exist and
		 * a 404 in the console for it.
		 */
		$draws_waveform = ! $track->is_video() && Skins::uses_waveform( $skin )
			// Nor may a broadcast: it has no shape, and looking for one opens a
			// connection to the station.
			&& ( '' !== $peaks_payload['peaks'] || ! $track->is_stream() );

		// The length found when the waveform was measured, for a file that
		// lives elsewhere and says nothing about itself here.
		if ( $track->duration <= 0 ) {
			$track->duration = (float) $peaks_payload['duration'];
		}

		if ( $track->duration <= 0 ) {
			$track->duration = $this->list_duration;
		}

		if ( ! $this->in_list && ! $this->sampled ) {
			VideoData::note( $track, $atts, $track->duration, $this->anchor );
		}

		// Resolved once: the site's video settings with this block's own
		// answers over them. Every reader below takes it rather than going back
		// to the options table, or two of them could disagree.
		$video_config = Video::resolve( $atts );

		/*
		 * The viewer's own name over the picture, when the site asks for it
		 * and somebody is signed in. Picture-in-picture goes with it: the
		 * floating window shows the bare video, which is exactly what the
		 * mark is there to prevent being recorded.
		 */
		$viewer = $track->is_video() ? self::viewer_mark_text( $video_config ) : '';

		if ( '' !== $viewer ) {
			$video_config['show_pip']         = false;
			$video_config['show_cast']        = false;
			$video_config['viewer_mark_text'] = $viewer;
			Access::do_not_cache();
		}

		/*
		 * For a video, the video settings are the authority on which controls
		 * appear. The preset's own `show_*` flags describe an audio player —
		 * they are what the Controls panel has always edited — and letting both
		 * lists apply is exactly what made a video block show a mixture of the
		 * two with neither of them complete.
		 */
		if ( $track->is_video() ) {
			foreach ( array( 'show_skip', 'show_time', 'show_volume', 'show_title', 'show_speed' ) as $key ) {
				$config[ $key ] = (bool) $video_config[ $key ];
			}
		}

		$classes = array(
			'imgp',
			'imgp--skin-' . $skin,
			'button' === $skin ? 'imgp--button-' . $atts['buttonSize'] . ' imgp--button-' . $atts['buttonAlign'] . ' imgp--button-' . $atts['buttonShape'] . ' imgp--button-' . $atts['buttonStyle'] : '',
			'button' === $skin && '' !== $atts['buttonLabel'] ? 'imgp--button-labelled' : '',
			// Audio only: a video's picture is its poster, and the cover was
			// never printed for one, so the class promised a thumbnail that
			// was not there.
			! $track->is_video() && $track->thumbnail && $config['show_thumbnail'] ? 'imgp--has-thumb' : '',
			$config['sticky'] ? 'imgp--sticky' : '',
			$config['sticky'] ? 'imgp--stick-' . $config['sticky_position'] : '',
			$track->is_video() ? 'imgp--video' : 'imgp--audio',
			// Chapters cut the scrub bar into segments; the class is what
			// restyles it, before the script has measured anything.
			$track->is_video() && array() !== (array) ( $atts['chapters'] ?? array() ) ? 'imgp--chaptered' : '',
			$track->is_video() ? 'imgp--cc-' . sanitize_html_class( (string) $video_config['caption_size'] ) : '',
			$track->is_video() ? 'imgp--ccbg-' . sanitize_html_class( (string) $video_config['caption_bg'] ) : '',
			/*
			 * Printed by the server rather than added by the script, so the
			 * crop is in place before the frame is: a frame that appears at
			 * full height and is cropped a moment later shows the provider's
			 * title bar for exactly that moment, which is the thing being
			 * hidden.
			 */
			$track->is_provider() && ! empty( $video_config['provider_bare'] ) ? 'imgp--bare-provider' : '',
			$track->is_station() ? 'imgp--station is-live' : '',
			$this->sampled ? 'imgp--sample' : '',
			(int) $config['border_radius'] > 0 || self::needs_box( $config, $skin, $track ) ? 'imgp--rounded-box' : '',
			$config['rounded_bars'] ? 'imgp--rounded' : '',
			$atts['className'],
		);

		$client_config = array(
			'id'          => $id,
			'skin'        => $skin,
			'centered'    => Skins::is_centered( $skin ),
			'bars'        => (int) $config['wave_bars'],
			'gap'         => (int) $config['wave_gap'],
			'reflection'  => (float) $config['wave_reflection'],
			'resolution'  => PeaksRepository::resolution(),
			'startTime'   => (float) $atts['startTime'],
			'skipSeconds' => (int) $config['skip_seconds'],
			'remember'    => (bool) $config['remember_position'],
			'onEnd'       => (string) $config['on_end'],
			'sticky'      => (bool) $config['sticky'],
			'duration'    => $track->duration,
			'peaksKey'    => $draws_waveform ? $track->peaks_key() : '',
			/*
			 * A name for this player that survives a page load, so a call to
			 * action somebody has dismissed stays dismissed. The DOM id was
			 * being used for that and it is minted fresh on every render, so
			 * nothing was ever recognised — the promise not to show the same
			 * gate twice was never kept once, and the browser's storage filled
			 * with keys that could not match anything again.
			 */
			'layerKey'    => '' === $track->stable_key() ? '' : substr( md5( $track->stable_key() ), 0, 12 ),
			'peaksToken'  => $peaks_payload['token'],
			'canCompute'  => $peaks_payload['can_compute'],
			// Non-zero when the file is served through a signed link, which can
			// expire while a cached page is still being served.
			'protectedId' => Vault::is_protected( $track->attachment_id ) ? $track->attachment_id : 0,
		);

		// Only present when there is something to run, because its absence is
		// what keeps the layer chunk from being downloaded at all.
		if ( array() !== (array) $atts['layers'] ) {
			/*
			 * Rebuilt key by key rather than passed through, so a field that is
			 * only for the server never reaches the page. The cost of that is
			 * this list has to be kept in step with what the script reads: an
			 * end time added to the schema and sanitised and rendered still did
			 * nothing, because it stopped here.
			 */
			$client_config['layers'] = array_map(
				static fn( array $layer ): array => array(
					'type'  => (string) $layer['type'],
					'at'    => (int) $layer['at'],
					'until' => (int) ( $layer['until'] ?? 0 ),
					// As closable as the button says: see `part_layer()`.
					'skip'  => (bool) $layer['skip'] || ( 'cta' === $layer['type'] && (int) $layer['at'] < 100 ),
					'list'  => (string) ( $layer['list'] ?? '' ),
				),
				(array) $atts['layers']
			);
		}

		// Namespaced rather than flattened: the video module reads `video` and
		// nothing else, so growing it later cannot collide with an audio key.
		if ( $track->is_video() ) {
			$video = $video_config;

			$client_config['video'] = array(
				'ratio'     => $track->aspect_ratio,
				'poster'    => $track->poster,
				'hideAfter' => max( 0, (int) $video['hide_after'] ),
				// The browser cannot tell from the element that this is adaptive
				// streaming, and loading 400 KB of hls.js to find out would be
				// the whole cost of the feature paid on every video.
				'hls'       => $track->is_hls(),
				// Stop when the tab is hidden or the picture scrolls away.
				'focus'     => (bool) $video_config['focus_mode'],
				// Subtitles on from the first frame.
				'captionsOn' => (bool) $video_config['captions_on'],
				// Its absence is what keeps the storyboard chunk unloaded.
				'storyboard' => (string) $atts['storyboard'],
				// Chapter starts, so the module can draw markers on the scrub bar
				// without parsing the VTT it just handed the browser.
				'chapters'  => array_map(
					static fn( array $chapter ): array => array(
						'start' => round( (float) $chapter['start'], 3 ),
						'title' => (string) $chapter['title'],
					),
					(array) $atts['chapters']
				),
			) + $this->choices( $track, $atts );

			/*
			 * Its presence is what makes the browser load the provider chunk at
			 * all, so it is added only when there is a provider — and the frame
			 * address is built here rather than in the browser, so the privacy
			 * setting is applied in one place.
			 */
			if ( $track->is_provider() && null !== $track->provider ) {
				$client_config['video']['provider']     = $track->provider->name;
				$client_config['video']['providerId']   = $track->provider->id;
				$client_config['video']['providerHash'] = $track->provider->hash;
				$client_config['video']['watchUrl']     = $track->src;
				$client_config['video']['embedUrl']     = $track->provider->embed_url(
					(bool) ( $video_config['provider_privacy'] ?? true )
				);

				/*
				 * A provider video has no element, so `autoplay`, `muted` and
				 * `loop` — which the renderer prints as attributes on an
				 * `<audio>` or `<video>` — reached nothing at all. They were
				 * switches in the block that did nothing on a YouTube video,
				 * with no sign of it anywhere. The provider takes them as
				 * parameters instead.
				 */
				$client_config['video']['autoplay'] = (bool) $atts['autoplay'];
				$client_config['video']['muted']    = (bool) $atts['muted'];
				$client_config['video']['loop']     = (bool) $atts['loop'];

				/*
				 * Whether to hide the provider's own interface. Only ever sent
				 * for a provider video, because on a file served from here
				 * there is no other interface to hide.
				 */
				$client_config['video']['providerBare'] = ! empty( $video_config['provider_bare'] );
			}
		}

		/*
		 * What plays, for the screen of a locked phone, which the page's own
		 * markup may not name at all: a button has no title to read.
		 */
		$client_config += array_filter(
			array(
				'title'  => $track->title,
				'artist' => $track->artist,
				'art'    => '' !== $track->thumbnail ? $track->thumbnail : $track->poster,
			)
		);

		if ( $track->is_station() ) {
			$client_config['station'] = self::station( $track, $atts );
		}

		/*
		 * A television fetches the file by itself, and from then on the link
		 * is out of this page's hands: a protected one is not sent to any.
		 */
		if ( ! $track->is_provider() && 0 === $client_config['protectedId'] && ( ! $track->is_video() || ! empty( $video_config['show_cast'] ) ) ) {
			$client_config['cast'] = true;
		}

		if ( ! empty( $atts['completeLesson'] ) && ! $track->is_station() ) {
			$client_config += array_filter( array( 'lesson' => Lessons::claim( Stats::current_post() ) ) );
		}

		/*
		 * Counting plays: the player's name, the page it is on, and a token
		 * for both, so the report can be told from an invented one. Absent
		 * when counting is off, which keeps the counting chunk unloaded.
		 */
		$stats = '' === $client_config['layerKey'] ? null : Stats::client( (string) $client_config['layerKey'], Stats::current_post(), $this->sampled ? Sample::name( $track->title ) : $track->title, (float) $client_config['duration'] );

		if ( null !== $stats ) {
			$client_config['stats'] = $stats;
		}

		/**
		 * Filter the JSON config handed to the front-end for one player.
		 *
		 * @param array<string, mixed> $client_config Client config.
		 * @param array<string, mixed> $atts          Sanitised attributes.
		 * @param Track                $track         Resolved track.
		 */
		$client_config = apply_filters( 'imagina_player_client_config', $client_config, $atts, $track );

		$vars = Config::css_variables( $config );

		/*
		 * The video half of the paint. These were hard-coded in the stylesheet
		 * — a bar of near-black and white subtitles — so a player could carry a
		 * site's colours everywhere except the two places a viewer looks at
		 * most while a video is actually playing.
		 */
		if ( $track->is_video() ) {
			$vars['--imgp-chrome']    = self::translucent( (string) $video_config['chrome_color'], 0.78 );
			$vars['--imgp-chrome-bg'] = (string) $video_config['chrome_color'];
			$vars['--imgp-cc']        = (string) $video_config['caption_color'];

			/*
			 * The controls on the bar. `--imgp-on-chrome` was `#fff` in the
			 * stylesheet and nowhere else, so the icons stayed white however
			 * pale the bar behind them was set — pick a light control bar and
			 * every icon disappeared into it. On `auto` the colour is worked
			 * out from the bar, the same way the accent's foreground is.
			 */
			$control = (string) $video_config['control_color'];

			$vars['--imgp-on-chrome'] = 'auto' === $control
				? Config::readable_on( (string) $video_config['chrome_color'] )
				: $control;

			/*
			 * The volume rail is drawn from `--imgp-control`, which on audio is
			 * the icon colour. A video's icons are the ones above, so the rail
			 * follows them rather than the audio preset's slate grey — which
			 * was a dark line on a dark bar.
			 */
			$vars['--imgp-control'] = $vars['--imgp-on-chrome'];

			/*
			 * The played part of the seek bar, and the volume knob that goes
			 * with it. It took `--imgp-wave-progress`, which is the waveform's
			 * colour: an audio-only setting the video block does not show, so
			 * the one coloured thing a viewer watches move could not be reached
			 * from the block at all. On `auto` it is the accent.
			 */
			$progress = (string) $video_config['progress_color'];
			$accent   = (string) $config['accent'];

			/*
			 * Except the factory accent, a dark slate chosen for a light page:
			 * as the played part of a line on a dark bar it could hardly be
			 * told from the part still to play. It takes the bar's own
			 * foreground instead.
			 */
			if ( 'auto' === $progress ) {
				$progress = Config::FACTORY['--imgp-accent'] === strtolower( trim( $accent ) )
					? $vars['--imgp-on-chrome']
					: $accent;
			}

			$vars['--imgp-progress'] = $progress;

			$vars['--imgp-on-progress'] = Config::readable_on( $vars['--imgp-progress'] );
		}

		if ( 'button' === $skin && '' !== $atts['buttonIconColor'] ) {
			$vars['--imgp-button-icon'] = $atts['buttonIconColor'];
		}

		$style = Config::style_attribute( $vars );

		// Layout follows the *medium*, not the skin. Every audio skin arranges a
		// row of controls beside a scrubber; a video needs them over the picture,
		// and no choice of skin changes that.
		$layout = $track->is_video() ? 'theater' : Skins::layout( $skin );

		$parts = array(
			'media'    => $this->part_media( $track, $atts, $config, $video_config ),
			// A video always gets a scrubber. A skin that hides it was designed for
			// a bar of audio controls, and a video without a seek bar is broken.
			'scrubber' => match ( true ) {
				$track->is_station()                                    => 'button' === $skin ? '' : $this->part_live( ! empty( $client_config['station']['file'] ) ),
				$track->is_video() || Skins::has_scrubber( $skin )      => $this->part_scrubber( $track, $config, $skin, ! $track->is_video() ),
				default                                                 => '',
			},
			/*
			 * A video's time is text on the bar, the way every video player
			 * shows it. Two dark pills riding the seek line covered its first
			 * and last chapter notches and the playhead itself; they stay on
			 * audio, where they float over a waveform with room around it.
			 */
			'clock'    => $track->is_video() && $config['show_time'] ? $this->part_clock( $track ) : '',
			'thumb'    => $config['show_thumbnail'] && '' !== $track->thumbnail ? $this->part_thumb( $track ) : '',
			'play'     => $this->part_play(),
			'meta'     => $this->part_meta( $track, $config ),
			// The brand mark goes inside the group of controls, so that on a
			// phone, where the group takes a line of its own, the mark goes
			// with it instead of wrapping onto a third line by itself.
			'controls' => $this->part_controls( $track, $config, $this->part_popout( $track, $atts ) . $this->part_logo() ),
			// Only when the player may detach. A floating player a reader
			// cannot dismiss is the thing everybody hates about floating
			// players; without this the only way out is to scroll back.
			'unstick'  => $config['sticky'] ? $this->part_unstick() : '',
		);

		/*
		 * Two groups, because they belong in two places.
		 *
		 * A call to action and an email gate cover the picture — they are
		 * asking a question and they stop playback, so covering the controls is
		 * the point. An action bar is a standing offer that does not interrupt,
		 * and pinning it to the bottom of the picture put it exactly on top of
		 * the control row: the headline landed behind the play button and the
		 * button landed on the volume slider. Presto puts its action bar
		 * underneath the video and Fluent's "sits below the player", for this
		 * reason.
		 */
		$parts['layers'] = $this->part_layers( $track, $config, $atts, $id, Layers::over() );
		$parts['bars']   = $this->part_layers( $track, $config, $atts, $id, array( 'bar' ) );
		/*
		 * The transcript wants the same three things the search box does —
		 * a real element, subtitle tracks and the author's say-so — and
		 * reads the same cues. It is a panel under the picture rather than
		 * a box on the bar, so it is printed with the bars, in the flow.
		 */
		$has_tracks   = array() !== (array) $atts['tracks'];
		$has_chapters = array() !== (array) $atts['chapters'];

		/*
		 * Audio has nowhere to put a subtitle, so what is said in it is only
		 * ever this: an author who gives an episode its text wants it read.
		 * It has no bar to put its chapters on either, and they are a list.
		 */
		$reads = $track->is_video()
			? ! $track->is_provider() && ! empty( $video_config['show_transcript'] )
			: 'button' !== $skin;

		$parts['transcript'] = '';

		if ( ! $track->is_video() && $reads && ( $has_chapters || $this->list_chapters ) ) {
			$parts['transcript'] .= $this->part_chapters( (array) $atts['chapters'] );
		}

		if ( $reads && ( $has_tracks || $this->list_tracks ) ) {
			$parts['transcript'] .= $this->part_transcript( $track, $atts );
		}

		if ( 'button' === $layout ) {
			$parts['play'] = $this->part_play( $id . '-name', $track->title, (string) $atts['buttonLabel'] );
		}

		if ( 'theater' === $layout ) {
			$video_settings = $video_config;

			$parts['poster']  = $this->part_poster( $track, $video_settings );
			$parts['bigplay'] = empty( $video_settings['big_play'] ) ? '' : $this->part_big_play();
			$parts['video']   = $this->part_video_controls( $config, $atts, $video_config, $track->is_provider() );
			$parts['mark']    = $this->part_watermark( $atts ) . $this->part_viewer_mark( $video_config );
		}

		ob_start();
		?>
		<div
			id="<?php echo esc_attr( $id ); ?>"
			class="<?php echo esc_attr( trim( implode( ' ', array_filter( $classes ) ) ) ); ?>"
			style="<?php echo esc_attr( $style ); ?>"
			data-imagina-player="<?php echo esc_attr( (string) wp_json_encode( $client_config ) ); ?>"
			<?php if ( '' !== $peaks_payload['peaks'] ) : ?>
				data-peaks="<?php echo esc_attr( $peaks_payload['peaks'] ); ?>"
			<?php endif; ?>
		>
			<?php
			// Audio hangs its shell beside the media element; video wraps around
			// it, because the controls sit on the picture.
			if ( 'theater' !== $layout ) {
				echo $parts['media']; // phpcs:ignore WordPress.Security.EscapeOutput -- assembled from escaped parts.
			}

			if ( 'theater' === $layout ) {
				/*
				 * The stacked skin puts the bar under the picture instead of on
				 * it, and that is a difference in where the markup goes rather
				 * than in how it is painted: the stage crops to the video's
				 * shape and hides anything past it, so a bar inside it can only
				 * ever be over the picture.
				 */
				$outside = 'stacked' === $skin;

				/*
				 * The title goes over the top of the picture, in a gradient
				 * that comes and goes with the controls, as on every video
				 * site. On the bar it shared a row with a dozen buttons and
				 * was down to "Clase 3: el…" at most widths. The stacked skin
				 * draws nothing over the picture, which is its whole point, so
				 * there it keeps its place on the bar.
				 */
				$top = ! $outside && '' !== $parts['meta']
					? '<div class="imgp__top">' . $parts['meta'] . '</div>'
					: '';

				$chrome = sprintf(
					'<div class="imgp__chrome">%s<div class="imgp__bar">%s%s%s%s<span class="imgp__spacer" aria-hidden="true"></span>%s</div></div>',
					$parts['scrubber'], // phpcs:ignore WordPress.Security.EscapeOutput
					$parts['play'], // phpcs:ignore WordPress.Security.EscapeOutput
					$parts['controls'], // phpcs:ignore WordPress.Security.EscapeOutput
					$parts['clock'], // phpcs:ignore WordPress.Security.EscapeOutput
					$outside ? $parts['meta'] : '', // phpcs:ignore WordPress.Security.EscapeOutput
					$parts['video'] // phpcs:ignore WordPress.Security.EscapeOutput
				);

				printf(
					'<div class="imgp__stage" style="--imgp-ratio:%s">%s%s%s%s%s%s</div>%s',
					esc_attr( str_replace( ':', ' / ', $track->aspect_ratio ) ),
					$parts['media'], // phpcs:ignore WordPress.Security.EscapeOutput -- assembled from escaped parts.
					$parts['poster'], // phpcs:ignore WordPress.Security.EscapeOutput
					$parts['bigplay'], // phpcs:ignore WordPress.Security.EscapeOutput
					$top, // phpcs:ignore WordPress.Security.EscapeOutput
					$parts['mark'] . $parts['layers'], // phpcs:ignore WordPress.Security.EscapeOutput
					$outside ? '' : $chrome, // phpcs:ignore WordPress.Security.EscapeOutput
					$outside ? $chrome : '' // phpcs:ignore WordPress.Security.EscapeOutput
				);
			} elseif ( 'card' === $layout ) {
				printf(
					'%s<div class="imgp__body">%s<div class="imgp__bar">%s%s%s</div></div>',
					$parts['thumb'], // phpcs:ignore WordPress.Security.EscapeOutput -- assembled from escaped parts.
					$parts['scrubber'], // phpcs:ignore WordPress.Security.EscapeOutput
					$parts['play'], // phpcs:ignore WordPress.Security.EscapeOutput
					$parts['meta'], // phpcs:ignore WordPress.Security.EscapeOutput
					$parts['controls'] // phpcs:ignore WordPress.Security.EscapeOutput
				);
			} elseif ( 'button' === $layout ) {
				/*
				 * The button, and the name of what it plays for a screen
				 * reader, which would otherwise hear "Play" and nothing about
				 * what. On screen the name is the button's tooltip.
				 */
				printf(
					'<div class="imgp__solo">%s%s</div>',
					$parts['play'], // phpcs:ignore WordPress.Security.EscapeOutput -- assembled from escaped parts.
					'' === $track->title ? '' : '<span class="imgp__sr" id="' . esc_attr( $id . '-name' ) . '">' . esc_html( $track->title ) . '</span>'
				);
			} elseif ( 'inline' === $layout ) {
				printf(
					'<div class="imgp__row">%s%s%s%s%s</div>',
					$parts['play'], // phpcs:ignore WordPress.Security.EscapeOutput
					$parts['thumb'], // phpcs:ignore WordPress.Security.EscapeOutput
					$parts['meta'], // phpcs:ignore WordPress.Security.EscapeOutput
					$parts['scrubber'], // phpcs:ignore WordPress.Security.EscapeOutput
					$parts['controls'] // phpcs:ignore WordPress.Security.EscapeOutput
				);
			} else {
				printf(
					'%s<div class="imgp__bar">%s%s%s%s</div>',
					$parts['scrubber'], // phpcs:ignore WordPress.Security.EscapeOutput
					$parts['thumb'], // phpcs:ignore WordPress.Security.EscapeOutput
					$parts['play'], // phpcs:ignore WordPress.Security.EscapeOutput
					$parts['meta'], // phpcs:ignore WordPress.Security.EscapeOutput
					$parts['controls'] // phpcs:ignore WordPress.Security.EscapeOutput
				);
			}

			/*
			 * Video puts the interrupting layers inside the stage, over the
			 * picture; audio has no picture, so they go on the player itself.
			 * The bar goes below the player either way.
			 */
			if ( 'theater' !== $layout ) {
				echo $parts['layers']; // phpcs:ignore WordPress.Security.EscapeOutput -- assembled from escaped parts.
			}

			echo $parts['bars']; // phpcs:ignore WordPress.Security.EscapeOutput -- assembled from escaped parts.
			echo $parts['transcript']; // phpcs:ignore WordPress.Security.EscapeOutput -- assembled from escaped parts.

			echo $parts['unstick']; // phpcs:ignore WordPress.Security.EscapeOutput -- assembled from escaped parts.
			?>
		</div>
		<?php

		$html = (string) ob_get_clean();

		/**
		 * Filter the rendered player markup.
		 *
		 * @param string               $html   Rendered markup.
		 * @param array<string, mixed> $atts   Sanitised attributes.
		 * @param array<string, mixed> $config Effective settings.
		 */
		return apply_filters( 'imagina_player_render', $html, $atts, $config );
	}

	/**
	 * @param array<string, mixed> $atts   Sanitised attributes.
	 * @param array<string, mixed> $config Effective settings.
	 */
	/**
	 * The media element itself, with native controls for the no-JavaScript case.
	 *
	 * @param array<string, mixed> $atts   Sanitised attributes.
	 * @param array<string, mixed> $config Effective settings.
	 */
	private function part_media( Track $track, array $atts, array $config, array $video_config ): string {
		if ( $track->is_provider() ) {
			return $this->part_embed( $track );
		}

		$is_video = $track->is_video();
		$tag      = $is_video ? 'video' : 'audio';

		/*
		 * A stream signed in its query string is played by hls.js, which
		 * signs every segment. A browser that plays streams itself — Safari,
		 * and Chrome now — would otherwise start on the manifest as the page
		 * loads and ask for its segments unsigned, to be refused, before the
		 * script takes over.
		 */
		$preload = (string) $config['preload'];

		if ( $track->is_hls() && str_contains( $track->src, '?' ) ) {
			$preload = 'none';
		} elseif ( $track->is_stream() ) {
			// A listener the station would count who never pressed play.
			$preload = 'none';
		} elseif ( ! $is_video && 'metadata' === $preload && $track->duration > 0 ) {
			// Asked for to know the length, which is already known: a hundred
			// kilobytes of every file on the page, for nothing.
			$preload = 'none';
		}

		// Everything here is what the visitor gets if our JavaScript never
		// arrives: a real media element with native controls. The enhancement
		// takes the controls off, it does not put the player there.
		ob_start();
		?>
		<<?php echo esc_attr( $tag ); ?>
			class="imgp__media"
			src="<?php echo esc_url( $track->src ); ?>"
			preload="<?php echo esc_attr( $preload ); ?>"
			controls
			<?php echo $atts['loop'] ? 'loop' : ''; ?>
			<?php echo $atts['muted'] ? 'muted' : ''; ?>
			<?php echo $atts['autoplay'] ? 'autoplay' : ''; ?>
			<?php echo $atts['autoplay'] && ! $is_video ? 'playsinline' : ''; ?>
			<?php echo '' !== $track->title ? 'title="' . esc_attr( $track->title ) . '"' : ''; ?>
			<?php if ( $is_video ) : ?>
				playsinline
				<?php echo '' !== $track->poster ? 'poster="' . esc_url( $track->poster ) . '"' : ''; ?>
				<?php echo $this->download_guards( $track, $config, $video_config ); // phpcs:ignore WordPress.Security.EscapeOutput -- fixed attribute names. ?>
				<?php echo empty( $video_config['viewer_mark_text'] ) ? '' : 'disablepictureinpicture'; ?>
			<?php endif; ?>
		><?php echo $this->text_tracks( $track, $atts ); // phpcs:ignore WordPress.Security.EscapeOutput -- assembled from escaped parts. ?></<?php echo esc_attr( $tag ); ?>>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * Subtitle and chapter tracks.
	 *
	 * Subtitles that are already WebVTT are linked straight to the file. SubRip
	 * goes through an endpoint that converts it, because `<track>` reads WebVTT
	 * and nothing else, and telling people to go and convert their subtitles is
	 * not a feature.
	 *
	 * Chapters are inlined as a data URI: they are a few hundred bytes, so a
	 * request would cost more than the content, and inlining means they still
	 * work on a site whose REST API is behind a security plugin.
	 *
	 * @param array<string, mixed> $atts Sanitised attributes.
	 */
	private function text_tracks( Track $track, array $atts ): string {
		$html = '';

		foreach ( (array) ( $atts['tracks'] ?? array() ) as $subtitle ) {
			if ( ! is_array( $subtitle ) || empty( $subtitle['src'] ) ) {
				continue;
			}

			$src = esc_url( self::subtitle_url( $subtitle, $track->attachment_id ) );

			if ( self::$inline_captions ) {
				$vtt = self::subtitle_text( $subtitle, $track->attachment_id );

				if ( null === $vtt ) {
					++self::$linked_captions;
				} else {
					// A file of this site's, read and converted by Captions.
					$src = esc_url( Captions::data_uri( $vtt ), array( 'data' ) );
				}
			}

			$html .= sprintf(
				'<track kind="%s" src="%s" srclang="%s" label="%s"%s />',
				esc_attr( (string) $subtitle['kind'] ),
				$src,
				esc_attr( (string) $subtitle['srclang'] ),
				esc_attr( (string) $subtitle['label'] ),
				empty( $subtitle['default'] ) ? '' : ' default'
			);
		}

		/*
		 * Chapters are drawn by the video chrome — markers, segments, a menu.
		 * An audio player has none of that, so a chapter track on it was a
		 * file the browser fetched and nothing read.
		 */
		$chapters = $track->is_video()
			? Captions::chapters_vtt( (array) ( $atts['chapters'] ?? array() ), $track->duration )
			: '';

		if ( '' !== $chapters ) {
			/*
			 * `data` has to be asked for. `esc_url()` allows the protocols in
			 * `wp_allowed_protocols()`, which does not include it, so escaping
			 * this the ordinary way emptied the attribute and the chapters
			 * simply were not there — on every real site, silently, because the
			 * test stub for `esc_url()` was `htmlspecialchars` and passed it.
			 *
			 * Safe to allow here because the content is not a URL somebody
			 * supplied: `Captions::data_uri()` base64-encodes a VTT file this
			 * code just built out of already-sanitised chapter titles.
			 */
			$html .= sprintf(
				'<track kind="chapters" src="%s" label="%s" default />',
				esc_url( Captions::data_uri( $chapters ), array( 'data' ) ),
				esc_attr__( 'Chapters', 'imagina-player' )
			);
		}

		return $html;
	}

	/**
	 * Where the browser asks for a subtitle file.
	 *
	 * The subtitles of a protected file are in the vault with it, and are
	 * asked for as it is: with a link, for somebody it opens for.
	 *
	 * @param array<string, mixed> $subtitle Sanitised subtitle.
	 * @param int                  $media_id The file it belongs to.
	 */
	public static function subtitle_url( array $subtitle, int $media_id ): string {
		$kept = ProtectedMedia::subtitle( (string) $subtitle['src'], $media_id );

		return $kept > 0 ? (string) wp_get_attachment_url( $kept ) : CaptionController::track_url( (string) $subtitle['src'] );
	}

	/**
	 * What the file says, as WebVTT, when it is one of this site's.
	 *
	 * @param array<string, mixed> $subtitle Sanitised subtitle.
	 * @param int                  $media_id The file it belongs to.
	 */
	private static function subtitle_text( array $subtitle, int $media_id ): ?string {
		$kept = ProtectedMedia::subtitle( (string) $subtitle['src'], $media_id );

		if ( $kept <= 0 ) {
			return Captions::read( (string) $subtitle['src'] );
		}

		$text = Captions::read_file( (string) get_attached_file( $kept ) );

		return null !== $text && Captions::is_srt( (string) $subtitle['src'] ) ? Captions::srt_to_vtt( $text ) : $text;
	}

	/**
	 * Attributes that make the file harder to walk away with.
	 *
	 * None of these stop a determined person — a screen recorder always works,
	 * and nothing short of DRM changes that. What they stop is the easy path:
	 * the browser's own download button, "Save video as", and sending a
	 * protected address to a device. The link expiring is what does the real work; this is
	 * the layer above it.
	 *
	 * @param array<string, mixed> $config       Effective settings.
	 * @param array<string, mixed> $video_config Effective video settings.
	 */
	private function download_guards( Track $track, array $config, array $video_config ): string {
		if ( ! empty( $config['show_download'] ) || empty( $video_config['block_download'] ) ) {
			// Two reasons not to: the setting is off, or a download was offered
			// deliberately — and hiding the browser's own next to our own
			// download button would be theatre.
			return '';
		}

		$guards = array( 'controlslist="nodownload noplaybackrate"' );

		// Sent by its own button, when it has one.
		if ( empty( $video_config['show_cast'] ) || Vault::is_protected( $track->attachment_id ) ) {
			$guards[] = 'disableremoteplayback';
		}

		/**
		 * Filter the hardening attributes placed on a protected video element.
		 *
		 * @param array<int, string> $guards Attribute strings.
		 * @param Track              $track  Resolved track.
		 */
		$guards = (array) apply_filters( 'imagina_player_video_guards', $guards, $track );

		return implode( ' ', array_map( 'strval', $guards ) );
	}

	/**
	 * The waveform or progress bar, plus the accessible seek slider over it.
	 *
	 * @param array<string, mixed> $config Effective settings.
	 */
	private function part_scrubber( Track $track, array $config, string $skin, bool $pills = true ): string {
		// No waveform over a video: it would mean downloading and decoding the
		// audio of a file the visitor may never play, to draw a picture nobody
		// looks at while watching one.
		// The resolved skin, not the preset's raw one: a preset whose skin is a
		// video skin used by an audio block resolves to the wave skin above and
		// draws its class, and asking the raw value here said "no waveform" —
		// a wave-skinned player with no canvas and no peaks.
		$waveform = ! $track->is_video() && Skins::uses_waveform( $skin );

		ob_start();
		?>
		<div class="imgp__scrubber">
			<?php if ( $waveform ) : ?>
				<canvas class="imgp__wave" aria-hidden="true"></canvas>
			<?php else : ?>
				<div class="imgp__track" aria-hidden="true"><div class="imgp__progress"></div></div>
			<?php endif; ?>

			<div
				class="imgp__seek"
				role="slider"
				tabindex="0"
				aria-label="<?php esc_attr_e( 'Seek', 'imagina-player' ); ?>"
				aria-valuemin="0"
				aria-valuemax="100"
				aria-valuenow="0"
				aria-valuetext="<?php esc_attr_e( 'Not started', 'imagina-player' ); ?>"
			>
				<?php if ( $pills && $config['show_time'] ) : ?>
					<span class="imgp__time imgp__time--current">0:00</span>
					<span class="imgp__time imgp__time--total"><?php echo esc_html( $this->format_time( $track->duration ) ); ?></span>
				<?php endif; ?>
			</div>
		</div>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * Elapsed and total time as one line of text, for the bar of a video.
	 */
	private function part_clock( Track $track ): string {
		return sprintf(
			'<span class="imgp__clock"><span class="imgp__time imgp__time--current">0:00</span><span class="imgp__clock-sep" aria-hidden="true">/</span><span class="imgp__time imgp__time--total">%s</span></span>',
			esc_html( $this->format_time( $track->duration ) )
		);
	}

	private function part_thumb( Track $track ): string {
		ob_start();
		?>
		<div class="imgp__thumb">
			<img
				src="<?php echo esc_url( $track->thumbnail ); ?>"
				alt=""
				loading="lazy"
				decoding="async"
				width="72"
				height="72"
			/>
		</div>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * The site's brand mark, when one is configured.
	 */
	/**
	 * The still shown before playback starts.
	 *
	 * A real `<img>` rather than the `poster` attribute alone, because the
	 * attribute gives no control over loading priority or fit — and a poster is
	 * very often the page's largest contentful paint. `decoding=async` and a
	 * plain `loading=eager` say what this is: the one image on the page that
	 * should not be deferred.
	 */
	private function part_poster( Track $track, array $video ): string {
		if ( '' === $track->poster ) {
			return '';
		}

		$fit = 'contain' === ( $video['poster_fit'] ?? 'cover' ) ? 'contain' : 'cover';

		return sprintf(
			'<div class="imgp__poster imgp__poster--%s" aria-hidden="true"><img src="%s" alt="" decoding="async" fetchpriority="high" /></div>',
			esc_attr( $fit ),
			esc_url( $track->poster )
		);
	}

	/**
	 * The play button in the middle of the picture.
	 *
	 * A real button, not a click handler on the stage: it is the first thing a
	 * keyboard reaches, and it is what a screen reader announces.
	 */
	private function part_big_play(): string {
		return sprintf(
			'<button type="button" class="imgp__bigplay" aria-label="%s">%s%s</button>',
			esc_attr__( 'Play', 'imagina-player' ),
			Icons::get( 'play', 'imgp__icon--play' ),
			Icons::get( 'pause', 'imgp__icon--pause' )
		);
	}

	/**
	 * The qualities and the soundtracks a viewer can choose between, the main
	 * file first in each list.
	 *
	 * A list of one is not a choice and is left out, and its absence is what
	 * keeps the browser from fetching the code for it. A file from the library
	 * is asked for its address now, as the main one is, so a protected file
	 * answers on a signed link and says which file to refresh it from.
	 *
	 * @param array<string, mixed> $atts Sanitised attributes.
	 * @return array<string, array<int, array<string, mixed>>>
	 */
	private function choices( Track $track, array $atts ): array {
		if ( $track->is_provider() ) {
			return array();
		}

		$resolve = static function ( array $item ): array {
			$id  = (int) ( $item['id'] ?? 0 );
			$src = (string) ( $item['src'] ?? '' );
			$url = $id > 0 ? wp_get_attachment_url( $id ) : false;

			if ( $url ) {
				$src = (string) $url;
			} else {
				$id = 0;
			}

			return array(
				'src'         => $src,
				'protectedId' => $id > 0 && Vault::is_protected( $id ) ? $id : 0,
				// A label left empty is the file's own name.
				'label'       => '' !== (string) ( $item['label'] ?? '' )
					? (string) $item['label']
					: Track::title_from_filename( $src ),
			);
		};

		$original = __( 'Original', 'imagina-player' );
		$out      = array();

		// A stream picks its own quality, and offers its renditions itself.
		if ( ! $track->is_hls() ) {
			$qualities = array(
				array(
					'src'         => $track->src,
					'protectedId' => Vault::is_protected( $track->attachment_id ) ? $track->attachment_id : 0,
					'label'       => '' !== (string) $atts['qualityLabel'] ? (string) $atts['qualityLabel'] : $original,
				),
			);

			foreach ( (array) $atts['sources'] as $source ) {
				$choice = $resolve( (array) $source );

				if ( '' !== $choice['src'] ) {
					$qualities[] = $choice;
				}
			}

			if ( count( $qualities ) > 1 ) {
				$out['qualities'] = $qualities;
			}
		}

		$dubs = array(
			array(
				'src'         => '',
				'protectedId' => 0,
				'label'       => '' !== (string) $atts['audioLabel'] ? (string) $atts['audioLabel'] : $original,
				'srclang'     => '',
			),
		);

		foreach ( (array) $atts['audioTracks'] as $dub ) {
			$choice = $resolve( (array) $dub );

			if ( '' === $choice['src'] ) {
				continue;
			}

			$language = (string) ( $dub['srclang'] ?? '' );

			// Named by its language before its file, when it has one.
			if ( '' === (string) ( $dub['label'] ?? '' ) && '' !== $language ) {
				$choice['label'] = $language;
			}

			$dubs[] = $choice + array( 'srclang' => $language );
		}

		if ( count( $dubs ) > 1 ) {
			$out['dubs'] = $dubs;
		}

		return $out;
	}

	/**
	 * Controls that only make sense over a picture.
	 *
	 * Built from a list rather than written out, so a later control — captions,
	 * quality, chapters — is an entry here and a case in the module, not a
	 * rewrite of this markup.
	 *
	 * @param array<string, mixed> $config       Effective player settings.
	 * @param array<string, mixed> $atts         Sanitised attributes.
	 * @param array<string, mixed> $video_config Effective video settings.
	 */
	private function part_video_controls( array $config, array $atts, array $video_config, bool $provider = false ): string {
		$buttons = array();

		// Two conditions each, and they say different things: whether there is
		// anything to show, and whether the author wants the button for it.
		// A provider video may carry the provider's own subtitles, which this
		// bar can switch; the button starts hidden and the browser shows it
		// once the provider has said there are any.
		$tracks   = $this->list_tracks || array() !== (array) ( $atts['tracks'] ?? array() );
		$chapters = $this->list_chapters || array() !== (array) ( $atts['chapters'] ?? array() );

		if ( ( $provider || $tracks ) && ! empty( $video_config['show_captions'] ) ) {
			$buttons['captions'] = array(
				'icons' => array( 'cc' ),
				'label' => __( 'Subtitles', 'imagina-player' ),
			);
		}

		if ( $chapters && ! empty( $video_config['show_chapters'] ) ) {
			$buttons['chapters'] = array(
				'icons' => array( 'chapters' ),
				'label' => __( 'Chapters', 'imagina-player' ),
			);
		}

		/*
		 * Finding the moment a word is said. Only offered when the video
		 * carries subtitles, because that is the text it searches — there is
		 * nothing to index on the server and nothing extra to fetch.
		 */
		if ( $tracks && ! empty( $video_config['show_search'] ) ) {
			$buttons['search'] = array(
				'icons' => array( 'search' ),
				'label' => __( 'Search what is said', 'imagina-player' ),
			);
		}

		// Hidden until the manifest reports more than one rendition; a stream with
		// a single quality is not a choice.
		$buttons['quality'] = array(
			'icons' => array( 'quality' ),
			'label' => __( 'Quality', 'imagina-player' ),
		);

		/*
		 * The gear. Playback speed as a list rather than a button to press
		 * five times, and a link to the moment being watched. Hidden until
		 * the script has something to put in it, like every other button.
		 */
		$buttons['settings'] = array(
			'icons' => array( 'gear' ),
			'label' => __( 'Settings', 'imagina-player' ),
		);

		$video = $video_config;

		if ( ! empty( $video['show_pip'] ) ) {
			$buttons['pip'] = array(
				'icons' => array( 'pip' ),
				'label' => __( 'Picture in picture', 'imagina-player' ),
			);
		}

		// A provider's frame has its own, where it has one.
		if ( ! $provider && ! empty( $video_config['show_cast'] ) ) {
			$buttons['cast'] = array(
				'icons' => array( 'cast' ),
				'label' => __( 'Play on a TV', 'imagina-player' ),
			);
		}

		if ( ! empty( $video['show_fullscreen'] ) ) {
			$buttons['fullscreen'] = array(
				'icons' => array( 'expand', 'collapse' ),
				'label' => __( 'Full screen', 'imagina-player' ),
			);
		}

		/**
		 * Filter the buttons on the video control bar.
		 *
		 * Each entry is `key => [ icons: string[], label: string ]`. The module
		 * binds `.imgp__vbtn--{key}`; a button with no handler does nothing, so
		 * add both or neither.
		 *
		 * @param array<string, array{icons: array<int, string>, label: string}> $buttons Buttons.
		 * @param array<string, mixed>                                           $config  Effective settings.
		 */
		$buttons = (array) apply_filters( 'imagina_player_video_controls', $buttons, $config );

		$html = '';

		foreach ( $buttons as $key => $button ) {
			$icons = '';

			foreach ( (array) ( $button['icons'] ?? array() ) as $icon ) {
				$icons .= Icons::get( (string) $icon, 'imgp__icon--' . sanitize_html_class( (string) $icon ) );
			}

			$html .= sprintf(
				'<button type="button" class="imgp__vbtn imgp__vbtn--%s" aria-label="%s" hidden>%s</button>',
				esc_attr( sanitize_html_class( (string) $key ) ),
				esc_attr( (string) ( $button['label'] ?? '' ) ),
				$icons
			);
		}

		if ( '' === $html ) {
			return '';
		}

		// One panel, shared. The captions and chapters menus never open at the
		// same time, so a second container would only be a second thing to
		// position, style and keep in step.
		return '<div class="imgp__vcontrols">' . $html
			. '<div class="imgp__menu" role="menu" hidden></div></div>';
	}

	/**
	 * One layer, hidden until its moment.
	 *
	 * Rendered by the server rather than built in JavaScript so that it is in
	 * the page for anything that reads the page — a search engine, a reader
	 * mode, someone with scripting off. `hidden` is the only thing standing
	 * between it and being visible, and the runtime removes that.
	 *
	 * @param array<string, mixed> $layer Sanitised layer.
	 */
	private function part_layer( array $layer, string $id, int $index = 0 ): string {
		$type = (string) $layer['type'];

		if ( in_array( $type, Layers::DECOR, true ) ) {
			return $this->part_decor( $layer, $id, $index );
		}

		ob_start();
		?>
		<div
			class="imgp__layer imgp__layer--<?php echo esc_attr( $type ); ?>"
			<?php
			/*
			 * Its own place in the list, carried in the markup.
			 *
			 * The script used to line the elements up with the settings by
			 * walking the document in order, which only holds while every layer
			 * is rendered in one container. Bars now sit below the picture and
			 * the rest over it, so document order and list order are no longer
			 * the same thing — and a mismatch there does not fail, it shows the
			 * wrong layer at the wrong moment.
			 */
			?>
			data-layer-index="<?php echo esc_attr( (string) $index ); ?>"
			data-layer="<?php echo esc_attr( (string) wp_json_encode( array( 'type' => $type, 'at' => $layer['at'], 'until' => $layer['until'] ?? 0 ) ) ); ?>"
			role="<?php echo 'bar' === $type ? 'complementary' : 'dialog'; ?>"
			<?php echo 'bar' === $type ? '' : 'aria-modal="false"'; ?>
			<?php
			// Named by its title, or by what its button says when it has none.
			echo '' !== $layer['title']
				? 'aria-labelledby="' . esc_attr( $id ) . '-t"'
				: 'aria-label="' . esc_attr( (string) $layer['button'] ) . '"';
			?>
			hidden
		>
			<div class="imgp__layer-body">
				<?php
				/*
				 * Copy and action are separate boxes rather than one stack,
				 * because beside an audio player there is no picture to cover
				 * and the offer has to read as a strip: words on one side, the
				 * thing to press on the other. Over a video the same two boxes
				 * sit one above the other.
				 */
				?>
				<div class="imgp__layer-copy">
					<?php if ( '' !== $layer['title'] ) : ?>
						<p class="imgp__layer-title" id="<?php echo esc_attr( $id ); ?>-t">
							<?php echo esc_html( (string) $layer['title'] ); ?>
						</p>
					<?php endif; ?>

					<?php if ( '' !== $layer['text'] ) : ?>
						<p class="imgp__layer-text"><?php echo esc_html( (string) $layer['text'] ); ?></p>
					<?php endif; ?>
				</div>

				<div class="imgp__layer-action">
				<?php if ( 'email' === $type ) : ?>
					<form class="imgp__layer-form" novalidate>
						<label class="imgp__sr" for="<?php echo esc_attr( $id ); ?>-e">
							<?php esc_html_e( 'Email address', 'imagina-player' ); ?>
						</label>
						<input
							class="imgp__layer-input"
							id="<?php echo esc_attr( $id ); ?>-e"
							type="email"
							name="email"
							autocomplete="email"
							required
							placeholder="<?php esc_attr_e( 'you@example.com', 'imagina-player' ); ?>"
						/>
						<?php
						/*
						 * A field no person can see and no person will fill in.
						 * Anything that arrives with it filled came from a script,
						 * and is dropped without a word — which is cheaper and
						 * kinder than a captcha.
						 */
						?>
						<div class="imgp__hp" aria-hidden="true">
							<label for="<?php echo esc_attr( $id ); ?>-w">
								<?php esc_html_e( 'Leave this field empty', 'imagina-player' ); ?>
							</label>
							<input id="<?php echo esc_attr( $id ); ?>-w" type="text" name="website" tabindex="-1" autocomplete="off" />
						</div>
						<button type="submit" class="imgp__layer-button">
							<?php echo esc_html( (string) $layer['button'] ); ?>
						</button>
					</form>

					<?php if ( '' !== $layer['consent'] ) : ?>
						<p class="imgp__layer-fine"><?php echo esc_html( (string) $layer['consent'] ); ?></p>
					<?php endif; ?>

					<p class="imgp__layer-thanks" hidden><?php echo esc_html( (string) $layer['thanks'] ); ?></p>
				<?php else : ?>
					<a
						class="imgp__layer-button"
						href="<?php echo esc_url( (string) $layer['url'] ); ?>"
						<?php echo $layer['newTab'] ? 'target="_blank" rel="noopener noreferrer"' : ''; ?>
					><?php echo esc_html( (string) $layer['button'] ); ?></a>
				<?php endif; ?>
				</div>
			</div>

			<?php
			/*
			 * Only an email gate can insist on an answer. A call to action
			 * part-way through that cannot be closed covered the picture and
			 * its controls for good — there was no way back to the video — so
			 * one before the end is always closable. At the end there is
			 * nothing left to go back to, and "cannot be closed" is honoured.
			 */
			$closable = ! empty( $layer['skip'] ) || 'bar' === $type || ( 'cta' === $type && (int) $layer['at'] < 100 );
			?>
			<?php if ( $closable ) : ?>
				<button type="button" class="imgp__layer-close" aria-label="<?php esc_attr_e( 'Close', 'imagina-player' ); ?>">
					<?php echo Icons::get( 'close' ); // phpcs:ignore WordPress.Security.EscapeOutput -- static SVG. ?>
				</button>
			<?php endif; ?>
		</div>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * A decoration over the picture: a caption, a logo, a spot to press, or
	 * another plugin's shortcode.
	 *
	 * Rendered by the server like every other layer, hidden until its moment,
	 * and never pausing anything. A shortcode runs here, at render time, so
	 * whatever it prints — a form, a button, a countdown — is in the page for
	 * anything that reads pages.
	 *
	 * @param array<string, mixed> $layer Sanitised layer.
	 */
	/**
	 * Whether a shortcode overlay may run its shortcode in this request.
	 *
	 * Always on a page. The editor's preview turns it off for an author who
	 * may not publish arbitrary markup.
	 */
	private static bool $shortcodes = true;

	public static function allow_shortcodes( bool $allowed ): void {
		self::$shortcodes = $allowed;
	}

	/**
	 * Whether subtitle files are written into the page rather than linked.
	 *
	 * Only for the editor's preview, which runs in a sandboxed frame with no
	 * origin of its own: a `<track>` there may not load a file from the site,
	 * so the preview's transcript was always empty and its subtitles button
	 * did nothing, which read as subtitles being broken.
	 */
	private static bool $inline_captions = false;

	/** How many subtitle files could not be written in, since the last reset. */
	private static int $linked_captions = 0;

	public static function inline_captions( bool $inline ): void {
		self::$inline_captions = $inline;
		self::$linked_captions = 0;
	}

	public static function linked_captions(): int {
		return self::$linked_captions;
	}

	private function part_decor( array $layer, string $id, int $index ): string {
		$type    = (string) $layer['type'];
		$title   = (string) ( $layer['title'] ?? '' );
		$text    = (string) ( $layer['text'] ?? '' );
		$url     = (string) ( $layer['url'] ?? '' );
		$classes = array( 'imgp__layer', 'imgp__layer--decor', 'imgp__layer--' . $type );
		$style   = '';

		if ( 'hotspot' === $type ) {
			$style = sprintf( '--imgp-x:%d%%;--imgp-y:%d%%', (int) $layer['x'], (int) $layer['y'] );

			/*
			 * Which way the label opens. Centred above the dot it was cut off
			 * by the edge of the picture for a spot near a side, and for a spot
			 * near the top it opened above the picture, where nothing shows.
			 */
			if ( (int) $layer['y'] < 25 ) {
				$classes[] = 'imgp__hotspot--below';
			}

			if ( (int) $layer['x'] < 20 ) {
				$classes[] = 'imgp__hotspot--left';
			} elseif ( (int) $layer['x'] > 80 ) {
				$classes[] = 'imgp__hotspot--right';
			}
		} else {
			$classes[] = 'imgp__layer--at-' . (string) $layer['position'];
		}

		if ( 'image' === $type ) {
			$style = sprintf( '--imgp-layer-width:%d%%', (int) $layer['width'] );
		}

		$inner = '';

		if ( 'text' === $type ) {
			$inner .= '' === $title ? '' : '<p class="imgp__layer-title" id="' . esc_attr( $id ) . '-t">' . esc_html( $title ) . '</p>';
			$inner .= '' === $text ? '' : '<p class="imgp__layer-text">' . esc_html( $text ) . '</p>';
		} elseif ( 'image' === $type ) {
			$inner = sprintf(
				'<img class="imgp__layer-image" src="%s" alt="%s" decoding="async" loading="lazy" />',
				esc_url( (string) $layer['image'] ),
				esc_attr( $title )
			);
		} elseif ( 'hotspot' === $type ) {
			$inner = '<span class="imgp__hotspot-dot" aria-hidden="true"></span>'
				. '<span class="imgp__hotspot-label">'
				. ( '' === $title ? '' : '<span class="imgp__hotspot-title">' . esc_html( $title ) . '</span>' )
				. ( '' === $text ? '' : '<span class="imgp__hotspot-text">' . esc_html( $text ) . '</span>' )
				. '</span>';
		} elseif ( self::$shortcodes ) {
			// Another plugin's output, trusted as far as the post it sits in is:
			// a shortcode in a block attribute runs for the same author who
			// could have put it in the paragraph below.
			$inner = '<div class="imgp__layer-shortcode">' . do_shortcode( (string) $layer['shortcode'] ) . '</div>';
		} else {
			$inner = '<div class="imgp__layer-shortcode imgp__layer-shortcode--held"><code>'
				. esc_html( (string) $layer['shortcode'] ) . '</code><br />'
				. esc_html__( 'Runs on the published page.', 'imagina-player' ) . '</div>';
		}

		if ( '' !== $url ) {
			$inner = sprintf(
				'<a class="imgp__layer-link" href="%s"%s>%s</a>',
				esc_url( $url ),
				! empty( $layer['newTab'] ) ? ' target="_blank" rel="noopener noreferrer"' : '',
				$inner
			);
		} elseif ( 'hotspot' === $type ) {
			// With nowhere to go, the spot opens its label when pressed —
			// a finger cannot hover.
			$inner = '<button type="button" class="imgp__layer-link" aria-expanded="false">' . $inner . '</button>';
		}

		$close = empty( $layer['skip'] )
			? ''
			: sprintf(
				'<button type="button" class="imgp__layer-close" aria-label="%s">%s</button>',
				esc_attr__( 'Close', 'imagina-player' ),
				Icons::get( 'close' )
			);

		return sprintf(
			'<div class="%s" data-layer-index="%s" data-layer="%s"%s%s hidden>%s%s</div>',
			esc_attr( implode( ' ', $classes ) ),
			esc_attr( (string) $index ),
			esc_attr( (string) wp_json_encode( array( 'type' => $type, 'at' => $layer['at'], 'until' => $layer['until'] ?? 0 ) ) ),
			'' === $style ? '' : ' style="' . esc_attr( $style ) . '"',
			'' === $title ? '' : ' aria-label="' . esc_attr( $title ) . '"',
			$inner,
			$close
		);
	}

	/**
	 * Whether other items of the list this player plays carry subtitles or
	 * chapters: the first one may have none, and what shows them has to be
	 * there for the one that does.
	 */
	private bool $list_tracks = false;

	private bool $list_chapters = false;

	private bool $in_list = false;

	/** The first one's length, when the list was told and the file was not. */
	private float $list_duration = 0.0;

	/** The name a link tells this player from the page's others by. */
	private string $anchor = '';

	/** Whether what is drawn is a piece of something that is closed. */
	private bool $sampled = false;

	public function as_sample(): self {
		$this->sampled = true;

		return $this;
	}

	/** Draw this player for a list, any item of which may bring its own text. */
	public function for_list( bool $tracks, bool $chapters, float $duration = 0.0 ): self {
		$this->in_list       = true;
		$this->list_duration = $duration;
		$this->list_tracks   = $tracks;
		$this->list_chapters = $chapters;

		return $this;
	}

	/**
	 * The chapters of an audio player: a list to jump about in, closed until
	 * opened, with the one that is playing named beside its title.
	 *
	 * @param array<int, array<string, mixed>> $chapters Sanitised chapters.
	 */
	private function part_chapters( array $chapters ): string {
		$rows = '';

		foreach ( $chapters as $chapter ) {
			$rows .= sprintf(
				'<li><button type="button" class="imgp__cue" data-at="%s"><span class="imgp__cue-at">%s</span><span class="imgp__cue-said">%s</span></button></li>',
				esc_attr( (string) round( (float) $chapter['start'], 3 ) ),
				esc_html( $this->moment( (float) $chapter['start'] ) ),
				esc_html( (string) $chapter['title'] )
			);
		}

		return sprintf(
			'<details class="imgp__transcript imgp__chapters"%s><summary class="imgp__transcript-summary">%s <span class="imgp__transcript-count">%s</span><span class="imgp__chapters-now"></span></summary>'
			. '<div class="imgp__transcript-panel"><ol class="imgp__transcript-body">%s</ol></div></details>',
			array() === $chapters ? ' hidden' : '',
			esc_html__( 'Chapters', 'imagina-player' ),
			array() === $chapters ? '' : esc_html( (string) count( $chapters ) ),
			$rows
		);
	}

	/**
	 * What is said, to read: closed until opened.
	 *
	 * The words are in the page, for whoever cannot hear it, whoever would
	 * rather read, and whatever reads pages. The script puts lines to press
	 * in their place, from the subtitles the browser loads, the first time it
	 * is opened. A file that lives on another site is only read there.
	 *
	 * @param array<string, mixed> $atts Sanitised attributes.
	 */
	private function transcript_text( Track $track, array $atts ): string {
		$tracks = array_values( array_filter( (array) $atts['tracks'], static fn( $one ): bool => is_array( $one ) && 'descriptions' !== $one['kind'] ) );
		$main   = array_values( array_filter( $tracks, static fn( array $one ): bool => ! empty( $one['default'] ) ) )[0] ?? $tracks[0] ?? null;
		$text   = null === $main ? null : self::subtitle_text( $main, $track->attachment_id );
		$rows   = '';

		foreach ( null === $text ? array() : Captions::transcript( $text ) as $line ) {
			$rows .= sprintf(
				'<li class="imgp__cue"><span class="imgp__cue-at">%s</span><span class="imgp__cue-said">%s</span></li>',
				esc_html( $this->moment( $line['at'] ) ),
				esc_html( $line['text'] )
			);
		}

		return $rows;
	}

	/**
	 * The panel the text goes in.
	 *
	 * Rendered by the server so the control exists without the script.
	 *
	 * @param array<string, mixed> $atts Sanitised attributes.
	 */
	private function part_transcript( Track $track, array $atts ): string {
		return sprintf(
			'<details class="imgp__transcript"%s><summary class="imgp__transcript-summary">%s <span class="imgp__transcript-count"></span></summary>'
			. '<div class="imgp__transcript-panel"><div class="imgp__transcript-tools">'
			. '<input type="search" class="imgp__transcript-search" placeholder="%s" aria-label="%s" />'
			. '<label class="imgp__transcript-follow"><input type="checkbox" checked /> %s</label></div>'
			. '<p class="imgp__transcript-note" role="status" hidden></p><ol class="imgp__transcript-body">%s</ol></div></details>',
			array() === (array) $atts['tracks'] ? ' hidden' : '',
			esc_html__( 'Transcript', 'imagina-player' ),
			esc_attr__( 'Search the transcript', 'imagina-player' ),
			esc_attr__( 'Search the transcript', 'imagina-player' ),
			$track->is_video() ? esc_html__( 'Follow the video', 'imagina-player' ) : esc_html__( 'Follow the audio', 'imagina-player' ),
			$this->transcript_text( $track, $atts )
		);
	}

	/**
	 * Where things that sit on top of the picture mount.
	 *
	 * Empty today. It exists now because chapters, captions, calls to action and
	 * an email gate all need the same thing — a stacking context above the video
	 * and below the controls — and retrofitting one later means moving every
	 * z-index in the stylesheet.
	 *
	 * @param array<string, mixed> $config Effective settings.
	 */
	/**
	 * A colour with an alpha, for painting over a picture.
	 *
	 * The bar has always been translucent so the video is not lost behind it;
	 * making the colour settable must not quietly make it opaque.
	 *
	 * @param string $hex   A colour from the settings, already sanitised.
	 * @param float  $alpha How much of it to keep.
	 */
	private static function translucent( string $hex, float $alpha ): string {
		$clean = ltrim( trim( $hex ), '#' );

		if ( 3 === strlen( $clean ) ) {
			$clean = $clean[0] . $clean[0] . $clean[1] . $clean[1] . $clean[2] . $clean[2];
		}

		if ( 6 !== strlen( $clean ) || ! ctype_xdigit( $clean ) ) {
			return 'rgb(0 0 0 / 78%)';
		}

		return sprintf(
			'rgb(%d %d %d / %d%%)',
			hexdec( substr( $clean, 0, 2 ) ),
			hexdec( substr( $clean, 2, 2 ) ),
			hexdec( substr( $clean, 4, 2 ) ),
			(int) round( $alpha * 100 )
		);
	}

	/**
	 * The stand-in for a video somebody else serves.
	 *
	 * No iframe. An iframe in the markup is a request to Google on every page
	 * view whether or not anyone watches — a third-party cookie and a few
	 * hundred kilobytes charged to a page that may never use them. What is here
	 * instead is the still image the visitor would see anyway, and a link to
	 * the video, which is what somebody with no JavaScript gets. The frame is
	 * built by the browser when play is pressed.
	 */
	private function part_embed( Track $track ): string {
		$provider = $track->provider;

		if ( null === $provider ) {
			return '';
		}

		ob_start();
		?>
		<div class="imgp__embed" data-provider="<?php echo esc_attr( $provider->name ); ?>">
			<noscript>
				<a class="imgp__embed-link" href="<?php echo esc_url( $track->src ); ?>" rel="noopener noreferrer" target="_blank">
					<?php
					printf(
						/* translators: %s: YouTube or Vimeo. */
						esc_html__( 'Watch this video on %s', 'imagina-player' ),
						esc_html( $provider->label() )
					);
					?>
				</a>
			</noscript>
		</div>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * A mark over the picture.
	 *
	 * Not protection, and it should not be sold as any: anybody recording the
	 * screen records the mark too, and anybody who wants it gone crops it. What
	 * it does is make a copy traceable and an embed on somebody else's site
	 * obviously somebody else's, which is the honest reason to want one.
	 *
	 * @param array<string, mixed> $atts Sanitised attributes.
	 */
	private function part_watermark( array $atts ): string {
		// Checked before the element is built, not while it is printed: an
		// address that does not survive escaping should leave no element at
		// all, rather than an `<img src="">` that every browser reports as a
		// broken image.
		$src = esc_url_raw( (string) ( $atts['watermark'] ?? '' ) );

		if ( '' === $src ) {
			return '';
		}

		$positions = array( 'top-left', 'top-right', 'bottom-left', 'bottom-right' );
		$position  = (string) ( $atts['watermarkPosition'] ?? 'top-right' );
		$position  = in_array( $position, $positions, true ) ? $position : 'top-right';
		$opacity   = max( 5, min( 100, (int) ( $atts['watermarkOpacity'] ?? 55 ) ) );

		return sprintf(
			'<img class="imgp__watermark imgp__watermark--%s" src="%s" alt="" aria-hidden="true" decoding="async" style="--imgp-mark-opacity:%s" />',
			esc_attr( $position ),
			esc_url( $src ),
			esc_attr( (string) round( $opacity / 100, 2 ) )
		);
	}

	/**
	 * What the viewer mark says for the person signed in, or nothing.
	 *
	 * @param array<string, mixed> $video Effective video settings.
	 */
	private static function viewer_mark_text( array $video ): string {
		$mode = (string) ( $video['viewer_mark'] ?? 'off' );

		if ( 'off' === $mode || ! is_user_logged_in() ) {
			return '';
		}

		$user = wp_get_current_user();

		if ( ! $user instanceof \WP_User || ! $user->exists() ) {
			return '';
		}

		$name  = trim( (string) $user->display_name );
		$email = trim( (string) $user->user_email );

		$text = match ( $mode ) {
			'email' => $email,
			'both'  => trim( $name . ' · ' . $email, ' ·' ),
			default => '' !== $name ? $name : $email,
		};

		/**
		 * Filter what the viewer mark says.
		 *
		 * @param string   $text  The text drawn over the picture.
		 * @param \WP_User $user  The person signed in.
		 * @param string   $mode  name, email or both.
		 */
		return trim( (string) apply_filters( 'imagina_player_viewer_mark', $text, $user, $mode ) );
	}

	/**
	 * The viewer's own name, drifting over the picture.
	 *
	 * A deterrent, not a lock: a screen recording keeps it, which is the
	 * point — a lesson passed around carries the name of whoever recorded it.
	 * The script moves it every few seconds, so it cannot be cropped out of
	 * one corner.
	 *
	 * @param array<string, mixed> $video Effective video settings.
	 */
	private function part_viewer_mark( array $video ): string {
		$text = (string) ( $video['viewer_mark_text'] ?? '' );

		if ( '' === $text ) {
			return '';
		}

		$opacity = max( 10, min( 80, (int) ( $video['viewer_mark_opacity'] ?? 30 ) ) );

		return sprintf(
			'<div class="imgp__viewer-mark" aria-hidden="true" style="--imgp-vm-opacity:%s">%s</div>',
			esc_attr( (string) round( $opacity / 100, 2 ) ),
			esc_html( $text )
		);
	}

	/**
	 * A player this visitor may not play: what it is, and how to get in.
	 *
	 * Nothing of the file is printed — no address, no subtitles, no download
	 * link, no configuration for the script — so there is nothing in the page
	 * to lift. The poster and the title are: they are what the offer is for.
	 *
	 * @param array<string, mixed> $atts   Sanitised attributes.
	 * @param array<string, mixed> $config Effective settings.
	 */
	private function render_locked( Track $track, array $atts, array $config ): string {
		$is_video = $track->is_video();
		$actions  = self::ways_in( $atts, 'imgp__locked' );

		$panel = sprintf(
			'<div class="imgp__locked" role="group" aria-label="%s"><span class="imgp__locked-icon" aria-hidden="true">%s</span><p class="imgp__locked-text">%s</p>%s</div>',
			esc_attr__( 'Locked', 'imagina-player' ),
			Icons::get( 'lock' ),
			esc_html( Access::message( $atts, $is_video ) ),
			'' === $actions ? '' : '<div class="imgp__locked-actions">' . $actions . '</div>'
		);

		$style = Config::style_attribute( Config::css_variables( $config ) );
		$meta  = $this->part_meta( $track, $config );

		if ( $is_video ) {
			$poster = '' === $track->poster
				? ''
				: sprintf(
					'<div class="imgp__poster" aria-hidden="true"><img src="%s" alt="" decoding="async" /></div>',
					esc_url( $track->poster )
				);

			return sprintf(
				'<div class="imgp imgp--video imgp--locked" style="%s"><div class="imgp__stage" style="--imgp-ratio:%s">%s%s%s</div></div>',
				esc_attr( $style ),
				esc_attr( str_replace( ':', ' / ', $track->aspect_ratio ) ),
				$poster, // phpcs:ignore WordPress.Security.EscapeOutput -- built above from escaped parts.
				'' === $meta ? '' : '<div class="imgp__top">' . $meta . '</div>', // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in part_meta().
				$panel // phpcs:ignore WordPress.Security.EscapeOutput -- built above from escaped parts.
			);
		}

		$thumb = $config['show_thumbnail'] && '' !== $track->thumbnail ? $this->part_thumb( $track ) : '';

		return sprintf(
			'<div class="imgp imgp--audio imgp--locked" style="%s"><div class="imgp__bar">%s%s</div>%s</div>',
			esc_attr( $style ),
			$thumb, // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in part_thumb().
			$meta, // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in part_meta().
			$panel // phpcs:ignore WordPress.Security.EscapeOutput -- built above from escaped parts.
		);
	}

	/**
	 * The links of an offer: to where it is had, and to signing in.
	 *
	 * @param array<string, mixed> $atts Sanitised attributes.
	 */
	private static function ways_in( array $atts, string $name ): string {
		$url = Access::offer_url( $atts );
		$out = '';

		if ( '' !== $url ) {
			$out .= sprintf( '<a class="%s-button" href="%s">%s</a>', esc_attr( $name ), esc_url( $url ), esc_html( Access::button( $atts ) ) );
		}

		if ( ! is_user_logged_in() ) {
			$out .= sprintf( '<a class="%s-login" href="%s">%s</a>', esc_attr( $name ), esc_url( wp_login_url( self::here() ) ), esc_html__( 'Sign in', 'imagina-player' ) );
		}

		return $out;
	}

	/**
	 * A piece of it, for whoever may not play the rest, with the offer under
	 * it. A player like any other, given another file: nothing of the one that
	 * is closed goes with it, neither its subtitles nor its other qualities.
	 *
	 * @param array<string, mixed> $atts   Sanitised attributes.
	 * @param array<string, mixed> $config Effective settings.
	 */
	private function render_sample( Track $track, array $atts, array $config ): ?string {
		$sample = $track->is_station() ? null : Sample::from( $atts, $track->attachment_id );

		if ( null === $sample ) {
			return null;
		}

		$url    = Access::offer_url( $atts );
		$to     = '' === $url && ! is_user_logged_in() ? wp_login_url( self::here() ) : $url;
		$player = clone $this;

		$player->sampled       = true;
		$player->list_duration = $sample['duration'];

		ProtectedMedia::draw( true );

		try {
			$html = $player->draw(
				array(
					'src'              => $sample['src'],
					'attachmentId'     => $sample['id'],
					'title'            => $track->title,
					'artist'           => $track->artist,
					'thumbnail'        => $track->thumbnail,
					'poster'           => $track->poster,
					'sourceField'      => '',
					'downloadUrl'      => '',
					'storyboard'       => '',
					'storyboardId'     => 0,
					'tracks'           => array(),
					'chapters'         => array(),
					'sources'          => array(),
					'audioTracks'      => array(),
					'startTime'        => 0.0,
					'loop'             => false,
					'showDownload'     => 'no',
					'rememberPosition' => 'no',
					// Hearing a piece of it is not attending it.
					'completeLesson'   => false,
					// Over the picture once it ends, where the eyes are.
					'layers'           => ! $track->is_video() ? array() : Layers::sanitize(
						array(
							array(
								'type'   => 'cta',
								'at'     => 100,
								'title'  => Access::message( $atts, true ),
								'button' => '' === $url ? __( 'Sign in', 'imagina-player' ) : Access::button( $atts ),
								'url'    => $to,
							),
						)
					),
					'accessRule'       => Access::ANYONE,
				) + $atts,
				true
			);
		} finally {
			ProtectedMedia::finish();
		}

		return sprintf(
			'<div class="imgp-sample imgp-sample--%s" style="%s">%s%s</div>',
			$track->is_video() ? 'video' : 'audio',
			esc_attr( Config::style_attribute( Config::shared_variables( $config ) ) ),
			$html, // phpcs:ignore WordPress.Security.EscapeOutput -- a player, which escapes.
			self::sample_offer( $atts, $track->is_video(), $sample['src'] === $atts['sampleSrc'] || $sample['id'] > 0 ) // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in there.
		);
	}

	/**
	 * What says that this is a piece, and how to have the rest.
	 *
	 * @param array<string, mixed> $atts Sanitised attributes: the rule and what it says.
	 * @param bool                 $own  Whether it is a file made to be one.
	 */
	public static function sample_offer( array $atts, bool $is_video, bool $own = false ): string {
		$ways = self::ways_in( $atts, 'imgp-sample__offer' );

		return sprintf(
			'<div class="imgp-sample__offer"><span class="imgp-sample__tag">%s</span><p class="imgp-sample__text">%s</p>%s</div>',
			$own ? esc_html__( 'Trailer', 'imagina-player' ) : esc_html__( 'Excerpt', 'imagina-player' ),
			esc_html( Access::message( $atts, $is_video ) ),
			'' === $ways ? '' : '<div class="imgp-sample__actions">' . $ways . '</div>'
		);
	}

	/**
	 * The address of the page being drawn, to come back to after signing in.
	 */
	private static function here(): string {
		$link = get_permalink();

		return is_string( $link ) && '' !== $link ? $link : home_url( '/' );
	}

	/**
	 * The way out of a player that has detached and started following.
	 *
	 * Hidden until it does. A floating player with no way to dismiss it is the
	 * single most disliked thing about floating players, and scrolling back to
	 * where it came from is not an answer on a long page.
	 */
	private function part_unstick(): string {
		return sprintf(
			'<button type="button" class="imgp__unstick" aria-label="%s">%s</button>',
			esc_attr__( 'Stop following', 'imagina-player' ),
			Icons::get( 'close' )
		);
	}

	/**
	 * @param array<int, string> $only Layer types to render, or empty for all.
	 */
	private function part_layers( Track $track, array $config, array $atts, string $id, array $only = array() ): string {
		$layers = array();

		foreach ( (array) ( $atts['layers'] ?? array() ) as $index => $layer ) {
			if ( array() !== $only && ! in_array( (string) ( ( (array) $layer )['type'] ?? '' ), $only, true ) ) {
				continue;
			}

			$layers[ 'layer-' . $index ] = $this->part_layer( (array) $layer, $id . '-l' . $index, (int) $index );
		}

		/**
		 * Filter the overlay layers rendered above a video.
		 *
		 * Each entry is a block of HTML, already escaped by whoever added it.
		 * Keys are for ordering and de-duplication, not output.
		 *
		 * @param array<string, string> $layers Layer markup, keyed by name.
		 * @param Track                 $track  Resolved track.
		 * @param array<string, mixed>  $config Effective settings.
		 * @param string                $id     Player DOM id.
		 */
		$layers = (array) apply_filters( 'imagina_player_video_layers', $layers, $track, $config, $id );

		if ( array() === $layers ) {
			return '';
		}

		$html = implode( '', array_map( 'strval', $layers ) );

		$class = array( 'imgp__layers' );

		if ( array( 'bar' ) === $only ) {
			$class[] = 'imgp__layers--under';
		}

		return '<div class="' . esc_attr( implode( ' ', $class ) ) . '">' . $html . '</div>';
	}

	private function part_logo(): string {
		$branding = Settings::branding();
		$logo     = (string) ( $branding['logo'] ?? '' );

		if ( '' === $logo ) {
			return '';
		}

		$height = max( 8, min( 80, (int) ( $branding['logo_height'] ?? 20 ) ) );
		$link   = (string) ( $branding['logo_link'] ?? '' );

		ob_start();
		?>
		<div class="imgp__logo" style="--imgp-logo-height:<?php echo esc_attr( (string) $height ); ?>px">
			<?php if ( '' !== $link ) : ?>
				<a href="<?php echo esc_url( $link ); ?>" rel="noopener" aria-label="<?php echo esc_attr( (string) get_bloginfo( 'name' ) ); ?>">
			<?php endif; ?>
			<img src="<?php echo esc_url( $logo ); ?>" alt="" loading="lazy" decoding="async" />
			<?php if ( '' !== $link ) : ?>
				</a>
			<?php endif; ?>
		</div>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * @param string $described_by The element that names what it plays.
	 * @param string $tooltip      That name, for the pointer.
	 * @param string $label        Words beside the icon. They name the
	 *                             button, so there is no separate label to
	 *                             say "Play" over them; pressed or not is
	 *                             what it says to a screen reader.
	 */
	private function part_play( string $described_by = '', string $tooltip = '', string $label = '' ): string {
		ob_start();
		?>
		<button
			type="button"
			class="imgp__play"
			<?php if ( '' === $label ) : ?>
				aria-label="<?php esc_attr_e( 'Play', 'imagina-player' ); ?>"
			<?php endif; ?>
			aria-pressed="false"
			<?php if ( '' !== $tooltip ) : ?>
				aria-describedby="<?php echo esc_attr( $described_by ); ?>"
				title="<?php echo esc_attr( $tooltip ); ?>"
			<?php endif; ?>
		>
			<?php
			echo Icons::get( 'play', 'imgp__icon--play' ); // phpcs:ignore WordPress.Security.EscapeOutput -- static SVG.
			echo Icons::get( 'pause', 'imgp__icon--pause' ); // phpcs:ignore WordPress.Security.EscapeOutput -- static SVG.
			?>
			<?php if ( '' !== $label ) : ?>
				<span class="imgp__play-label"><?php echo esc_html( $label ); ?></span>
			<?php endif; ?>
		</button>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * @param array<string, mixed> $config Effective settings.
	 */
	private function part_meta( Track $track, array $config ): string {
		// In a list, a first track without one leaves its place for the next.
		$show_artist = $config['show_artist'] && ( $this->in_list || '' !== $track->artist );
		$show_title  = $config['show_title'] && ( $this->in_list || '' !== $track->title );

		if ( ! $show_artist && ! $show_title ) {
			return '';
		}

		ob_start();
		?>
		<div class="imgp__meta">
			<?php if ( $show_artist ) : ?>
				<span class="imgp__artist"><?php echo esc_html( $track->artist ); ?></span>
			<?php endif; ?>
			<?php if ( $show_title ) : ?>
				<span class="imgp__title"><?php echo esc_html( $track->title ); ?></span>
			<?php endif; ?>
		</div>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * Skip, speed, download and volume — everything that sits to the trailing side.
	 *
	 * @param array<string, mixed> $config Effective settings.
	 * @param string               $logo   The brand mark, already escaped.
	 */
	private function part_controls( Track $track, array $config, string $logo = '' ): string {
		ob_start();
		?>
		<div class="imgp__controls">
			<?php if ( $config['show_skip'] ) : ?>
				<button
					type="button"
					class="imgp__skip imgp__skip--back"
					aria-label="<?php echo esc_attr( sprintf( /* translators: %d: number of seconds */ __( 'Rewind %d seconds', 'imagina-player' ), (int) $config['skip_seconds'] ) ); ?>"
				><?php echo Icons::get( 'back' ); // phpcs:ignore WordPress.Security.EscapeOutput -- static SVG. ?></button>
				<button
					type="button"
					class="imgp__skip imgp__skip--forward"
					aria-label="<?php echo esc_attr( sprintf( /* translators: %d: number of seconds */ __( 'Forward %d seconds', 'imagina-player' ), (int) $config['skip_seconds'] ) ); ?>"
				><?php echo Icons::get( 'forward' ); // phpcs:ignore WordPress.Security.EscapeOutput -- static SVG. ?></button>
			<?php endif; ?>

			<?php if ( $config['show_speed'] ) : ?>
				<button
					type="button"
					class="imgp__speed"
					aria-label="<?php echo esc_attr( __( 'Playback speed', 'imagina-player' ) . ': 1×' ); ?>"
				>1&times;</button>
			<?php endif; ?>

			<?php if ( $config['show_download'] ) : ?>
				<a
					class="imgp__download"
					href="<?php echo esc_url( '' !== $track->download_url ? $track->download_url : $track->src ); ?>"
					download
					aria-label="<?php esc_attr_e( 'Download', 'imagina-player' ); ?>"
				><?php echo Icons::get( 'download' ); // phpcs:ignore WordPress.Security.EscapeOutput -- static SVG. ?></a>
			<?php endif; ?>

			<?php if ( $config['show_volume'] ) : ?>
				<div class="imgp__volume">
					<button
						type="button"
						class="imgp__mute"
						aria-label="<?php esc_attr_e( 'Mute', 'imagina-player' ); ?>"
						aria-pressed="false"
					>
						<?php
						echo Icons::get( 'volume', 'imgp__icon--volume' ); // phpcs:ignore WordPress.Security.EscapeOutput -- static SVG.
						echo Icons::get( 'muted', 'imgp__icon--muted' ); // phpcs:ignore WordPress.Security.EscapeOutput -- static SVG.
						?>
					</button>
					<input
						class="imgp__volume-slider"
						type="range"
						min="0"
						max="1"
						step="0.01"
						value="1"
						aria-label="<?php esc_attr_e( 'Volume', 'imagina-player' ); ?>"
					/>
				</div>
			<?php endif; ?>

			<?php if ( ! $track->is_video() && ! empty( $config['show_more'] ) ) : ?>
				<?php
				/*
				 * A sleep timer, bookmarks and a link to the moment, in a
				 * menu of their own: three things a listener wants now and
				 * then, which would be three more buttons on the bar. A video
				 * has its gear for the same purpose.
				 */
				?>
				<span class="imgp__more-wrap">
					<button
						type="button"
						class="imgp__more"
						aria-label="<?php esc_attr_e( 'More', 'imagina-player' ); ?>"
						aria-haspopup="menu"
						aria-expanded="false"
					><?php echo Icons::get( 'more' ); // phpcs:ignore WordPress.Security.EscapeOutput -- static SVG. ?></button>
					<span class="imgp__more-menu imgp__menu" role="menu" hidden></span>
				</span>
			<?php endif; ?>

			<?php echo $logo; // phpcs:ignore WordPress.Security.EscapeOutput -- built by part_logo(), which escapes. ?>
		</div>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * Whether a background was chosen for a skin with no room of its own
	 * round it: the button and the waveform touched the edges of the colour.
	 *
	 * @param array<string, mixed> $config Effective settings.
	 */
	private static function needs_box( array $config, string $skin, Track $track ): bool {
		return ! $track->is_video()
			&& ! in_array( (string) $config['background'], array( '', 'transparent' ), true )
			&& ! in_array( $skin, array( 'card', 'pill', 'button' ), true );
	}

	/**
	 * What the browser is told about a station: how to ask what it is playing,
	 * and where else it is broadcast.
	 *
	 * @param array<string, mixed> $atts Sanitised attributes.
	 * @return array<string, string>
	 */
	public static function station( Track $track, array $atts ): array {
		// In an editor's preview nobody is listening, and the station is not
		// asked for the sake of a picture.
		$ask = $atts['showSong'] && ! Stats::previewing();

		return array_filter(
			array(
				'token'  => $ask ? Station::token( $track->src ) : '',
				'file'   => $ask ? Station::file_url( $track->src ) : '',
				'backup' => (string) $atts['backup'],
			)
		);
	}

	/**
	 * A station's place for the bar it has no use for: that it is live, and
	 * what is playing once somebody knows.
	 *
	 * @param bool $says Whether this station has been heard to say it: its
	 *                   room is kept, and the page does not move when it does.
	 */
	private function part_live( bool $says ): string {
		return '<div class="imgp__live"><span class="imgp__live-badge"><i class="imgp__live-bars" aria-hidden="true"><b></b><b></b><b></b></i><span class="imgp__live-state">'
			. esc_html__( 'Live', 'imagina-player' )
			. '</span></span><span class="imgp__song">' . ( $says ? '&nbsp;' : '' ) . '</span></div>';
	}

	/**
	 * The button that carries the station on in a small window.
	 *
	 * @param array<string, mixed> $atts Sanitised attributes.
	 */
	private function part_popout( Track $track, array $atts ): string {
		// Not in a list of stations: the window would go on with the first of
		// them, whichever is playing here.
		$url = $atts['popup'] && ! $this->in_list && $track->is_station() ? Popup::url( $atts ) : '';

		return '' === $url ? '' : sprintf(
			'<button type="button" class="imgp__popout" data-url="%1$s" aria-label="%2$s" title="%2$s">%3$s</button>',
			esc_url( $url ),
			esc_attr__( 'Listen in a small window', 'imagina-player' ),
			Icons::get( 'popout' )
		);
	}

	private function peaks_payload( Track $track, array $config, string $skin ): array {
		// A video never gets peaks — no waveform is drawn over it, so measuring
		// one would be a download and a decode for nothing. The resolved skin,
		// for the same reason as in part_scrubber().
		if ( $track->is_video() || $track->is_station() || ! Skins::uses_waveform( $skin ) ) {
			return array(
				'peaks'       => '',
				'token'       => '',
				'can_compute' => false,
				'duration'    => 0.0,
			);
		}

		$key = $track->peaks_key();

		if ( '' === $key ) {
			return array(
				'peaks'       => '',
				'token'       => '',
				'can_compute' => false,
				'duration'    => 0.0,
			);
		}

		$record = $this->peaks->get( $key );

		if ( is_array( $record ) ) {
			return array(
				'peaks'       => (string) $record['peaks'],
				'token'       => '',
				'can_compute' => false,
				'duration'    => (float) $record['duration'],
			);
		}

		// Nothing cached: try to get the server to do the work out of band, and
		// let the browser fill in meanwhile if the site allows it.
		if ( $track->attachment_id > 0 ) {
			PeaksRepository::schedule_generation( $track->attachment_id );
		}

		$token = $track->is_stream() ? '' : self::peaks_token( $key );

		return array(
			'peaks'       => '',
			'token'       => $token,
			'can_compute' => '' !== $token,
			'duration'    => 0.0,
		);
	}

	/**
	 * Leave for a visitor's browser to measure one file, when the site lets
	 * them. Each file has its own: with the first one's, what a browser
	 * measured for the second track of a list was stored as the first's.
	 */
	public static function peaks_token( string $key ): string {
		return '' !== $key && ! empty( Settings::peaks_settings()['client_fallback'] )
			? PeaksToken::create( $key, PeaksRepository::resolution() )
			: '';
	}

	/**
	 * Sanitised attributes, with the file the post's custom field names in
	 * place of the block's own when the block names such a field.
	 *
	 * @param array<string, mixed> $raw_atts Unsanitised attributes.
	 * @return array<string, mixed>
	 */
	public static function resolve( array $raw_atts, ?int $post_id = null ): array {
		$atts = Attributes::sanitize( $raw_atts );

		if ( '' === DynamicSource::key( $atts ) ) {
			return $atts;
		}

		return DynamicSource::apply( $atts, $post_id ?? DynamicSource::current_post_id() );
	}

	/**
	 * Editors need to see why nothing rendered; visitors should see nothing.
	 *
	 * @param string $field The custom field the block takes its file from,
	 *                      when it does: a block in a template shows this in
	 *                      the editor, where there is no post to read from.
	 */
	private function render_placeholder( string $field = '' ): string {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return '';
		}

		if ( '' !== $field ) {
			return sprintf(
				'<div class="imgp imgp--empty imgp--dynamic"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: the name of a custom field. */
						__( 'Imagina Player: the file comes from the custom field “%s” of the post this block is shown on. This one has none, so visitors see nothing here.', 'imagina-player' ),
						$field
					)
				)
			);
		}

		return sprintf(
			'<div class="imgp imgp--empty"><p>%s</p></div>',
			esc_html__( 'Imagina Player: no audio file selected.', 'imagina-player' )
		);
	}

	/** Where in the file something is, which may well be its first second. */
	private function moment( float $seconds ): string {
		return $seconds < 1 ? '0:00' : $this->format_time( floor( $seconds ) );
	}

	public function format_time( float $seconds ): string {
		if ( $seconds <= 0 ) {
			return '--:--';
		}

		$seconds = (int) round( $seconds );
		$hours   = intdiv( $seconds, 3600 );
		$minutes = intdiv( $seconds % 3600, 60 );
		$rest    = $seconds % 60;

		if ( $hours > 0 ) {
			return sprintf( '%d:%02d:%02d', $hours, $minutes, $rest );
		}

		return sprintf( '%d:%02d', $minutes, $rest );
	}
}
