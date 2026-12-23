/**
 * The files of subtitles and the chapters of one recording, as rows to edit.
 *
 * Shared by a video, an audio and each entry of a playlist. An audio had
 * neither, and a playlist lost whatever its first entry came with as soon as
 * the second one started.
 */

import { MediaUpload, MediaUploadCheck } from '@wordpress/block-editor';
import { Button, TextControl, ToggleControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

import { ChapterTools, SubtitleTools } from './subtitle-tools';

type Row = Record< string, unknown >;

interface ListProps {
	attributes: Record< string, unknown >;
	setAttributes: ( next: Record< string, unknown > ) => void;
}

interface SubtitleListProps extends ListProps {
	/** Nothing is shown over a sound: what it has is a transcript. */
	medium?: 'audio' | 'video';
}

/**
 * The rows of a list, and how one of them changes.
 * @param props What the list is part of.
 * @param name  Which list.
 */
function useRows( props: ListProps, name: 'tracks' | 'chapters' ) {
	const rows = ( props.attributes[ name ] ?? [] ) as Row[];
	const replace = ( next: Row[] ): void =>
		props.setAttributes( { [ name ]: next } );

	return {
		rows,
		replace,
		patch: ( index: number, next: Row ): void =>
			replace(
				rows.map( ( row, i ) =>
					i === index ? { ...row, ...next } : row
				)
			),
		remove: ( index: number ): void =>
			replace( rows.filter( ( _row, i ) => i !== index ) ),
	};
}

export function SubtitleList( props: SubtitleListProps ) {
	const { rows: tracks, replace, patch, remove } = useRows( props, 'tracks' );
	const isAudio = 'audio' === props.medium;

	return (
		<>
			{ tracks.map( ( track, index ) => (
				<div className="imgp-editor__row" key={ index }>
					<TextControl
						__nextHasNoMarginBottom
						label={ __( 'Language name', 'imagina-player' ) }
						value={ String( track.label ?? '' ) }
						placeholder={ __( 'Español', 'imagina-player' ) }
						onChange={ ( value: string ) =>
							patch( index, { label: value } )
						}
					/>
					<TextControl
						__nextHasNoMarginBottom
						label={ __( 'Language code', 'imagina-player' ) }
						value={ String( track.srclang ?? '' ) }
						placeholder="es"
						help={ __(
							'Two letters, as in es, en, pt-br.',
							'imagina-player'
						) }
						onChange={ ( value: string ) =>
							patch( index, { srclang: value } )
						}
					/>
					{ ! isAudio && (
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __( 'Show by default', 'imagina-player' ) }
							checked={ Boolean( track.default ) }
							onChange={ ( value: boolean ) =>
								replace(
									tracks.map( ( item, i ) => ( {
										...item,
										// Only one can be the default; a
										// browser has no answer for two.
										default: value && i === index,
									} ) )
								)
							}
						/>
					) }
					<div className="imgp-editor__media-picker">
						{ Boolean( track.src ) && (
							<code className="imgp-editor__media-path">
								{ String( track.src ).split( '/' ).pop() }
							</code>
						) }
						<MediaUploadCheck>
							<MediaUpload
								allowedTypes={ [ 'text' ] }
								onSelect={ ( media: { url?: string } ) =>
									patch( index, {
										src: media.url ?? '',
									} )
								}
								render={ ( { open }: { open: () => void } ) => (
									<Button
										variant="secondary"
										onClick={ open }
									>
										{ track.src
											? __(
													'Replace file',
													'imagina-player'
											  )
											: __(
													'Choose file',
													'imagina-player'
											  ) }
									</Button>
								) }
							/>
						</MediaUploadCheck>
						<Button
							variant="tertiary"
							isDestructive
							onClick={ () => remove( index ) }
						>
							{ __( 'Remove', 'imagina-player' ) }
						</Button>
					</div>
				</div>
			) ) }

			<Button
				variant="secondary"
				onClick={ () =>
					replace( [
						...tracks,
						{
							src: '',
							srclang: '',
							label: '',
							kind: 'subtitles',
							default: false,
						},
					] )
				}
			>
				{ isAudio
					? __( 'Add a file', 'imagina-player' )
					: __( 'Add subtitles', 'imagina-player' ) }
			</Button>

			<SubtitleTools
				attributes={ props.attributes }
				setAttributes={ props.setAttributes }
			/>
		</>
	);
}

export function ChapterList( props: ListProps ) {
	const {
		rows: chapters,
		replace,
		patch,
		remove,
	} = useRows( props, 'chapters' );

	return (
		<>
			{ chapters.map( ( chapter, index ) => (
				<div className="imgp-editor__row" key={ index }>
					<TextControl
						__nextHasNoMarginBottom
						label={ __( 'Starts at', 'imagina-player' ) }
						value={ String( chapter.start ?? '' ) }
						placeholder="1:30"
						onChange={ ( value: string ) =>
							patch( index, { start: value } )
						}
					/>
					<TextControl
						__nextHasNoMarginBottom
						label={ __( 'Title', 'imagina-player' ) }
						value={ String( chapter.title ?? '' ) }
						onChange={ ( value: string ) =>
							patch( index, { title: value } )
						}
					/>
					<Button
						variant="tertiary"
						isDestructive
						onClick={ () => remove( index ) }
					>
						{ __( 'Remove', 'imagina-player' ) }
					</Button>
				</div>
			) ) }

			<Button
				variant="secondary"
				onClick={ () =>
					replace( [ ...chapters, { start: '', title: '' } ] )
				}
			>
				{ __( 'Add chapter', 'imagina-player' ) }
			</Button>

			<ChapterTools
				attributes={ props.attributes }
				setAttributes={ props.setAttributes }
			/>
		</>
	);
}
