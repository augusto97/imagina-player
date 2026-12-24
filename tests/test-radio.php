<?php
/**
 * A radio station that is treated as one.
 *
 * What is drawn has to be what a broadcast has — no bar, no times, nothing to
 * skip — and nothing may be asked of the station before somebody presses play.
 * The song it is playing is found out by the server, which goes to an address
 * an editor wrote: only to one this site signed, and never to one inside its
 * own network. And when the connection drops, which it does, the player has to
 * bring it back by itself and stop trying when it is told to.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/browser.php';

use ImaginaPlayer\Player\Attributes;
use ImaginaPlayer\Player\Skins;
use ImaginaPlayer\Radio\Popup;
use ImaginaPlayer\Radio\Station;
use ImaginaPlayer\Render\PlayerRenderer;
use ImaginaPlayer\Rest\StationController;
use ImaginaPlayer\Shortcodes\PlayerShortcode;
use ImaginaPlayer\Support\Signature;

defined( 'WPINC' ) || define( 'WPINC', 'wp-includes' );

$root     = dirname( __DIR__ );
$failures = 0;

function check( string $label, bool $ok, string $detail = '' ): void {
	global $failures;
	if ( ! $ok ) { $failures++; }
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : "  [{$detail}]" ) . PHP_EOL;
}

$workdir = $root . '/build/.radio-test';

if ( ! is_dir( $workdir ) ) {
	mkdir( $workdir, 0777, true );
}

foreach ( (array) glob( $workdir . '/{,uploads/,uploads/imagina-player/}*', GLOB_BRACE ) as $old ) {
	if ( is_file( (string) $old ) ) {
		unlink( (string) $old );
	}
}

$GLOBALS['stub_uploads_dir'] = $workdir . '/uploads';
$GLOBALS['stub_uploads_url'] = 'https://example.test/wp-content/uploads';

function get_bloginfo( $what = '' ) { return 'charset' === $what ? 'UTF-8' : 'My site'; }
function get_language_attributes() { return 'lang="en"'; }
function wp_site_icon() {}
function wp_print_styles( $handles ) { echo '<!-- styles ' . implode( ',', $handles ) . ' -->'; }
function wp_print_scripts( $handles ) { echo '<!-- scripts ' . implode( ',', $handles ) . ' -->'; }

if ( ! class_exists( 'WP_Http' ) ) {
	class WP_Http {
		public static function make_absolute_url( $to, $from ) {
			$at = parse_url( $from );
			return str_starts_with( $to, '/' ) ? "{$at['scheme']}://{$at['host']}:{$at['port']}{$to}" : $to;
		}
	}
}

/** The client config a player was drawn with. */
function config_of( string $html ): array {
	preg_match( '/data-imagina-player="([^"]+)"/', $html, $m );
	return (array) json_decode( html_entity_decode( $m[1] ?? '', ENT_QUOTES ), true );
}

$address = 'https://radio.example.com:8443/live';
$station = array( 'src' => $address, 'title' => 'Radio Imagina', 'artist' => 'The voice of the city', 'station' => true );
$draw    = static fn( array $more = array() ): string => ( new PlayerRenderer() )->render( $more + $station );

echo '# What is drawn' . PHP_EOL;

foreach ( array_keys( Skins::all() ) as $skin ) {
	$html = $draw( array( 'skin' => $skin, 'popup' => true ) );
	$live = str_contains( $html, 'imgp--station is-live' ) && ! str_contains( $html, 'imgp__scrubber' ) && ! str_contains( $html, 'class="imgp__time' );

	check( "{$skin}: a broadcast, with no bar and no times", $live );

	if ( 'button' === $skin ) {
		check( 'button: and still only the button', ! str_contains( $html, 'imgp__live' ) && ! str_contains( $html, 'imgp__popout' ) );
	} else {
		check( "{$skin}: says that it is live, and has room for the song", str_contains( $html, 'class="imgp__live-state">Live<' ) && str_contains( $html, 'class="imgp__song"' ) );
		check( "{$skin}: and the button for the small window", 1 === substr_count( $html, 'class="imgp__popout"' ) );
	}
}

$html   = $draw();
$config = config_of( $html );

check( 'nothing is asked of the station before anybody plays it', str_contains( $html, 'preload="none"' ) );
check( 'nothing to skip, no speeds, nothing to download', ! preg_match( '/class="imgp__(skip|speed|download|more)/', $html ) );
check( 'no waveform is looked for', empty( $config['peaks'] ) && empty( $config['peaksEndpoint'] ) );
check( 'no small window unless it is asked for', ! str_contains( $html, 'imgp__popout' ) );
check( 'the page is told what the phone will show', 'Radio Imagina' === $config['title'] && 'The voice of the city' === $config['artist'] );
check( 'and is given leave to ask for the song', $address === Station::address( (string) ( $config['station']['token'] ?? '' ) ) );
check( 'which is not given when the song is not to be shown', ! isset( config_of( $draw( array( 'showSong' => false ) ) )['station']['token'] ) );
check( 'a file is not a station', ! str_contains( ( new PlayerRenderer() )->render( array( 'src' => 'https://example.com/a.mp3' ) ), 'imgp--station' ) );
check( 'a video is not one either', ! str_contains( ( new PlayerRenderer() )->render( array( 'src' => 'https://example.com/a.mp4', 'type' => 'video', 'station' => true ) ), 'imgp--station' ) );

$other = config_of( $draw( array( 'backup' => 'https://b.example.com/live' ) ) );

check( 'its other address goes with it', 'https://b.example.com/live' === ( $other['station']['backup'] ?? '' ) );
check( 'if it is an address', '' === Attributes::sanitize( array( 'backup' => 'javascript:alert(1)' ) )['backup'] );

$short = ( new PlayerShortcode() )->render( array( 'src' => $address, 'station' => 'yes', 'backup' => 'https://b.example.com/live', 'show_song' => 'no', 'popup' => 'yes' ) );
$said  = config_of( $short )['station'] ?? array();

check( 'the shortcode has all four', str_contains( $short, 'imgp__popout' ) && 'https://b.example.com/live' === ( $said['backup'] ?? '' ) && ! isset( $said['token'] ) );

echo PHP_EOL . '# The small window' . PHP_EOL;

preg_match( '/data-url="([^"]+)"/', $draw( array( 'popup' => true, 'skin' => 'card', 'backup' => 'https://b.example.com/live', 'accent' => '#ff0000' ) ), $found );
parse_str( (string) parse_url( html_entity_decode( $found[1] ?? '' ), PHP_URL_QUERY ), $query );

$token = (string) ( $query[ Popup::QUERY_VAR ] ?? '' );
$inside = Popup::attributes( $token );

check( 'the address says which station it is', $address === ( $inside['src'] ?? '' ) && 'card' === ( $inside['skin'] ?? '' ) && 'https://b.example.com/live' === ( $inside['backup'] ?? '' ) );
check( 'in the colours it has on the page', '#ff0000' === ( $inside['accent'] ?? '' ) );
check( 'it starts by itself, and does not offer another window', true === $inside['autoplay'] && false === $inside['popup'] );
check( 'an address nobody signed opens nothing', null === Popup::attributes( $token . 'x' ) && null === Popup::attributes( '' ) );
check( 'nor one signed for something else', null === Popup::attributes( Station::token( $address ) ) );
check( 'a player that is not for everybody has none', '' === Popup::url( Attributes::sanitize( $station + array( 'popup' => true, 'accessRule' => 'logged_in' ) ) ) );

$page = ( new Popup() )->page( $inside );

check( 'the window has the one player', 1 === substr_count( $page, 'data-imagina-player=' ) && str_contains( $page, 'autoplay' ) );
check( 'with its name on it, and out of the search engines', str_contains( $page, '<title>Radio Imagina – My site</title>' ) && str_contains( $page, 'content="noindex"' ) );
check( 'and a name cannot be anything else', ! str_contains( ( new Popup() )->page( array( 'title' => '</title><script>x()</script>' ) + $inside ), '<script>x()' ) );
$papered = ( new Popup() )->page( array( 'thumbnail' => 'https://example.test/a.jpg"onerror="x()' ) + $inside );
check( 'it is papered with the station’s cover', 1 === preg_match( '~<body><img src="https://example\.test/a\.jpg[^"]*" alt="">~', $papered ), $papered );
check( 'which cannot be anything else either', ! str_contains( $papered, '"onerror' ) );
check( 'and is plain without one', str_contains( ( new Popup() )->page( array( 'thumbnail' => '', 'thumbnailId' => 0 ) + $inside ), '<body><main' ) );

echo PHP_EOL . '# Reading a station’s line' . PHP_EOL;

foreach ( array(
	'Andrés Cepeda - Día tras día' => array( 'Andrés Cepeda', 'Día tras día' ),
	'AC/DC – Back in Black - Live' => array( 'AC/DC', 'Back in Black - Live' ),
	'The news at nine'             => array( '', 'The news at nine' ),
	'Up-tempo'                     => array( '', 'Up-tempo' ),
	'Simon &amp; Garfunkel - Mrs. Robinson' => array( 'Simon & Garfunkel', 'Mrs. Robinson' ),
	'title="x",artist="y",text="We will be back" song_spot="T"' => array( '', 'We will be back' ),
	'<b>Bold</b> - One<script>x</script>' => array( 'Bold', 'One' ),
	' - '                          => null,
	''                             => null,
) as $line => $wanted ) {
	$read = Station::read( (string) $line );

	check( '"' . $line . '"', $wanted === ( null === $read ? null : array_values( $read ) ), (string) json_encode( $read ) );
}

echo PHP_EOL . '# Tuning in' . PHP_EOL;

$port = random_int( 20000, 40000 );
$log  = $workdir . '/station.log';
$here = "http://127.0.0.1:{$port}";
$run  = proc_open( array( PHP_BINARY, __DIR__ . '/fixtures/station.php', (string) $port, $log ), array( 2 => array( 'file', $workdir . '/station.err', 'w' ) ), $pipes );

register_shutdown_function(
	static function () use ( $run ): void {
		proc_terminate( $run );
	}
);

for ( $i = 0; $i < 40; $i++ ) {
	$up = @fsockopen( '127.0.0.1', $port, $code, $why, 0.2 );
	if ( $up ) { fclose( $up ); break; }
	usleep( 50000 );
}

$heads = static fn(): int => substr_count( (string) @file_get_contents( $log ), 'GET ' );

check( 'an address inside the network is not asked', null === Station::listen( "{$here}/live" ) && null === Station::listen( 'http://192.168.1.1/live' ) && null === Station::listen( 'http://169.254.169.254/latest' ) );
check( 'by its name either', null === Station::listen( "http://localhost:{$port}/live" ) );
check( 'so nobody was asked', 0 === $heads() );
check( 'nor is what is not an address', null === Station::listen( 'file:///etc/passwd' ) && null === Station::listen( 'live' ) && null === Station::listen( '' ) );

// As a site whose station is on its own machine says it.
add_filter( 'http_request_host_is_external', static fn( $ok ) => $GLOBALS['mine'] ?? $ok );
$GLOBALS['mine'] = true;

foreach ( array(
	'/live'    => 'Andrés Cepeda - Día tras día',
	'/latin'   => 'Andrés Cepeda - Día tras día',
	'/old'     => "It's Oh So Quiet",
	'/moved'   => 'Andrés Cepeda - Día tras día',
	'/between' => '',
	'/silent'  => null,
	'/chunked' => null,
	'/far'     => null,
	'/round'   => null,
	'/off'     => null,
) as $path => $wanted ) {
	$from  = microtime( true );
	$heard = Station::listen( $here . $path );

	check( $path . ': ' . ( null === $wanted ? 'says nothing' : '"' . $wanted . '"' ), $wanted === $heard && microtime( true ) - $from < 3, (string) json_encode( $heard ) );
}

$asked = (string) file_get_contents( $log );

check( 'it is asked for its line, and told nothing of this site', str_contains( $asked, 'Icy-MetaData: 1' ) && ! str_contains( $asked, 'example.test' ) );

// Allowed to go to that machine by its number, and sent on to a name.
remove_all_filters( 'http_request_host_is_external' );
add_filter( 'http_request_host_is_external', static fn( $ok, $host = '' ) => $ok, 10, 2 );
check( 'a station cannot send it inside', null === Station::listen( "{$here}/inside" ) );

remove_all_filters( 'http_request_host_is_external' );
add_filter( 'http_request_host_is_external', static fn() => true );

echo PHP_EOL . '# Once for everybody' . PHP_EOL;

$before = $heads();
$first  = Station::song( "{$here}/live" );
$second = Station::song( "{$here}/live" );

check( 'the song is told', array( 'artist' => 'Andrés Cepeda', 'title' => 'Día tras día' ) === $first['song'] );
check( 'and the station is asked once for two who want it', 1 === $heads() - $before && $first['song'] === $second['song'] );
check( 'with when to ask again', $first['next'] > 0 && $first['next'] <= Station::FRESH );
check( 'from then on a file has it', str_starts_with( $first['file'], 'https://example.test/wp-content/uploads/imagina-player/station-' ) );

$written = (array) json_decode( (string) @file_get_contents( $workdir . '/uploads/imagina-player/' . basename( $first['file'] ) ), true );

check( 'which says the same, and when it was heard', $first['song'] === ( $written['song'] ?? null ) && $first['at'] === ( $written['at'] ?? 0 ) );
check( 'with no draft of it left behind', 1 === count( (array) glob( $workdir . '/uploads/imagina-player/*' ) ) );

$mute = Station::song( "{$here}/silent" );

check( 'one that says nothing is left alone for a while, and has no file', null === $mute['song'] && $mute['next'] > 300 && '' === $mute['file'] );

$controller = new StationController();
$answer     = $controller->song( new WP_REST_Request( array( 'station' => Station::token( "{$here}/live" ) ) ) );
$refused    = $controller->song( new WP_REST_Request( array( 'station' => "{$here}/live" ) ) );
$forged     = $controller->song( new WP_REST_Request( array( 'station' => Signature::create( array( 's' => "{$here}/live" ), 3600, 'radio' ) ) ) );

check( 'the browser is told', 'Día tras día' === ( $answer->get_data()['song']['title'] ?? '' ) );
check( 'and only of a station this site signed', $refused instanceof WP_Error && 'imagina_player_station' === $refused->get_error_code() && $forged instanceof WP_Error );

Station::forget_all();
check( 'uninstalling takes the files away', array() === (array) glob( $workdir . '/uploads/imagina-player/station-*' ) );

echo PHP_EOL . '# In a browser' . PHP_EOL;

if ( '' === imgp_test_browser() ) {
	echo 'SKIP  no Chromium found; the page was not opened' . PHP_EOL;
	exit( $failures > 0 ? 1 : 0 );
}

@mkdir( $workdir . '/uploads', 0777, true );
file_put_contents( $workdir . '/uploads/short.wav', imgp_test_wav( 3 ) );
file_put_contents( $workdir . '/uploads/long.wav', imgp_test_wav( 60 ) );

$both = array( 'backup' => 'https://b.example.com/live', 'skin' => 'card', 'popup' => true );

$seen = imgp_test_visit(
	$workdir,
	array(
		'drops'  => $draw( $both ),
		'held'   => $draw( array( 'showSong' => false ) ),
		'wrong'  => $draw( array( 'backup' => 'https://b.example.com/live', 'showSong' => false ) ),
		'gone'   => $draw( array( 'showSong' => false ) ),
		'button' => $draw( array( 'skin' => 'button' ) ),
		'file'   => str_replace( '&quot;station&quot;:{', '&quot;station&quot;:{&quot;file&quot;:&quot;https://cdn.example.com/station-1.json&quot;,', $draw() ),
		'window' => $draw( array( 'autoplay' => true, 'showSong' => false ) ),
	),
	<<<'JS'
		const wav = ( name ) => fs.readFileSync( path.join( work, 'uploads', name + '.wav' ) );
		// Each address says what it answers, and is told apart by its host.
		const station = ( plan ) => async ( route, url ) => {
			if ( url.pathname.startsWith( '/wp-json/' ) ) {
				plan.rest = ( plan.rest || 0 ) + 1;
				return route.fulfill( { json: plan.song || { song: null, at: 0, next: 300, file: '' } } );
			}
			const main = 'radio.example.com' === url.hostname;
			const list = main ? plan.main : plan.backup;
			const what = list.length > 1 ? list.shift() : list[ 0 ];
			plan.asked = [ ...( plan.asked || [] ), main ? 'main' : 'backup' ];
			return 'off' === what ? route.fulfill( { status: 503, body: '' } ) : route.fulfill( { body: wav( what ), contentType: 'audio/wav' } );
		};
		const state = ( page ) => page.evaluate( () => {
			const root = document.querySelector( '.imgp' );
			const media = root.querySelector( '.imgp__media' );
			return {
				reconnecting: root.classList.contains( 'is-reconnecting' ), badge: root.querySelector( '.imgp__live-state' )?.textContent,
				said: root.querySelector( '[role=status]' )?.textContent, song: root.querySelector( '.imgp__song' )?.textContent,
				src: media.src, paused: media.paused, pressed: root.querySelector( '.imgp__play' ).getAttribute( 'aria-pressed' ),
				trouble: !! root.querySelector( '.imgp__trouble' ), tip: root.querySelector( '.imgp__play' ).title,
			};
		} );
		const until = async ( page, test, ms = 7000 ) => {
			for ( let past = 0; past < ms; past += 100 ) { const now = await state( page ); if ( test( now ) ) { return now; } await sleep( 100 ); }
			return state( page );
		};

		const drops = async () => {
			const plan = { main: [ 'short', 'off' ], backup: [ 'long' ], song: { song: { artist: 'Andrés Cepeda', title: 'Día tras día' }, at: 1, next: 9, file: '' } };
			const page = await open( 'drops', { answer: station( plan ) } );
			await page.evaluate( () => { window.told = []; document.addEventListener( 'imagina:song', ( e ) => window.told.push( e.detail ) ); } );
			const song = await until( page, ( now ) => now.song );
			const before = [ ...( plan.asked || [] ) ];
			await page.click( '.imgp__play' );
			const playing = await until( page, ( now ) => ! now.paused );
			const lost = await until( page, ( now ) => now.reconnecting );
			const back = await until( page, ( now ) => now.src.includes( 'b.example.com' ) && ! now.paused && ! now.reconnecting, 9000 );
			// The window is another page: a frame stands in for it.
			await page.evaluate( () => {
				const frame = document.body.appendChild( document.createElement( 'iframe' ) );
				window.open = ( ...args ) => { window.opened = args; return frame.contentWindow; };
			} );
			await page.click( '.imgp__popout' );
			await sleep( 200 );
			const opened = await page.evaluate( () => window.opened );
			const still = await state( page );
			await page.evaluate( () => window.postMessage( 'imagina:radio', location.origin ) );
			await sleep( 200 );
			const stranger = await state( page );
			await page.evaluate( () => document.querySelector( 'iframe' ).contentWindow.setTimeout( "parent.postMessage( 'imagina:radio', '*' )", 0 ) );
			const handed = await until( page, ( now ) => now.paused, 2000 );
			return { song, before, playing, lost, back, asked: plan.asked, opened, still, stranger, handed };
		};
		const held = async () => {
			const plan = { main: [ 'short', 'off' ], backup: [ 'off' ] };
			const page = await open( 'held', { answer: station( plan ) } );
			await page.click( '.imgp__play' );
			const lost = await until( page, ( now ) => now.reconnecting );
			await page.click( '.imgp__play' );
			await sleep( 200 );
			const stopped = await state( page );
			const count = plan.asked.length;
			await sleep( 2500 );
			return { lost, stopped, more: plan.asked.length - count, after: await state( page ) };
		};
		const wrong = async () => {
			const plan = { main: [ 'off' ], backup: [ 'long' ] };
			const page = await open( 'wrong', { answer: station( plan ) } );
			await page.click( '.imgp__play' );
			return { now: await until( page, ( now ) => ! now.paused && ! now.reconnecting && now.src.includes( 'b.example' ), 4000 ), asked: plan.asked };
		};
		const gone = async () => {
			const plan = { main: [ 'off' ], backup: [ 'off' ] };
			const page = await open( 'gone', { answer: station( plan ) } );
			await page.click( '.imgp__play' );
			const now = await until( page, ( at ) => at.trouble, 6000 );
			await sleep( 1500 );
			return { now, asked: plan.asked };
		};
		const button = async () => {
			const plan = { main: [ 'long' ], backup: [ 'off' ], song: { song: { artist: '', title: 'The news' }, at: 1, next: 9, file: '' } };
			const page = await open( 'button', { answer: station( plan ) } );
			return until( page, ( now ) => now.tip.includes( 'news' ) );
		};
		const file = async () => {
			const asked = [];
			const song = ( title, at ) => ( { json: { song: { artist: '', title }, at, next: 9, file: '' }, headers: { date: 'Wed, 01 Jan 2031 10:00:00 GMT', 'access-control-allow-origin': '*', 'access-control-expose-headers': 'date' } } );
			const at = Date.UTC( 2031, 0, 1, 10 ) / 1000;
			const visit = async ( name, answer ) => {
				const page = await open( 'file', { answer: ( route, url ) => {
					const rest = url.pathname.startsWith( '/wp-json/' );
					asked.push( name + ( rest ? ' site' : ' file' ) );
					return rest ? route.fulfill( song( 'From the site', at ) ) : answer( route );
				} } );
				return ( await until( page, ( now ) => now.song ) ).song;
			};
			return { fresh: await visit( 'fresh', ( route ) => route.fulfill( song( 'From the file', at - 5 ) ) ), old: await visit( 'old', ( route ) => route.fulfill( song( 'From the file', at - 90 ) ) ), refused: await visit( 'refused', ( route ) => route.abort() ), asked };
		};
		const small = async () => {
			const plan = { main: [ 'long' ], backup: [ 'off' ] };
			const page = await open( 'window', { answer: station( plan ) } );
			return until( page, ( now ) => ! now.paused, 4000 );
		};

		const [ a, b, c, d, e, f, g ] = await Promise.all( [ drops(), held(), wrong(), gone(), button(), small(), file() ] );
		return { drops: a, held: b, wrong: c, gone: d, button: e, small: f, file: g };
JS,
	array( 'reconnecting' => 'Reconnecting…' )
);

if ( isset( $seen['failed'] ) ) {
	check( 'the page could be opened', false, (string) $seen['failed'] );
	exit( 1 );
}

$is = static fn( string $path ) => array_reduce( explode( '.', $path ), static fn( $at, $key ) => $at[ $key ] ?? null, $seen );

check( 'the song is shown before anybody plays it', 'Andrés Cepeda – Día tras día' === $is( 'drops.song.song' ), (string) $is( 'drops.song.song' ) );
check( 'without connecting to the station for it', array() === $is( 'drops.before' ) );
check( 'it plays', false === $is( 'drops.playing.paused' ) );
check( 'dropped, it says that it is reconnecting', true === $is( 'drops.lost.reconnecting' ) && 'Reconnecting…' === $is( 'drops.lost.badge' ) && 'Reconnecting…' === $is( 'drops.lost.said' ) );
check( 'with the button as it was: pressing it stops it', 'true' === $is( 'drops.lost.pressed' ) );
check( 'tries its address again, and then the other one', 'main main backup' === implode( ' ', (array) $is( 'drops.asked' ) ), implode( ' ', (array) $is( 'drops.asked' ) ) );
check( 'and plays again by itself', false === $is( 'drops.back.paused' ) && 'Live' === $is( 'drops.back.badge' ) && '' === $is( 'drops.back.said' ) );
check( 'the small window opens on the station', str_contains( (string) $is( 'drops.opened.0' ), Popup::QUERY_VAR . '=' ) && 'imagina-radio' === $is( 'drops.opened.1' ) );
check( 'and it goes on here until it sounds there', false === $is( 'drops.still.paused' ) );
check( 'which only that window can say', false === $is( 'drops.stranger.paused' ) );
check( 'then it is quiet here', true === $is( 'drops.handed.paused' ) );
check( 'pressed while it reconnects, it stops', true === $is( 'held.lost.reconnecting' ) && false === $is( 'held.stopped.reconnecting' ) && 'false' === $is( 'held.stopped.pressed' ) );
check( 'and leaves the station alone', 0 === $is( 'held.more' ) && true === $is( 'held.after.paused' ) );
check( 'an address that is wrong gives way to the other at once', false === $is( 'wrong.now.paused' ), implode( ' ', (array) $is( 'wrong.asked' ) ) );
check( 'and with nowhere else to go, it says that it cannot play, and stops', true === $is( 'gone.now.trouble' ) && false === $is( 'gone.now.reconnecting' ) && 'main main' === implode( ' ', (array) $is( 'gone.asked' ) ), (string) json_encode( $seen['gone'] ) );
check( 'the button alone says the song as its tooltip', 'Radio Imagina · The news' === $is( 'button.tip' ), (string) $is( 'button.tip' ) );
check( 'the song is read from the file, and the site is left alone', 'From the file' === $is( 'file.fresh' ) && ! in_array( 'fresh site', (array) $is( 'file.asked' ), true ), (string) json_encode( $seen['file'] ) );
check( 'an old one, or one that cannot be read, is asked of the site', 'From the site' === $is( 'file.old' ) && 'From the site' === $is( 'file.refused' ), (string) json_encode( $seen['file'] ) );
check( 'the window starts by itself where the browser lets it', false === $is( 'small.paused' ) && 'true' === $is( 'small.pressed' ) );
check( 'with no error in any of them', array() === $seen['errors'], implode( ' ', (array) $seen['errors'] ) );

echo PHP_EOL . ( 0 === $failures ? 'All checks passed.' : "{$failures} check(s) failed." ) . PHP_EOL;
exit( $failures > 0 ? 1 : 0 );
