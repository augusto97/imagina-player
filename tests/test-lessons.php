<?php
/**
 * A lesson of a course plugin, finished by watching it; and the television.
 *
 * Marking a lesson done is a promise a school makes about somebody: it is
 * worth nothing if it can be had by dragging the bar to the end, by somebody
 * who is not enrolled, or past the quiz. So each course plugin is stood in for
 * by the functions it really has, with a gate that says no, and what is
 * checked is that no is what comes back.
 *
 * Tutor LMS 4, LifterLMS and Sensei were also run for real, with a course, a
 * student and a quiz; LearnDash, which is not free, only against what its
 * documentation says of these functions.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/browser.php';

use ImaginaPlayer\Integrations\Lessons;
use ImaginaPlayer\Render\PlayerRenderer;
use ImaginaPlayer\Render\PlaylistRenderer;
use ImaginaPlayer\Rest\LessonController;
use ImaginaPlayer\Shortcodes\PlayerShortcode;
use ImaginaPlayer\Shortcodes\PlaylistShortcode;

$failures = 0;

function check( string $label, bool $ok, string $detail = '' ): void {
	global $failures;
	if ( ! $ok ) { $failures++; }
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : "  [{$detail}]" ) . PHP_EOL;
}

if ( ! function_exists( 'get_post' ) ) {
	function get_post( $id = 0 ) { return (object) array( 'ID' => (int) $id ); }
}

if ( ! function_exists( 'remove_action' ) ) {
	function remove_action( $hook, $run, $priority = 10 ) {
		foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ] ?? array() as $key => $callback ) {
			if ( $callback['function'] === $run ) { unset( $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ][ $key ] ); }
		}
	}
}

// Who is enrolled, what is done, and what each plugin would refuse.
$GLOBALS['school'] = array( 'enrolled' => array( 7 ), 'done' => array(), 'refuses' => array(), 'calls' => array() );

function school_said( string $what ): void { $GLOBALS['school']['calls'][] = $what; }
function school_done( int $user, int $post ): bool { return in_array( "$user:$post", $GLOBALS['school']['done'], true ); }
function school_finish( int $user, int $post ): void { $GLOBALS['school']['done'][] = "$user:$post"; }
function school_refuses( int $post ): bool { return in_array( $post, $GLOBALS['school']['refuses'], true ); }
function school_enrolled( int $user ): bool { return in_array( $user, $GLOBALS['school']['enrolled'], true ); }

function open_school( string $system ): void {
	switch ( $system ) {
		case 'sensei':
			class Sensei_Utils {
				public static function sensei_start_lesson( $lesson, $user, $complete = false ) { school_said( 'sensei' ); $complete && school_finish( $user, $lesson ); }
				public static function user_completed_lesson( $lesson, $user ) { return school_done( $user, $lesson ); }
			}
			class Sensei_Course { public static function is_user_enrolled( $course, $user ) { return 900 === $course && school_enrolled( $user ); } }
			class Sensei_Lesson {
				public static function is_prerequisite_complete( $lesson, $user ) { return true; }
				public function get_course_id( $lesson ) { return 900; }
				public function lesson_has_quiz_with_questions_and_pass_required( $lesson ) { return school_refuses( $lesson ); }
			}
			function Sensei() { return (object) array( 'lesson' => new Sensei_Lesson() ); }
			function sensei_get_prev_next_lessons( $lesson ) { return array( 'next' => array( 'url' => 'https://example.test/?p=' . ( $lesson + 1 ) ) ); }
			break;

		case 'lifterlms':
			class LLMS_Lesson { public function __construct( private int $id ) {} public function get_next_lesson() { return $this->id + 1; } }
			function llms_mark_complete() {}
			function llms_is_user_enrolled( $user, $post ) { return school_enrolled( $user ); }
			function llms_is_complete( $user, $post, $type ) { return 'lesson' === $type && school_done( $user, $post ); }
			add_action( 'llms_trigger_lesson_completion', static function ( $user, $lesson ) { school_said( 'lifterlms' ); school_refuses( $lesson ) || school_finish( $user, $lesson ); } );
			break;

		case 'tutor':
			class Stub_Tutor_Model { public static function mark_lesson_complete( $post, $user ) { school_said( 'tutor' ); school_finish( $user, $post ); } }
			class Stub_Tutor_Lesson { public function tutor_lesson_completed_after() { school_said( 'REDIRECTED' ); } }
			class_alias( 'Stub_Tutor_Model', 'Tutor\Models\LessonModel' );
			class_alias( 'Stub_Tutor_Lesson', 'TUTOR\Lesson' );
			function tutor_utils() {
				return new class() {
					public function get_course_id_by( $what, $id ) { return 'lesson' === $what ? 900 : 0; }
					public function is_enrolled( $course, $user ) { return 900 === $course && school_enrolled( $user ); }
					public function is_completed_lesson( $post, $user ) { return school_done( $user, $post ) ? '1798067576' : false; }
					public function get_course_prev_next_contents_by_id( $post ) { return (object) array( 'next_id' => $post + 1 ); }
				};
			}
			$GLOBALS['wp_filter']['tutor_lesson_completed_after'] = (object) array( 'callbacks' => array( 999 => array( 'its' => array( 'function' => array( new Stub_Tutor_Lesson(), 'tutor_lesson_completed_after' ) ) ), 10 => array( 'theirs' => array( 'function' => 'school_said' ) ) ) );
			add_filter( 'tutor_validate_lesson_complete', static fn( $ok, $user = 0, $lesson = 0 ) => $ok && ! school_refuses( (int) $lesson ), 10, 3 );
			break;

		case 'learndash':
			function learndash_get_course_id( $post ) { return 901; }
			function sfwd_lms_has_access( $post, $user ) { return school_enrolled( $user ); }
			function learndash_can_complete_step( $user, $step, $course ) { return 901 === $course && ! school_refuses( $step ); }
			function learndash_process_mark_complete( $user, $post, $force, $course ) { school_said( 'learndash' . ( $force ? ' FORCED' : '' ) ); school_finish( $user, $post ); }
			function learndash_user_progress_is_step_complete( $user, $course, $step ) { return 901 === $course && school_done( $user, $step ); }
			function learndash_next_post_link( $link, $url, $post ) { return $url && is_object( $post ) ? 'https://example.test/?p=' . ( $post->ID + 1 ) : ''; }
			break;
	}
}

$rest = static fn( string $claim ): array => Lessons::complete( $claim );

foreach ( array( 'lesson' => 40, 'sfwd-lessons' => 50, 'sfwd-topic' => 60, 'post' => 70 ) as $type => $first ) {
	for ( $i = 0; $i < 6; $i++ ) { $GLOBALS['stub_posts'][ $first + $i ] = array( 'type' => $type, 'title' => "$type $i" ); }
}

echo '# A site without a course plugin' . PHP_EOL;

$GLOBALS['stub_current_user'] = 7;
check( 'there is none', '' === Lessons::here() );
check( 'a post called lesson by something else is not one', '' === Lessons::system( 40 ) && '' === Lessons::claim( 40 ) );

foreach ( array( 'sensei' => 'Sensei LMS', 'lifterlms' => 'LifterLMS', 'tutor' => 'Tutor LMS', 'learndash' => 'LearnDash' ) as $system => $name ) {
	echo PHP_EOL . "# {$name}" . PHP_EOL;

	open_school( $system );
	$GLOBALS['school'] = array( 'enrolled' => array( 7 ), 'done' => array(), 'refuses' => array(), 'calls' => array() );
	$first             = 'learndash' === $system ? 50 : 40;

	check( 'is known by name', $name === Lessons::here(), Lessons::here() );
	check( 'and its lessons are its', $system === Lessons::system( $first ), Lessons::system( $first ) );
	check( 'a post is not', '' === Lessons::system( 70 ) && '' === Lessons::claim( 70 ) );

	$GLOBALS['stub_current_user'] = 0;
	check( 'nobody signed in is given nothing to finish', '' === Lessons::claim( $first ) );

	$GLOBALS['stub_current_user'] = 7;
	$claim                        = Lessons::claim( $first );
	$heard                        = array();
	$GLOBALS['stub_actions']['imagina_player_lesson_completed'] = array( static function ( ...$said ) use ( &$heard ) { $heard[] = $said; } );

	$GLOBALS['stub_current_user'] = 0;
	check( 'nor can they use somebody else’s', false === $rest( $claim )['done'] && array() === $GLOBALS['school']['calls'] );

	$GLOBALS['stub_current_user'] = 8;
	check( 'somebody who is not enrolled does not finish it', false === $rest( $claim )['done'] && array() === $GLOBALS['school']['done'], implode( ',', $GLOBALS['school']['done'] ) );

	$GLOBALS['stub_current_user'] = 7;
	$answer                       = $rest( $claim );
	check( 'a student does, and is told where to go on', true === $answer['done'] && 'https://example.test/?p=' . ( $first + 1 ) === $answer['next'], json_encode( $answer ) );
	check( 'by asking the plugin, once and without forcing it', array( $system ) === $GLOBALS['school']['calls'], implode( ',', $GLOBALS['school']['calls'] ) );
	check( 'and other code hears of it', array( array( $first, 7, $system ) ) === $heard, json_encode( $heard ) );
	check( 'asked again, it is done and nothing is done twice', true === $rest( $claim )['done'] && 1 === count( $GLOBALS['school']['calls'] ) && 1 === count( $heard ) );
	check( 'and the page has nothing more to finish', '' === Lessons::claim( $first ) );

	$GLOBALS['school']['refuses'] = array( $first + 2 );
	check( 'a lesson with a quiz to pass is not finished', false === $rest( Lessons::claim( $first + 2 ) )['done'] && ! school_done( 7, $first + 2 ) );
	check( 'a claim that was written by hand is nothing', false === $rest( 'eyJwb3N0Ijo0MX0.abc' )['done'] && false === $rest( '' )['done'] && false === $rest( substr( $claim, 0, -2 ) . 'aa' )['done'] );
}

check( 'a topic of LearnDash counts too', 'learndash' === Lessons::system( 60 ) );
check( 'and Tutor’s own button is not left without the others that listen', array( 10 ) === array_keys( array_filter( $GLOBALS['wp_filter']['tutor_lesson_completed_after']->callbacks ) ) );

echo PHP_EOL . '# Another course plugin' . PHP_EOL;

$GLOBALS['mine'] = array();
add_filter( 'imagina_player_lesson_system', static fn( $found, $post ) => 70 === $post ? 'mine' : $found, 10, 2 );
add_filter( 'imagina_player_lesson_is_complete', static fn( $done, $post, $user, $system ) => 'mine' === $system && in_array( $post, $GLOBALS['mine'], true ), 10, 4 );
add_action( 'imagina_player_complete_lesson', static function ( $post ) { $GLOBALS['mine'][] = $post; } );
check( 'can be added with two filters and an action', true === $rest( Lessons::claim( 70 ) )['done'] );

echo PHP_EOL . '# What a page is given' . PHP_EOL;

$renderer = new PlayerRenderer( new ImaginaPlayer\Peaks\PeaksRepository() );
$said     = static function ( string $html ): array {
	return preg_match( '/data-imagina-player="([^"]+)"/', $html, $m ) ? (array) json_decode( html_entity_decode( $m[1], ENT_QUOTES ), true ) : array();
};
$video = array( 'src' => 'https://example.test/wp-content/uploads/class.mp4', 'title' => 'Class', 'completeLesson' => true );

$GLOBALS['stub_current_post'] = 43;
$config                       = $said( $renderer->render( $video ) );
check( 'a player asked to finish the lesson has what it takes', '' !== ( $config['lesson'] ?? '' ) );
check( 'which is for this lesson', true === $rest( (string) $config['lesson'] )['done'] && school_done( 7, 43 ) );
check( 'and once done, no longer', ! isset( $said( $renderer->render( $video ) )['lesson'] ) );

$GLOBALS['stub_current_post'] = 44;
check( 'one that was not asked has nothing', ! isset( $said( $renderer->render( array( 'completeLesson' => false ) + $video ) )['lesson'] ) );
check( 'nor has a station, which has no end', ! isset( $said( $renderer->render( array( 'src' => 'https://radio.example.com/live', 'station' => true, 'completeLesson' => true ) ) )['lesson'] ) );
$GLOBALS['stub_current_post'] = 71;
check( 'nor one on a page that is no lesson', ! isset( $said( $renderer->render( $video ) )['lesson'] ) );

$GLOBALS['stub_current_post'] = 44;
check( 'the shortcode takes complete_lesson', isset( $said( ( new PlayerShortcode( $renderer ) )->render( array( 'src' => $video['src'], 'complete_lesson' => 'yes' ) ) )['lesson'] ) );

$tracks = 'https://example.test/wp-content/uploads/a.wav, https://example.test/wp-content/uploads/b.wav';
$list   = new PlaylistRenderer( $renderer, new ImaginaPlayer\Peaks\PeaksRepository() );
$course = static function ( string $html ): array {
	return preg_match( '/data-imagina-course="([^"]+)"/', $html, $m ) ? (array) json_decode( html_entity_decode( $m[1], ENT_QUOTES ), true ) : array();
};
$items  = array( array( 'src' => 'https://example.test/wp-content/uploads/a.wav', 'title' => 'A' ), array( 'src' => 'https://example.test/wp-content/uploads/b.wav', 'title' => 'B' ) );
$album  = $list->render( array( 'items' => $items, 'course' => true, 'completeLesson' => true ) );
check( 'a list that is a course can finish it as a whole', '' !== ( $course( $album )['lesson'] ?? '' ) );
check( 'and its player does not do it by itself', ! isset( $said( $album )['lesson'] ) );
check( 'a list that is not a course does not count, and cannot', array() === $course( $list->render( array( 'items' => $items, 'completeLesson' => true ) ) ) );

$controller = new LessonController();
$controller->register_routes();
$response = null;
foreach ( $GLOBALS['stub_rest_routes'] ?? array() as $path => $route ) {
	if ( str_ends_with( (string) $path, '/lesson' ) ) { $response = $route; }
}
$GLOBALS['stub_current_user'] = 0;
check( 'the route is shut to whoever is not signed in', null === $response || false === ( $response['permission_callback'] )() );
$GLOBALS['stub_current_user'] = 7;

echo PHP_EOL . '# The television, on the page' . PHP_EOL;

$html = $renderer->render( $video );
check( 'a video may be sent, and has a button that waits', true === ( $said( $html )['cast'] ?? null ) && 1 === preg_match( '/imgp__vbtn--cast"[^>]*hidden/s', $html ) );
check( 'and still no download', str_contains( $html, 'nodownload' ) && ! str_contains( $html, 'disableremoteplayback' ) );
$off = $renderer->render( array( 'videoCast' => 'no' ) + $video );
check( 'turned off, there is neither', ! isset( $said( $off )['cast'] ) && ! str_contains( $off, 'imgp__vbtn--cast' ) && str_contains( $off, 'disableremoteplayback' ) );
$yt = $renderer->render( array( 'src' => 'https://www.youtube.com/watch?v=aqz-KE-bpKQ' ) );
check( 'a video on YouTube has its own', ! isset( $said( $yt )['cast'] ) && ! str_contains( $yt, 'imgp__vbtn--cast' ) );

$GLOBALS['stub_posts'][ 88 ] = array( 'type' => 'attachment', 'mime' => 'video/mp4', 'url' => 'https://example.test/wp-content/uploads/imagina-protected/x.mp4', 'title' => 'Shut' );
update_post_meta( 88, ImaginaPlayer\Protection\Vault::META_PROTECTED, 1 );
$shut = $renderer->render( array( 'attachmentId' => 88 ) );
check( 'a protected file is never sent', ! isset( $said( $shut )['cast'] ) && str_contains( $shut, 'disableremoteplayback' ), json_encode( $said( $shut )['cast'] ?? null ) );

echo PHP_EOL . '# In a browser' . PHP_EOL;

if ( '' === imgp_test_browser() ) {
	echo 'SKIP  no Chromium on this machine' . PHP_EOL . ( $failures ? "{$failures} FAILURE(S)" : 'All checks passed.' ) . PHP_EOL;
	exit( $failures ? 1 : 0 );
}

$workdir = sys_get_temp_dir() . '/imgp-lessons-' . getmypid();
mkdir( $workdir . '/uploads', 0777, true );
file_put_contents( $workdir . '/uploads/class.mp4', imgp_test_wav( 12 ) );
file_put_contents( $workdir . '/uploads/a.wav', imgp_test_wav( 5 ) );
file_put_contents( $workdir . '/uploads/b.wav', imgp_test_wav( 5 ) );

$GLOBALS['stub_posts'][ 89 ] = array( 'type' => 'attachment', 'mime' => 'audio/mpeg', 'url' => 'https://example.test/wp-content/uploads/imagina-protected/y.mp3', 'title' => 'Shut' );
update_post_meta( 89, ImaginaPlayer\Protection\Vault::META_PROTECTED, 1 );

$pages = array(
	'one'  => '<main>' . $renderer->render( $video ) . '</main>',
	'list' => '<main>' . $album . '</main>',
	'mixed' => '<main>' . $list->render( array( 'items' => array( $items[0], array( 'id' => 89 ) ) ) ) . '</main>',
	'song' => '<main>' . $renderer->render( array( 'src' => 'https://example.test/wp-content/uploads/a.wav', 'title' => 'Song', 'showMore' => 'yes' ) ) . '</main>',
);

$r = imgp_test_visit(
	$workdir,
	$pages,
	<<<'JS'
	const out = {};
	// What the course plugin answers: nothing the first time, then this.
	let answers = [];
	const sent = [];
	const answer = ( route, url ) => {
		if ( ! url.pathname.endsWith( '/lesson' ) ) { return route.fulfill( { status: 404, body: '' } ); }
		sent.push( [ route.request().postDataJSON(), route.request().headers()[ 'x-wp-nonce' ] ] );
		const next = answers.shift();
		return next ? route.fulfill( { status: 200, contentType: 'application/json', body: JSON.stringify( next ) } ) : route.fulfill( { status: 503, body: '' } );
	};
	const start = ( page, rate = 8 ) => page.evaluate( ( speed ) => { window.imaginaPlayer.nonce = 'n0nce'; const m = document.querySelector( '.imgp__media' ); m.muted = true; m.playbackRate = speed; document.querySelector( '.imgp__play' ).click(); }, rate );
	const seen = ( page ) => page.evaluate( () => Object.entries( localStorage ).filter( ( [ key ] ) => key.startsWith( 'imagina-player:lesson:' ) ).map( ( [ , value ] ) => value.split( '1' ).length - 1 )[ 0 ] ?? 0 );

	const page = await open( 'one', { answer } );
	await start( page, 1 );
	await page.waitForFunction( () => performance.getEntriesByType( 'resource' ).some( ( r ) => r.name.includes( 'imagina-lesson' ) ) );
	await sleep( 700 );
	await page.evaluate( () => { const m = document.querySelector( '.imgp__media' ); m.currentTime = m.duration - 0.4; } );
	await sleep( 1200 );
	out.skipped = [ sent.length, await seen( page ) ];

	answers = [ { done: true, next: 'https://example.test/next' } ];
	await page.evaluate( () => { window.heard = []; document.addEventListener( 'imagina:lesson', ( e ) => window.heard.push( e.detail.next ) ); const m = document.querySelector( '.imgp__media' ); m.currentTime = 0; m.playbackRate = 4; return m.play(); } );
	await page.waitForSelector( '.imgp-lesson__text' );
	out.sent = sent.slice();
	out.note = await page.evaluate( () => { const n = document.querySelector( '.imgp-lesson' ), p = document.querySelector( '.imgp' ), a = n.querySelector( 'a' ); return { role: n.getAttribute( 'role' ), text: n.querySelector( '.imgp-lesson__text' ).textContent, link: a.href, label: a.textContent, after: p.nextElementSibling === n, wide: Math.abs( n.offsetWidth - p.offsetWidth ), colour: getComputedStyle( a ).backgroundColor, heard: window.heard }; } );
	await page.evaluate( () => { const m = document.querySelector( '.imgp__media' ); m.currentTime = 0; return m.play(); } );
	await sleep( 1500 );
	out.once = sent.length;
	await page.close();

	// A quiz to pass: the plugin says no, and nobody is told they are done.
	answers = [ { done: false, next: '' } ]; sent.length = 0;
	const quiz = await open( 'one', { answer } );
	await start( quiz, 6 );
	for ( let i = 0; i < 50 && ! sent.length; i++ ) { await sleep( 100 ); }
	await sleep( 600 );
	out.quiz = [ sent.length, await quiz.locator( '.imgp-lesson' ).count() ];
	await quiz.close();

	// A whole list, one after the other.
	answers = [ { done: true, next: '' } ]; sent.length = 0;
	const list = await open( 'list', { answer } );
	await list.evaluate( () => { document.querySelector( '.imgp__media' ).addEventListener( 'play', ( e ) => { e.target.playbackRate = 3; } ); } );
	await start( list, 3 );
	await sleep( 1000 );
	out.half = sent.length;
	await list.waitForSelector( '.imgp-lesson__text' );
	out.list = await list.evaluate( () => [ document.querySelector( '.imgp-playlist' ).nextElementSibling?.className, document.querySelectorAll( '.imgp-lesson a' ).length ] );
	out.listSent = sent.length;
	await list.close();

	// A phone with a television in the room, and what it is asked.
	const room = async ( name, near ) => {
		const tv = await open( name, {} );
		await tv.evaluate( ( found ) => {
			window.asked = [];
			const remote = Object.assign( new EventTarget(), {
				watchAvailability( tell ) { window.asked.push( 'watch' ); window.tell = tell; if ( null === found ) { return Promise.reject( new DOMException( '', 'NotSupportedError' ) ); } tell( found ); return Promise.resolve( 1 ); },
				cancelWatchAvailability: () => Promise.resolve(),
				prompt() { window.asked.push( 'prompt' ); if ( null === found ) { return Promise.reject( new DOMException( '', 'NotFoundError' ) ); } this.dispatchEvent( new Event( 'connect' ) ); return Promise.resolve(); },
			} );
			Object.defineProperty( HTMLMediaElement.prototype, 'remote', { configurable: true, get: () => remote } );
		}, near );
		return tv;
	};
	const button = ( tv ) => tv.evaluate( () => { const b = document.querySelector( '.imgp__vbtn--cast' ); return b ? [ ! b.hidden, b.classList.contains( 'is-active' ) ] : null; } );
	const tv = await room( 'one', true );
	out.before = [ await button( tv ), await tv.evaluate( () => window.asked.length ) ];
	await start( tv, 1 );
	await tv.waitForFunction( () => window.asked.length );
	out.near = await button( tv );
	await tv.evaluate( () => document.querySelector( '.imgp__vbtn--cast' ).click() );
	out.there = [ await button( tv ), await tv.evaluate( () => window.asked.join() ) ];
	await tv.evaluate( () => window.tell( false ) );
	out.gone = await button( tv );
	await tv.close();

	const alone = await room( 'one', false );
	await start( alone, 1 );
	await alone.waitForFunction( () => window.asked.length );
	out.alone = await button( alone );
	await alone.close();

	const blind = await room( 'one', null );
	await start( blind, 1 );
	await blind.waitForFunction( () => ! document.querySelector( '.imgp__vbtn--cast' ).hidden );
	await blind.evaluate( () => document.querySelector( '.imgp__vbtn--cast' ).click() );
	await sleep( 100 );
	out.blind = await button( blind );
	await blind.close();

	const song = await room( 'song', true );
	await start( song, 1 );
	await song.waitForFunction( () => window.asked.length );
	await song.evaluate( () => document.querySelector( '.imgp__more' ).click() );
	out.menu = await song.evaluate( () => { const m = document.querySelector( '.imgp__more-menu' ).getBoundingClientRect(); return [ Math.round( m.top ), m.bottom <= window.innerHeight ]; } );
	await song.locator( 'text=Play on a TV or a speaker' ).click();
	out.song = await song.evaluate( () => [ window.asked.join(), document.querySelector( '.imgp__media' ).disableRemotePlayback ] );
	await song.close();

	// A list whose next track is protected.
	const mixed = await room( 'mixed', true );
	await start( mixed, 1 );
	await mixed.waitForFunction( () => window.asked.length );
	const go = ( at ) => mixed.evaluate( async ( index ) => {
		document.querySelectorAll( '.imgp-playlist__link' )[ index ].click();
		await new Promise( ( done ) => setTimeout( done, 500 ) );
		document.querySelector( '.imgp__more' ).click();
		await new Promise( ( done ) => setTimeout( done, 500 ) );
		const offered = /Play on a TV/.test( document.querySelector( '.imgp__more-wrap' ).textContent );
		document.querySelector( '.imgp__more' ).click();
		return [ document.querySelector( '.imgp__media' ).disableRemotePlayback, offered ];
	}, at );
	out.mixed = [ await go( 1 ), await go( 0 ) ];
	await mixed.close();

	return out;
JS
);

exec( 'rm -rf ' . escapeshellarg( $workdir ) );

if ( isset( $r['failed'] ) ) {
	check( 'the pages were visited', false, (string) $r['failed'] );
	exit( 1 );
}

$told = static fn( string $key ): string => (string) json_encode( $r[ $key ] ?? null );

check( 'nothing went wrong on the pages', array() === $r['errors'], $told( 'errors' ) );
check( 'dragging to the end does not finish it', 0 === $r['skipped'][0] && $r['skipped'][1] > 0 && $r['skipped'][1] < 40, $told( 'skipped' ) );
check( 'watching it does, with the page’s claim and the visitor’s nonce', 1 === count( $r['sent'] ) && '' !== ( $r['sent'][0][0]['claim'] ?? '' ) && 'n0nce' === $r['sent'][0][1], $told( 'sent' ) );
check( 'the student is told, aloud too', 'status' === $r['note']['role'] && 'Lesson complete' === $r['note']['text'], $told( 'note' ) );
check( 'with a way on to the next', 'https://example.test/next' === $r['note']['link'] && '' !== $r['note']['label'] );
check( 'under the player, as wide as it, in its colour', true === $r['note']['after'] && $r['note']['wide'] <= 1 && 'rgba(0, 0, 0, 0)' !== $r['note']['colour'], $told( 'note' ) );
check( 'and the page hears of it', array( 'https://example.test/next' ) === $r['note']['heard'] );
check( 'watched again, it is not said again', 1 === $r['once'], $told( 'once' ) );
check( 'when the plugin says no, nobody is told they are done', array( 1, 0 ) === $r['quiz'], $told( 'quiz' ) );
check( 'a list is not finished by its first track', 0 === $r['half'], $told( 'half' ) );
check( 'but by all of them, and says so after the list', 1 === $r['listSent'] && 'imgp-lesson' === $r['list'][0] && 0 === $r['list'][1], $told( 'list' ) . $told( 'listSent' ) );
check( 'nobody looks for a television before playing', array( array( false, false ), 0 ) === $r['before'], $told( 'before' ) );
check( 'with one near, the button comes', array( true, false ) === $r['near'], $told( 'near' ) );
check( 'and sends it there, and says that it is there', array( array( true, true ), 'watch,prompt' ) === $r['there'], $told( 'there' ) );
check( 'it goes when the television does', false === $r['gone'][0], $told( 'gone' ) );
check( 'with none, there is no button', array( false, false ) === $r['alone'], $told( 'alone' ) );
check( 'a browser that cannot look asks when pressed, and finding none stops offering', array( false, false ) === $r['blind'], $told( 'blind' ) );
check( 'an audio has it in its menu', array( 'watch,prompt', false ) === $r['song'], $told( 'song' ) );
check( 'which opens downwards on a player at the top of the page', $r['menu'][0] >= 0 && true === $r['menu'][1], $told( 'menu' ) );
check( 'a protected track in a list stays here, and the next may go', array( array( true, false ), array( false, true ) ) === $r['mixed'], $told( 'mixed' ) );

echo PHP_EOL . ( $failures ? "{$failures} FAILURE(S)" : 'All checks passed.' ) . PHP_EOL;
exit( $failures ? 1 : 0 );
