<?php
/**
 * A list that fills itself, and what search engines are told of a video.
 *
 * What goes in the list comes from other posts, each with its own idea of who
 * reads it. The one thing that must never happen is that a member's recording
 * turns up in a list on the front page, so most of this is about what is left
 * out: closed by a rule, by a password, by a plugin that hides the content or
 * by one that sends the visitor elsewhere. The rest is that a feed that is
 * down does not empty a page, that nobody waits for one, and that a cached
 * page is let go of when there is something new for it.
 */

require __DIR__ . '/bootstrap.php';

use ImaginaPlayer\Playlist\Automatic;
use ImaginaPlayer\Playlist\Covers;
use ImaginaPlayer\Playlist\Feed;
use ImaginaPlayer\Playlist\Posts;
use ImaginaPlayer\Render\PlayerRenderer;
use ImaginaPlayer\Render\PlaylistRenderer;
use ImaginaPlayer\Render\VideoData;
use ImaginaPlayer\Rest\ListController;
use ImaginaPlayer\Settings;
use ImaginaPlayer\Shortcodes\PlaylistShortcode;

$root     = dirname( __DIR__ );
$failures = 0;

function check( string $label, bool $ok, string $detail = '' ): void {
	global $failures;
	if ( ! $ok ) { $failures++; }
	echo ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label . ( $ok || '' === $detail ? '' : "  [{$detail}]" ) . PHP_EOL;
}

/*
 * Enough of WordPress for posts, terms and somebody reading them.
 */
class WP_Post {
	public int $ID = 0;
	public string $post_type = 'post';
	public string $post_status = 'publish';
	public string $post_password = '';
	public string $post_content = '';
	public string $post_excerpt = '';
	public string $post_modified_gmt = '2026-01-01 00:00:00';
	public function __construct( array $fields = array() ) {
		foreach ( $fields as $key => $value ) { $this->$key = $value; }
	}
}
class WP_Term {
	public function __construct( public int $term_id = 0, public string $name = '', public string $slug = '', public string $taxonomy = 'category' ) {}
}
class Queue { public array $queue = array( 'the-page' ); }

$GLOBALS['terms'] = array( 7 => new WP_Term( 7, 'Podcast', 'podcast' ), 8 => new WP_Term( 8, 'News', 'news', 'post_tag' ) );
$GLOBALS['types'] = array( 'post' => true, 'page' => true, 'attachment' => true, 'sfwd-lessons' => true, 'hidden' => false, 'episode' => true );

function get_post( $id ) { return $GLOBALS['posts'][ (int) $id ] ?? null; }
function get_term( $id, $taxonomy = '' ) { return $GLOBALS['terms'][ (int) $id ] ?? null; }
function get_term_by( $by, $value, $taxonomy ) {
	foreach ( $GLOBALS['terms'] as $term ) { if ( $term->slug === $value && $term->taxonomy === $taxonomy ) { return $term; } }
	return false;
}
function get_terms( $args ) { $GLOBALS['asked_terms'] = $args; return array_values( $GLOBALS['terms'] ); }
function get_object_taxonomies( $type, $output = '' ) {
	$make = static fn( $name, $label ) => (object) array( 'name' => $name, 'public' => true, 'labels' => (object) array( 'singular_name' => $label ) );
	return array( 'category' => $make( 'category', 'Category' ), 'post_tag' => $make( 'post_tag', 'Tag' ) );
}
function get_post_types( $args = array(), $output = '' ) {
	return array_map( static fn( $name ) => (object) array( 'name' => $name, 'labels' => (object) array( 'name' => ucfirst( $name ) ) ), array_combine( array_keys( $GLOBALS['types'] ), array_keys( $GLOBALS['types'] ) ) );
}
function is_post_type_viewable( $type ) { return ! empty( $GLOBALS['types'][ $type ] ); }
function sanitize_title( $text ) { return strtolower( (string) preg_replace( '/[^A-Za-z0-9]+/', '-', (string) $text ) ); }
function wp_parse_id_list( $list ) { return array_values( array_unique( array_filter( array_map( 'intval', preg_split( '/[\s,]+/', (string) $list ) ) ) ) ); }
function wp_basename( $path ) { return basename( (string) $path ); }
function strip_shortcodes( $text ) { return (string) preg_replace( '/\[[^\]]+\]/', '', (string) $text ); }
function get_the_post_thumbnail_url( $post, $size = '' ) { return isset( $GLOBALS['featured'][ $post->ID ] ) ? "https://example.test/{$size}.jpg" : ''; }
function get_post_time( $format, $gmt, $post ) { return '2026-02-03T10:00:00+01:00'; }
function wp_set_current_user( $id ) { $GLOBALS['stub_current_user'] = $id; $GLOBALS['readers'][] = $id; }
function wp_scripts() { static $q; return $q ??= new Queue(); }
function wp_styles() { static $q; return $q ??= new Queue(); }
function have_posts() { return ! empty( $GLOBALS['stub_loop'] ); }
function the_post() { $GLOBALS['post'] = array_shift( $GLOBALS['stub_loop'] ); $GLOBALS['stub_current_post'] = $GLOBALS['post']->ID; }
function setup_postdata( $post ) { $GLOBALS['stub_current_post'] = $post->ID; }
function is_singular() { return 0 !== (int) ( $GLOBALS['stub_queried_post'] ?? 0 ); }
function get_queried_object() { return get_post( (int) ( $GLOBALS['stub_queried_post'] ?? 0 ) ); }
function is_preview() { return false; }
function is_feed() { return false; }
function is_404() { return false; }
function is_search() { return false; }
function did_action( $hook ) { return 'template_redirect' === $hook ? (int) ( $GLOBALS['on_a_page'] ?? 0 ) : 0; }
function remove_action( $hook, $callback, $priority = 10 ) { $GLOBALS['stub_actions'][ $hook ] = array_filter( $GLOBALS['stub_actions'][ $hook ] ?? array(), static fn( $one ) => $one !== $callback ); }
function has_action( $hook ) { return ! empty( $GLOBALS['stub_actions'][ $hook ] ); }
function wp_doing_cron() { return ! empty( $GLOBALS['cron'] ); }
function wp_doing_ajax() { return false; }

/** Every post published here, in the order asked for, as WordPress finds them. */
$GLOBALS['stub_query'] = static function ( array $args ): array {
	if ( isset( $args['p'] ) || isset( $args['page_id'] ) ) {
		$GLOBALS['stub_loop'] = array( $GLOBALS['posts'][ $args['p'] ?? $args['page_id'] ] );
		$GLOBALS['drawn'][]   = $args['p'] ?? $args['page_id'];
		return $GLOBALS['stub_loop'];
	}

	$GLOBALS['asked'] = $args;

	$found = array_filter( $GLOBALS['posts'], static fn( WP_Post $post ): bool => $args['post_type'] === $post->post_type && 'publish' === $post->post_status && '' === $post->post_password );
	krsort( $found );

	return array_slice( array_values( $found ), ( $args['paged'] - 1 ) * $args['posts_per_page'], $args['posts_per_page'] );
};

add_filter(
	'the_content',
	static function ( $content ) {
		$content = (string) preg_replace_callback( '/<!-- wp:imagina\/(?:audio|video)-player (\{.*?\}) \/-->/s', static fn( $block ) => ( new PlayerRenderer() )->render( (array) json_decode( $block[1], true ) ), (string) $content );
		wp_scripts()->queue[] = 'the-post';

		return (string) preg_replace_callback( '/<!-- wp:imagina\/playlist (\{.*?\}) \/-->/s', static fn( $block ) => ( new PlaylistRenderer() )->render( (array) json_decode( $block[1], true ) ), $content );
	},
	9
);

/** A post, by its number: the higher, the newer. */
function post( int $id, string $content, array $more = array(), array $meta = array() ): void {
	$GLOBALS['posts'][ $id ]       = new WP_Post( array( 'ID' => $id, 'post_content' => $content ) + $more );
	$GLOBALS['stub_titles'][ $id ] = "Post {$id}";
	$GLOBALS['stub_meta'][ $id ]   = $meta;
}

function own( string $file, array $more = array() ): string {
	return '<p>What this one is about, told in a few lines before it begins.</p><!-- wp:imagina/audio-player ' . json_encode( array( 'src' => "https://cdn.example.com/{$file}" ) + $more, JSON_UNESCAPED_SLASHES ) . ' /-->';
}

/** The names of what a list of posts would have in it. */
function files( array $more = array() ): string {
	$GLOBALS['stub_transients'] = array();
	return implode( ' ', array_map( static fn( array $item ): string => basename( $item['src'] ?: 'library-' . $item['id'] ), Automatic::items( $more + array( 'source' => 'posts' ) ) ) );
}

echo '# What it finds in the posts' . PHP_EOL;

$GLOBALS['on_a_page']                  = 1;
$GLOBALS['stub_caps']                  = array();
$GLOBALS['stub_posts'][ 50 ]           = array( 'url' => 'https://example.test/wp-content/uploads/a.mp3', 'mime' => 'audio/mpeg', 'type' => 'attachment' );
$GLOBALS['stub_covers']                = array();

post( 101, own( 'one.mp3', array( 'artist' => 'Ana' ) ) );
post( 102, '<figure class="wp-block-audio"><audio controls src="https://cdn.example.com/core.mp3?_=2"></audio></figure>' );
post( 103, '<!-- wp:imagina/audio-player {"attachmentId":50} /-->' );
post( 104, '<p>Nothing but words.</p>' );
post( 105, '<!-- wp:imagina/playlist {"items":[{"src":"https://cdn.example.com/album.mp3"}]} /-->' );
$GLOBALS['featured'][101] = true;

check( 'our own player, WordPress’s, a library file and the first of a list; newest first', 'album.mp3 library-50 core.mp3 one.mp3' === files(), files() );

$one = Automatic::items( array( 'source' => 'posts' ) )[3];

check( 'each called as its post, by who the player says', 'Post 101' === $one['title'] && 'Ana' === $one['artist'] );
check( 'with the post’s picture, small in the list and large in the player', 'https://example.test/medium.jpg' === $one['thumbnail'] && 'https://example.test/large.jpg' === $one['poster'] );
check( 'a file of the library by its number, since its address is each visitor’s own', '' === Automatic::items( array( 'source' => 'posts' ) )[1]['src'] );
check( 'what those posts load is not loaded here', array( 'the-page' ) === wp_scripts()->queue );
check( 'the newest first', array( 'date' => 'DESC', 'ID' => 'DESC' ) === $GLOBALS['asked']['orderby'] );

files( array( 'order' => 'menu' ) );
check( 'or in the order given to them', 'ASC' === ( $GLOBALS['asked']['orderby']['menu_order'] ?? '' ) );
files( array( 'terms' => array( array( 'id' => 7, 'name' => 'Podcast' ), array( 'id' => 8, 'name' => 'News' ) ) ) );
check( 'in any of the categories and tags chosen', 'OR' === $GLOBALS['asked']['tax_query']['relation'] && array( 7 ) === $GLOBALS['asked']['tax_query'][0]['terms'] && 'post_tag' === $GLOBALS['asked']['tax_query'][1]['taxonomy'] );
check( 'a category that is gone fills nothing, rather than everything', '' === files( array( 'terms' => array( 99 ) ) ) );
check( 'as many as asked for', 'album.mp3 library-50' === files( array( 'number' => 2 ) ) );

$GLOBALS['stub_queried_post'] = 105;
check( 'the page the list is on is not in it', 'library-50 core.mp3 one.mp3' === files(), files() );
$GLOBALS['stub_queried_post'] = 0;

post( 106, '<!-- wp:imagina/video-player {"src":"https://www.youtube.com/watch?v=dQw4w9WgXcQ"} /-->' );
$look = Automatic::look( array( 'source' => 'posts' ) );
check( 'one of another kind does not go in the same player', ! str_contains( files(), 'watch' ) );
$GLOBALS['stub_transients'] = array();
$look = Automatic::look( array( 'source' => 'posts' ) );
check( 'and the author is told how many were left out', 1 === $look['others'], (string) $look['others'] );
unset( $GLOBALS['posts'][106] );

echo PHP_EOL . '# What it must not' . PHP_EOL;

$open  = files();
$clean = static function ( string $label, int $id ) use ( $open ): void {
	$now = files();
	check( $label, $open === $now, $now );
	unset( $GLOBALS['posts'][ $id ] );
};

post( 120, own( 'secret.mp3', array( 'accessRule' => 'logged_in' ) ) );
$clean( 'a player behind a rule', 120 );
post( 120, '<!-- wp:imagina/playlist {"items":[{"src":"https://cdn.example.com/secret.mp3"}],"accessRule":"logged_in"} /-->' );
$clean( 'the first of a list behind a rule', 120 );
post( 120, own( 'secret.mp3' ), array( 'post_password' => 'x' ) );
$clean( 'a post with a password', 120 );
post( 120, own( 'secret.mp3' ), array( 'post_status' => 'private' ) );
$clean( 'a private one', 120 );
post( 120, own( 'secret.mp3', array( 'station' => true ) ) );
$clean( 'a radio station, which is not an episode', 120 );

$close = static fn( $html ) => 120 === get_the_ID() && 0 === get_current_user_id() ? '<p>What this one is about…</p><p>Join to read on.</p>' : $html;
add_filter( 'the_content', $close, 95 );
post( 120, own( 'secret.mp3' ) );
$clean( 'one whose content a plugin takes away', 120 );

$GLOBALS['stub_current_user'] = 5;
post( 120, own( 'secret.mp3' ) );
$clean( 'not even when it is a member who opens the page', 120 );
check( 'who is still who they were afterwards', 5 === get_current_user_id() );
$GLOBALS['stub_current_user'] = 0;

$feed = array( 'enclosure' => array( "https://cdn.example.com/secret.mp3\n100\naudio/mpeg\n" ), 'audio' => 'https://cdn.example.com/secret.mp3' );
post( 120, '<p>What this one is about, told in a few lines before it begins.</p>', array(), $feed );
$clean( 'nor its file in the feed', 120 );
post( 120, '<p>What this one is about, told in a few lines before it begins.</p>', array(), $feed );
check( 'nor the one in its field', '' === files( array( 'field' => 'audio' ) ), files( array( 'field' => 'audio' ) ) );
remove_filter( 'the_content', $close, 95 );
check( 'which are there once it is open', str_starts_with( files(), 'secret.mp3 ' ) && 'secret.mp3' === files( array( 'field' => 'audio' ) ), files() );

function members_can_user_view_post( $user, $id ) { return 120 !== $id || 0 !== $user || empty( $GLOBALS['members'] ); }
$GLOBALS['members'] = true;
$clean( 'one a membership plugin sends visitors away from', 120 );
$GLOBALS['members'] = false;

post( 120, own( 'secret.mp3' ) );
add_filter( 'imagina_player_list_post', $veto = static fn( $yes, $post ) => 120 !== $post->ID && $yes, 10, 2 );
$clean( 'one the site’s own code says no to', 120 );
remove_filter( 'imagina_player_list_post', $veto );

$noted = "https://cdn.example.com/gone.mp3";
post( 120, "<p>A link to {$noted} that a plugin takes out of the page.</p>", array(), array( 'enclosure' => array( "{$noted}\n1\naudio/mpeg\n" ) ) );
$clean( 'what WordPress noted down from the content by itself', 120 );

check( 'course lessons are not offered, nor what has no page', array( 'post', 'page', 'episode' ) === array_keys( Posts::types() ), implode( ',', array_keys( Posts::types() ) ) );
post( 120, own( 'secret.mp3' ), array( 'post_type' => 'sfwd-lessons' ) );
check( 'nor given when asked for by name', '' === files( array( 'postType' => 'sfwd-lessons' ) ) );
unset( $GLOBALS['posts'][120] );

echo PHP_EOL . '# Without drawing everything on every visit' . PHP_EOL;

$visit = static function (): string {
	$GLOBALS['drawn'] = array();
	Automatic::items( array( 'source' => 'posts' ) );
	return implode( ' ', $GLOBALS['drawn'] );
};

$GLOBALS['stub_transients'] = array();
check( 'the first visit looks into the posts that may have something', '105 103 102 101' === $visit(), $visit() );
check( 'the second into none', '' === $visit() );
$GLOBALS['posts'][102]->post_modified_gmt = '2026-01-02 00:00:00';
check( 'one that is edited, into that one', '102' === $visit() );

foreach ( $GLOBALS['stub_transients'] as $name => $row ) {
	if ( str_starts_with( $name, 'imgp_list_' ) ) {
		foreach ( $row['value'] as $id => $seen ) { $GLOBALS['stub_transients'][ $name ]['value'][ $id ]['u'] = time() - 60; }
	}
}
$GLOBALS['stub_current_user'] = 5;
check( 'an hour later, not on account of somebody signed in', '' === $visit() );
$GLOBALS['stub_current_user'] = 0;
check( 'but of the next one who is not', '105 103 102 101' === $visit() );

$GLOBALS['stub_transients'] = array();
$GLOBALS['cron']            = true;
$visit();
check( 'what is seen away from a page is not kept', array() === array_filter( array_keys( $GLOBALS['stub_transients'] ), static fn( $name ) => str_starts_with( (string) $name, 'imgp_list_' ) ) );
$GLOBALS['cron'] = false;

echo PHP_EOL . '# A feed' . PHP_EOL;

/** What SimplePie makes of one, as far as it is asked. */
class Entry {
	public function __construct( private array $of ) {}
	public function get_title() { return $this->of['title']; }
	public function get_date( $format ) { return $this->of['date']; }
	public function get_permalink() { return $this->of['page'] ?? 'https://show.example.com/episode'; }
	public function get_item_tags( $space, $tag ) { return isset( $this->of['cover'] ) ? array( array( 'attribs' => array( '' => array( 'href' => $this->of['cover'] ) ) ) ) : null; }
	public function get_enclosures() {
		return array_map(
			static fn( array $file ) => new class( $file ) {
				public function __construct( private array $file ) {}
				public function get_link() { return $this->file[0]; }
				public function get_type() { return $this->file[1]; }
				public function get_thumbnail() { return $this->file[2] ?? null; }
				public function get_duration() { return $this->file[3] ?? null; }
			},
			$this->of['files'] ?? array()
		);
	}
}
class WP_Feed {
	public int $timeout = 10;
	public function set_timeout( $seconds ) { $this->timeout = $seconds; }
	public function enable_order_by_date( $yes ) {}
	public function get_title() { return 'The &amp; Show'; }
	public function get_channel_tags( $space, $tag ) { return array( array( 'attribs' => array( '' => array( 'href' => 'https://img.example.com/show.jpg' ) ) ) ); }
	public function get_image_url() { return null; }
	public function get_items() { return array_map( static fn( array $of ) => new Entry( $of ), $GLOBALS['episodes'] ); }
}
function fetch_feed( $url ) {
	$GLOBALS['read'][] = $url;
	$feed              = new WP_Feed();
	do_action( 'wp_feed_options', $feed, $url );
	$GLOBALS['patience'] = $feed->timeout;
	return isset( $GLOBALS['down'] ) ? new WP_Error( 'simplepie-error', 'It is down.' ) : $feed;
}

$GLOBALS['episodes'] = array(
	array( 'title' => 'B &quot;two&quot;', 'date' => 200, 'cover' => 'https://img.example.com/two.jpg', 'files' => array( array( 'https://cdn.example.com/two.mp3?a=1&amp;b=2', 'audio/mpeg', null, 125 ) ) ),
	array( 'title' => 'C three', 'date' => 300, 'files' => array( array( 'https://cdn.example.com/three.pdf', 'application/pdf' ), array( 'https://cdn.example.com/three.mp3', '' ) ) ),
	array( 'title' => 'A one', 'date' => 100, 'files' => array( array( 'https://cdn.example.com/one.mp3', 'audio/mpeg' ) ) ),
	array( 'title' => 'No file', 'date' => 400 ),
);

$show  = 'https://show.example.com/feed';
$ask   = static fn( array $more = array() ): array => Automatic::items( $more + array( 'source' => 'feed', 'feed' => $show ) );
$names = static fn( array $items ): string => implode( ' ', array_map( static fn( array $item ): string => basename( (string) parse_url( $item['src'], PHP_URL_PATH ) ), $items ) );
$items = $ask();

check( 'its episodes, newest first, without the ones that play nothing', 'three.mp3 two.mp3 one.mp3' === $names( $items ), $names( $items ) );
check( 'by the show, called as they are', 'B "two"' === $items[1]['title'] && 'The & Show' === $items[1]['artist'] );
check( 'an address with its parameters whole', 'https://cdn.example.com/two.mp3?a=1&b=2' === $items[1]['src'], $items[1]['src'] );
check( 'with their length and their cover, or the show’s', 125.0 === $items[1]['duration'] && 'https://img.example.com/two.jpg' === $items[1]['thumbnail'] && 'https://img.example.com/show.jpg' === $items[0]['thumbnail'] );
check( 'a server that does not answer is not waited for as long as WordPress would', 6 === $GLOBALS['patience'] );
check( 'oldest first, by title, or as it comes', 'one.mp3 two.mp3 three.mp3' === $names( $ask( array( 'order' => 'old' ) ) ) && 'one.mp3 two.mp3 three.mp3' === $names( $ask( array( 'order' => 'title' ) ) ) && 'two.mp3 three.mp3 one.mp3' === $names( $ask( array( 'order' => 'menu' ) ) ) );

$GLOBALS['read'] = array();
$ask();
check( 'read once, not on every visit', array() === $GLOBALS['read'] );

$age = static function ( int $seconds ): void {
	foreach ( $GLOBALS['stub_transients'] as $name => $row ) {
		if ( str_starts_with( (string) $name, 'imgp_feed_' ) ) { $GLOBALS['stub_transients'][ $name ]['value']['until'] = time() - $seconds; }
	}
};

$age( 60 );
$GLOBALS['stub_scheduled'] = array();
$ask();
check( 'an hour later it is sent for, and nobody waits', array() === $GLOBALS['read'] && in_array( array( Feed::READ_HOOK, array( $show, 'new' ) ), $GLOBALS['stub_scheduled'], true ) );

$GLOBALS['down'] = true;
Feed::read_later( $show, 'new' );
check( 'one that is down keeps the page as it was', 'three.mp3 two.mp3 one.mp3' === $names( $ask() ) );
check( 'and is tried again before the hour', 1 === count( array_filter( $GLOBALS['stub_transients'], static fn( $row ) => is_array( $row['value'] ) && 'It is down.' === ( $row['value']['why'] ?? '' ) && $row['value']['until'] <= time() + 900 ) ) );
check( 'one that never answered says why, to the author', str_contains( Feed::trouble( 'https://nowhere.example.com/feed' ) . implode( Automatic::items( array( 'source' => 'feed', 'feed' => 'https://nowhere.example.com/feed' ) ) ) . Feed::trouble( 'https://nowhere.example.com/feed' ), 'It is down.' ) );
unset( $GLOBALS['down'] );
$age( 2 * DAY_IN_SECONDS );
$GLOBALS['read'] = array();
$ask();
check( 'where nothing scheduled ever runs, a visit reads it once a day', array( $show ) === $GLOBALS['read'] );

$GLOBALS['episodes'] = array( array( 'title' => 'A video', 'date' => 1, 'page' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'files' => array( array( 'https://www.youtube.com/v/dQw4w9WgXcQ?version=3', 'application/x-shockwave-flash', 'https://i1.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg' ) ) ) );
$videos = Automatic::items( array( 'source' => 'feed', 'feed' => 'https://www.youtube.com/channel/UC_x5XG1OV2P6uZZ5FSM9Ttw/videos' ) );
check( 'a channel’s videos', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ' === ( $videos[0]['src'] ?? '' ) && 'youtube' === $videos[0]['kind'] );
check( 'by the address people have, which is its page', 'https://www.youtube.com/feeds/videos.xml?channel_id=UC_x5XG1OV2P6uZZ5FSM9Ttw' === end( $GLOBALS['read'] ) );
check( 'or its playlist’s', 'https://www.youtube.com/feeds/videos.xml?playlist_id=PLOU2XLYxmsILVTiOlMJdo7RQS55jYhsMi' === Feed::address( 'https://www.youtube.com/playlist?list=PLOU2XLYxmsILVTiOlMJdo7RQS55jYhsMi' ) );
check( 'nothing that is not an address', '' === Feed::address( 'javascript:alert(1)' ) && '' === Feed::address( 'file:///etc/passwd' ) && '' === Feed::address( '' ) );

echo PHP_EOL . '# Its covers' . PHP_EOL;

$GLOBALS['stub_uploads_dir'] = $root . '/build/.lists-test';
$GLOBALS['stub_uploads_url'] = 'https://example.test/wp-content/uploads';
$folder                      = $GLOBALS['stub_uploads_dir'] . '/imagina-player/covers';
is_dir( $folder ) || mkdir( $folder, 0777, true );
array_map( 'unlink', glob( $folder . '/*.jpg' ) ?: array() );

$GLOBALS['stub_scheduled'] = array();
$cover                     = 'https://img.example.com/two.jpg';
$shown                     = Covers::on( array( array( 'thumbnail' => $cover ), array( 'thumbnail' => '' ), array( 'thumbnail' => 'https://example.test/mine.jpg' ) ) );

check( 'until it is here, the one it was given', $cover === $shown[0]['thumbnail'] );
check( 'and only that one is sent for: not the site’s own', array( array( Covers::FETCH_HOOK, array( array( $cover ) ) ) ) === $GLOBALS['stub_scheduled'] );
file_put_contents( $folder . '/' . md5( $cover ) . '.jpg', 'x' );
check( 'once it is, the one kept here', 'https://example.test/wp-content/uploads/imagina-player/covers/' . md5( $cover ) . '.jpg' === Covers::on( array( array( 'thumbnail' => $cover ) ) )[0]['thumbnail'] );
touch( $folder . '/' . md5( $cover ) . '.jpg', time() - 61 * DAY_IN_SECONDS );
// What PHP remembers of a file from a moment ago; the cleaning runs in a request of its own.
clearstatcache();
Covers::purge();
check( 'one that no list has asked for in two months goes', array() === ( glob( $folder . '/*.jpg' ) ?: array() ) );

echo PHP_EOL . '# A page kept in a cache' . PHP_EOL;

/** Which pages a change lets go of. */
$let_go = static function ( callable $change ): string {
	$GLOBALS['gone'] = array();
	$change();
	Automatic::forget_pages();
	return implode( ' ', $GLOBALS['gone'] );
};
add_action( 'imagina_player_forget_page', static function ( $id ) { $GLOBALS['gone'][] = $id; }, 10, 2 );
add_action( 'imagina_player_clear_page_cache', static function () { $GLOBALS['gone'][] = 'all'; } );

$GLOBALS['stub_options']['imagina_player_list_pages'] = array();
$GLOBALS['posts'][300] = new WP_Post( array( 'ID' => 300, 'post_type' => 'page' ) );
$GLOBALS['posts'][301] = new WP_Post( array( 'ID' => 301, 'post_type' => 'page' ) );
$GLOBALS['stub_queried_post'] = 300;
files();
$GLOBALS['stub_queried_post'] = 301;
$ask();

$change = static fn( string $type, string $new, string $old = 'publish' ): callable => static fn() => ( new Automatic() )->post_changed( $new, $old, new WP_Post( array( 'post_type' => $type ) ) );

check( 'a post published lets go of the page with a list of posts', '300' === $let_go( $change( 'post', 'publish', 'draft' ) ), implode( ',', (array) get_option( 'imagina_player_list_pages' ) ) );
check( 'and one taken down', '300' === $let_go( $change( 'post', 'trash' ) ) );
check( 'a draft of one, none', '' === $let_go( $change( 'post', 'draft', 'auto-draft' ) ) );
check( 'nor a kind of post no list is made of', '' === $let_go( $change( 'page', 'publish' ) ) );
$GLOBALS['episodes'] = array( array( 'title' => 'New', 'date' => 1, 'files' => array( array( 'https://cdn.example.com/new.mp3', 'audio/mpeg' ) ) ) );
$age( 60 );
check( 'an episode in the feed, the page with that feed', '301' === $let_go( static fn() => Feed::read_later( $show, 'new' ) ) );
$age( 60 );
check( 'and none when it brings nothing new', '' === $let_go( static fn() => Feed::read_later( $show, 'new' ) ) );
$GLOBALS['stub_queried_post'] = 0;
files();
check( 'a list on every page, the whole cache', 'all' === $let_go( $change( 'post', 'publish' ) ) );

echo PHP_EOL . '# As a list' . PHP_EOL;

$html = ( new PlaylistRenderer() )->render( array( 'source' => 'feed', 'feed' => $show, 'items' => array( array( 'src' => 'https://cdn.example.com/old.mp3' ) ) ) );
check( 'drawn like any other, with what it found and not what it had', str_contains( $html, 'imgp-playlist__title">New<' ) && ! str_contains( $html, 'old.mp3' ) );
$GLOBALS['episodes'] = array( array( 'title' => 'Long', 'date' => 1, 'files' => array( array( 'https://cdn.example.com/long.mp3', 'audio/mpeg', null, 3600 ) ) ) );
$html                = ( new PlaylistRenderer() )->render( array( 'source' => 'feed', 'feed' => 'https://long.example.com/feed' ) );
check( 'the feed says how long it is, and its server is asked for nothing before play', str_contains( $html, 'preload="none"' ) && str_contains( $html, '1:00:00' ) );
$html = ( new PlaylistRenderer() )->render( array( 'source' => 'feed', 'feed' => $show, 'accessRule' => 'logged_in' ) );
check( 'behind a rule, its titles and not one address', str_contains( $html, 'New' ) && ! str_contains( $html, 'new.mp3' ) );
$GLOBALS['episodes'] = array();
$empty               = array( 'source' => 'feed', 'feed' => 'https://empty.example.com/feed' );
check( 'with nothing in it, nothing for a visitor', '' === ( new PlaylistRenderer() )->render( $empty ) );
$GLOBALS['stub_caps'] = array( 'edit_posts' );
check( 'and why, for the author', str_contains( ( new PlaylistRenderer() )->render( $empty ), 'nothing to play' ) );
$GLOBALS['stub_caps'] = array();

$map = static fn( array $atts ): array => PlaylistShortcode::attributes( $atts );
check( 'by shortcode: a feed', 'feed' === $map( array( 'feed' => $show ) )['source'] );
check( 'a category by its name, or by its number', array( 7 ) === $map( array( 'category' => 'podcast' ) )['terms'] && array( 7 ) === $map( array( 'category' => '7' ) )['terms'] && 'posts' === $map( array( 'category' => 'podcast' ) )['source'] );
check( 'one that does not exist is not every post', array( PHP_INT_MAX ) === $map( array( 'category' => 'nope' ) )['terms'] );
check( 'files by their numbers', array( array( 'id' => 12 ), array( 'id' => 15 ) ) === $map( array( 'ids' => '12, 15' ) )['items'] && '' === $map( array( 'ids' => '12, 15' ) )['source'] );
$GLOBALS['stub_transients'] = array();
$GLOBALS['posts'][101]->post_content = own( 'one.mp3' );
check( 'and drawn', str_contains( ( new PlaylistShortcode() )->render( array( 'category' => 'podcast', 'layout' => 'grid', 'class' => 'mine' ) ), '<div class="imgp-block mine">' ) );

$GLOBALS['stub_titles'][50] = 'The rain';
$html                       = ( new PlaylistShortcode() )->render( array( 'ids' => '50' ) );
check( 'each called as in the library when it is given by its number', str_contains( $html, 'imgp-playlist__title">The rain<' ) );
$html = ( new PlaylistRenderer() )->render( array( 'items' => array( array( 'src' => 'https://cdn.example.com/a/morning-song.mp3' ) ) ) );
check( 'or by its file when it is an address and nothing else', (bool) preg_match( '/imgp-playlist__title">Morning song</i', $html ) );

$terms = ListController::found( 'post', 'pod' );
check( 'the editor is told a category from a tag', 'Category: Podcast' === $terms[0]['name'] && 'Tag: News' === $terms[1]['name'] );
check( 'and nothing of a kind of post with no page', array() === ListController::found( 'hidden' ) );

echo PHP_EOL . '# What search engines are told of a video' . PHP_EOL;

/** What the page says once a player has been drawn on it. */
$told = static function ( array $atts, array $post = array() ): ?array {
	$GLOBALS['posts'][400]        = new WP_Post( $post + array( 'ID' => 400, 'post_excerpt' => 'How to <b>begin</b>.' ) );
	$GLOBALS['stub_titles'][400]  = 'The class';
	$GLOBALS['stub_queried_post'] = 400;
	$GLOBALS['stub_current_post'] = 400;
	( new PlayerRenderer() )->render( $atts );
	ob_start();
	( new VideoData() )->print();
	$out                          = (string) ob_get_clean();
	$GLOBALS['stub_queried_post'] = 0;
	return preg_match( '#<script type="application/ld\+json">(.*)</script>#s', $out, $m ) ? (array) json_decode( $m[1], true ) : null;
};

$film = array( 'src' => 'https://cdn.example.com/class.mp4', 'poster' => 'https://cdn.example.com/still.jpg' );
$data = $told( $film + array( 'title' => 'Voice </script><b>', 'chapters' => array( array( 'start' => 0, 'title' => 'Hello' ), array( 'start' => 95, 'title' => 'Breathing' ) ), 'anchor' => 'class' ) );

check( 'its name, its picture and when', 'VideoObject' === ( $data['@type'] ?? '' ) && str_starts_with( (string) $data['name'], 'Voice' ) && $film['poster'] === $data['thumbnailUrl'] && '2026-02-03T10:00:00+01:00' === $data['uploadDate'] );
check( 'what the post says it is about', 'How to begin.' === $data['description'] );
check( 'where the film is', $film['src'] === $data['contentUrl'] );
check( 'its chapters, each with a link that opens there', 2 === count( $data['hasPart'] ) && 95 === $data['hasPart'][1]['startOffset'] && 95 === $data['hasPart'][0]['endOffset'] && str_contains( $data['hasPart'][1]['url'], 't=95' ) && str_contains( $data['hasPart'][1]['url'], 'player=class' ) );
check( 'the last one with no end while its length is not known', ! isset( $data['hasPart'][1]['endOffset'] ) );

$GLOBALS['stub_posts'][60]           = array( 'url' => 'https://example.test/wp-content/uploads/film.mp4', 'mime' => 'video/mp4', 'type' => 'attachment' );
$GLOBALS['stub_attachment_meta'][60] = array( 'length' => 3725 );
$data                                = $told( array( 'attachmentId' => 60, 'poster' => $film['poster'] ) );
check( 'its length', 'PT1H2M5S' === ( $data['duration'] ?? '' ) && 'PT45S' === VideoData::length( 45 ) && 'PT2M' === VideoData::length( 120 ) );
check( 'with no chapters, how to link to a moment', str_contains( $data['potentialAction']['target'] ?? '', 't={seek_to_second_number}' ) );

$GLOBALS['stub_meta'][60]['_imagina_protected'] = '1';
$data = $told( array( 'attachmentId' => 60, 'poster' => $film['poster'] ) );
check( 'a protected film by its player and never by its file', isset( $data['embedUrl'] ) && ! isset( $data['contentUrl'] ) && ! str_contains( (string) json_encode( $data ), 'imgpt' ) && ! str_contains( (string) json_encode( $data ), 'film.mp4' ), (string) json_encode( $data ) );

$data = $told( array( 'src' => 'https://youtu.be/dQw4w9WgXcQ' ) );
check( 'one of YouTube’s, by YouTube’s', 'https://www.youtube.com/embed/dQw4w9WgXcQ' === ( $data['embedUrl'] ?? '' ) && 'The class' === $data['name'] );

$GLOBALS['stub_current_user'] = 5;
check( 'nothing of one behind a rule, even for somebody it opens for', null === $told( $film + array( 'accessRule' => 'logged_in' ) ) );
$GLOBALS['stub_current_user'] = 0;
check( 'nothing of a silent loop behind a heading', null === $told( $film + array( 'autoplay' => true, 'muted' => true, 'loop' => true ) ) );
check( 'nothing without a picture, which is required', null === $told( array( 'src' => $film['src'] ) ) );
check( 'nothing of a sound', null === $told( array( 'src' => 'https://cdn.example.com/a.mp3', 'thumbnail' => $film['poster'] ) ) );
check( 'nothing of a draft or behind a password', null === $told( $film, array( 'post_status' => 'draft' ) ) && null === $told( $film, array( 'post_password' => 'x' ) ) );

add_filter( 'imagina_player_video_data', '__return_empty_array' );
function __return_empty_array() { return array(); }
check( 'nothing when the site’s own code says so', null === $told( $film ) );
remove_filter( 'imagina_player_video_data', '__return_empty_array' );

update_option( Settings::OPTION_KEY, array( 'video' => array( 'schema' => false ) ) );
Settings::flush_cache();
check( 'nor when it is turned off', null === $told( $film ) );
update_option( Settings::OPTION_KEY, array() );
Settings::flush_cache();
check( 'and it is on unless it is', null !== $told( $film ) );

echo PHP_EOL . ( $failures ? "{$failures} failed" : 'All good.' ) . PHP_EOL;
exit( $failures ? 1 : 0 );
