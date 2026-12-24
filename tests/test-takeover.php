<?php
/**
 * Another plugin's players, played by this one once that one is off.
 *
 * What is read here is what Radio Player 2.0.91 and HTML5 Audio Player 2.11.1
 * wrote on a real WordPress, from their own screens and their own blocks: a
 * station that is a recording from the library, "Audio Title" and "Author
 * Name" where nobody wrote anything, a gradient for a colour. On that same
 * WordPress their pages were opened with them, and then without.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/browser.php';
require __DIR__ . '/elementor-stubs.php';

use ImaginaPlayer\Integrations\Elementor\Html5AudioPlayerStandIn;
use ImaginaPlayer\Integrations\Elementor\RadioPlayerStandIn;
use ImaginaPlayer\Render\PlaylistRenderer;
use ImaginaPlayer\Render\PlayerRenderer;
use ImaginaPlayer\Rest\TakeoverController;
use ImaginaPlayer\Takeover\Html5AudioPlayer;
use ImaginaPlayer\Takeover\Made;
use ImaginaPlayer\Takeover\RadioPlayer;
use ImaginaPlayer\Takeover\Takeover;

$failures = 0;

function check( string $label, bool $ok, string $detail = '' ): void {
	global $failures;
	if ( ! $ok ) { $failures++; }
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : "  [{$detail}]" ) . PHP_EOL;
}

/* ---- What of WordPress this needs --------------------------------------- */

function is_serialized( $data ) { return is_string( $data ) && 1 === preg_match( '/^(a|O|s|i|b|d):/', $data ); }
function attachment_url_to_postid( $url ) { return $GLOBALS['library'][ $url ] ?? 0; }

function serialize_block( $block ) {
	$json = strtr( (string) json_encode( (object) $block['attrs'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), array( '--' => '\\u002d\\u002d', '<' => '\\u003c', '>' => '\\u003e', '&' => '\\u0026' ) );
	return "<!-- wp:{$block['blockName']} {$json} /-->";
}

function get_shortcode_regex( $tags ) { return '\[(\[?)(' . implode( '|', $tags ) . ')(?![\w-])([^\]]*)\](\]?)'; }

function shortcode_parse_atts( $text ) {
	preg_match_all( '/([\w-]+)\s*=\s*(?:"([^"]*)"|([^\s"]+))/', (string) $text, $found, PREG_SET_ORDER );
	$atts = array();
	foreach ( $found as $one ) { $atts[ $one[1] ] = '' !== ( $one[2] ?? '' ) ? $one[2] : ( $one[3] ?? '' ); }
	return $atts;
}

class WP_Block_Type_Registry {
	public static function get_instance() { static $one; return $one ??= new self(); }
	public function is_registered( $name ) { return in_array( $name, $GLOBALS['registered'] ?? array(), true ); }
}

/** A database with their two tables in it. */
class Their_DB extends Stub_WPDB {
	public $posts    = 'wp_posts';
	public $postmeta = 'wp_postmeta';
	public $asked    = array();
	public function get_var( $query ) { return str_contains( $query, 'radio_player_players' ) && null !== $GLOBALS['radios'] ? 'wp_radio_player_players' : null; }
	public function get_results( $query, $output = null ) {
		$this->asked[] = $query;
		return match ( true ) {
			str_contains( $query, 'FROM wp_radio_player_players' ) => $GLOBALS['radios'] ?? array(),
			str_contains( $query, "post_type IN ( 'audioplayer'" ) => $GLOBALS['audios'],
			default => array_values( array_filter( $GLOBALS['written'], static function ( array $post ) use ( $query ): bool {
				preg_match_all( "/LIKE '%(.*?)%'/", $query, $traces );
				foreach ( $traces[1] as $trace ) { if ( str_contains( $post['content'], $trace ) ) { return true; } }
				return false;
			} ) ),
		};
	}
}

$GLOBALS['wpdb'] = new Their_DB();

/* ---- What they wrote ----------------------------------------------------- */

$mine  = 'https://example.test/wp-content/plugins/radio-player/assets/images/placeholder.png';
$radio = static fn( array $stations, array $more = array() ): array => $more + array(
	'id' => '', 'title' => 'Player Title', 'sticky' => '', 'status' => true, 'skin' => 'skin1', 'stations' => $stations, 'autoplay' => '', 'popup_icon' => '', 'playlist_icon' => '', 'volume_control' => true,
	'player_status' => true, 'show_artist' => '', 'show_artwork' => '', 'player_text' => 'Listen Live', 'width' => 350, 'width_mobile' => 320, 'border_radius' => 10,
	'bg_color' => 'linear-gradient(-225deg, #E3FDF5 0%, #FFE6FA 100%)', 'bg_image' => str_replace( 'placeholder', 'player-bg', $mine ), 'bg_type' => 'color', 'color_type' => 'solid', 'text_color' => '',
);
$row  = static fn( int $id, string $title, array $config, int $status = 1 ): array => array( 'id' => (string) $id, 'status' => (string) $status, 'title' => $title, 'config' => serialize( $config ) );
$live = array( 'title' => 'Radio Lab en vivo', 'stream' => 'https://radio.example.com/live', 'thumbnail' => $mine );

$GLOBALS['radios'] = array(
	$row( 1, 'Emisora de la mañana', $radio( array( $live ) ) ),
	$row( 2, 'Una grabación', $radio( array( array( 'title' => 'Entrevista', 'stream' => 'https://example.test/wp-content/uploads/ep-1.mp3', 'thumbnail' => $mine, 'source_type' => 'local' ) ) ) ),
	$row( 3, 'Tres', $radio( array( $live, array( 'title' => 'La otra', 'stream' => 'https://otra.example.com/live', 'thumbnail' => 'https://example.test/wp-content/uploads/otra.jpg' ) ), array( 'popup_icon' => true, 'volume_control' => '', 'bg_color' => '#0b1f3a', 'text_color' => '#ffffff', 'border_radius' => 24 ) ) ),
	$row( 4, 'Apagada', $radio( array( $live ) ), 0 ),
	$row( 5, 'Vacía', $radio( array( array( 'title' => 'Station Title', 'stream' => '', 'thumbnail' => $mine ) ) ) ),
	array( 'id' => '6', 'status' => '1', 'title' => 'Rota', 'config' => 'a:1:{s:3:"oops' ),
	array( 'id' => '7', 'status' => '1', 'title' => 'Con un objeto', 'config' => 'O:8:"stdClass":1:{s:8:"stations";a:0:{}}' ),
);

$audio = static fn( array $more ): array => $more + array(
	'h5ap_player_type' => 'opt-1', 'h5vp_default_audio' => 'https://example.test/wp-content/uploads/ep-2.mp3', 'title_sticky' => 'Audio Title', 'poster_sticky' => '', 'standard_skin' => 'default', 'title' => 'Audio Title', 'author' => 'Author Name',
	'sticky_poster' => '', 'hide_poster' => '', 'waveType' => 'equalizer', 'controls' => array( 'play', 'progress', 'current-time', 'mute', 'volume', 'settings' ), 'control_color' => '', 'width' => array( 'width' => '100', 'unit' => '%' ),
	'plp_align' => 'center', 'radius' => '10', 'autoplay' => '', 'muted' => '', 'repeat' => '0', 'preload' => 'metadata', 'enable_sticky' => '',
);

$GLOBALS['stub_meta'] = array(
	188 => array( '_h5ap_plyr' => $audio( array() ) ),
	189 => array( '_h5ap_plyr' => $audio( array( 'h5ap_player_type' => 'opt-3', 'title_sticky' => 'Suena abajo' ) ) ),
	191 => array( '_h5ap_plyr' => $audio( array( 'standard_skin' => 'wave', 'title' => 'El café de altura', 'author' => 'Ana Ruiz', 'primary_color' => '#ffcc33', 'controls' => array( 'play', 'download' ), 'repeat' => '1', 'autoplay' => '1', 'muted' => '1', 'preload' => 'none', 'hide_poster' => '1', 'width' => array( 'width' => '420', 'unit' => 'px' ), 'radius' => '18' ) ) ),
	192 => array( '_h5ap_plyr' => $audio( array( 'h5vp_default_audio' => 'https://drive.google.com/file/d/abc/view' ) ) ),
	300 => array( '_ahp_quick-audio-file' => 'https://example.test/wp-content/uploads/rapido.mp3' ),
	301 => array( '_ahp_quick-audio-file' => 'https://example.test/wp-content/uploads/cerrado.mp3' ),
);

$post = static fn( int $id, string $title, string $type = 'audioplayer', string $content = '' ): array => array( 'ID' => (string) $id, 'post_title' => $title, 'post_type' => $type, 'post_content' => $content );

$GLOBALS['audios'] = array(
	$post( 188, 'Episodio de prueba' ),
	$post( 189, 'Barra fija' ),
	$post( 190, 'Radio de bloque', 'radioplayer', '<!-- wp:h5ap/radio-player {"uniqueId":"h5ap3faa7072","source":"https://radio.example.com/live","poster":"https://example.test/wp-content/uploads/cover.jpg","title":"Radio Bloque FM"} /-->' ),
	$post( 191, 'Con de todo' ),
	$post( 192, 'En la nube' ),
	$post( 193, 'Sin nada' ),
);

$GLOBALS['library']    = array( 'https://example.test/wp-content/uploads/ep-2.mp3' => 77 );
$GLOBALS['stub_posts'] = array(
	77  => array( 'type' => 'attachment', 'mime' => 'audio/mpeg', 'url' => 'https://example.test/wp-content/uploads/ep-2.mp3', 'title' => 'Episodio dos' ),
	301 => array( 'status' => 'private' ),
);
$GLOBALS['written'] = array(
	array( 'ID' => 12, 'post_title' => 'Con shortcode', 'content' => 'Hola [radio_player id="1"]' ),
	array( 'ID' => 11, 'post_title' => '', 'content' => '<!-- wp:radio-player/radio-player {"id":1} /-->' ),
	array( 'ID' => 10, 'post_title' => 'Elementor', 'content' => '[{"widgetType":"radio_player"}]' ),
	array( 'ID' => 9, 'post_title' => 'Otra cosa', 'content' => 'La emisora radio_player' ),
);

/* -------------------------------------------------------------------------- */

echo '# Read from Radio Player' . PHP_EOL;

$from = new RadioPlayer();
$got  = $from->read();
$at   = static function ( int $id ) use ( &$got ): array { return $got[ $id ]['attributes'] ?? array(); };

check( 'a station is a station', array( 'src' => 'https://radio.example.com/live', 'title' => 'Radio Lab en vivo', 'station' => true ) === $at( 1 ), json_encode( $at( 1 ) ) );
check( 'with nothing said of what nobody chose there', Made::AUDIO === $got[1]['block'] && 'Emisora de la mañana' === $got[1]['title'] );
check( 'one that is a recording is an audio', 'Entrevista' === $at( 2 )['title'] && ! isset( $at( 2 )['station'] ) );
check( 'several are a list of stations', Made::LIST === $got[3]['block'] && true === $at( 3 )['stations'] && 2 === count( $at( 3 )['items'] ) );
check( 'each with its picture, and not the one that plugin puts', '' === $at( 3 )['items'][0]['thumbnail'] && str_ends_with( $at( 3 )['items'][1]['thumbnail'], 'otra.jpg' ) );
check( 'with the colours, the corners and the controls that were chosen', '#0b1f3a' === $at( 3 )['background'] && '#ffffff' === $at( 3 )['textColor'] && 24 === $at( 3 )['borderRadius'] && 'no' === $at( 3 )['showVolume'] );
check( 'one it had switched off is not brought', ! isset( $got[4] ) );
check( 'one with no address has none, nor the name that plugin gives it', ! isset( $at( 5 )['src'] ) && ! isset( $at( 5 )['title'] ), json_encode( $at( 5 ) ) );
check( 'what cannot be read is left out, and an object is never made', ! isset( $got[6] ) && ! isset( $got[7] ) );

$mixed = RadioPlayer::made( $radio( array( $live, array( 'title' => 'Grabado', 'stream' => 'https://example.test/a.mp3', 'source_type' => 'local' ) ) ) );
check( 'a list of both is not called live', ! isset( $mixed['attributes']['stations'] ) && 2 === count( $mixed['attributes']['items'] ) );

$GLOBALS['radios'] = null;
check( 'a site that never had it has none', array() === $from->read() );
$GLOBALS['radios'] = array( $row( 1, 'Emisora de la mañana', $radio( array( $live ) ) ) );

echo PHP_EOL . '# Read from HTML5 Audio Player' . PHP_EOL;

$from = new Html5AudioPlayer();
$got  = $from->read();

check( 'a file of the library is known as such', 77 === $at( 188 )['attachmentId'] );
check( 'and its "Audio Title" by "Author Name" is nobody\'s', ! isset( $at( 188 )['title'] ) && ! isset( $at( 188 )['artist'] ) );
check( 'no download where none was offered', 'no' === $at( 188 )['showDownload'] );
check( 'its bar at the bottom follows whoever scrolls', 'yes' === $at( 189 )['sticky'] && 'Suena abajo' === $at( 189 )['title'] );
check( 'its station is a post with a block in it', true === $at( 190 )['station'] && 'Radio Bloque FM' === $at( 190 )['title'] && str_ends_with( $at( 190 )['thumbnail'], 'cover.jpg' ) );

$all = $at( 191 );
check( 'title and artist, when somebody wrote them', 'El café de altura' === $all['title'] && 'Ana Ruiz' === $all['artist'] );
check( 'how it starts and ends', true === $all['autoplay'] && true === $all['muted'] && true === $all['loop'] && 'none' === $all['preload'] );
check( 'its controls', 'yes' === $all['showDownload'] && 'no' === $all['showVolume'] && 'no' === $all['showTime'] && 'no' === $all['showThumbnail'] );
check( 'its dark design is dark here, with words that can be read', '#161616' === $all['background'] && '#ffffff' === $all['textColor'] && '#ffcc33' === $all['accent'] );
check( 'its width and its corners', '420px' === $all[ Made::WIDTH ] && 18 === $all['borderRadius'] );
check( 'one on Google Drive is told apart', Made::CLOSED === $got[192]['note'] );
check( 'and one with nothing in it is not brought', ! isset( $got[193] ) );
check( 'only what is published, and without a password, is asked for', str_contains( end( $GLOBALS['wpdb']->asked ), "post_status = 'publish' AND post_password = ''" ) );

echo PHP_EOL . '# Colours' . PHP_EOL;

check( 'white words are not brought without what was behind them', array( 'background' => '', 'textColor' => '', 'accent' => '' ) === Made::colours( 'linear-gradient(#000,#111)', '#ffffff', '#fff' ) );
check( 'nor a colour that lets see through', '' === Made::colours( 'rgba(0,0,0,.4)', '#fff', '' )['background'] );
check( 'a solid one written another way is', '#0b1f3a' === Made::colours( 'rgba(11, 31, 58, 1)', '', '' )['background'] );
check( 'words that cannot be read on it are changed', '#ffffff' === Made::colours( '#101010', '#222222', '' )['textColor'] && '#111111' === Made::colours( '#fefefe', '#ffffff', '' )['textColor'] );
check( 'nothing that is not a colour gets through', array( '', '', '' ) === array_values( Made::colours( 'red;}</style><script>', 'url(x)', 'expression(1)' ) ) );

echo PHP_EOL . '# While that plugin is on' . PHP_EOL;

check( 'nothing is hooked on a site that asked for nothing', array() === Takeover::taken() && ( static function (): bool { $GLOBALS['stub_actions'] = array(); ( new Takeover() )->hooks(); return empty( $GLOBALS['stub_actions']['init'] ); } )() );

$report = Takeover::report();
check( 'the settings say what there is', array( 'radio-player', 'html5-audio-player' ) === array_column( $report, 'id' ) && 1 === count( $report[0]['players'] ) && 0 === $report[0]['since'] );
check( 'and where', array( 'Con shortcode', '#11', 'Elementor' ) === array_column( $report[0]['pages'], 'title' ), json_encode( $report[0]['pages'] ) );
check( 'with each as a block to paste', '<!-- wp:imagina/audio-player {"src":"https://radio.example.com/live","title":"Radio Lab en vivo","station":true} /-->' === $report[0]['players'][0]['block'], $report[0]['players'][0]['block'] );
check( 'and which cannot be played', array( 'closed' => true, 'empty' => false ) === array_intersect_key( $report[1]['players'][4], array( 'closed' => 1, 'empty' => 1 ) ) );

$rest = new TakeoverController();
$GLOBALS['stub_routes'] = array();
$rest->register_routes();
$routes = array_column( $GLOBALS['stub_routes'], 2, 1 );
$may    = static function ( callable $gate, array $caps ): bool { $GLOBALS['stub_caps'] = $caps; $yes = (bool) $gate(); unset( $GLOBALS['stub_caps'] ); return $yes; };

check( 'only who manages the site sees it or changes it', ! $may( $routes['/takeover'][0]['permission_callback'], array( 'edit_posts' ) ) && ! $may( $routes['/takeover'][1]['permission_callback'], array( 'edit_posts' ) ) && ! $may( $routes['/takeover/preview']['permission_callback'], array( 'edit_posts' ) ) && $may( $routes['/takeover'][1]['permission_callback'], array( 'manage_options' ) ) );
check( 'and who writes can turn one into a block', $may( $routes['/takeover/convert']['permission_callback'], array( 'edit_posts' ) ) && ! $may( $routes['/takeover/convert']['permission_callback'], array( 'read' ) ) );

$rest->update( new WP_REST_Request( array( 'source' => 'radio-player', 'on' => true ) ) );
$rest->update( new WP_REST_Request( array( 'source' => 'html5-audio-player', 'on' => true ) ) );
check( 'said yes to, they are copied', 1 === count( Takeover::saved( 'radio-player' ) ) && 5 === count( Takeover::saved( 'html5-audio-player' ) ) && array( 'html5-audio-player', 'radio-player' ) === array_keys( Takeover::taken() ) );

echo PHP_EOL . '# Once it is off' . PHP_EOL;

$GLOBALS['radios'] = null;
$GLOBALS['audios'] = array();
$GLOBALS['stub_shortcodes'] = array( 'player' => static fn(): string => 'somebody else' );

$takeover = new Takeover();
$takeover->hooks();
check( 'after everybody else has registered theirs', ! empty( $GLOBALS['stub_actions']['init'] ) );
$takeover->stand_in();

$say = static fn( string $tag, array $atts ): string => (string) $GLOBALS['stub_shortcodes'][ $tag ]( $atts );

check( 'its shortcode is a player of ours', str_contains( $say( 'radio_player', array( 'id' => '1' ) ), 'imgp--station' ) && str_contains( $say( 'radio_player', array( 'id' => '1' ) ), 'Radio Lab en vivo' ) );
check( 'one that somebody else has is left to them', 'somebody else' === $say( 'player', array( 'id' => '188' ) ) );
check( 'a number that was never there is nothing', '' === $say( 'radio_player', array( 'id' => '99' ) ) && '' === $say( 'radio_player', array() ) );
check( 'their audio', str_contains( $say( 'h5ap_player', array( 'id' => '188' ) ), 'ep-2.mp3' ) );
check( 'their station', str_contains( $say( 'h5ap_radio_player', array( 'id' => '190' ) ), 'imgp--station' ) );
check( 'as wide as it was', str_contains( $say( 'h5ap_player', array( 'id' => '191' ) ), 'style="max-width:420px"' ) );

$file = $say( 'audio_player', array( 'file' => 'https://example.test/wp-content/uploads/ep-6.mp3', 'width' => '400px;background:url(x)', 'controls' => 'play, download', 'repeat' => 'true' ) );
check( 'one written whole in the shortcode', str_contains( $file, 'ep-6.mp3' ) && str_contains( $file, 'imgp__download' ) );
check( 'whose width can be nothing else', ! str_contains( $file, 'max-width' ) );
check( 'the one beside a post', str_contains( $say( 'h5ap_audio_player', array( 'id' => '300' ) ), 'rapido.mp3' ) );
check( 'but not beside a post that is not for everybody', ! str_contains( $say( 'h5ap_audio_player', array( 'id' => '301' ) ), 'cerrado.mp3' ) );

$GLOBALS['stub_caps'] = array( 'read' );
check( 'what only that plugin could play is nothing to a visitor', '' === $say( 'h5ap_player', array( 'id' => '192' ) ) );
$GLOBALS['stub_caps'] = array( 'edit_posts' );
check( 'and says why to who can do something about it', str_contains( $say( 'h5ap_player', array( 'id' => '192' ) ), 'Google Drive' ) );
unset( $GLOBALS['stub_caps'] );

$html5  = new Html5AudioPlayer();
$saved  = Takeover::saved( 'html5-audio-player' );
$block  = static fn( string $name, array $atts ): ?array => $html5->from_block( $name, $atts, $saved );
$fusion = $block( 'h5ap/audioplayer', array( 'uniqueId' => 'x', 'source' => 'https://example.test/wp-content/uploads/ep-3.mp3', 'title' => 'Montaña adentro', 'artist' => 'Ana Ruiz', 'primaryColor' => '#ffcc33', 'skin' => 'Fusion' ) );

check( 'its blocks: an audio', 'Montaña adentro' === $fusion['attributes']['title'] && '#161616' === $fusion['attributes']['background'] );
check( 'one of the saved', $saved[188] === $block( 'h5ap/existing', array( 'selectedPlayer' => '188' ) ) );
$list = $block( 'h5ap/audioplaylist', array( 'audios' => array( array( 'title' => 'Uno', 'artist' => 'Ana', 'source' => 'https://example.test/a.mp3' ), array( 'title' => 'Title', 'artist' => 'artist', 'source' => 'https://example.test/b.mp3' ), array( 'title' => 'Nube', 'source' => 'https://soundcloud.com/x/y' ), array( 'title' => 'Vacía', 'source' => '' ) ) ) );
check( 'a list, without what is on SoundCloud', Made::LIST === $list['block'] && 2 === count( $list['attributes']['items'] ) && Made::CLOSED === $list['note'] && '' === $list['attributes']['items'][1]['title'] );
$feed = $block( 'h5ap/audioplaylist', array( 'sourceType' => 'podcast', 'podcastRssUrl' => 'https://example.test/feed', 'podcastLimit' => 5 ) );
check( 'and a podcast, which fills itself', array( 'source' => 'feed', 'feed' => 'https://example.test/feed', 'number' => 5 ) === $feed['attributes'] );
check( 'a block of somebody else is not its', null === $block( 'core/audio', array( 'source' => 'https://example.test/a.mp3' ) ) );
check( 'put where it was put', str_contains( Takeover::draw( $fusion, 'wide' ), 'class="imgp-block alignwide"' ) && ! str_contains( Takeover::draw( $fusion, 'x" onload="' ), 'onload' ) );

$strange = array( 'source' => array( 'x' ), 'title' => array(), 'artist' => 3.5, 'poster' => new stdClass(), 'width' => array( 'a' ), 'radius' => array(), 'startTime' => array(), 'controls' => 'x', 'skin' => array(), 'bgColor' => array(), 'audios' => 'x', 'podcastRssUrl' => array(), 'preload' => array() );
$drawn   = '';
foreach ( $html5->blocks() as $name ) { $drawn .= $block( $name, $strange )['attributes']['src'] ?? ''; }
$drawn .= $html5->from_widget( array( 'baudio_url' => array( 'url' => array() ), 'baudio_audio_title' => array() ), array() )['attributes']['src'] ?? '';
$drawn .= json_encode( RadioPlayer::made( array( 'stations' => array( 'x', array( 'stream' => array(), 'title' => array() ) ), 'bg_color' => array(), 'border_radius' => array() ) )['attributes']['src'] ?? '' );
check( 'nothing breaks on what is not what it should be', '""' === $drawn, $drawn );

$manager = new \Elementor\Widgets_Manager();
$takeover->stand_in_widgets( $manager );
check( 'its Elementor widgets, out of the panel', array( 'radio_player', 'SimpleAudioPlayer' ) === array_keys( $manager->registered ) && ! $manager->registered['radio_player']->show_in_panel() );
check( 'with what they were saved with', str_contains( ( new RadioPlayerStandIn() )->render_to_string( array( 'player_id' => '1' ) ), 'Radio Lab en vivo' ) );
$widget = ( new Html5AudioPlayerStandIn() )->render_to_string( array( 'baudio_url' => 'https://example.test/wp-content/uploads/ep-7.mp3', 'baudio_audio_title' => 'Desde Elementor', 'baudio_repeat' => 'true', 'primary' => '#c2410c' ) );
check( 'each of the two', str_contains( $widget, 'ep-7.mp3' ) && str_contains( $widget, 'Desde Elementor' ) && str_contains( $widget, '#c2410c' ) );

echo PHP_EOL . '# Put a block in its place' . PHP_EOL;

check( 'from a shortcode', '<!-- wp:imagina/audio-player {"src":"https://radio.example.com/live","title":"Radio Lab en vivo","station":true} /-->' === Takeover::convert( ' [radio_player id="1"] ' ), Takeover::convert( ' [radio_player id="1"] ' ) );
check( 'from a block', str_contains( Takeover::convert( '<!-- wp:h5ap/existing {"selectedPlayer":"188"} /-->' ), '"attachmentId":77' ) );
check( 'without what is not of the block\'s', ! str_contains( Takeover::convert( '[h5ap_player id="191"]' ), Made::WIDTH ) );
check( 'not one that would not play', '' === Takeover::convert( '[h5ap_player id="192"]' ) && '' === Takeover::convert( '[radio_player id="99"]' ) );
check( 'nor what is not theirs, or is among other things', '' === Takeover::convert( '[gallery id="1"]' ) && '' === Takeover::convert( 'Hola [radio_player id="1"]' ) && '' === Takeover::convert( '' ) );
check( 'the editor is told which', in_array( 'h5ap/existing', Takeover::answered()['blocks'], true ) && in_array( 'radio_player', Takeover::answered()['shortcodes'], true ) );

echo PHP_EOL . '# Its data gone, and back' . PHP_EOL;

Takeover::take( 'radio-player' );
check( 'copied again when there is nothing left, what there was stays', 1 === count( Takeover::saved( 'radio-player' ) ) );

define( 'RADIO_PLAYER_VERSION', '2.0.91' );
$GLOBALS['radios'] = array( $row( 1, 'Emisora de la mañana', $radio( array( $live ) ) ), $row( 8, 'Nueva', $radio( array( $live ) ) ) );
check( 'on again, it answers for itself', array( 'html5-audio-player' ) === array_keys( Takeover::away() ) );
Takeover::copy_again();
check( 'and switched off once more, what was made meanwhile is copied', array( 1, 8 ) === array_keys( Takeover::saved( 'radio-player' ) ) );

Takeover::leave( 'radio-player' );
Takeover::leave( 'html5-audio-player' );
check( 'left alone, nothing of it stays', array() === Takeover::taken() && ! isset( $GLOBALS['stub_options'][ Takeover::OPTION ] ) && ! isset( $GLOBALS['stub_options'][ Takeover::PLAYERS ] ) && null === Takeover::answered() );

echo PHP_EOL . '# A list of stations' . PHP_EOL;

$items = array(
	array( 'src' => 'https://radio.example.com/one', 'title' => 'La primera' ),
	array( 'src' => 'https://radio.example.com/two', 'title' => 'La segunda', 'artist' => 'Desde Cali' ),
);
$html  = ( new PlaylistRenderer() )->render( array( 'items' => $items, 'stations' => true, 'course' => true ) );
$plain = ( new PlaylistRenderer() )->render( array( 'items' => $items ) );

check( 'is live, all of it', str_contains( $html, 'imgp--station' ) && 2 === substr_count( html_entity_decode( $html ), '"station":{"token"' ) - 1, (string) substr_count( html_entity_decode( $html ), '"station":{"token"' ) );
check( 'and is nobody\'s course', ! str_contains( $html, 'imgp-playlist--course' ) );
check( 'one that does not say so is as it was', ! str_contains( $plain, '"station"' ) && ! str_contains( $plain, 'imgp--station' ) );
check( 'the first has no artist, and the next one has where to put its own', str_contains( $plain, '<span class="imgp__artist"></span>' ) );

$flat = static fn( array $atts ): string => ( new PlayerRenderer() )->render( $atts + array( 'src' => 'https://example.test/a.mp3', 'title' => 'A' ) );
check( 'a background gives a player room', str_contains( $flat( array( 'background' => '#161616' ) ), 'imgp--rounded-box' ) );
check( 'and none, or a skin with its own, stays as it was', ! str_contains( $flat( array() ), 'imgp--rounded-box' ) && ! str_contains( $flat( array( 'background' => '#161616', 'skin' => 'pill' ) ), 'imgp--rounded-box' ) );

if ( '' === imgp_test_browser() ) {
	echo 'SKIP  no Chromium found; the page was not opened' . PHP_EOL;
	exit( $failures > 0 ? 1 : 0 );
}

$workdir = sys_get_temp_dir() . '/imgp-takeover-' . getmypid();
@mkdir( $workdir . '/uploads', 0777, true );
file_put_contents( $workdir . '/uploads/long.wav', imgp_test_wav( 30 ) );

$seen = imgp_test_visit(
	$workdir,
	array( 'stations' => $html ),
	<<<'JS'
		const asked = [];
		const page = await open( 'stations', { answer: ( route, url ) => {
			if ( url.pathname.startsWith( '/wp-json/' ) ) {
				asked.push( 'song ' + url.search );
				return route.fulfill( { json: { song: asked[ 0 ] === 'song ' + url.search ? { artist: 'Andrés Cepeda', title: 'Día tras día' } : null, at: 1, next: 300, file: '' } } );
			}
			asked.push( url.pathname );
			return route.fulfill( { body: fs.readFileSync( path.join( work, 'uploads', 'long.wav' ) ), contentType: 'audio/wav' } );
		} } );
		const now = () => page.evaluate( () => {
			const root = document.querySelector( '.imgp-playlist .imgp' );
			return { live: root.classList.contains( 'is-live' ), song: root.querySelector( '.imgp__song' ).textContent.trim(), title: root.querySelector( '.imgp__title' ).textContent, artist: root.querySelector( '.imgp__artist' ).textContent, paused: root.querySelector( '.imgp__media' ).paused, told: root.querySelectorAll( '[role=status]' ).length };
		} );
		const until = async ( test ) => { for ( let i = 0; i < 60; i++ ) { const at = await now(); if ( test( at ) ) { return at; } await sleep( 100 ); } return now(); };
		const first = await until( ( at ) => at.song );
		const quiet = [ ...asked ];
		await page.locator( '.imgp-playlist__item button, .imgp-playlist__item a' ).nth( 1 ).click();
		const second = await until( ( at ) => ! at.paused && ! at.song );
		await sleep( 300 );
		return { first, quiet, second, asked };
JS
);

if ( isset( $seen['failed'] ) ) {
	check( 'the page could be opened', false, (string) $seen['failed'] );
	exit( 1 );
}

check( 'the first says what it is playing, and is not connected to', 'Andrés Cepeda – Día tras día' === $seen['first']['song'] && array() === array_filter( $seen['quiet'], static fn( string $one ): bool => ! str_starts_with( $one, 'song ' ) ), json_encode( $seen['quiet'] ) );
check( 'the second plays, live as well', false === $seen['second']['paused'] && true === $seen['second']['live'] && 'La segunda' === $seen['second']['title'] && 'Desde Cali' === $seen['second']['artist'], json_encode( $seen['second'] ) );
check( 'without the song of the first', '' === $seen['second']['song'] && 1 === $seen['second']['told'] );
check( 'and is asked for its own', 3 === count( array_unique( $seen['asked'] ) ) && in_array( '/two', $seen['asked'], true ) && ! in_array( '/one', $seen['asked'], true ), json_encode( $seen['asked'] ) );
check( 'with nothing broken on the way', array() === ( $seen['errors'] ?? array() ), json_encode( $seen['errors'] ?? array() ) );

echo PHP_EOL . ( $failures > 0 ? "{$failures} failure(s)" : 'All good.' ) . PHP_EOL;
exit( $failures > 0 ? 1 : 0 );
