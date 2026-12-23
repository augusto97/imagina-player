/**
 * What anybody may play of something that is closed to them.
 *
 * Whoever edits always sees the player open, so the piece is asked for and
 * played here: it is the only place an author can hear what a visitor will.
 */

import apiFetch from '@wordpress/api-fetch';
import { MediaUpload, MediaUploadCheck } from '@wordpress/block-editor';
import {
	Button,
	Notice,
	RangeControl,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

interface Made {
	made: number;
	of: number;
	src: string;
	length: number;
	why: string;
}

interface SampleProps {
	attributes: Record< string, unknown >;
	setAttributes: ( next: Record< string, unknown > ) => void;
	/** The files that are closed, by their number; 0 for one elsewhere. */
	files: number[];
	/** Whether another file can take its place: not for a whole list. */
	own?: boolean;
	video?: boolean;
}

/** The longest there may be: `Sample::LONGEST`. */
const LONGEST = 300;

export function Sample( {
	attributes,
	setAttributes,
	files,
	own = false,
	video = false,
}: SampleProps ) {
	const seconds = Number( attributes.sampleSeconds ?? 0 );
	const start = Number( attributes.sampleStart ?? 0 );
	const id = Number( attributes.sampleId ?? 0 );
	const src = String( attributes.sampleSrc ?? '' );
	const other = own && ( id > 0 || '' !== src );
	const [ made, setMade ] = useState< Made | null >( null );
	const [ busy, setBusy ] = useState( false );
	const turn = useRef( 0 );
	const which = files.join( ',' );

	useEffect( () => {
		const mine = ++turn.current;

		setMade( null );

		if ( seconds < 1 || other || '' === which ) {
			setBusy( false );

			return undefined;
		}

		setBusy( true );

		// Once the slider has stopped: each stop is a file.
		const wait = window.setTimeout( () => {
			apiFetch< Made >( {
				path: '/imagina-player/v1/sample',
				method: 'POST',
				data: { ids: which.split( ',' ).map( Number ), seconds, start },
			} )
				.catch( () => null )
				.then( ( answer ) => {
					if ( mine === turn.current ) {
						setMade( answer );
						setBusy( false );
					}
				} );
		}, 700 );

		return () => window.clearTimeout( wait );
	}, [ seconds, start, other, which ] );

	return (
		<div className="imgp-editor__sample">
			{ ! other && (
				<RangeControl
					__nextHasNoMarginBottom
					label={ __( 'Seconds anybody can play', 'imagina-player' ) }
					help={ __(
						'A preview cut by the server, for whoever may not play the rest: the whole file never leaves. Never more than half of it. Zero gives none.',
						'imagina-player'
					) }
					value={ seconds }
					min={ 0 }
					max={ LONGEST }
					step={ 5 }
					onChange={ ( value?: number ) =>
						setAttributes( { sampleSeconds: value ?? 0 } )
					}
				/>
			) }

			{ ! other && seconds > 0 && (
				<TextControl
					__nextHasNoMarginBottom
					type="number"
					label={ __( 'From second', 'imagina-player' ) }
					help={ __(
						'Zero is the beginning. A song may be better known by its chorus.',
						'imagina-player'
					) }
					min={ 0 }
					value={ String( start ) }
					onChange={ ( value: string ) =>
						setAttributes( {
							sampleStart: Math.max( 0, Number( value ) || 0 ),
						} )
					}
				/>
			) }

			{ busy && <Spinner /> }

			{ made && made.made > 0 && (
				<>
					<p className="imgp-editor__hint">
						{ made.of > 1
							? sprintf(
									/* translators: 1: how many have a preview, 2: how many there are. */
									__(
										'%1$d of %2$d tracks have their preview. This is the first:',
										'imagina-player'
									),
									made.made,
									made.of
							  )
							: __(
									'This is what everybody else will play:',
									'imagina-player'
							  ) }
					</p>
					{ video ? (
						<video
							key={ made.src }
							src={ made.src }
							controls
							preload="metadata"
						/>
					) : (
						<audio
							key={ made.src }
							src={ made.src }
							controls
							preload="metadata"
						/>
					) }
				</>
			) }

			{ made && '' !== made.why && (
				<Notice status="warning" isDismissible={ false }>
					{ made.why }
				</Notice>
			) }

			{ own && (
				<>
					<TextControl
						__nextHasNoMarginBottom
						label={ __(
							'Or another file as the preview',
							'imagina-player'
						) }
						help={ __(
							'A trailer, say. It is used instead of the seconds.',
							'imagina-player'
						) }
						placeholder="https://…"
						value={ src }
						onChange={ ( value: string ) =>
							setAttributes( { sampleSrc: value, sampleId: 0 } )
						}
					/>
					<MediaUploadCheck>
						<MediaUpload
							allowedTypes={ [ video ? 'video' : 'audio' ] }
							value={ id || undefined }
							onSelect={ ( media: { id: number; url: string } ) =>
								setAttributes( {
									sampleId: media.id,
									sampleSrc: media.url,
								} )
							}
							render={ ( { open }: { open: () => void } ) => (
								<Button
									__next40pxDefaultSize
									variant="secondary"
									onClick={ open }
								>
									{ __(
										'Choose from the library',
										'imagina-player'
									) }
								</Button>
							) }
						/>
					</MediaUploadCheck>
				</>
			) }
		</div>
	);
}
