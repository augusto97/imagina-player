<?php
/**
 * What is playing, told outside the player.
 *
 * To a phone's locked screen and the buttons of a headset; to the page's own
 * scripts, which have nothing else to hold on to; and to Google Analytics when
 * the site has asked for it, under the names Google gives a video's events.
 * Each of these is somebody else's interface, so what is checked is what
 * arrives there.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/browser.php';

use ImaginaPlayer\Render\PlayerRenderer;
use ImaginaPlayer\Render\PlaylistRenderer;
use ImaginaPlayer\Settings;

$root     = dirname( __DIR__ );
$failures = 0;

function check( string $label, bool $ok, string $detail = '' ): void {
	global $failures;
	if ( ! $ok ) { $failures++; }
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : "  [{$detail}]" ) . PHP_EOL;
}

echo '# The setting' . PHP_EOL;

check( 'Google is told nothing until the site asks for it', false === ( Settings::defaults()['stats']['analytics'] ?? null ) );

if ( '' === imgp_test_browser() ) {
	echo 'SKIP  no Chromium found; the page was not opened' . PHP_EOL;
	exit( $failures > 0 ? 1 : 0 );
}

$workdir = $root . '/build/.playing-test';

if ( ! is_dir( $workdir . '/uploads' ) ) {
	mkdir( $workdir . '/uploads', 0777, true );
}

file_put_contents( $workdir . '/uploads/episode.wav', imgp_test_wav( 60 ) );
file_put_contents( $workdir . '/uploads/film.mp4', imgp_test_wav( 60 ) );

$media = 'https://example.test/wp-content/uploads/';
$audio = ( new PlayerRenderer() )->render( array( 'src' => $media . 'episode.wav', 'title' => 'Episode "twelve"', 'artist' => 'The podcast', 'thumbnail' => $media . 'cover.jpg', 'skipSeconds' => 15 ) );
$video = ( new PlayerRenderer() )->render( array( 'src' => $media . 'film.mp4', 'type' => 'video', 'title' => 'The film' ) );
$gate  = ( new PlayerRenderer() )->render( array( 'src' => $media . 'episode.wav', 'title' => 'The lesson', 'layers' => array( array( 'type' => 'email', 'at' => 0, 'title' => 'Sign up', 'list' => 'news' ) ) ) );
$list  = ( new PlaylistRenderer() )->render(
	array(
		'items' => array(
			array( 'src' => $media . 'episode.wav', 'title' => 'One', 'artist' => 'Her' ),
			array( 'src' => $media . 'episode.wav?2', 'title' => 'Two', 'artist' => 'Him' ),
		),
	)
);

/** Before the player's own script: everything it tells, written down. */
$ears = static fn( string $page, bool $analytics = true ): string => '<script>
	window.told = [];
	window.hands = {};
	for ( const name of [ "play", "pause", "progress", "complete", "lead" ] ) { document.addEventListener( "imagina:" + name, ( e ) => window.told.push( { name, ...e.detail, from: e.target.className.includes( "imgp" ) } ) ); }
	navigator.mediaSession.setActionHandler = ( name, run ) => { window.hands[ name ] = run; };
	navigator.mediaSession.setPositionState = ( state ) => { window.place = state; };
	' . $page . '
	let given;
	Object.defineProperty( window, "imaginaPlayer", { get: () => given, set: ( value ) => { given = { ...value, analytics: ' . ( $analytics ? 'true' : 'false' ) . ' }; } } );
</script>';

$seen = imgp_test_visit(
	$workdir,
	array(
		'audio' => $ears( 'window.sent = []; window.gtag = ( ...args ) => window.sent.push( args );' ) . $audio,
		'video' => $ears( 'window.dataLayer = [];' ) . $video,
		'list'  => $ears( '', false ) . $list,
		'both'  => $ears( '' ) . $audio . $video,
		'gate'  => $ears( 'window.dataLayer = [];' ) . $gate,
	),
	<<<'JS'
		const at = ( page, seconds ) => page.evaluate( ( to ) => { document.querySelector( '.imgp__media' ).currentTime = to; }, seconds );
		const lock = ( page ) => page.evaluate( () => {
			const m = navigator.mediaSession.metadata;
			return { title: m?.title, artist: m?.artist, art: m?.artwork?.[ 0 ]?.src, hands: Object.keys( window.hands ).filter( ( key ) => window.hands[ key ] ).sort(), place: window.place };
		} );
		const now = ( page ) => page.evaluate( () => { const m = document.querySelector( '.imgp__media' ); return { at: m.currentTime, paused: m.paused }; } );
		const press = async ( page, name, about = {} ) => { await page.evaluate( ( [ key, with_ ] ) => window.hands[ key ]( with_ ), [ name, about ] ); await sleep( 400 ); return now( page ); };

		const audio = async () => {
			const page = await open( 'audio' );
			const before = await page.evaluate( () => ( { asked: performance.getEntriesByType( 'resource' ).some( ( r ) => r.name.includes( 'imagina-playing' ) ), title: navigator.mediaSession.metadata?.title } ) );
			await page.click( '.imgp__play' );
			await page.waitForFunction( () => window.told.length > 0 );
			await sleep( 400 );
			const out = { before, lock: await lock( page ) };
			out.on = await press( page, 'seekforward' );
			out.back = await press( page, 'seekbackward', { seekOffset: 5 } );
			out.to = await press( page, 'seekto', { seekTime: 20 } );
			out.paused = await press( page, 'pause' );
			out.again = await press( page, 'pause' );
			out.play = await press( page, 'play' );
			for ( const to of [ 31, 46, 59.6 ] ) { await at( page, to ); await sleep( 500 ); }
			await sleep( 700 );
			out.told = await page.evaluate( () => window.told );
			out.sent = await page.evaluate( () => window.sent );
			return out;
		};
		const video = async () => {
			const page = await open( 'video' );
			await page.click( '.imgp__play, .imgp__big-play' );
			await page.waitForFunction( () => window.told.length > 0 );
			await at( page, 16 );
			await sleep( 600 );
			return { layer: await page.evaluate( () => window.dataLayer ), told: await page.evaluate( () => window.told ) };
		};
		const list = async () => {
			const page = await open( 'list' );
			await page.click( '.imgp__play' );
			await page.waitForFunction( () => window.told.length > 0 );
			await sleep( 300 );
			const first = await lock( page );
			await press( page, 'nexttrack' );
			await sleep( 500 );
			const second = await lock( page );
			await press( page, 'previoustrack' );
			await sleep( 500 );
			return { first, second, third: await lock( page ), told: await page.evaluate( () => window.told.map( ( e ) => e.name + ' ' + e.title ) ), layer: await page.evaluate( () => typeof window.dataLayer ) };
		};
		const both = async () => {
			const page = await open( 'both' );
			await page.locator( '.imgp__play' ).first().click();
			await page.waitForFunction( () => navigator.mediaSession.metadata );
			const first = ( await lock( page ) ).title;
			await page.evaluate( () => document.querySelectorAll( '.imgp__media' )[ 1 ].play() );
			await sleep( 700 );
			const second = ( await lock( page ) ).title;
			await page.evaluate( () => document.querySelectorAll( '.imgp__media' )[ 1 ].closest( '.imgp' ).remove() );
			await sleep( 500 );
			return { first, second };
		};

		const gate = async () => {
			const page = await open( 'gate', { answer: ( route ) => route.fulfill( { json: { ok: true } } ) } );
			await page.click( '.imgp__play' );
			const box = page.locator( '.imgp input[type=email]' );
			await box.waitFor();
			await box.fill( 'somebody@example.com' );
			await box.press( 'Enter' );
			await page.waitForFunction( () => window.told.some( ( e ) => 'lead' === e.name ) );
			await sleep( 200 );
			return { told: await page.evaluate( () => window.told.find( ( e ) => 'lead' === e.name ) ), layer: await page.evaluate( () => window.dataLayer ) };
		};

		const [ a, b, c, d, e ] = await Promise.all( [ audio(), video(), list(), both(), gate() ] );
		return { audio: a, video: b, list: c, both: d, gate: e };
JS
);

if ( isset( $seen['failed'] ) ) {
	check( 'the page could be opened', false, (string) $seen['failed'] );
	exit( 1 );
}

$is = static fn( string $path ) => array_reduce( explode( '.', $path ), static fn( $at, $key ) => $at[ $key ] ?? null, $seen );

echo PHP_EOL . '# A locked phone' . PHP_EOL;

check( 'nothing of this is loaded before the first play', array( 'asked' => false ) === $is( 'audio.before' ) || false === $is( 'audio.before.asked' ) );
check( 'the title, the artist and the cover', 'Episode "twelve"' === $is( 'audio.lock.title' ) && 'The podcast' === $is( 'audio.lock.artist' ) && $media . 'cover.jpg' === $is( 'audio.lock.art' ), (string) json_encode( $is( 'audio.lock' ) ) );
check( 'with buttons to go back and on', array( 'pause', 'play', 'seekbackward', 'seekforward', 'seekto' ) === $is( 'audio.lock.hands' ), implode( ' ', (array) $is( 'audio.lock.hands' ) ) );
check( 'how long it is, and how far along', abs( 60 - (float) $is( 'audio.lock.place.duration' ) ) < 0.1 && 1 === (int) $is( 'audio.lock.place.playbackRate' ) );
check( 'on goes as far as the player’s own button', abs( (float) $is( 'audio.on.at' ) - 16 ) < 1.5, (string) $is( 'audio.on.at' ) );
check( 'back as far as the phone says', abs( (float) $is( 'audio.back.at' ) - 11.5 ) < 1.5, (string) $is( 'audio.back.at' ) );
check( 'and to a moment', abs( (float) $is( 'audio.to.at' ) - 20.4 ) < 1, (string) $is( 'audio.to.at' ) );
check( 'pause pauses, and pressed twice does not play', true === $is( 'audio.paused.paused' ) && true === $is( 'audio.again.paused' ) );
check( 'play plays', false === $is( 'audio.play.paused' ) );
check( 'in a list, the track before and the one after instead', array( 'nexttrack', 'pause', 'play', 'previoustrack', 'seekto' ) === $is( 'list.first.hands' ), implode( ' ', (array) $is( 'list.first.hands' ) ) );
check( 'which are the list’s', 'One' === $is( 'list.first.title' ) && 'Two' === $is( 'list.second.title' ) && 'Him' === $is( 'list.second.artist' ) && 'One' === $is( 'list.third.title' ), (string) json_encode( array( $is( 'list.first.title' ), $is( 'list.second.title' ), $is( 'list.third.title' ) ) ) );
check( 'with two players, the one that plays', 'Episode "twelve"' === $is( 'both.first' ) && 'The film' === $is( 'both.second' ), $is( 'both.first' ) . ' / ' . $is( 'both.second' ) );

echo PHP_EOL . '# The page’s own scripts' . PHP_EOL;

$names = array_map( static fn( $e ) => $e['name'] . ( 'progress' === $e['name'] ? ' ' . $e['percent'] : '' ), (array) $is( 'audio.told' ) );

check( 'told of each thing once, in order', array( 'play', 'pause', 'play', 'progress 25', 'progress 50', 'progress 75', 'complete' ) === $names || array( 'play', 'progress 25', 'pause', 'play', 'progress 50', 'progress 75', 'complete' ) === $names, implode( ', ', $names ) );

$last = (array) ( $is( 'audio.told' ) ? array_slice( (array) $is( 'audio.told' ), -1 )[0] : array() );

check( 'with what it was', 'audio' === $last['medium'] && 'Episode "twelve"' === $last['title'] && 'The podcast' === $last['artist'] && 60 === $last['duration'] && 60 === $last['seconds'] && 100 === $last['percent'], (string) json_encode( $last ) );
check( 'from the player it happened in', ! in_array( false, array_column( (array) $is( 'audio.told' ), 'from' ), true ) );
check( 'each track of a list is its own', array( 'play One', 'play Two', 'play One' ) === array_values( array_filter( (array) $is( 'list.told' ), static fn( $line ) => str_starts_with( $line, 'play' ) ) ), implode( ', ', (array) $is( 'list.told' ) ) );

echo PHP_EOL . '# Google Analytics' . PHP_EOL;

$sent = array_map( static fn( $e ) => $e[1] . ' ' . ( $e[2]['audio_percent'] ?? '' ), (array) $is( 'audio.sent' ) );

check( 'the start, each quarter and the end', array( 'audio_start 0', 'audio_progress 25', 'audio_progress 50', 'audio_progress 75', 'audio_complete 100' ) === $sent, implode( ', ', $sent ) );
check( 'with the title and the length', 'Episode "twelve"' === $is( 'audio.sent.0.2.audio_title' ) && 60 === $is( 'audio.sent.0.2.audio_duration' ) && 'event' === $is( 'audio.sent.0.0' ) );
check( 'a video under the names Google knows', array( 'video_start', 'video_progress' ) === array_column( (array) $is( 'video.layer' ), 'event' ) && 'The film' === $is( 'video.layer.0.video_title' ) && 25 === $is( 'video.layer.1.video_percent' ), (string) json_encode( $is( 'video.layer' ) ) );
check( 'a captured email, and never the address', 1 === count( array_keys( array_column( (array) $is( 'gate.layer' ), 'event' ), 'generate_lead', true ) ) && 'news' === $is( 'gate.told.list' ) && ! str_contains( (string) json_encode( $seen['gate'] ), 'somebody' ), (string) json_encode( $seen['gate'] ) );
check( 'and a site that has not asked for it sends nothing', 'undefined' === $is( 'list.layer' ) );
check( 'with no error in any of them', array() === $seen['errors'], implode( ' ', (array) $seen['errors'] ) );

echo PHP_EOL . ( 0 === $failures ? 'All checks passed.' : "{$failures} check(s) failed." ) . PHP_EOL;
exit( $failures > 0 ? 1 : 0 );
