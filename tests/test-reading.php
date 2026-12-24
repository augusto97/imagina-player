<?php
/**
 * What there is to read of what is played.
 *
 * Subtitles are the words of a recording, and only a video could show them:
 * an audio had nowhere to put them, a list forgot them from its second entry
 * on, and a transcript was an empty box until a script filled it — nothing
 * for a search engine, and nothing for somebody whose script did not run.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/browser.php';

use ImaginaPlayer\Media\Captions;
use ImaginaPlayer\Player\Attributes;
use ImaginaPlayer\Render\PlayerRenderer;
use ImaginaPlayer\Render\PlaylistRenderer;
use ImaginaPlayer\Shortcodes\PlayerShortcode;

$failures = 0;
function check( string $label, bool $ok, string $detail = '' ): void {
	global $failures;
	if ( ! $ok ) { $failures++; }
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : "  [{$detail}]" ) . PHP_EOL;
}

$root    = dirname( __DIR__ );
$workdir = $root . '/build/.reading-test';
$uploads = $workdir . '/uploads';

wp_mkdir_p( $uploads );

$GLOBALS['stub_uploads_dir'] = $uploads;

file_put_contents(
	$uploads . '/uno.vtt',
	"WEBVTT\n\n1\n00:00.000 --> 00:04.000\n<v Ana>Hola &amp; bienvenidos\n\n2\n00:04.000 --> 00:08.000\na la <i>primera</i> clase.\n\n3\n00:08.000 --> 00:12.000\na la primera clase.\n\n4\n00:20.000 --> 00:24.000\nY ahora, la segunda idea.\n"
);
file_put_contents( $uploads . '/dos.vtt', "WEBVTT\n\n00:00.000 --> 00:05.000\nEsta es la lección dos\n\n00:05.000 --> 00:09.000\ncon sus propias palabras\n" );
file_put_contents( $uploads . '/uno.wav', imgp_test_wav() );
file_put_contents( $uploads . '/dos.wav', imgp_test_wav( 30 ) );

$at    = 'https://example.test/wp-content/uploads/';
$uno   = array( array( 'src' => $at . 'uno.vtt', 'srclang' => 'es', 'label' => 'Español' ) );
$parts = array( array( 'start' => '0', 'title' => 'Saludo' ), array( 'start' => '0:20', 'title' => 'Segunda idea' ), array( 'start' => '0:40', 'title' => 'Cierre' ) );

echo '# From subtitles to a text' . PHP_EOL;

$lines = Captions::transcript( (string) file_get_contents( $uploads . '/uno.vtt' ) );
$said  = implode( ' ', array_column( $lines, 'text' ) );

check( 'cues are joined into sentences, without their markup or a line held over two of them', 'Hola & bienvenidos a la primera clase. Y ahora, la segunda idea.' === $said, $said );
check( 'each part keeps its time', 0.0 === $lines[0]['at'] );
check( 'a file with nothing in it is nothing', array() === Captions::transcript( "WEBVTT\n" ) );

echo PHP_EOL . '# In the page' . PHP_EOL;

$renderer = new PlayerRenderer();
$audio    = $renderer->render( array( 'src' => $at . 'uno.wav', 'title' => 'Uno', 'tracks' => $uno, 'chapters' => $parts ) );
$plain    = $renderer->render( array( 'src' => $at . 'uno.wav', 'title' => 'Uno' ) );
$button   = $renderer->render( array( 'src' => $at . 'uno.wav', 'skin' => 'button', 'tracks' => $uno, 'chapters' => $parts ) );
$film     = $renderer->render( array( 'src' => $at . 'clip.mp4', 'tracks' => $uno ) );
$asked    = $renderer->render( array( 'src' => $at . 'clip.mp4', 'tracks' => $uno, 'videoTranscript' => 'yes' ) );
$locked   = $renderer->render( array( 'src' => $at . 'uno.wav', 'tracks' => $uno, 'chapters' => $parts, 'accessRule' => 'members' ) );

check( 'an audio with subtitles has its words in the page', str_contains( $audio, 'Hola &amp; bienvenidos a la primera clase.' ), $audio );
check( 'beside the time each is said', 1 === preg_match( '/imgp__cue-at">0:00</', $audio ) );
check( 'and its chapters as a list to press', 3 === substr_count( $audio, 'data-at=' ) && str_contains( $audio, 'Segunda idea' ) );
check( 'both closed until opened', ! preg_match( '/<details[^>]* open/', $audio ) );
check( 'an audio without either is as it was', ! str_contains( $plain, 'imgp__transcript' ) );
check( 'nor on a lone play button, which has no room for them', ! str_contains( $button, 'imgp__transcript' ) );
check( 'a video shows its transcript when asked, now with the words in it', ! str_contains( $film, 'imgp__transcript' ) && str_contains( $asked, 'Hola &amp; bienvenidos' ) );
check( 'what is locked is not read out either', ! str_contains( $locked, 'bienvenidos' ) && ! str_contains( $locked, 'Segunda idea' ), $locked );

echo PHP_EOL . '# Written as text' . PHP_EOL;

check( 'one address is one file', array( $at . 'uno.vtt' ) === array_column( Attributes::tracks_from_text( $at . 'uno.vtt' ), 'src' ) );
$two = Attributes::tracks_from_text( 'es=' . $at . 'es.vtt | pt-br=' . $at . 'pt.vtt?v=2' );
check( 'several say their language', array( 'es', 'pt-br' ) === array_column( $two, 'srclang' ) && array( $at . 'es.vtt', $at . 'pt.vtt?v=2' ) === array_column( $two, 'src' ), json_encode( $two ) );
check( 'and are named, for the menu', '' !== $two[0]['label'] );
check( 'an address with an equals sign is not a language', $at . 'a.vtt?es=1' === Attributes::tracks_from_text( $at . 'a.vtt?es=1' )[0]['src'] );
check( 'nothing is nothing', array() === Attributes::tracks_from_text( '' ) && array() === Attributes::chapters_from_text( '' ) );
$written = Attributes::chapters_from_text( "0:00 Intro | 1:30 - Segunda parte\n[01:02:03] Fin\nsin tiempo" );
check( 'chapters are a time and a title', array( '0:00', '1:30', '01:02:03' ) === array_column( $written, 'start' ) && array( 'Intro', 'Segunda parte', 'Fin' ) === array_column( $written, 'title' ), json_encode( $written ) );

$short = ( new PlayerShortcode() )->render( array( 'src' => $at . 'uno.wav', 'subtitles' => 'es=' . $at . 'uno.vtt', 'chapters' => '0:00 Saludo | 0:20 Segunda idea' ) );
check( 'a shortcode takes both', str_contains( $short, 'Hola &amp; bienvenidos' ) && 2 === substr_count( $short, 'data-at=' ), $short );

echo PHP_EOL . '# A list' . PHP_EOL;

$items = array(
	array( 'src' => $at . 'uno.wav', 'title' => 'Lección uno' ),
	array( 'src' => $at . 'dos.wav', 'title' => 'Lección dos', 'tracks' => array( array( 'src' => $at . 'dos.vtt', 'srclang' => 'es', 'label' => 'Español' ) ), 'chapters' => array( array( 'start' => 0, 'title' => 'Arranque' ), array( 'start' => 10, 'title' => 'Mitad' ) ) ),
	array( 'src' => $at . 'uno.wav', 'title' => 'Lección tres' ),
);
$list = ( new PlaylistRenderer() )->render( array( 'items' => $items, 'heading' => 'Curso' ) );
$none = ( new PlaylistRenderer() )->render( array( 'items' => array( $items[0], $items[2] ), 'heading' => 'Curso', 'headingLevel' => 2 ) );
$odd  = ( new PlaylistRenderer() )->render( array( 'items' => array( $items[0] ), 'heading' => 'Curso', 'headingLevel' => 9 ) );

check( 'one entry with subtitles is enough for the place to put them', str_contains( $list, 'imgp__transcript' ) && ! str_contains( $none, 'imgp__transcript' ) );
check( 'which is put away while the first, that has none, plays', 2 === preg_match_all( '/<details class="imgp__transcript[^>]* hidden>/', $list ) );
check( 'the title of the list is where it belongs in the page', str_contains( $list, '<h3 class="imgp-playlist__heading">' ) && str_contains( $none, '<h2 class="imgp-playlist__heading">' ) );
check( 'and never a level there is not', str_contains( $odd, '<h6 ' ) );

echo PHP_EOL . '# In a browser' . PHP_EOL;

if ( '' === imgp_test_browser() ) {
	echo 'SKIP  no Chromium found; nothing was read' . PHP_EOL;
	exec( 'rm -rf ' . escapeshellarg( $workdir ) );
	echo PHP_EOL . ( $failures ? "{$failures} FAILURE(S)" : 'All checks passed.' ) . PHP_EOL;
	exit( $failures ? 1 : 0 );
}

$r = imgp_test_visit(
	$workdir,
	array(
		'audio' => "<main>{$audio}</main>",
		'list'  => "<main>{$list}</main>",
		'plain' => "<main>{$plain}</main>",
	),
	<<<'JS'
const out = {};
const words = ( page ) => page.$$eval( '.imgp__transcript:not(.imgp__chapters) .imgp__cue-said', ( all ) => all.map( ( one ) => one.textContent ) );
const chapters = ( page ) => page.$$eval( '.imgp__chapters .imgp__cue-said', ( all ) => all.map( ( one ) => one.textContent ) );
const time = ( page ) => page.$eval( '.imgp__media', ( media ) => media.currentTime );

let page = await open( 'plain' );
await sleep( 300 );
out.plainAsks = page.asked.filter( ( one ) => /reading|transcript/.test( one ) );
await page.close();

page = await open( 'audio' );
await page.waitForFunction( () => document.querySelector( '.imgp__media' ).readyState > 0 );
out.asksReading = page.asked.some( ( one ) => /imagina-reading/.test( one ) );
out.notYet = ! page.asked.some( ( one ) => /imagina-transcript|\.vtt/.test( one ) );
await page.click( '.imgp__transcript:not(.imgp__chapters) > summary' );
await page.waitForSelector( '.imgp__transcript:not(.imgp__chapters) button.imgp__cue' );
out.lines = await words( page );
out.stops = await page.$$eval( '.imgp__transcript:not(.imgp__chapters) button.imgp__cue', ( all ) => all.filter( ( one ) => 0 === one.tabIndex ).length );
await page.focus( '.imgp__transcript:not(.imgp__chapters) button.imgp__cue[tabindex="0"]' );
await page.keyboard.press( 'ArrowDown' );
await page.keyboard.press( 'ArrowDown' );
await page.keyboard.press( 'ArrowDown' );
out.arrowsTo = await page.evaluate( () => document.activeElement.querySelector( '.imgp__cue-said' )?.textContent );
await page.keyboard.press( 'Enter' );
await sleep( 250 );
out.lineAt = await time( page );
// Two lines tall, as an hour of talk is in its box: the one said stays in it.
out.kept = await page.evaluate( async () => {
	const body = document.querySelector( '.imgp__transcript:not(.imgp__chapters) .imgp__transcript-body' );
	const media = document.querySelector( '.imgp__media' );

	document.activeElement.blur();
	body.style.maxHeight = '60px';
	body.style.height = '60px';
	body.style.overflow = 'auto';

	const seen = [];

	for ( const at of [ 0.5, 20.5, 0.5 ] ) {
		media.currentTime = at;
		await new Promise( ( done ) => setTimeout( done, 900 ) );

		const line = body.querySelector( '.is-current' );
		const box = body.getBoundingClientRect();
		const own = line.getBoundingClientRect();

		seen.push( own.top >= box.top - 1 && own.bottom <= box.bottom + 1 );
	}

	const line = body.querySelector( '.is-current' );
	const other = body.querySelector( '.imgp__cue:not(.is-current)' );

	return { seen, tall: other.offsetHeight, told: getComputedStyle( line ).backgroundColor !== getComputedStyle( other ).backgroundColor && getComputedStyle( line ).backgroundImage.includes( 'gradient' ) };
} );
out.marks = await page.$$eval( '.imgp__mark', ( all ) => all.map( ( one ) => Math.round( parseFloat( one.style.left ) ) ) );
await page.click( '.imgp__chapters > summary' );
await page.click( '.imgp__chapters .imgp__cue >> nth=2' );
await sleep( 400 );
out.chapterAt = await time( page );
out.chapterPlays = await page.$eval( '.imgp__media', ( media ) => ! media.paused );
out.current = await page.$$eval( '.imgp__chapters [aria-current="true"]', ( all ) => all.map( ( one ) => one.querySelector( '.imgp__cue-said' ).textContent ) );
await page.click( '.imgp__chapters > summary' );
out.named = await page.textContent( '.imgp__chapters-now' );
out.namedShown = await page.isVisible( '.imgp__chapters-now' );
await page.close();

page = await open( 'list' );
await sleep( 300 );
out.firstHas = await page.$$eval( '.imgp__transcript', ( all ) => all.filter( ( one ) => ! one.hidden ).length );
await page.click( '.imgp-playlist__link >> nth=1' );
await page.waitForFunction( () => ! document.querySelector( '.imgp__chapters' ).hidden );
out.secondChapters = await chapters( page );
await page.click( '.imgp__transcript:not(.imgp__chapters) > summary' );
await page.waitForSelector( '.imgp__transcript:not(.imgp__chapters) button.imgp__cue' );
out.secondWords = await words( page );
out.secondMarks = await page.waitForSelector( '.imgp__mark', { timeout: 4000, state: 'attached' } ).then( () => true, () => false );
out.saidByClick = await page.textContent( '.imgp-playlist__now' );
// To its end, and on by itself.
await page.$eval( '.imgp__media', ( media ) => { media.currentTime = media.duration - 0.2; return media.play(); } );
await page.waitForFunction( () => document.querySelectorAll( '.imgp-playlist__item' )[ 2 ].classList.contains( 'is-current' ), null, { timeout: 8000 } );
await sleep( 200 );
out.thirdHas = await page.$$eval( '.imgp__transcript', ( all ) => all.filter( ( one ) => ! one.hidden ).length );
out.thirdMarks = await page.$$eval( '.imgp__mark', ( all ) => all.length );
out.said = await page.textContent( '.imgp-playlist__now' );
await page.click( '.imgp-playlist__link >> nth=1' );
await page.waitForFunction( () => 2 === document.querySelectorAll( '.imgp__transcript:not(.imgp__chapters) button.imgp__cue' ).length, null, { timeout: 5000 } ).catch( () => {} );
out.backWords = await words( page );
await page.close();

return out;
JS
);

exec( 'rm -rf ' . escapeshellarg( $workdir ) );

$json = static fn( $value ): string => (string) json_encode( $value, JSON_UNESCAPED_UNICODE );

check( 'the pages ran, without an error', ! isset( $r['failed'] ) && array() === ( $r['errors'] ?? null ), $json( $r['failed'] ?? $r['errors'] ?? null ) );
check( 'a player with nothing to read asks for nothing', array() === ( $r['plainAsks'] ?? null ), $json( $r['plainAsks'] ?? null ) );
check( 'one with something asks for the small half, and for the subtitles only when opened', true === ( $r['asksReading'] ?? null ) && true === ( $r['notYet'] ?? null ) );
check( 'opened, each cue is a line', array( 'Hola & bienvenidos', 'a la primera clase.', 'a la primera clase.', 'Y ahora, la segunda idea.' ) === ( $r['lines'] ?? null ), $json( $r['lines'] ?? null ) );
check( 'the keyboard stops at the list once', 1 === ( $r['stops'] ?? null ), $json( $r['stops'] ?? null ) );
check( 'and walks it with the arrows', 'Y ahora, la segunda idea.' === ( $r['arrowsTo'] ?? null ), $json( $r['arrowsTo'] ?? null ) );
check( 'and a line takes the sound to where it is said', abs( ( $r['lineAt'] ?? 0 ) - 20 ) < 1.5, $json( $r['lineAt'] ?? null ) );
check( 'the line being said stays in sight', array( true, true, true ) === ( $r['kept']['seen'] ?? null ), $json( $r['kept'] ?? null ) );
check( 'and looks different from the rest, which are tall enough for a finger', true === ( $r['kept']['told'] ?? null ) && ( $r['kept']['tall'] ?? 0 ) >= 24, $json( $r['kept'] ?? null ) );
check( 'chapters are marked on the waveform', array( 33, 67 ) === ( $r['marks'] ?? null ), $json( $r['marks'] ?? null ) );
check( 'pressing one goes there, and plays', abs( ( $r['chapterAt'] ?? 0 ) - 40 ) < 1.5 && true === ( $r['chapterPlays'] ?? null ), $json( $r['chapterAt'] ?? null ) );
check( 'the one playing is marked, for the eye and for a screen reader', array( 'Cierre' ) === ( $r['current'] ?? null ), $json( $r['current'] ?? null ) );
check( 'and named while the list is closed', 'Cierre' === ( $r['named'] ?? null ) && true === ( $r['namedShown'] ?? null ), $json( $r['named'] ?? null ) );
check( 'in a list, the first entry has nothing to read', 0 === ( $r['firstHas'] ?? null ), $json( $r['firstHas'] ?? null ) );
check( 'the second brings its chapters', array( 'Arranque', 'Mitad' ) === ( $r['secondChapters'] ?? null ), $json( $r['secondChapters'] ?? null ) );
check( 'and its words', array( 'Esta es la lección dos', 'con sus propias palabras' ) === ( $r['secondWords'] ?? null ), $json( $r['secondWords'] ?? null ) );
check( 'and its marks', true === ( $r['secondMarks'] ?? null ) );
check( 'what somebody presses is not read back to them', '' === trim( (string) ( $r['saidByClick'] ?? '?' ) ), $json( $r['saidByClick'] ?? null ) );
check( 'the third takes them all away', 0 === ( $r['thirdHas'] ?? null ) && 0 === ( $r['thirdMarks'] ?? null ), $json( array( $r['thirdHas'] ?? null, $r['thirdMarks'] ?? null ) ) );
check( 'and started by itself, so it is said', str_contains( (string) ( $r['said'] ?? '' ), 'Lección tres' ), $json( $r['said'] ?? null ) );
check( 'going back brings back the second’s', 2 === count( (array) ( $r['backWords'] ?? array() ) ), $json( $r['backWords'] ?? null ) );

echo PHP_EOL . ( $failures ? "{$failures} FAILURE(S)" : 'All checks passed.' ) . PHP_EOL;
exit( $failures ? 1 : 0 );
