<?php
/**
 * A piece of a closed recording, for whoever may not play the rest.
 *
 * It is worth having only if the rest stays where it is: a page that plays
 * thirty seconds of an address with the whole file behind it has given the
 * file away. So this cuts real files and measures what comes out, and then
 * reads the pages for anything that leads to the whole.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/browser.php';

use ImaginaPlayer\Media\Cut;
use ImaginaPlayer\Peaks\PeaksGenerator;
use ImaginaPlayer\Player\Attributes;
use ImaginaPlayer\Protection\Sample;
use ImaginaPlayer\Render\PlayerRenderer;
use ImaginaPlayer\Render\PlaylistRenderer;
use ImaginaPlayer\Rest\SampleController;
use ImaginaPlayer\Shortcodes\PlayerShortcode;
use ImaginaPlayer\Shortcodes\PlaylistShortcode;

const ANY_SIZE = 100000000;

$failures = 0;

function check( string $label, bool $ok, string $detail = '' ): void {
	global $failures;
	if ( ! $ok ) { $failures++; }
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : "  [{$detail}]" ) . PHP_EOL;
}

$uploads = sys_get_temp_dir() . '/imgp-samples-' . getmypid();
$GLOBALS['stub_uploads_dir'] = $uploads;
mkdir( $uploads, 0777, true );

// There is a table for the waveform of each piece.
$GLOBALS['stub_table_exists'] = ImaginaPlayer\Peaks\PeaksRepository::table_name();

/** Frames of 128 kbit/s at 44.1 kHz, each with its number inside. */
function an_mp3( int $seconds, string $front = '' ): string {
	$out = $front;

	for ( $i = 0, $frames = (int) ceil( $seconds * 44100 / 1152 ); $i < $frames; $i++ ) {
		$out .= str_pad( "\xFF\xFB\x90\xC0" . str_repeat( "\0", 40 ) . sprintf( '#%07d', $i ), 417, "\0" );
	}

	return $out;
}

/** The numbers of the frames of one, and the count its first says there is. */
function frames_of( string $file ): array {
	$bytes = (string) file_get_contents( $file );
	preg_match_all( '~#(\d{7})~', $bytes, $m );
	$at = strpos( $bytes, 'Xing' );

	return array( array_map( 'intval', $m[1] ), false === $at ? 0 : unpack( 'N', $bytes, $at + 8 )[1] );
}

function put( int $id, string $name, string $bytes, string $mime, int $length, string $title ): string {
	global $uploads;
	file_put_contents( "$uploads/$name", $bytes );
	$GLOBALS['stub_posts'][ $id ]           = array( 'url' => 'https://example.test/wp-content/uploads/' . $name, 'mime' => $mime, 'file' => "$uploads/$name" );
	$GLOBALS['stub_attachment_meta'][ $id ] = $length > 0 ? array( 'length' => $length ) : array();
	$GLOBALS['stub_titles'][ $id ]          = $title;

	return "$uploads/$name";
}

/** The file on the disk behind an address of a sample. */
function on_disk( ?array $sample ): string {
	global $uploads;
	return null === $sample ? '' : str_replace( 'https://example.test/wp-content/uploads', $uploads, $sample['src'] );
}

/** As somebody who may not play it and cannot edit either. */
function as_visitor( int $user = 0 ): void {
	$GLOBALS['stub_current_user'] = $user;
	$GLOBALS['stub_caps']         = array();
}

$mp3 = put( 11, 'whole-song.mp3', an_mp3( 120 ), 'audio/mpeg', 120, 'Mar adentro' );
$wav = put( 12, 'whole-talk.wav', imgp_test_wav( 60 ), 'audio/wav', 60, 'La charla' );
put( 13, 'whole-jingle.mp3', an_mp3( 4 ), 'audio/mpeg', 4, 'Sintonia' );
put( 14, 'whole-fake.mp3', str_repeat( 'nothing to hear', 9000 ), 'audio/mpeg', 90, 'Roto' );
put( 15, 'whole-book.pdf', '%PDF-1.4', 'application/pdf', 0, 'Un libro' );

echo '# The knife' . PHP_EOL;

$to = $uploads . '/piece';
check( 'an MP3 is cut', Cut::make( $mp3, $to, 0, 30, ANY_SIZE ) );
list( $numbers, $said ) = frames_of( $to );
check( 'to thirty seconds of it, to the frame', 1149 === count( $numbers ) && 0 === $numbers[0], count( $numbers ) . '' );
check( 'and says so in front, for a browser to know the length', count( $numbers ) === $said, "$said" );

Cut::make( $mp3, $to, 45, 20, ANY_SIZE );
list( $numbers ) = frames_of( $to );
check( 'from the second it was asked to begin at', abs( $numbers[0] * 1152 / 44100 - 45 ) < 0.05 && abs( count( $numbers ) * 1152 / 44100 - 20 ) < 0.05, $numbers[0] . '+' . count( $numbers ) );

$tagged = put( 16, 'whole-tagged.mp3', an_mp3( 60, "ID3\x03\0\0\0\0\x07\x68" . str_repeat( "\xFF\xFB", 500 ) ), 'audio/mpeg', 60, 'Con portada' );
Cut::make( $tagged, $to, 0, 10, ANY_SIZE );
list( $numbers ) = frames_of( $to );
check( 'a cover in front of the sound is passed over, and does not come with it', 0 === $numbers[0] && ! str_contains( (string) file_get_contents( $to ), 'ID3' ) );

Cut::make( $mp3, $to, 0, 100, 100000 );
check( 'however many seconds, no more bytes than allowed', filesize( $to ) < 101500, filesize( $to ) . '' );
check( 'what is no MP3 inside is not cut into one', ! Cut::make( $GLOBALS['stub_posts'][14]['file'], $to, 0, 10, ANY_SIZE ) || filesize( $to ) < 1 );

Cut::make( $wav, $to, 10, 5, ANY_SIZE );
$bytes = (string) file_get_contents( $to );
check( 'a WAV is cut, with a header of its own', 44 + 5 * 8000 === strlen( $bytes ) && 5 * 8000 === unpack( 'V', $bytes, 40 )[1] && strlen( $bytes ) - 8 === unpack( 'V', $bytes, 4 )[1], strlen( $bytes ) . '' );
check( 'nothing else is taken for a recording', '' === Cut::ending( 'a.pdf' ) && '' === Cut::ending( 'a' ) && ! Cut::make( $GLOBALS['stub_posts'][15]['file'], $to, 0, 5, ANY_SIZE ) );
unlink( $to );

if ( '' !== PeaksGenerator::binary() ) {
	$ffmpeg = escapeshellarg( PeaksGenerator::binary() );

	foreach ( array( 'm4a' => '-c:a aac', 'ogg' => '-c:a libvorbis', 'flac' => '-c:a flac' ) as $kind => $how ) {
		shell_exec( "$ffmpeg -v error -y -i " . escapeshellarg( $wav ) . " $how " . escapeshellarg( "$uploads/whole.$kind" ) . ' 2>&1' );

		if ( ! is_file( "$uploads/whole.$kind" ) || filesize( "$uploads/whole.$kind" ) < 1 ) {
			echo "SKIP  this ffmpeg makes no $kind" . PHP_EOL;
			continue;
		}

		$ok   = Cut::make( "$uploads/whole.$kind", "$uploads/piece.$kind", 10, 20, ANY_SIZE );
		$says = (string) shell_exec( "$ffmpeg -i " . escapeshellarg( "$uploads/piece.$kind" ) . ' 2>&1' );
		preg_match( '~Duration: 00:00:(\d+\.\d+)~', $says, $m );
		check( "a $kind is cut by ffmpeg, and says its own length", $ok && abs( (float) ( $m[1] ?? 0 ) - 20 ) < 0.6, ( $m[1] ?? $says ) . '' );
	}
} else {
	echo 'SKIP  no ffmpeg here: only MP3 and WAV are cut' . PHP_EOL;
}

echo PHP_EOL . '# The piece on the server' . PHP_EOL;

$one = Sample::of( 11, 30 );
check( 'it is a file of its own in the public folder', null !== $one && is_file( on_disk( $one ) ) && 30.0 === $one['duration'] );
check( 'whose name does not say the file it comes from', null !== $one && ! str_contains( $one['src'], 'whole-song' ) && 0 === $one['id'], (string) ( $one['src'] ?? '' ) );
$when = filemtime( on_disk( $one ) );
check( 'made once and found after', Sample::of( 11, 30 ) === $one && filemtime( on_disk( $one ) ) === $when );
check( 'another for other seconds', Sample::of( 11, 20 )['src'] !== $one['src'] && Sample::of( 11, 30, 40 )['src'] !== $one['src'] );
check( 'never more than half of it, whatever was asked', 60.0 === Sample::of( 11, 300 )['duration'] && filesize( on_disk( Sample::of( 11, 300 ) ) ) < filesize( $mp3 ) * 0.51 );
check( 'one asked to begin past the end begins before it', null !== Sample::of( 12, 10, 900 ) && filesize( on_disk( Sample::of( 12, 10, 900 ) ) ) > 9 * 8000 );
check( 'none of something too short to have a half', null === Sample::of( 13, 30 ) );
check( 'none of a file that cannot be cut', null === Sample::of( 14, 10 ) && null === Sample::of( 15, 10 ) && null === Sample::of( 99, 10 ) && null === Sample::of( 0, 10 ) );
check( 'and that is not tried again on every visit', array() !== preg_grep( '~^imgp_sample_~', array_keys( $GLOBALS['stub_transients'] ) ) );
check( 'nothing half made is left behind', array() === preg_grep( '~\.\d{4}$~', glob( $uploads . '/imagina-player/samples/*' ) ) );

$GLOBALS['stub_attachment_meta'][11] = array();
$blind = Sample::of( 11, 300 );
check( 'without knowing its length, still no more than half of the file', null !== $blind && filesize( on_disk( $blind ) ) < filesize( $mp3 ) / 2 + 2000, null === $blind ? 'none' : (string) filesize( on_disk( $blind ) ) );
$GLOBALS['stub_attachment_meta'][11] = array( 'length' => 120 );

touch( $mp3, time() - 500 );
clearstatcache();
check( 'a new recording in its place has a new piece', Sample::of( 11, 30 )['src'] !== $one['src'] );
$one = Sample::of( 11, 30 );

echo PHP_EOL . '# The page of somebody left out' . PHP_EOL;

$renderer = new PlayerRenderer();
$closed   = array( 'attachmentId' => 11, 'title' => 'Mar adentro', 'accessRule' => 'logged_in', 'accessMessage' => 'El disco, en la tienda.', 'accessButton' => 'Comprar', 'accessUrl' => 'https://example.test/tienda' );
$extras   = array(
	'tracks'      => array( array( 'src' => 'https://example.test/secret.vtt', 'srclang' => 'es', 'label' => 'ES', 'kind' => 'captions' ) ),
	'chapters'    => array( array( 'time' => 5, 'label' => 'Secret chapter' ) ),
	'downloadUrl' => 'https://example.test/secret.zip',
	'sources'     => array( array( 'src' => 'https://example.test/secret-720.mp4', 'label' => '720p' ) ),
	'showDownload' => 'yes',
);

as_visitor();
$html = $renderer->render( $closed + $extras + array( 'sampleSeconds' => 30 ) );
check( 'they get a player, with the piece in it', str_contains( $html, 'data-imagina-player=' ) && str_contains( $html, basename( $one['src'] ) ), substr( $html, 0, 300 ) );
check( 'nothing in the page leads to the whole', ! str_contains( $html, 'whole-song' ) );
check( 'nor to what goes with it', ! str_contains( $html, 'secret' ) && ! str_contains( $html, 'Secret' ) );
check( 'it says it is a piece, and how to have the rest', str_contains( $html, 'imgp-sample__tag">Excerpt' ) && str_contains( $html, 'El disco, en la tienda.' ) && str_contains( $html, 'href="https://example.test/tienda"' ) );
check( 'there is a way in for somebody who has it already', str_contains( $html, 'imgp-sample__offer-login' ) );
check( 'its plays are not counted as those of the whole', str_contains( $html, 'Mar adentro (excerpt)' ) );
check( 'with no seconds given it is closed, as always', ! str_contains( $renderer->render( $closed ), 'data-imagina-player=' ) && str_contains( $renderer->render( $closed ), 'imgp--locked' ) );
check( 'and so it is when it cannot be cut', ! str_contains( $renderer->render( array( 'attachmentId' => 14 ) + $closed + array( 'sampleSeconds' => 30 ) ), 'data-imagina-player=' ) );
check( 'an address elsewhere is not cut, and is not given either', ! str_contains( $renderer->render( array( 'attachmentId' => 0, 'src' => 'https://cdn.example.com/whole.mp3' ) + $closed + array( 'sampleSeconds' => 30 ) ), 'whole.mp3' ) );

as_visitor( 5 );
$html = $renderer->render( $closed + array( 'sampleSeconds' => 30 ) );
check( 'whoever may play it has the whole and no offer', str_contains( $html, 'whole-song' ) && ! str_contains( $html, 'imgp-sample' ) );
as_visitor();
check( 'seconds without a rule change nothing', str_contains( $renderer->render( array( 'accessRule' => '' ) + $closed + array( 'sampleSeconds' => 30 ) ), 'whole-song' ) );

echo PHP_EOL . '# A file of its own instead' . PHP_EOL;

$video = array( 'src' => 'https://example.test/wp-content/uploads/course.mp4', 'title' => 'Curso', 'accessRule' => 'logged_in' );
$html  = $renderer->render( $video + array( 'sampleSrc' => 'https://example.test/wp-content/uploads/trailer.mp4', 'sampleSeconds' => 30 ) );
check( 'the trailer plays, and not the course', str_contains( $html, 'trailer.mp4' ) && ! str_contains( $html, 'course.mp4' ) );
check( 'called what it is', str_contains( $html, 'imgp-sample__tag">Trailer' ) );
check( 'with the offer over the picture when it ends', str_contains( $html, 'imgp-sample--video' ) && 1 === preg_match( '~imgp__layer~', $html ) );
$html = $renderer->render( $video + array( 'sampleSrc' => 'https://www.youtube.com/watch?v=2wvRG12xP1c' ) );
check( 'it may be on YouTube', str_contains( $html, '2wvRG12xP1c' ) && ! str_contains( $html, 'course.mp4' ) );

foreach ( array(
	'the same address'               => array( 'sampleSrc' => 'https://example.test/wp-content/uploads/course.mp4' ),
	'the same without the s'         => array( 'sampleSrc' => 'http://example.test/wp-content/uploads/course.mp4' ),
	'the same with something behind' => array( 'sampleSrc' => 'https://example.test/wp-content/uploads/course.mp4?v=2#t=1' ),
) as $label => $mistake ) {
	check( "the closed file chosen as its own trailer does not open it: $label", ! str_contains( $renderer->render( $video + $mistake ), 'course.mp4' ) );
}

check( 'nor by its number', ! str_contains( $renderer->render( $closed + array( 'sampleId' => 11, 'sampleSrc' => 'https://example.test/wp-content/uploads/whole-song.mp3' ) ), 'whole-song' ) );
check( 'nor by the address of a player that has only the number', ! str_contains( $renderer->render( $closed + array( 'sampleSrc' => 'https://example.test/wp-content/uploads/whole-song.mp3' ) ), 'whole-song' ) );
check( 'an address that is no address is none', '' === Attributes::sanitize( array( 'sampleSrc' => 'javascript:alert(1)' ) )['sampleSrc'] );
check( 'the seconds have a limit, and the beginning may be written as a clock', Sample::LONGEST === Attributes::sanitize( array( 'sampleSeconds' => 99999 ) )['sampleSeconds'] && 90 === Attributes::sanitize( array( 'sampleStart' => '1:30' ) )['sampleStart'] && 0 === Attributes::sanitize( array( 'sampleSeconds' => -5 ) )['sampleSeconds'] );

echo PHP_EOL . '# A list' . PHP_EOL;

$items = array(
	array( 'id' => 0, 'src' => 'https://cdn.example.com/whole-bonus.mp3', 'title' => 'Bonus' ),
	array( 'id' => 11, 'src' => 'https://example.test/wp-content/uploads/whole-song.mp3', 'title' => 'Mar adentro' ) + $extras,
	array( 'id' => 14, 'src' => 'https://example.test/wp-content/uploads/whole-fake.mp3', 'title' => 'Roto' ),
	array( 'id' => 12, 'src' => 'https://example.test/wp-content/uploads/whole-talk.wav', 'title' => 'La charla' ),
);
$list = array( 'items' => $items, 'accessRule' => 'logged_in', 'accessMessage' => 'El disco, en la tienda.', 'sampleSeconds' => 20 );

$html = ( new PlaylistRenderer() )->render( $list );
preg_match( '~data-imagina-playlist="([^"]*)"~', $html, $m );
$tracks = json_decode( html_entity_decode( $m[1] ?? '', ENT_QUOTES ), true );
$tracks = $tracks['tracks'] ?? $tracks;

check( 'nothing in the page leads to any of them', ! str_contains( $html, 'whole-' ) && ! str_contains( $html, 'secret' ), (string) preg_match( '~.{60}(whole-|secret).{40}~s', $html, $w ) . ( $w[0] ?? '' ) );
check( 'every title is there', 4 === preg_match_all( '~<li~', $html ) && str_contains( $html, 'Bonus' ) && str_contains( $html, 'Roto' ) );
check( 'the two that can be cut play, and the other two do not', is_array( $tracks ) && 2 === count( $tracks ) && 2 === substr_count( $html, '<a class="imgp-playlist__link"' ) && 2 === substr_count( $html, '<span class="imgp-playlist__link is-locked">' ), (string) count( (array) $tracks ) );
check( 'the first that plays is the one in the player', 1 === preg_match( '~<li[^>]*is-current[^>]*>.*?Mar adentro~s', $html ) && 1 === preg_match_all( '~<li[^>]*is-current~', $html ) );
check( 'one offer, for all of it', 1 === substr_count( $html, 'imgp-sample__offer"' ) && ! str_contains( $html, 'imgp-playlist--locked' ) );
check( 'each row keeps the length of the whole', str_contains( $html, '2:00' ) && str_contains( $html, '1:00' ) );

$shut = ( new PlaylistRenderer() )->render( array( 'items' => array( $items[0], $items[2] ) ) + $list );
check( 'one of which nothing can be cut is closed, as always', str_contains( $shut, 'imgp-playlist--locked' ) && ! str_contains( $shut, 'whole-' ) && ! str_contains( $shut, 'data-imagina-playlist=' ) );
check( 'and so is one with no seconds given', str_contains( ( new PlaylistRenderer() )->render( array( 'sampleSeconds' => 0 ) + $list ), 'imgp-playlist--locked' ) );

as_visitor( 5 );
$html = ( new PlaylistRenderer() )->render( $list );
check( 'whoever may play it has all four, whole', str_contains( $html, 'whole-song' ) && 4 === substr_count( $html, '<a class="imgp-playlist__link"' ) && ! str_contains( $html, 'imgp-sample' ) );
as_visitor();

echo PHP_EOL . '# Shortcodes' . PHP_EOL;

$html = ( new PlayerShortcode( $renderer ) )->render( array( 'id' => '11', 'access_rule' => 'logged_in', 'sample' => '30' ) );
check( '[imagina_player sample="30"] is the same piece', str_contains( $html, basename( $one['src'] ) ), substr( $html, 0, 200 ) );
$html = ( new PlayerShortcode( $renderer ) )->render( array( 'id' => '11', 'access_rule' => 'logged_in', 'sample' => '30', 'sample_start' => '0:40' ) );
check( 'with sample_start, one from there', str_contains( $html, basename( Sample::of( 11, 30, 40 )['src'] ) ) );
$html = ( new PlaylistShortcode() )->render( array( 'ids' => '11,12', 'access_rule' => 'logged_in', 'sample' => '20' ) );
check( 'and [imagina_playlist] gives one of each', 2 === substr_count( $html, '<a class="imgp-playlist__link"' ) && ! str_contains( $html, 'whole-' ) );

echo PHP_EOL . '# What the editor asks' . PHP_EOL;

$ask    = static fn( array $what ): array => ( new SampleController() )->make( new WP_REST_Request( $what ) )->get_data();
$answer = $ask( array( 'ids' => array( 11, 14, 12 ), 'seconds' => 20 ) );
check( 'how many can be cut, and the first to listen to', 2 === $answer['made'] && 3 === $answer['of'] && str_contains( $answer['src'], '/samples/11-' ) && 20.0 === $answer['length'], wp_json_encode( $answer ) );
check( 'why the others cannot', '' !== $answer['why'] );
check( 'one that is elsewhere is told apart', str_contains( $ask( array( 'ids' => array( 0 ), 'seconds' => 20 ) )['why'], 'media library' ) );
check( 'and nothing is said when all of them can', '' === $ask( array( 'ids' => array( 11, 12 ), 'seconds' => 20 ) )['why'] );
( new SampleController() )->register_routes();
$route = end( $GLOBALS['stub_routes'] );
check( 'only somebody who may upload is answered', false === ( $route[2]['permission_callback'] )() );
$GLOBALS['stub_caps'] = array( 'upload_files' );
check( 'who is', true === ( $route[2]['permission_callback'] )() );

echo PHP_EOL . '# Letting go of them' . PHP_EOL;

$folder = $uploads . '/imagina-player/samples';
$old    = on_disk( Sample::of( 12, 10 ) );
touch( $old, time() - 61 * DAY_IN_SECONDS );
clearstatcache();
$all = count( glob( $folder . '/*' ) );
Sample::purge();
check( 'one that no page has shown in two months is deleted, and only it', ! is_file( $old ) && $all - 1 === count( glob( $folder . '/*' ) ) );
touch( on_disk( $one ), time() - 20 * DAY_IN_SECONDS );
clearstatcache();
Sample::of( 11, 30 );
clearstatcache();
check( 'one that is shown is kept from it', filemtime( on_disk( $one ) ) > time() - 60 );
Sample::forget( 1 );
check( 'deleting file 1 does not take those of file 11', array() !== glob( $folder . '/11-*' ) );
Sample::forget( 11 );
check( 'deleting file 11 does', array() === glob( $folder . '/11-*' ) && array() !== glob( $folder . '/12-*' ) );
Sample::forget_all();
check( 'uninstalling leaves none', ! is_dir( $folder ) );

foreach ( glob( $uploads . '/*' ) as $file ) { is_file( $file ) && unlink( $file ); }
@rmdir( $uploads . '/imagina-player' );
@rmdir( $uploads );

echo PHP_EOL;
if ( $failures > 0 ) {
	echo "{$failures} check(s) failed." . PHP_EOL;
	exit( 1 );
}
echo 'All sample checks passed.' . PHP_EOL;
