<?php
/**
 * The three players as Elementor widgets.
 *
 * Elementor keeps a widget's settings in its own shape, and the renderer takes
 * the block's attributes; every choice a widget offers has to arrive at the
 * renderer as the attribute it stands for. That mapping is the whole of what
 * can go wrong here, and it is checked choice by choice, with Elementor's
 * base classes stood in for so the widgets can be built without it.
 *
 * On a real Elementor 4.4 the same widgets registered, rendered on a page and
 * enqueued the front end; that run is in the changelog, and this is what
 * keeps it true.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/elementor-stubs.php';

use ImaginaPlayer\Integrations\Elementor\AudioWidget;
use ImaginaPlayer\Integrations\Elementor\Integration;
use ImaginaPlayer\Integrations\Elementor\PlaylistWidget;
use ImaginaPlayer\Integrations\Elementor\VideoWidget;
use ImaginaPlayer\Player\Attributes;

$failures = 0;
function check( string $label, bool $ok, string $detail = '' ): void {
	global $failures;
	if ( ! $ok ) { $failures++; }
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : "  [{$detail}]" ) . PHP_EOL;
}

$GLOBALS['stub_posts'] = array(
	77 => array( 'type' => 'attachment', 'mime' => 'audio/mpeg', 'url' => 'https://example.test/uploads/track.mp3', 'title' => 'Track' ),
	78 => array( 'type' => 'attachment', 'mime' => 'image/jpeg', 'url' => 'https://example.test/uploads/cover.jpg', 'title' => 'Cover' ),
	79 => array( 'type' => 'attachment', 'mime' => 'video/mp4', 'url' => 'https://example.test/uploads/clip.mp4', 'title' => 'Clip' ),
);

echo '# Registration' . PHP_EOL;

$integration = new Integration();
$widgets     = new Elementor\Widgets_Manager();
$elements    = new Elementor\Elements_Manager();

define( 'ELEMENTOR_VERSION', '3.5.0' );

$integration->register_category( $elements );
$integration->register_widgets( $widgets );

check( 'a category of its own', isset( $elements->categories['imagina-player'] ) && '' !== ( $elements->categories['imagina-player']['title'] ?? '' ) );
check( 'three widgets', array( 'imagina-audio-player', 'imagina-video-player', 'imagina-playlist' ) === array_keys( $widgets->registered ), implode( ',', array_keys( $widgets->registered ) ) );

foreach ( $widgets->registered as $name => $widget ) {
	check( "{$name} sits in that category and needs the front-end bundle", array( 'imagina-player' ) === $widget->get_categories() && array( 'imagina-player' ) === $widget->get_script_depends() && array( 'imagina-player' ) === $widget->get_style_depends() );
}

echo PHP_EOL . '# The panel each one shows' . PHP_EOL;

$audio_controls = $widgets->registered['imagina-audio-player']->get_controls();
$video_controls = $widgets->registered['imagina-video-player']->get_controls();
$list_controls  = $widgets->registered['imagina-playlist']->get_controls();

check( 'the audio widget offers the library, an address, or a custom field', array( 'library', 'url', 'field' ) === array_keys( $audio_controls['source']['options'] ?? array() ) );
check( 'its library picker offers audio and video files', array( 'audio', 'video' ) === ( $audio_controls['media']['media_types'] ?? array() ) );
check( 'the address takes a dynamic tag', true === ( $audio_controls['url']['dynamic']['active'] ?? false ) );
check( 'and so does the title', true === ( $audio_controls['title']['dynamic']['active'] ?? false ) );
check( 'every audio switch is a three-way choice', array() === array_diff( array_keys( AudioWidget::SWITCHES ), array_keys( $audio_controls ) ) && array( '', 'yes', 'no' ) === array_keys( $audio_controls['showSpeed']['options'] ?? array() ) );
check( 'the video widget offers subtitles, chapters and calls to action as lists', 'repeater' === ( $video_controls['tracks']['type'] ?? '' ) && 'repeater' === ( $video_controls['chapters']['type'] ?? '' ) && 'repeater' === ( $video_controls['layers']['type'] ?? '' ) );
check( 'every video switch is offered', array() === array_diff( array_keys( VideoWidget::SWITCHES ), array_keys( $video_controls ) ) );
check( 'the playlist widget is a list of tracks with a layout and a preset', 'repeater' === ( $list_controls['items']['type'] ?? '' ) && array( 'list', 'grid', 'side', 'rail', 'slider' ) === array_keys( $list_controls['layout']['options'] ?? array() ) && isset( $list_controls['preset'] ) );
check( 'the preset choices are the site’s presets', array_key_exists( 'default', $audio_controls['preset']['options'] ?? array() ) );
check( 'the skins offered to a video are the video skins', array( '', 'theater', 'minimal', 'stacked' ) === array_keys( $video_controls['skin']['options'] ?? array() ), implode( ',', array_keys( $video_controls['skin']['options'] ?? array() ) ) );

echo PHP_EOL . '# What the audio widget’s choices become' . PHP_EOL;

$audio = new AudioWidget();

$said = $audio->attributes_from( array(
	'tracks'   => array( array( 'label' => 'Español', 'srclang' => 'es', 'src' => array( 'url' => 'https://example.test/es.vtt' ) ) ),
	'chapters' => array( array( 'start' => '1:30', 'title' => 'Tema' ) ),
) );
check( 'an audio offers a transcript and chapters too', 'repeater' === ( $audio_controls['tracks']['type'] ?? '' ) && 'repeater' === ( $audio_controls['chapters']['type'] ?? '' ) );
check( 'and hands them on', 'https://example.test/es.vtt' === ( $said['tracks'][0]['src'] ?? '' ) && 'Tema' === ( $said['chapters'][0]['title'] ?? '' ) );

$from_library = $audio->attributes_from( array(
	'source'        => 'library',
	'media'         => array( 'id' => 77, 'url' => 'https://example.test/uploads/track.mp3' ),
	'title'         => 'Chosen title',
	'artist'        => 'Somebody',
	'thumbnail'     => array( 'id' => 78, 'url' => 'https://example.test/uploads/cover.jpg' ),
	'download_url'  => array( 'url' => 'https://example.test/get.mp3' ),
	'autoplay'      => 'yes',
	'loop'          => '',
	'start_time'    => '12',
	'preset'        => 'default',
	'skin'          => 'card',
	'accent'        => '#ff0000',
	'border_radius' => '12',
	'showSpeed'     => 'yes',
	'showDownload'  => 'no',
	'showTitle'     => '',
	'skip_seconds'  => '30',
	'layers'        => array(
		array( '_id' => 'a', 'type' => 'cta', 'at' => '50', 'until' => '0', 'title' => 'Halfway', 'button' => 'Go', 'url' => array( 'url' => 'https://example.test/go' ), 'new_tab' => 'yes', 'skip' => 'yes' ),
		array( '_id' => 'b', 'type' => 'email', 'at' => '10', 'title' => 'Sign up', 'list' => 'news', 'consent' => 'I agree', 'thanks' => 'Thanks' ),
	),
) );

check( 'a library file is the attachment, by id and address', 77 === $from_library['attachmentId'] && 'https://example.test/uploads/track.mp3' === $from_library['src'] );
check( 'the title and artist as typed', 'Chosen title' === $from_library['title'] && 'Somebody' === $from_library['artist'] );
check( 'the cover as an image', 78 === $from_library['thumbnailId'] && 'https://example.test/uploads/cover.jpg' === $from_library['thumbnail'] );
check( 'the download address', 'https://example.test/get.mp3' === $from_library['downloadUrl'] );
check( 'a switch on is true, a switch off is false', true === $from_library['autoplay'] && false === $from_library['loop'] );
check( 'a start time as seconds', 12.0 === $from_library['startTime'] );
check( 'the preset, skin and accent', 'default' === $from_library['preset'] && 'card' === $from_library['skin'] && '#ff0000' === $from_library['accent'] );
check( 'a radius in pixels', '12px' === $from_library['borderRadius'], (string) $from_library['borderRadius'] );
check( 'three-way choices: show, hide, and the preset’s', 'yes' === $from_library['showSpeed'] && 'no' === $from_library['showDownload'] && '' === $from_library['showTitle'] );
check( 'skip seconds as text, as the block stores it', '30' === $from_library['skipSeconds'] );
check( 'a call to action in the renderer’s shape', 'cta' === ( $from_library['layers'][0]['type'] ?? '' ) && 50 === ( $from_library['layers'][0]['at'] ?? 0 ) && 'https://example.test/go' === ( $from_library['layers'][0]['url'] ?? '' ) && true === ( $from_library['layers'][0]['newTab'] ?? false ) );
check( 'and an email gate with its list', 'email' === ( $from_library['layers'][1]['type'] ?? '' ) && 'news' === ( $from_library['layers'][1]['list'] ?? '' ) );

$radio = Attributes::sanitize( $audio->attributes_from( array( 'source' => 'url', 'url' => 'https://radio.example.test/live', 'station' => 'yes', 'show_song' => 'yes', 'backup' => 'https://b.example.test/live', 'popup' => 'yes' ) ) );
check( 'a radio station, with its song, its other address and its window', true === $radio['station'] && true === $radio['showSong'] && 'https://b.example.test/live' === $radio['backup'] && true === $radio['popup'] );
check( 'and only when it says so', false === $from_library['station'] && false === $from_library['popup'] );
check( 'asked about once it is a station', array( 'station' => 'yes' ) === ( $audio_controls['backup']['condition'] ?? null ) && 'yes' === ( $audio_controls['show_song']['default'] ?? '' ) );

$taste = Attributes::sanitize( $audio->attributes_from( array( 'access_rule' => 'logged_in', 'sample_seconds' => '30', 'sample_start' => '45', 'sample_url' => array( 'url' => 'https://example.test/trailer.mp3' ) ) ) );
check( 'what everybody else may play of a closed one: seconds, from where, or another file', 30 === $taste['sampleSeconds'] && 45 === $taste['sampleStart'] && 'https://example.test/trailer.mp3' === $taste['sampleSrc'] );
check( 'asked only once it is closed, and a list has no single file for it', array( 'access_rule!' => '' ) === ( $audio_controls['sample_seconds']['condition'] ?? null ) && isset( $list_controls['sample_seconds'], $list_controls['sample_start'] ) && ! isset( $list_controls['sample_url'] ) );
check( 'and the list hands them on', 20 === ( ( new PlaylistWidget() )->attributes_from( array( 'access_rule' => 'logged_in', 'sample_seconds' => '20' ) )['sampleSeconds'] ?? 0 ) );

$sane = Attributes::sanitize( $from_library );
check( 'and the renderer’s own sanitiser accepts all of it', 77 === $sane['attachmentId'] && 'card' === $sane['skin'] && 'yes' === $sane['showSpeed'] && 2 === count( $sane['layers'] ) && '12px' === $sane['borderRadius'] );

$from_url = $audio->attributes_from( array( 'source' => 'url', 'url' => array( 'url' => 'https://cdn.example.test/a.mp3' ), 'media' => array( 'id' => 77, 'url' => 'x' ) ) );
check( 'an address is used when chosen, and the library file left alone', 'https://cdn.example.test/a.mp3' === $from_url['src'] && 0 === $from_url['attachmentId'] );

$from_tag = $audio->attributes_from( array( 'source' => 'url', 'url' => 'https://cdn.example.test/from-a-dynamic-tag.mp3' ) );
check( 'a dynamic tag that hands over a plain string is an address too', 'https://cdn.example.test/from-a-dynamic-tag.mp3' === $from_tag['src'] );

$from_field = $audio->attributes_from( array( 'source' => 'field', 'source_field' => 'audio_url', 'media' => array( 'id' => 77, 'url' => 'x' ) ) );
check( 'a custom field is named and nothing else is used', 'audio_url' === $from_field['sourceField'] && '' === $from_field['src'] && 0 === $from_field['attachmentId'] );

$empty = $audio->attributes_from( array() );
check( 'nothing chosen is nothing, not an error', '' === $empty['src'] && 0 === $empty['attachmentId'] && '' === $empty['borderRadius'] && array() === $empty['layers'] );

echo PHP_EOL . '# What the video widget’s choices become' . PHP_EOL;

$video = new VideoWidget();

$vid = $video->attributes_from( array(
	'source'             => 'url',
	'url'                => array( 'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ' ),
	'poster'             => array( 'id' => 78, 'url' => 'https://example.test/uploads/cover.jpg' ),
	'aspect_ratio'       => '4:3',
	'muted'              => 'yes',
	'hide_after'         => '1500',
	'poster_fit'         => 'contain',
	'caption_size'       => 'large',
	'videoProviderBare'  => 'no',
	'videoCaptionsOn'    => 'yes',
	'tracks'             => array( array( '_id' => 't', 'label' => 'Español', 'srclang' => 'es', 'src' => array( 'url' => 'https://example.test/es.vtt' ), 'default' => 'yes' ) ),
	'chapters'           => array( array( '_id' => 'c', 'start' => '1:30', 'title' => 'Second part' ) ),
) );

check( 'the address and the poster', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ' === $vid['src'] && 78 === $vid['posterId'] );
check( 'the ratio, the muting and the delay', '4:3' === $vid['aspectRatio'] && true === $vid['muted'] && '1500' === $vid['videoHideAfter'] );
check( 'the poster fit and subtitle size', 'contain' === $vid['videoPosterFit'] && 'large' === $vid['videoCaptionSize'] );
check( 'the provider interface switch and subtitles-on', 'no' === $vid['videoProviderBare'] && 'yes' === $vid['videoCaptionsOn'] );
check( 'a subtitle track in the renderer’s shape', 'es' === ( $vid['tracks'][0]['srclang'] ?? '' ) && 'https://example.test/es.vtt' === ( $vid['tracks'][0]['src'] ?? '' ) && true === ( $vid['tracks'][0]['default'] ?? false ) );
check( 'a chapter with its start as typed', '1:30' === ( $vid['chapters'][0]['start'] ?? '' ) && 'Second part' === ( $vid['chapters'][0]['title'] ?? '' ) );

$vsane = Attributes::sanitize( $vid );
check( 'and the sanitiser keeps them', 1 === count( $vsane['tracks'] ) && 90.0 === ( $vsane['chapters'][0]['start'] ?? 0 ) && 'no' === $vsane['videoProviderBare'], json_encode( $vsane['chapters'] ) );

$choices = $video->attributes_from( array(
	'quality_label' => '1080p',
	'sources'       => array(
		array( 'label' => '720p', 'file' => array( 'id' => 88, 'url' => 'https://example.test/uploads/clase-720.mp4' ) ),
		array( 'label' => '480p', 'file' => array( 'id' => 0, 'url' => '' ), 'url' => array( 'url' => 'https://cdn.example.test/clase-480.mp4' ) ),
	),
	'audio_label'   => 'Español',
	'audio_tracks'  => array(
		array( 'label' => 'English', 'srclang' => 'en', 'url' => array( 'url' => 'https://cdn.example.test/en.mp3' ) ),
	),
) );
check( 'other qualities: the library’s file by number, or an address', 88 === ( $choices['sources'][0]['id'] ?? 0 ) && 'https://cdn.example.test/clase-480.mp4' === ( $choices['sources'][1]['src'] ?? '' ) && '1080p' === $choices['qualityLabel'] );
check( 'and soundtracks with their language', 'en' === ( $choices['audioTracks'][0]['srclang'] ?? '' ) && 'Español' === $choices['audioLabel'] );
check( 'which the sanitiser keeps', 2 === count( Attributes::sanitize( $choices )['sources'] ) && 1 === count( Attributes::sanitize( $choices )['audioTracks'] ) );

echo PHP_EOL . '# What the playlist widget’s choices become' . PHP_EOL;

$list = new PlaylistWidget();

$items = $list->attributes_from( array(
	'heading' => 'Album',
	'layout'  => 'grid',
	'preset'  => 'default',
	'items'   => array(
		array( '_id' => '1', 'media' => array( 'id' => 77, 'url' => 'https://example.test/uploads/track.mp3' ), 'title' => 'One' ),
		array( '_id' => '2', 'media' => array( 'id' => 0, 'url' => '' ), 'url' => array( 'url' => 'https://cdn.example.test/two.mp3' ), 'title' => 'Two', 'artist' => 'B' ),
		array( '_id' => '3', 'title' => 'Nothing chosen' ),
	),
) );

check( 'a library track by id', 77 === ( $items['items'][0]['id'] ?? 0 ) );
check( 'a track by address when no file is chosen', 'https://cdn.example.test/two.mp3' === ( $items['items'][1]['src'] ?? '' ) && 'B' === ( $items['items'][1]['artist'] ?? '' ) );
check( 'a row with neither is dropped', 2 === count( $items['items'] ) );
check( 'the heading and the layout', 'Album' === $items['heading'] && 'grid' === $items['layout'] );
check( 'a heading at the level it had', 3 === $items['headingLevel'] && 2 === $list->attributes_from( array( 'heading_level' => '2' ) )['headingLevel'] );

$read = $list->attributes_from( array( 'items' => array( array(
	'media'     => array( 'id' => 77, 'url' => 'https://example.test/uploads/track.mp3' ),
	'subtitles' => array( 'url' => 'https://example.test/uploads/track.vtt' ),
	'srclang'   => 'es',
	'chapters'  => "0:00 Intro\n1:30 Tema",
) ) ) )['items'][0];
check( 'each track with its own subtitles', 'https://example.test/uploads/track.vtt' === ( $read['tracks'][0]['src'] ?? '' ) && 'es' === ( $read['tracks'][0]['srclang'] ?? '' ), json_encode( $read ) );
check( 'and chapters, written one a line', array( '0:00', '1:30' ) === array_column( $read['chapters'], 'start' ) && 'Tema' === ( $read['chapters'][1]['title'] ?? '' ), json_encode( $read ) );
check( 'and a track without them has none', array() === $items['items'][0]['tracks'] && array() === $items['items'][0]['chapters'] );
$course = $list->attributes_from( array( 'course' => 'yes', 'course_sequential' => 'yes' ) );
check( 'a course, one lesson at a time', true === $course['course'] && true === $course['courseSequential'] );
check( 'named after the widget, so lessons can come and go', 'el3f9a2c1' === $course['courseKey'] );
check( 'and a list that is not one', false === $list->attributes_from( array() )['course'] );
check( 'an unknown layout falls back to the list', 'list' === $list->attributes_from( array( 'layout' => 'carousel' ) )['layout'] );

echo PHP_EOL . '# And they render' . PHP_EOL;

$audio_html = $audio->render_to_string( array( 'source' => 'library', 'media' => array( 'id' => 77, 'url' => 'https://example.test/uploads/track.mp3' ), 'title' => 'Rendered' ) );
check( 'the audio widget renders the real player', str_contains( $audio_html, 'data-imagina-player=' ) && str_contains( $audio_html, 'imgp--audio' ) && str_contains( $audio_html, 'Rendered' ) );
check( 'inside the same wrapper the block uses, marked as Elementor’s', str_contains( $audio_html, 'class="imgp-block imgp-block--elementor"' ) );

$video_html = $video->render_to_string( array( 'source' => 'url', 'url' => array( 'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ' ) ) );
check( 'the video widget renders a video player for a YouTube address', str_contains( $video_html, 'imgp--video' ) && str_contains( $video_html, 'dQw4w9WgXcQ' ) );

$list_html = $list->render_to_string( array( 'items' => array( array( 'media' => array( 'id' => 77, 'url' => 'https://example.test/uploads/track.mp3' ), 'title' => 'One' ) ) ) );
check( 'the playlist widget renders a playlist', str_contains( $list_html, 'imgp-playlist' ) );

$fills = $list->attributes_from( array( 'source' => 'posts', 'post_type' => 'post', 'terms' => array( '7', '8' ), 'number' => 4, 'order' => 'old', 'field' => 'audio', 'items' => array( array( 'title' => 'Left from before' ) ) ) );
check( 'or a list that fills itself with posts', 'posts' === $fills['source'] && 'post' === $fills['postType'] && array( 7, 8 ) === array_map( 'intval', $fills['terms'] ) && 4 === (int) $fills['number'] && 'old' === $fills['order'] && 'audio' === $fills['field'] );
$fills = $list->attributes_from( array( 'source' => 'feed', 'feed' => array( 'url' => 'https://show.example.com/feed' ) ) );
check( 'or with a podcast', 'feed' === $fills['source'] && 'https://show.example.com/feed' === $fills['feed'] );
check( 'each choice shown only where it means something', array( 'source' => '' ) === ( $list_controls['items']['condition'] ?? null ) && array( 'source' => 'feed' ) === ( $list_controls['feed']['condition'] ?? null ) && array( 'source' => 'posts' ) === ( $list_controls['terms']['condition'] ?? null ) );

echo PHP_EOL . '# The play-button-only skin' . PHP_EOL;

check( 'its background has a control of its own, beside the icon’s', 'color' === ( $audio_controls['button_color']['type'] ?? '' ) && array( 'skin' => 'button' ) === ( $audio_controls['button_color']['condition'] ?? null ) && 'Button background' === $audio_controls['button_color']['label'] && 'Icon colour' === ( $audio_controls['button_icon_color']['label'] ?? '' ) );
$keys = array_keys( $audio_controls );
check( 'placed before the icon’s', array_search( 'button_color', $keys, true ) + 1 === array_search( 'button_icon_color', $keys, true ) );
check( 'and the accent and corner radius, which it does not use, are hidden', array( 'skin!' => 'button' ) === ( $audio_controls['accent']['condition'] ?? null ) && array( 'skin!' => 'button' ) === ( $audio_controls['border_radius']['condition'] ?? null ) );
check( 'as are the controls and skipping, which it has none of', array( 'skin!' => 'button' ) === ( $audio_controls['controls_section']['condition'] ?? null ) && array( 'skin!' => 'button' ) === ( $audio_controls['skip_section']['condition'] ?? null ) );

$radio  = array( 'source' => 'url', 'url' => array( 'url' => 'https://radio.example.test/live' ), 'title' => 'Radio' );
$button = $audio->render_to_string( $radio + array( 'skin' => 'button', 'button_color' => '#7c3aed' ) );
check( 'the background chosen is the button’s colour', str_contains( $button, 'imgp--skin-button' ) && str_contains( $button, '--imgp-accent:#7c3aed' ) );
$both = $audio->render_to_string( $radio + array( 'skin' => 'button', 'button_color' => '#7c3aed', 'accent' => '#0e7490' ) );
check( 'over an accent saved before', str_contains( $both, '--imgp-accent:#7c3aed' ) && ! str_contains( $both, '#0e7490' ) );
$earlier = $audio->render_to_string( $radio + array( 'skin' => 'button', 'accent' => '#0e7490' ) );
check( 'a button drawn in 1.58.1 with the accent keeps its colour, hidden control and all', str_contains( $earlier, '--imgp-accent:#0e7490' ) );
$wave = $audio->render_to_string( $radio + array( 'skin' => 'wave', 'button_color' => '#7c3aed', 'accent' => '#0e7490' ) );
check( 'another skin keeps the accent, whatever a button was once given', str_contains( $wave, '--imgp-accent:#0e7490' ) && ! str_contains( $wave, '#7c3aed' ) );
$film = $video->render_to_string( array( 'source' => 'url', 'url' => array( 'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ' ), 'accent' => '#0e7490' ) );
check( 'and the video widget its accent, which no skin of its hides', str_contains( $film, '--imgp-accent:#0e7490' ) );

$GLOBALS['stub_caps'] = array();
check( 'an empty widget prints nothing for visitors', '' === $audio->render_to_string( array() ) );
unset( $GLOBALS['stub_caps'] );

echo PHP_EOL . '# Nothing runs without Elementor' . PHP_EOL;

check( 'the widgets are registered only through Elementor’s own hook', str_contains( (string) file_get_contents( dirname( __DIR__ ) . '/src/Integrations/Elementor/Integration.php' ), "'elementor/widgets/register'" ) );
check( 'and the preview frame is given the front-end bundle', str_contains( (string) file_get_contents( dirname( __DIR__ ) . '/src/Integrations/Elementor/Integration.php' ), "'elementor/preview/enqueue_scripts'" ) );

echo PHP_EOL . ( $failures ? "{$failures} FAILURE(S)" : 'All Elementor checks passed.' ) . PHP_EOL;
exit( $failures ? 1 : 0 );
