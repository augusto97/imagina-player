<?php
/**
 * A file that is closed stays closed wherever WordPress is asked for it.
 *
 * The player printed nothing for a visitor it was not for, and the file was
 * one request away all the same: the media endpoint handed out a working
 * link, the frame for sharing opened where a membership plugin had closed the
 * page, the feed named the file, and a link that had run out was traded for a
 * new one by anybody who had kept it. Each of those doors is tried here as a
 * stranger, and then as somebody the file is for.
 */

require __DIR__ . '/bootstrap.php';

use ImaginaPlayer\Player\Access;
use ImaginaPlayer\Player\Enclosures;
use ImaginaPlayer\Protection\Integration;
use ImaginaPlayer\Protection\ProtectedMedia;
use ImaginaPlayer\Render\PlayerRenderer;
use ImaginaPlayer\Render\PlaylistRenderer;
use ImaginaPlayer\Settings;
use ImaginaPlayer\Support\Signature;

$failures = 0;
function check( string $label, bool $ok, string $detail = '' ): void {
	global $failures;
	if ( ! $ok ) { $failures++; }
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : "  [{$detail}]" ) . PHP_EOL;
}

if ( ! class_exists( 'WP_Post' ) ) {
	final class WP_Post {
		public int $ID = 0;
		public string $post_content = '';
		public function __construct( array $fields = array() ) {
			foreach ( $fields as $key => $value ) { $this->$key = $value; }
		}
	}
}
function get_post( $id ) { return $GLOBALS['stub_posts_objects'][ (int) $id ] ?? null; }

( new Integration() )->hooks();

$GLOBALS['stub_posts'] = array(
	10 => array( 'type' => 'attachment', 'post_parent' => 0, 'url' => 'https://example.test/wp-content/uploads/vault/leccion.mp3', 'mime' => 'audio/mpeg' ),
	11 => array( 'type' => 'attachment', 'post_parent' => 0, 'url' => 'https://example.test/wp-content/uploads/abierta.mp3', 'mime' => 'audio/mpeg' ),
	20 => array( 'type' => 'post', 'status' => 'publish' ),
);
$GLOBALS['stub_meta']  = array( 10 => array( '_imagina_protected' => '1' ) );
$GLOBALS['stub_users'] = array( 5 => array( 'display_name' => 'Ana', 'user_email' => 'ana@example.com', 'roles' => array( 'customer' ) ) );

$defaults                          = Settings::defaults();
$defaults['protection']['enabled'] = true;
$defaults['protection']['ttl']     = 12 * HOUR_IN_SECONDS;
update_option( Settings::OPTION_KEY, $defaults );
Settings::flush_cache();

function as_visitor( int $user = 0, array $caps = array() ): void {
	$GLOBALS['stub_current_user'] = $user;
	$GLOBALS['stub_caps']         = $caps;
}

/** The token in the first signed link of some markup, or of an address. */
function token_in( string $html ): string {
	return preg_match( '/imgpt=([A-Za-z0-9_\-.]+)/', $html, $found ) ? $found[1] : '';
}

$player = new PlayerRenderer();

echo '# Asked for outside a player' . PHP_EOL;

as_visitor();
$address = (string) wp_get_attachment_url( 10 );
check( 'a stranger gets the file’s name and no way in', 'https://example.test/?imagina_media=10' === $address, $address );
check( 'which is not where it is kept', ! str_contains( $address, 'vault' ) );
as_visitor( 5 );
check( 'nor does somebody merely signed in', '' === token_in( (string) wp_get_attachment_url( 10 ) ) );
as_visitor( 5, array( 'edit_post' ) );
$own = token_in( (string) wp_get_attachment_url( 10 ) );
check( 'whoever may edit the file gets a link that plays', true === ProtectedMedia::authorize( 10, $own ) );
as_visitor();
check( 'and it is theirs alone', 'wrong_user' === ProtectedMedia::authorize( 10, $own ) );
check( 'a file that is not protected keeps its own address', 'https://example.test/wp-content/uploads/abierta.mp3' === wp_get_attachment_url( 11 ) );

add_filter( 'imagina_player_sign_outside_player', static fn( $sign, $id ) => 10 === $id, 10, 2 );
check( 'a site whose own code plays the file can ask for a link', true === ProtectedMedia::authorize( 10, token_in( (string) wp_get_attachment_url( 10 ) ) ) );
remove_all_filters( 'imagina_player_sign_outside_player' );

echo PHP_EOL . '# In a player anyone may play' . PHP_EOL;

$GLOBALS['stub_current_post'] = 20;
$html  = $player->render( array( 'attachmentId' => 10 ) );
$token = token_in( $html );
check( 'the page carries a link that plays', true === ProtectedMedia::authorize( 10, $token ) );
check( 'and once the player is drawn, WordPress gives none again', '' === token_in( (string) wp_get_attachment_url( 10 ) ) );
check( 'the same link for the next visitor, so a cached page stays whole', token_in( $player->render( array( 'attachmentId' => 10 ) ) ) === $token );

$GLOBALS['stub_posts'][20]['status'] = 'private';
check( 'the post made private, the link stops with it', 'not_visible' === ProtectedMedia::authorize( 10, $token ) );
$GLOBALS['stub_posts'][20]['status']   = 'publish';
$GLOBALS['stub_posts'][20]['password'] = true;
check( 'and the post put behind a password', 'not_visible' === ProtectedMedia::authorize( 10, $token ) );
unset( $GLOBALS['stub_posts'][20]['password'] );

$pasted = $player->render( array( 'src' => 'https://example.test/?imagina_media=10&imgpt=long.gone' ) );
check( 'the library’s address pasted in stands for the file, not for the link that ran out', true === ProtectedMedia::authorize( 10, token_in( $pasted ) ) );
check( 'another site’s address that looks like it does not', 0 === ProtectedMedia::id_from_address( 'https://elsewhere.test/?imagina_media=10' ) );

echo PHP_EOL . '# In a player behind a rule' . PHP_EOL;

$locked = array( 'attachmentId' => 10, 'accessRule' => 'roles', 'accessIds' => 'customer' );
check( 'a stranger’s page has no link in it', '' === token_in( $player->render( $locked ) ) && ! str_contains( $player->render( $locked ), 'imagina_media' ) );
as_visitor( 5 );
$token = token_in( $player->render( $locked ) );
check( 'a customer’s has one, and it plays', true === ProtectedMedia::authorize( 10, $token ) );
as_visitor();
check( 'handed to a stranger, it does not', 'not_allowed' === ProtectedMedia::authorize( 10, $token ) );
check( 'nor is it renewed for one', '' === ProtectedMedia::renew( 10, $token ) );
as_visitor( 5 );
$fresh = token_in( ProtectedMedia::renew( 10, $token ) );
check( 'it is for the customer', '' !== $fresh );
$GLOBALS['stub_users'][5]['roles'] = array( 'subscriber' );
check( 'who, once no longer a customer, is refused like anyone', 'not_allowed' === ProtectedMedia::authorize( 10, $fresh ) && '' === ProtectedMedia::renew( 10, $fresh ) );
$GLOBALS['stub_users'][5]['roles'] = array( 'customer' );

$list = ( new PlaylistRenderer() )->render( array( 'items' => array( array( 'id' => 10, 'title' => 'Uno' ), array( 'id' => 10, 'title' => 'Dos' ) ), 'accessRule' => 'logged_in' ) );
as_visitor();
check( 'a playlist’s links carry its rule too', '' !== token_in( $list ) && 'not_allowed' === ProtectedMedia::authorize( 10, token_in( $list ) ) );

echo PHP_EOL . '# When a site’s own code decides' . PHP_EOL;

as_visitor( 5 );
add_filter( 'imagina_player_can_view', static fn( $allowed, $atts, $user ) => 'vip' === ( $atts['className'] ?? '' ) ? 5 === $user : $allowed, 10, 3 );
$opened = token_in( $player->render( array( 'className' => 'vip', 'accessRule' => 'woocommerce', 'accessIds' => '1' ) + $locked ) );
check( 'a player it opened plays for whom it was opened', true === ProtectedMedia::authorize( 10, $opened ) );
as_visitor();
check( 'and for nobody else', 'wrong_user' === ProtectedMedia::authorize( 10, $opened ) );
remove_all_filters( 'imagina_player_can_view' );

echo PHP_EOL . '# How long a link lasts' . PHP_EOL;

$left = array();
foreach ( range( 0, 23 ) as $hour ) {
	$now    = 1800000000 + $hour * 1800;
	$left[] = Signature::window_start( 3 * HOUR_IN_SECONDS, $now ) + 12 * HOUR_IN_SECONDS - $now;
}
check( 'never under three quarters of what the site says', min( $left ) > 9 * HOUR_IN_SECONDS && max( $left ) <= 12 * HOUR_IN_SECONDS, min( $left ) . '–' . max( $left ) );
$claims = Signature::verify( token_in( ProtectedMedia::signed_url( 10 ) ), ProtectedMedia::CONTEXT );
check( 'and the link says so', $claims['exp'] - time() > 9 * HOUR_IN_SECONDS && $claims['exp'] - time() <= 12 * HOUR_IN_SECONDS );

echo PHP_EOL . '# A rule nobody knows' . PHP_EOL;

$typo = $player->render( array( 'attachmentId' => 11, 'accessRule' => 'members' ) );
check( 'locks the player rather than opening it', str_contains( $typo, 'imgp--locked' ) && ! str_contains( $typo, 'abierta.mp3' ) );
as_visitor( 5, array( 'edit_post' ) );
$typo = $player->render( array( 'attachmentId' => 11, 'accessRule' => 'members' ), 20 );
check( 'and whoever can edit the page is told', str_contains( $typo, 'abierta.mp3' ) && str_contains( $typo, '“members” is not a rule' ) && str_contains( $typo, 'logged_in' ) );
$typo = ( new PlaylistRenderer() )->render( array( 'items' => array( array( 'id' => 11 ) ), 'accessRule' => 'members' ) );
as_visitor();

echo PHP_EOL . '# The feed' . PHP_EOL;

$GLOBALS['stub_posts_objects'] = array(
	20 => new WP_Post( array( 'ID' => 20, 'post_content' => '<!-- wp:imagina/audio-player {"src":"https://cdn.example.com/cerrada.mp3?a=1\u0026b=2","accessRule":"logged_in"} /-->'
		. '<!-- wp:imagina/audio-player {"src":"https://cdn.example.com/abierta.mp3"} /-->'
		. '<!-- wp:imagina/playlist {"accessRule":"logged_in","items":[{"src":"https://cdn.example.com/uno.mp3"},{"src":"https://cdn.example.com/dos.mp3"},{"src":"https://cdn.example.com/abierta.mp3"}]} /-->' ) ),
	21 => new WP_Post( array( 'ID' => 21, 'post_content' => '<!-- wp:imagina/audio-player {"src":"https://cdn.example.com/podcast.mp3"} /-->' ) ),
);
$feed = new Enclosures();
$tag  = static fn( string $url ): string => '<enclosure url="' . $url . '" length="10" type="audio/mpeg" />';
check( 'does not name the file of a locked player', '' === $feed->filter_tag( $tag( 'https://cdn.example.com/cerrada.mp3?a=1&amp;b=2' ) ) );
check( 'nor any in a locked list', '' === $feed->filter_tag( $tag( 'https://cdn.example.com/dos.mp3' ) ) );
check( 'and does the open one’s, even when the list has it as well', '' !== $feed->filter_tag( $tag( 'https://cdn.example.com/abierta.mp3' ) ) );
check( 'WordPress is not left remembering them either', array( 'https://cdn.example.com/abierta.mp3' ) === array_values( $feed->filter_links( array( 'https://cdn.example.com/cerrada.mp3', 'https://cdn.example.com/abierta.mp3', 'https://cdn.example.com/uno.mp3' ), 20 ) ) );
$GLOBALS['stub_current_post'] = 21;
check( 'a podcast with no rule is untouched', $tag( 'https://cdn.example.com/podcast.mp3' ) === $feed->filter_tag( $tag( 'https://cdn.example.com/podcast.mp3' ) ) );

echo PHP_EOL . ( $failures ? "{$failures} FAILURE(S)" : 'All checks passed.' ) . PHP_EOL;
exit( $failures ? 1 : 0 );
