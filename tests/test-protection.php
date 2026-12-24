<?php
/**
 * Protected media: token signing, access decisions and range parsing.
 */

require __DIR__ . '/bootstrap.php';

use ImaginaPlayer\Protection\ProtectedMedia;
use ImaginaPlayer\Protection\StreamServer;
use ImaginaPlayer\Protection\Vault;
use ImaginaPlayer\Settings;
use ImaginaPlayer\Support\Signature;

$failures = 0;
function check( string $label, bool $ok ): void {
	global $failures;
	if ( ! $ok ) { $failures++; }
	echo ( $ok ? "PASS  " : "FAIL  " ) . $label . PHP_EOL;
}

// The files these checks stream belong to no post, so anyone may see them;
// whether a post's privacy reaches its files is tested in test-security.php.
foreach ( array( 7, 8 ) as $file ) {
	$GLOBALS['stub_posts'][ $file ] = array( 'type' => 'attachment', 'post_parent' => 0 ) + ( $GLOBALS['stub_posts'][ $file ] ?? array() );
}

// --- Signature --------------------------------------------------------------

$token  = Signature::create( array( 'id' => 42 ), 3600, 'stream' );
$claims = Signature::verify( $token, 'stream' );

check( 'signature round-trips', is_array( $claims ) && 42 === $claims['id'] );
check( 'signature carries an expiry', is_array( $claims ) && $claims['exp'] > time() );
check( 'tampered payload rejected', null === Signature::verify( 'x' . $token, 'stream' ) );
check( 'tampered signature rejected', null === Signature::verify( substr( $token, 0, -4 ) . 'aaaa', 'stream' ) );
check( 'garbage rejected', null === Signature::verify( 'nonsense', 'stream' ) );

// A token minted for one purpose must not validate for another.
check( 'context isolation holds', null === Signature::verify( $token, 'peaks' ) );

// Expired tokens: issue one in the past.
$expired = Signature::create( array( 'id' => 42 ), 60, 'stream', time() - 7200 );
check( 'expired token rejected', null === Signature::verify( $expired, 'stream' ) );

// Window alignment keeps the URL stable for everyone in the same window.
$window = 3600;
check(
	'window start is stable inside a window',
	Signature::window_start( $window, 1000000 ) === Signature::window_start( $window, 1000000 + 59 )
);
check(
	'window start advances between windows',
	Signature::window_start( $window, 1000000 ) !== Signature::window_start( $window, 1000000 + $window * 2 )
);

// --- Range parsing ----------------------------------------------------------

$size = 1000;

check( 'no header means the whole file', null === StreamServer::parse_range( '', $size ) );
check( 'open-ended range', StreamServer::parse_range( 'bytes=0-', $size ) === array( 0, 999 ) );
check( 'closed range', StreamServer::parse_range( 'bytes=100-199', $size ) === array( 100, 199 ) );
check( 'suffix range', StreamServer::parse_range( 'bytes=-500', $size ) === array( 500, 999 ) );
check( 'range past the end is clamped', StreamServer::parse_range( 'bytes=900-5000', $size ) === array( 900, 999 ) );
check( 'start past the end is unsatisfiable', false === StreamServer::parse_range( 'bytes=1000-', $size ) );
check( 'reversed range is unsatisfiable', false === StreamServer::parse_range( 'bytes=500-100', $size ) );
check( 'multipart ranges fall back to the whole file', null === StreamServer::parse_range( 'bytes=0-99,200-299', $size ) );
check( 'nonsense header falls back to the whole file', null === StreamServer::parse_range( 'chickens=0-99', $size ) );
check( 'empty spec falls back to the whole file', null === StreamServer::parse_range( 'bytes=-', $size ) );

// --- Access decisions -------------------------------------------------------

$settings = Settings::defaults();

$configure = static function ( array $protection ) use ( $settings ): void {
	$next               = $settings;
	$next['protection'] = array_replace( $settings['protection'], $protection );
	update_option( Settings::OPTION_KEY, $next );
	Settings::flush_cache();
};

$configure( array( 'enabled' => true ) );

$url = ProtectedMedia::signed_url( 7 );

check( 'signed URL points at the site', str_starts_with( $url, 'https://example.test/?' ) );
check( 'signed URL names the attachment', str_contains( $url, 'imagina_media=7' ) );
check( 'signed URL carries a token', str_contains( $url, 'imgpt=' ) );

parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
$issued = (string) $query[ ProtectedMedia::TOKEN_VAR ];

check( 'a valid token authorises', true === ProtectedMedia::authorize( 7, $issued ) );
check( 'a token for another file is refused', 'token_mismatch' === ProtectedMedia::authorize( 8, $issued ) );
check( 'a missing token is refused', 'invalid_token' === ProtectedMedia::authorize( 7, '' ) );

// Login requirement.
$configure( array( 'enabled' => true, 'require_login' => true ) );
$GLOBALS['stub_current_user'] = 0;
check( 'logged-out visitor is refused when login is required', 'login_required' === ProtectedMedia::authorize( 7, $issued ) );

$GLOBALS['stub_current_user'] = 5;
check( 'logged-in visitor passes', true === ProtectedMedia::authorize( 7, $issued ) );

// User binding: a link issued to one user must not work for another.
$configure( array( 'enabled' => true, 'bind_to_user' => true ) );
$GLOBALS['stub_current_user'] = 5;
parse_str( (string) wp_parse_url( ProtectedMedia::signed_url( 7 ), PHP_URL_QUERY ), $bound_query );
$bound = (string) $bound_query[ ProtectedMedia::TOKEN_VAR ];

check( 'user-bound link works for its owner', true === ProtectedMedia::authorize( 7, $bound ) );

$GLOBALS['stub_current_user'] = 9;
check( 'user-bound link fails for someone else', 'wrong_user' === ProtectedMedia::authorize( 7, $bound ) );

// The membership hook has the final say. This is the integration point a
// course or membership plugin uses, so it is checked in both directions.
$configure( array( 'enabled' => true ) );
$GLOBALS['stub_current_user'] = 5;

check( 'access is allowed with no membership rule', true === ProtectedMedia::authorize( 7, $issued ) );

add_filter( 'imagina_player_can_stream', static fn( $allowed, $id ) => 7 === $id ? false : $allowed, 10, 2 );

check( 'the can_stream filter can deny', 'denied_by_filter' === ProtectedMedia::authorize( 7, $issued ) );

remove_all_filters( 'imagina_player_can_stream' );

check( 'removing the rule restores access', true === ProtectedMedia::authorize( 7, $issued ) );

// --- Vault ------------------------------------------------------------------

check( 'vault directory name is stable', Vault::directory_name() === Vault::directory_name() );
check( 'vault directory name is not guessable', 1 === preg_match( '/^imagina-protected-[a-f0-9]{12}$/', Vault::directory_name() ) );
check( 'vault path sits inside uploads', str_contains( Vault::base_dir(), Vault::directory_name() ) );

// --- Moving files in and out of the vault ------------------------------------
//
// This code relocates a user's media, so it is checked against real files.

$uploads = sys_get_temp_dir() . '/imgp-vault-test-' . getmypid();
$GLOBALS['stub_uploads_dir'] = $uploads;

mkdir( $uploads . '/2026/08', 0777, true );
file_put_contents( $uploads . '/2026/08/pista.mp3', 'audio-bytes' );

$GLOBALS['stub_posts'] = array(
	11 => array( 'type' => 'attachment', 'mime' => 'audio/mpeg', 'file' => $uploads . '/2026/08/pista.mp3' ),
);
$GLOBALS['stub_meta']  = array( 11 => array( '_wp_attached_file' => '2026/08/pista.mp3' ) );

// `get_attached_file()` follows `_wp_attached_file`, as WordPress does.
$resolve = static function ( int $id ) use ( $uploads ): void {
	$GLOBALS['stub_posts'][ $id ]['file'] = $uploads . '/' . $GLOBALS['stub_meta'][ $id ]['_wp_attached_file'];
};

check( 'file starts out unprotected', ! Vault::is_protected( 11 ) );

$result = Vault::protect( 11 );
$resolve( 11 );

check( 'protect() succeeds', true === $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
check( 'the file is now flagged protected', Vault::is_protected( 11 ) );
check( 'the original path is empty', ! file_exists( $uploads . '/2026/08/pista.mp3' ) );
check( 'the file now lives in the vault', file_exists( Vault::base_dir() . '/2026/08/pista.mp3' ) );
check( 'its contents survived the move', 'audio-bytes' === file_get_contents( Vault::base_dir() . '/2026/08/pista.mp3' ) );
check( 'WordPress points at the new path', str_starts_with( $GLOBALS['stub_meta'][11]['_wp_attached_file'], Vault::directory_name() . '/' ) );
check( 'deny rules were written', file_exists( Vault::base_dir() . '/.htaccess' ) );
check( 'the deny rules actually deny', str_contains( (string) file_get_contents( Vault::base_dir() . '/.htaccess' ), 'Require all denied' ) );

$result = Vault::unprotect( 11 );
$resolve( 11 );

check( 'unprotect() succeeds', true === $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
check( 'the file came back', file_exists( $uploads . '/2026/08/pista.mp3' ) );
check( 'the flag is gone', ! Vault::is_protected( 11 ) );
check( 'the path was restored', '2026/08/pista.mp3' === $GLOBALS['stub_meta'][11]['_wp_attached_file'] );

// --- What was transcribed from a file goes with it ---------------------------

file_put_contents( $uploads . '/2026/08/pista-es.vtt', "WEBVTT\n\n00:00.000 --> 00:02.000\nLa clase entera\n" );
$GLOBALS['stub_posts'][13] = array( 'type' => 'attachment', 'mime' => 'text/vtt', 'post_parent' => 11, 'file' => $uploads . '/2026/08/pista-es.vtt', 'url' => 'https://example.test/wp-content/uploads/2026/08/pista-es.vtt' );
$GLOBALS['stub_meta'][13]  = array( '_wp_attached_file' => '2026/08/pista-es.vtt' );
file_put_contents( $uploads . '/2026/08/suelto.vtt', "WEBVTT\n" );
$GLOBALS['stub_posts'][14] = array( 'type' => 'attachment', 'mime' => 'text/vtt', 'post_parent' => 0, 'file' => $uploads . '/2026/08/suelto.vtt' );
$GLOBALS['stub_meta'][14]  = array( '_wp_attached_file' => '2026/08/suelto.vtt' );

( new ImaginaPlayer\Protection\Integration() )->hooks();
$address = 'https://example.test/wp-content/uploads/2026/08/pista-es.vtt';

check( 'subtitles of an open file are asked for as they are', 0 === ProtectedMedia::subtitle( $address, 11 ) );

Vault::protect( 11 );
$resolve( 11 );
$resolve( 13 );

check( 'protecting a file takes its subtitles into the vault', Vault::is_protected( 13 ) && ! file_exists( $uploads . '/2026/08/pista-es.vtt' ) && file_exists( Vault::base_dir() . '/2026/08/pista-es.vtt' ) );
check( 'and no other subtitles', ! Vault::is_protected( 14 ) && file_exists( $uploads . '/2026/08/suelto.vtt' ) );
check( 'which cannot be taken in on their own', is_wp_error( Vault::protect( 14 ) ) );
check( 'the address the post still has leads to them', 13 === ProtectedMedia::subtitle( $address, 11 ) );
check( 'and so does the one that names them', 13 === ProtectedMedia::subtitle( ProtectedMedia::bare_url( 13 ), 11 ) );
check( 'somebody else\'s address does not', 0 === ProtectedMedia::subtitle( 'https://example.test/wp-content/uploads/2026/08/otra.vtt', 11 ) );
check( 'nor does the address of the video itself', 0 === ProtectedMedia::subtitle( ProtectedMedia::bare_url( 11 ), 11 ) );

// Written while the file is already in the vault, which is the usual order.
file_put_contents( $uploads . '/2026/08/pista-en.vtt', "WEBVTT\n" );
$GLOBALS['stub_posts'][15] = array( 'type' => 'attachment', 'mime' => 'text/vtt', 'post_parent' => 11, 'file' => $uploads . '/2026/08/pista-en.vtt' );
$GLOBALS['stub_meta'][15]  = array( '_wp_attached_file' => '2026/08/pista-en.vtt' );
do_action( 'add_attachment', 15 );
$resolve( 15 );
check( 'subtitles written later are private from the start', Vault::is_protected( 15 ) );

// --- The folder keeps its name -----------------------------------------------

$name = Vault::directory_name();
check( 'the name is written down once there is a vault', $name === get_option( Vault::OPTION ) );

$forget = static function (): void {
	$names = imgp_test_open( new ReflectionProperty( Vault::class, 'names' ) );
	$names->setValue( null, array() );
};

update_option( Vault::OPTION, 'imagina-protected-0123456789ab' );
$forget();
check( 'and is what counts, whatever the salts say now', 'imagina-protected-0123456789ab' === Vault::directory_name() );
update_option( Vault::OPTION, '../../wp-content' );
$forget();
check( 'as long as it is one of ours', $name === Vault::directory_name() );

// A site whose salts changed before this: its files are in the first folder.
update_option( Vault::OPTION, 'imagina-protected-0123456789ab' );
$forget();

Vault::unprotect( 11 );

foreach ( array( 11, 13, 15 ) as $id ) {
	$resolve( $id );
}

check( 'a file in a vault of another name can still come out', file_exists( $uploads . '/2026/08/pista.mp3' ) && '2026/08/pista.mp3' === $GLOBALS['stub_meta'][11]['_wp_attached_file'] );
check( 'and its subtitles come out with it', file_exists( $uploads . '/2026/08/pista-es.vtt' ) && ! Vault::is_protected( 13 ) && ! Vault::is_protected( 15 ) );

update_option( Vault::OPTION, $name );
$forget();

// --- Said and changed from the editor -----------------------------------------

( new ImaginaPlayer\Protection\Integration() )->register_field();
$field = $GLOBALS['stub_rest_fields']['attachment']['imagina_protected'];
$reads = static fn( int $id ) => $field['get_callback']( array( 'id' => $id ) );
$post  = (object) array( 'ID' => 11 );

check( 'only who edits is told which files are protected', array( 'edit' ) === $field['schema']['context'] );
check( 'one that is not says so', false === $reads( 11 ) );
check( 'subtitles and pictures are not asked about', null === $reads( 13 ) );

$GLOBALS['stub_caps'] = array( 'read' );
check( 'nor is it told to who cannot edit the file, or changed by them', null === $reads( 11 ) && is_wp_error( $field['update_callback']( true, $post ) ) && ! Vault::is_protected( 11 ) );
unset( $GLOBALS['stub_caps'] );

$field['update_callback']( true, $post );
$resolve( 11 );
check( 'the button protects it', true === $reads( 11 ) && ! file_exists( $uploads . '/2026/08/pista.mp3' ) );

$row = ( new ImaginaPlayer\Admin\Dashboard() )->row_meta( array( 'v' ), 'otro/otro.php' );
check( 'the plugins screen says nothing beside another plugin', array( 'v' ) === $row );

$field['update_callback']( false, $post );
$resolve( 11 );
check( 'and it can come out again', false === $reads( 11 ) && file_exists( $uploads . '/2026/08/pista.mp3' ) );

// Images keep their generated sizes next to them; moving one would strand them.
$GLOBALS['stub_posts'][12] = array( 'type' => 'attachment', 'mime' => 'image/jpeg', 'file' => '' );
$image_result              = Vault::protect( 12 );
check( 'images cannot be protected', is_wp_error( $image_result ) );

// Clean up.
exec( 'rm -rf ' . escapeshellarg( $uploads ) );

echo PHP_EOL . ( $failures ? "{$failures} FAILURE(S)" : 'All checks passed.' ) . PHP_EOL;
exit( $failures ? 1 : 0 );
