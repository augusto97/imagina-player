/**
 * Finishing the lesson of a course plugin by watching what is in it.
 *
 * Shown on a site that has one of those plugins, and wherever it was turned
 * on: an author who moved the page to another site should see that it is.
 */

import { ToggleControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

interface LessonProps {
	checked: boolean;
	onChange: ( value: boolean ) => void;
	/** A whole list has to be watched, and says when each one has. */
	list?: boolean;
}

/** The course plugin this site has, or nothing. */
export function lessons(): string {
	return window.imaginaPlayerEditor?.lessons ?? '';
}

export function LessonToggle( {
	checked,
	onChange,
	list = false,
}: LessonProps ) {
	const plugin = lessons();

	if ( '' === plugin && ! checked ) {
		return null;
	}

	let help: string = __(
		'There is no course plugin active on this site, so it does nothing here.',
		'imagina-player'
	);

	if ( '' !== plugin && list ) {
		help = sprintf(
			/* translators: %s: the name of a course plugin. */
			__(
				'When every one in the list has been watched, on a page that is a lesson of %s and for a student who is signed in. A lesson with a quiz to pass still needs it.',
				'imagina-player'
			),
			plugin
		);
	} else if ( '' !== plugin ) {
		help = sprintf(
			/* translators: %s: the name of a course plugin. */
			__(
				'When nine tenths of it have really been watched — skipping ahead does not count — on a page that is a lesson of %s and for a student who is signed in. A lesson with a quiz to pass still needs it.',
				'imagina-player'
			),
			plugin
		);
	}

	return (
		<ToggleControl
			__nextHasNoMarginBottom
			label={ __( 'Complete the lesson once watched', 'imagina-player' ) }
			help={ help }
			checked={ checked }
			onChange={ onChange }
		/>
	);
}
