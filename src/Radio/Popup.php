<?php
/**
 * A station in a small window of its own.
 *
 * A page that is left takes its sound with it, and somebody listening to the
 * radio wants to go on reading the site. The window holds one player and
 * nothing else, drawn from what the player on the page is — signed, because it
 * travels in the address — rather than looked for in a post: a station is as
 * often in a header, a sidebar or a builder's template as in the content.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Radio;

use ImaginaPlayer\Assets;
use ImaginaPlayer\Player\Access;
use ImaginaPlayer\Player\Attributes;
use ImaginaPlayer\Player\Config;
use ImaginaPlayer\Render\PlayerRenderer;
use ImaginaPlayer\Support\Signature;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Popup {

	public const QUERY_VAR = 'imagina_radio';

	private const CONTEXT = 'radio';

	/** What of the player on the page the one in the window has. */
	private const KEPT = array( 'src', 'title', 'artist', 'thumbnail', 'thumbnailId', 'preset', 'backup', 'showSong', 'borderRadius' );

	public function hooks(): void {
		/*
		 * The last thing before the theme's own page, as the shared clip's
		 * frame is: whatever sends a visitor to sign in has had its turn.
		 */
		add_filter( 'template_include', array( $this, 'maybe_open' ), PHP_INT_MAX );
	}

	/**
	 * The window's address, or nothing for a player that is not for everybody.
	 *
	 * @param array<string, mixed> $atts Sanitised attributes.
	 */
	public static function url( array $atts ): string {
		if ( Access::ANYONE !== (string) ( $atts['accessRule'] ?? '' ) ) {
			return '';
		}

		$default = Attributes::defaults();
		$kept    = array();

		foreach ( array_merge( self::KEPT, array_values( Attributes::override_map() ) ) as $name ) {
			if ( isset( $atts[ $name ] ) && $atts[ $name ] !== ( $default[ $name ] ?? null ) ) {
				$kept[ $name ] = $atts[ $name ];
			}
		}

		// Cut to months, so that the page is the same for as long as a cache
		// may hold it.
		$token = Signature::create( array( 'a' => (string) wp_json_encode( $kept ) ), YEAR_IN_SECONDS, self::CONTEXT, Signature::window_start( MONTH_IN_SECONDS ) );

		return add_query_arg( array( self::QUERY_VAR => $token ), home_url( '/' ) );
	}

	/**
	 * The player an address asks for, or null when it is not one of ours.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function attributes( string $token ): ?array {
		$claims = Signature::verify( $token, self::CONTEXT );
		$kept   = is_array( $claims ) ? json_decode( (string) ( $claims['a'] ?? '' ), true ) : null;

		return is_array( $kept )
			? array( 'station' => true, 'popup' => false, 'sticky' => 'no', 'autoplay' => true ) + $kept
			: null;
	}

	/**
	 * @param mixed $template The theme's page, handed back when this is not one.
	 * @return mixed
	 */
	public function maybe_open( $template = '' ) {
		$token = $_GET[ self::QUERY_VAR ] ?? null; // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- signed, and checked below.

		if ( ! is_string( $token ) ) {
			return $template;
		}

		$attributes = self::attributes( (string) wp_unslash( $token ) );

		if ( null === $attributes ) {
			return $template;
		}

		status_header( 200 );
		echo $this->page( $attributes ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts.
		exit;
	}

	/**
	 * @param array<string, mixed> $attributes From `attributes()`.
	 */
	public function page( array $attributes ): string {
		$player = ( new PlayerRenderer() )->render( $attributes );
		$name   = (string) ( $attributes['title'] ?? '' );
		$site   = (string) get_bloginfo( 'name' );
		// Colours chosen for a dark part of the site need one here too.
		$paper  = Config::readable_on( (string) Config::resolve( Attributes::sanitize( $attributes ) )['text_color'] );

		// The station's cover, out of focus, is what the window is papered with.
		$cover = esc_url( (string) ( $attributes['thumbnail'] ?? '' ) );
		$cover = '' === $cover && ! empty( $attributes['thumbnailId'] ) ? esc_url( (string) wp_get_attachment_image_url( (int) $attributes['thumbnailId'], 'medium' ) ) : $cover;

		if ( ! headers_sent() ) {
			header( 'X-Robots-Tag: noindex' );
		}

		ob_start();
		wp_print_styles( array( Assets::FRONTEND_HANDLE ) );
		wp_site_icon();
		$head = (string) ob_get_clean();

		ob_start();
		wp_print_scripts( array( Assets::FRONTEND_HANDLE ) );
		$scripts = (string) ob_get_clean();

		return '<!DOCTYPE html><html ' . get_language_attributes() . '><head><meta charset="' . esc_attr( (string) get_bloginfo( 'charset' ) ) . '">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">'
			. '<title>' . esc_html( '' === $name ? $site : $name . ' – ' . $site ) . '</title>' . $head
			. '<style>html{background:' . $paper . ';color:' . Config::readable_on( $paper ) . '}body{display:grid;align-content:center;min-height:100vh;margin:0;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}main{box-sizing:border-box;padding:20px}'
			// Behind a veil of the paper, thick enough for the words to read on any cover.
			. 'body>img{position:fixed;inset:-20%;z-index:-1;width:140%;height:140%;object-fit:cover;filter:blur(36px) saturate(1.4);opacity:.3}</style></head><body>'
			. ( '' === $cover ? '' : '<img src="' . $cover . '" alt="">' )
			. '<main class="imgp-block imgp-block--popup">' . $player . '</main>' . $scripts
			// As tall as what is in it: how much that is depends on the skin.
			. '<script>addEventListener("load",function(){if(window.opener){resizeTo(outerWidth,outerHeight-innerHeight+document.querySelector("main").offsetHeight)}})</script>'
			. '</body></html>';
	}
}
