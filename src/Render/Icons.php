<?php
/**
 * Inline SVG icons.
 *
 * Icons are inlined rather than served as a font or sprite so the player has no
 * second network request and inherits `currentColor` for theming.
 *
 * @package ImaginaPlayer
 */

declare( strict_types = 1 );

namespace ImaginaPlayer\Render;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Icons {

	/**
	 * @var array<string, string>
	 */
	private const PATHS = array(
		'play'     => '<path d="M8 5.14v13.72L19 12z"/>',
		'pause'    => '<path d="M6 5h4v14H6zM14 5h4v14h-4z"/>',
		'volume'   => '<path d="M3 9v6h4l5 5V4L7 9H3zm11-1v8a4.5 4.5 0 0 0 0-8zm0-4.8v2.1a7 7 0 0 1 0 13.4v2.1a9 9 0 0 0 0-17.6z"/>',
		'search'   => '<path d="M10 4a6 6 0 104.47 10.03l4.25 4.25 1.41-1.41-4.25-4.25A6 6 0 0010 4zm0 2a4 4 0 110 8 4 4 0 010-8z"/>',
		'muted'    => '<path d="M3 9v6h4l5 5V4L7 9H3z"/><path d="M16.5 8.5l5 5m0-5l-5 5" stroke="currentColor" stroke-width="2" fill="none" stroke-linecap="round"/>',
		'download' => '<path d="M12 3v10.2l3.6-3.6 1.4 1.4-6 6-6-6 1.4-1.4L10 13.2V3zM4 19h16v2H4z"/>',
		'back'     => '<path d="M12 5V1L7 6l5 5V7a6 6 0 1 1-6 6H4a8 8 0 1 0 8-8z"/>',
		'forward'  => '<path d="M12 5V1l5 5-5 5V7a6 6 0 1 0 6 6h2a8 8 0 1 1-8-8z"/>',
		'spinner'  => '<circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-dasharray="40 20"/>',
		'expand'   => '<path d="M4 9V4h5v2H6v3zm11-5h5v5h-2V6h-3zM6 15v3h3v2H4v-5zm12 0h2v5h-5v-2h3z"/>',
		'collapse' => '<path d="M9 4v5H4V7h3V4zm6 0h2v3h3v2h-5zM4 15h5v5H7v-3H4zm12 2v3h-2v-5h5v2z"/>',
		'pip'      => '<path d="M3 4h18v10h-2V6H5v10h6v2H3zm10 10h8v6h-8z"/>',
		'cast'     => '<path d="M3 5h18v14h-7v-2h5V7H5v3H3zm0 12a2 2 0 0 1 2 2H3zm0-3.5A5.5 5.5 0 0 1 8.5 19h-1.8A3.7 3.7 0 0 0 3 15.3z"/>',
		'close'    => '<path d="M18.3 5.7 12 12l6.3 6.3-1.4 1.4L10.6 13.4 5.7 18.3 4.3 16.9 10.6 12 4.3 5.7 5.7 4.3 12 10.6l4.9-4.9z"/>',
		'quality'  => '<path d="M12 2 4 6v6c0 4.4 3.4 8.5 8 10 4.6-1.5 8-5.6 8-10V6zm-1 5h2v4h3l-4 5-4-5h3z"/>',
		'back-arrow'    => '<path d="M15.4 5.6 9 12l6.4 6.4-1.4 1.4L6.2 12l7.8-7.8z"/>',
		'forward-arrow' => '<path d="M8.6 5.6 15 12l-6.4 6.4 1.4 1.4 7.8-7.8-7.8-7.8z"/>',
		'gear'     => '<path d="M19.4 13a7.6 7.6 0 0 0 0-2l2.1-1.6-2-3.5-2.5 1a7.7 7.7 0 0 0-1.7-1L15 3H9l-.3 2.9a7.7 7.7 0 0 0-1.7 1l-2.5-1-2 3.5L4.6 11a7.6 7.6 0 0 0 0 2l-2.1 1.6 2 3.5 2.5-1a7.7 7.7 0 0 0 1.7 1L9 21h6l.3-2.9a7.7 7.7 0 0 0 1.7-1l2.5 1 2-3.5zM12 15.5a3.5 3.5 0 1 1 0-7 3.5 3.5 0 0 1 0 7z"/>',
		'chapters' => '<path d="M3 5h2v2H3zm4 0h14v2H7zM3 11h2v2H3zm4 0h14v2H7zM3 17h2v2H3zm4 0h14v2H7z"/>',
		'popout'   => '<path d="M5 5h6v2H7v10h10v-4h2v6H5zm9 0h5v5h-2V8.4l-5.3 5.3-1.4-1.4L15.6 7H14z"/>',
		'more'     => '<path d="M12 7a2 2 0 1 1 0-4 2 2 0 0 1 0 4zm0 7a2 2 0 1 1 0-4 2 2 0 0 1 0 4zm0 7a2 2 0 1 1 0-4 2 2 0 0 1 0 4z"/>',
		'lock'     => '<path d="M7 10V8a5 5 0 0 1 10 0v2h1a1 1 0 0 1 1 1v9a1 1 0 0 1-1 1H6a1 1 0 0 1-1-1v-9a1 1 0 0 1 1-1zm2 0h6V8a3 3 0 0 0-6 0zm3 4a1.5 1.5 0 0 0-1 2.6V18h2v-1.4a1.5 1.5 0 0 0-1-2.6z"/>',
		'cc'       => '<path d="M3 5h18v14H3zm4.6 4.4a2.6 2.6 0 1 0 0 5.2 2.6 2.6 0 0 0 2.2-1.2l-1.3-.7a1.1 1.1 0 1 1 0-1.4l1.3-.7a2.6 2.6 0 0 0-2.2-1.2zm7 0a2.6 2.6 0 1 0 0 5.2 2.6 2.6 0 0 0 2.2-1.2l-1.3-.7a1.1 1.1 0 1 1 0-1.4l1.3-.7a2.6 2.6 0 0 0-2.2-1.2z"/>',
	);

	public static function get( string $name, string $class = '' ): string {
		if ( ! isset( self::PATHS[ $name ] ) ) {
			return '';
		}

		return sprintf(
			'<svg class="imgp__icon%s" viewBox="0 0 24 24" width="24" height="24" fill="currentColor" aria-hidden="true" focusable="false">%s</svg>',
			'' !== $class ? ' ' . esc_attr( $class ) : '',
			self::PATHS[ $name ]
		);
	}
}
