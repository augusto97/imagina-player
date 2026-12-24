/**
 * A closed player over a file that is not.
 *
 * The rule keeps the address out of the page, and WordPress goes on listing
 * the file for whoever asks: the author who closed the player thinks both are
 * done. So it is said where the rule is chosen, with the button that closes
 * the file as well.
 */

import apiFetch from '@wordpress/api-fetch';
import { Button, Notice } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

interface Media {
	id: number;
	/** Null for what cannot be, or is not this person's to change. */
	imagina_protected: boolean | null;
}

/** As many as WordPress gives in one answer. */
const MOST = 100;

export function Exposed( { files }: { files: number[] } ) {
	const ids = [ ...new Set( files.filter( ( id ) => id > 0 ) ) ].slice(
		0,
		MOST
	);
	const which = ids.join( ',' );
	const [ open, setOpen ] = useState< number[] >( [] );
	const [ busy, setBusy ] = useState( false );
	const [ wrong, setWrong ] = useState( '' );

	useEffect( () => {
		let gone = false;

		setOpen( [] );
		setWrong( '' );

		if ( '' !== which ) {
			apiFetch< Media[] >( {
				path: `/wp/v2/media?context=edit&per_page=${ MOST }&include=${ which }&_fields=id,imagina_protected`,
			} )
				.then( ( found ) => {
					if ( ! gone ) {
						setOpen(
							found
								.filter(
									( one ) => false === one.imagina_protected
								)
								.map( ( one ) => one.id )
						);
					}
				} )
				// Nothing is known of them, and nothing is said.
				.catch( () => undefined );
		}

		return () => {
			gone = true;
		};
	}, [ which ] );

	if ( 0 === open.length ) {
		return null;
	}

	const protect = async () => {
		setBusy( true );
		setWrong( '' );

		// One after another: each is a file being moved.
		let left = open;

		try {
			for ( const id of open ) {
				await apiFetch( {
					path: `/wp/v2/media/${ id }?_fields=id`,
					method: 'POST',
					data: { imagina_protected: true },
				} );
				left = left.filter( ( one ) => one !== id );
			}
		} catch ( error ) {
			setWrong(
				( error as { message?: string } )?.message ??
					__( 'It could not be saved.', 'imagina-player' )
			);
		}

		setOpen( left );
		setBusy( false );
	};

	return (
		<Notice
			className="imgp-editor__exposed"
			status="warning"
			isDismissible={ false }
		>
			<p>
				{ 1 === ids.length
					? __(
							'The player is closed, but its file is not: WordPress lists it for anybody, with its address. Protected, it plays only in this plugin’s players and only for whom they open.',
							'imagina-player'
					  )
					: sprintf(
							/* translators: %d: how many files. */
							_n(
								'The list is closed, but %d of its files is not: WordPress lists it for anybody, with its address. Protected, it plays only in this plugin’s players and only for whom they open.',
								'The list is closed, but %d of its files are not: WordPress lists them for anybody, with their address. Protected, they play only in this plugin’s players and only for whom they open.',
								open.length,
								'imagina-player'
							),
							open.length
					  ) }
			</p>
			{ '' !== wrong && <p role="alert">{ wrong }</p> }
			<Button
				__next40pxDefaultSize
				variant="secondary"
				isBusy={ busy }
				disabled={ busy }
				onClick={ protect }
			>
				{ 1 === open.length
					? __( 'Protect the file', 'imagina-player' )
					: __( 'Protect the files', 'imagina-player' ) }
			</Button>
		</Notice>
	);
}
