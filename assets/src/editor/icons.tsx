/**
 * The icons drawn on the block itself.
 *
 * WordPress paints an icon asked for by name with a typeface, and the editor's
 * canvas is a page of its own where that typeface is not loaded: the buttons
 * were there, could be pressed, and nobody could see them. In the toolbar and
 * the sidebar, which are outside the canvas, a name is fine.
 */

function draw( path: string ): JSX.Element {
	return (
		<svg
			xmlns="http://www.w3.org/2000/svg"
			viewBox="0 0 24 24"
			width="24"
			height="24"
			fill="currentColor"
			aria-hidden="true"
			focusable="false"
		>
			<path d={ path } />
		</svg>
	);
}

export const gear = draw(
	'M19.1 12.9a7 7 0 0 0 0-1.8l2-1.6a.5.5 0 0 0 .1-.6l-1.9-3.3a.5.5 0 0 0-.6-.2l-2.4 1a7 7 0 0 0-1.6-.9l-.4-2.6a.5.5 0 0 0-.4-.4h-3.8a.5.5 0 0 0-.5.4l-.3 2.6a7 7 0 0 0-1.6.9l-2.4-1a.5.5 0 0 0-.6.2L2.8 8.9a.5.5 0 0 0 .1.6l2 1.6a7 7 0 0 0 0 1.8l-2 1.6a.5.5 0 0 0-.1.6l1.9 3.3c.1.2.4.3.6.2l2.4-1c.5.4 1 .7 1.6.9l.4 2.6c0 .2.2.4.4.4h3.8c.3 0 .5-.2.5-.4l.4-2.6a7 7 0 0 0 1.6-.9l2.4 1c.2.1.5 0 .6-.2l1.9-3.3a.5.5 0 0 0-.1-.6l-2.1-1.6ZM12 15.6a3.6 3.6 0 1 1 0-7.2 3.6 3.6 0 0 1 0 7.2Z'
);

export const up = draw( 'm6.5 15.4 1.1 1.1 4.4-4.4 4.4 4.4 1.1-1.1L12 9.9Z' );

export const down = draw(
	'm17.5 9.6-1.1-1.1-4.4 4.4-4.4-4.4-1.1 1.1 5.5 5.5Z'
);

export const audio = draw(
	'M12 3v10.6A4 4 0 1 0 14 17V7h4V3h-6Zm-2 16a2 2 0 1 1 0-4 2 2 0 0 1 0 4Z'
);

export const video = draw(
	'M4 5h16a1 1 0 0 1 1 1v12a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1Zm6 3.8v6.4l5.2-3.2L10 8.8Z'
);

export const list = draw(
	'M3 5h12v2H3V5Zm0 5h12v2H3v-2Zm0 5h8v2H3v-2Zm14-5v6.2a2.8 2.8 0 1 0 1.8 2.6V12H22v-2h-5Z'
);
