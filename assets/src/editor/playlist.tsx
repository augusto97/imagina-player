/**
 * The playlist block's editor half.
 *
 * Deliberately not a preview of the finished playlist. The list is the thing
 * being edited and the player below it is the same one the audio block already
 * shows, so what earns its place here is the order of the tracks and the
 * ability to change it — which is what the editor cannot do on the front end.
 */

import {
	BlockControls,
	InspectorControls,
	MediaPlaceholder,
	MediaUpload,
	MediaUploadCheck,
	useBlockProps,
} from '@wordpress/block-editor';
import {
	Button,
	PanelBody,
	SelectControl,
	TextControl,
	ToggleControl,
	ToolbarButton,
	ToolbarGroup,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { WaveformNotice } from './waveform-notice';
import { AccessPanel } from './access-panel';
import { LessonToggle } from './lesson';
import { AutomaticList, FillItself, SourcePanel } from './automatic';
import { clock, merge, seconds, toItem } from './playlist-items';
import { down, gear, list as listIcon, up } from './icons';
import { ChapterList, SubtitleList } from './track-lists';
import type { Item, Selected } from './playlist-items';
import type { Ask } from './automatic';

interface PlaylistAttributes extends Ask {
	items?: Item[];
	layout?: string;
	heading?: string;
	preset?: string;
	[ key: string ]: unknown;
}

interface EditProps {
	attributes: PlaylistAttributes;
	setAttributes: ( next: Partial< PlaylistAttributes > ) => void;
}

/* Typed as plain strings so the control accepts whatever was saved, rather
   than only the two shapes offered today. */
const LAYOUTS: Array< { value: string; label: string } > = [
	{ value: 'list', label: __( 'List', 'imagina-player' ) },
	{ value: 'grid', label: __( 'Grid of covers', 'imagina-player' ) },
	{
		value: 'side',
		label: __( 'Video with the list beside it', 'imagina-player' ),
	},
	{
		value: 'rail',
		label: __(
			'Video with a rail of thumbnails under it',
			'imagina-player'
		),
	},
	{
		value: 'slider',
		label: __( 'Video with a slider of cards under it', 'imagina-player' ),
	},
];

interface Preset {
	value: string;
	label: string;
}

function presets(): Preset[] {
	return (
		(
			window as unknown as {
				imaginaPlayerEditor?: { presets?: Preset[] };
			}
		 ).imaginaPlayerEditor?.presets ?? [
			{ value: 'default', label: __( 'Default', 'imagina-player' ) },
		]
	);
}

/** The files the player of this plugin draws with a picture. */
const FILM = /\.(mp4|m4v|webm|mov|ogv|mkv|m3u8)(?:[?#]|$)/i;
const ELSEWHERE = /(?:youtube\.com|youtu\.be|vimeo\.com)\//i;

/**
 * What is said in one entry, and its chapters.
 *
 * Folded, since most lists have neither: an entry's details are its artist
 * and its cover before they are its subtitles.
 * @param props
 * @param props.item
 * @param props.onChange
 */
function Texts( {
	item,
	onChange,
}: {
	item: Item;
	onChange: ( next: Partial< Item > ) => void;
} ) {
	const src = item.src ?? '';
	const shared = {
		attributes: {
			src,
			attachmentId: item.id ?? 0,
			tracks: item.tracks ?? [],
			chapters: item.chapters ?? [],
		},
		setAttributes: onChange,
	};

	return (
		<>
			{ ! ELSEWHERE.test( src ) && (
				<details className="imgp-playlist-editor__fold">
					<summary>
						{ __( 'Subtitles or transcript', 'imagina-player' ) }
						{ item.tracks?.length
							? ` (${ item.tracks.length })`
							: '' }
					</summary>
					<SubtitleList
						{ ...shared }
						medium={ FILM.test( src ) ? 'video' : 'audio' }
					/>
				</details>
			) }
			<details className="imgp-playlist-editor__fold">
				<summary>
					{ __( 'Chapters', 'imagina-player' ) }
					{ item.chapters?.length
						? ` (${ item.chapters.length })`
						: '' }
				</summary>
				<ChapterList { ...shared } />
			</details>
		</>
	);
}

export function PlaylistEdit( { attributes, setAttributes }: EditProps ) {
	const blockProps = useBlockProps( { className: 'imgp-playlist-editor' } );
	const items = attributes.items ?? [];
	const automatic = Boolean( attributes.source );

	// Only to re-key the list after measuring, so the covers and titles are
	// re-read rather than left showing what was there before.
	const [ refresh, setRefresh ] = useState( 0 );
	const [ address, setAddress ] = useState( '' );
	const [ open, setOpen ] = useState( -1 );
	// What is being typed into a length, so "3:" is not wiped on the way to
	// "3:14".
	const [ typed, setTyped ] = useState( '' );

	const replace = ( next: Item[] ): void => setAttributes( { items: next } );

	const patch = ( index: number, next: Partial< Item > ): void =>
		replace(
			items.map( ( item, i ) =>
				i === index ? { ...item, ...next } : item
			)
		);

	const move = ( index: number, by: number ): void => {
		const target = index + by;

		if ( target < 0 || target >= items.length ) {
			return;
		}

		const next = items.slice();

		[ next[ index ], next[ target ] ] = [ next[ target ], next[ index ] ];
		replace( next );
	};

	if ( 0 === items.length && ! automatic ) {
		return (
			<div { ...blockProps }>
				<InspectorControls>
					<SourcePanel
						attributes={ attributes }
						setAttributes={ setAttributes }
					/>
				</InspectorControls>
				<MediaPlaceholder
					icon={ listIcon }
					labels={ {
						title: __( 'Imagina Playlist', 'imagina-player' ),
						instructions: __(
							'Choose several files from your media library, or start from one address. They play in the order you pick them, and you can reorder them and add more afterwards.',
							'imagina-player'
						),
					} }
					accept="audio/*,video/*"
					allowedTypes={ [ 'audio', 'video' ] }
					multiple
					onSelect={ ( media: Selected[] | Selected ) =>
						replace(
							( Array.isArray( media ) ? media : [ media ] ).map(
								toItem
							)
						)
					}
					onSelectURL={ ( url: string ) =>
						replace( [
							{
								id: 0,
								src: url,
								title: '',
								artist: '',
								thumbnail: '',
								duration: 0,
							},
						] )
					}
				>
					<FillItself
						onChoose={ ( source ) => setAttributes( { source } ) }
					/>
				</MediaPlaceholder>
			</div>
		);
	}

	return (
		<div { ...blockProps }>
			{ ! automatic && (
				<BlockControls>
					<ToolbarGroup>
						<MediaUploadCheck>
							<MediaUpload
								multiple
								addToGallery
								gallery={ false }
								allowedTypes={ [ 'audio', 'video' ] }
								value={ items.map( ( item ) => item.id ?? 0 ) }
								onSelect={ ( media: Selected[] ) =>
									replace( merge( items, media ) )
								}
								render={ ( {
									open: pick,
								}: {
									open: () => void;
								} ) => (
									<ToolbarButton
										icon="edit"
										label={ __(
											'Edit tracks',
											'imagina-player'
										) }
										onClick={ pick }
									/>
								) }
							/>
						</MediaUploadCheck>
					</ToolbarGroup>
				</BlockControls>
			) }

			<InspectorControls>
				<SourcePanel
					attributes={ attributes }
					setAttributes={ setAttributes }
				/>

				<PanelBody title={ __( 'Playlist', 'imagina-player' ) }>
					<TextControl
						__nextHasNoMarginBottom
						label={ __( 'Heading', 'imagina-player' ) }
						value={ attributes.heading ?? '' }
						onChange={ ( value: string ) =>
							setAttributes( { heading: value } )
						}
					/>
					{ Boolean( attributes.heading ) && (
						<SelectControl
							__nextHasNoMarginBottom
							label={ __( 'Heading level', 'imagina-player' ) }
							help={ __(
								'One below the heading of the part of the page it is in, so those who move by headings find it in its place.',
								'imagina-player'
							) }
							value={ String( attributes.headingLevel ?? 3 ) }
							options={ [ 2, 3, 4, 5, 6 ].map( ( level ) => ( {
								value: String( level ),
								label: `H${ level }`,
							} ) ) }
							onChange={ ( value: string ) =>
								setAttributes( {
									headingLevel: Number( value ),
								} )
							}
						/>
					) }
					<SelectControl
						__nextHasNoMarginBottom
						label={ __( 'Layout', 'imagina-player' ) }
						value={ attributes.layout ?? 'list' }
						options={ LAYOUTS }
						onChange={ ( value: string ) =>
							setAttributes( { layout: value } )
						}
					/>
					{ /* The preset was an attribute the block honoured and
					     the editor never offered. */ }
					<SelectControl
						__nextHasNoMarginBottom
						label={ __( 'Preset', 'imagina-player' ) }
						value={ attributes.preset ?? 'default' }
						options={ presets() }
						onChange={ ( value: string ) =>
							setAttributes( { preset: value } )
						}
					/>
				</PanelBody>

				{ ! automatic && (
					<PanelBody
						title={ __( 'Add by address', 'imagina-player' ) }
						initialOpen={ false }
					>
						<TextControl
							__nextHasNoMarginBottom
							label={ __( 'Address', 'imagina-player' ) }
							help={ __(
								'A YouTube or Vimeo link, an MP4, an MP3 or an HLS stream on any site.',
								'imagina-player'
							) }
							placeholder="https://…"
							value={ address }
							onChange={ setAddress }
						/>
						<Button
							variant="secondary"
							disabled={
								! /^https?:\/\/\S+$/.test( address.trim() )
							}
							onClick={ () => {
								replace( [
									...items,
									{
										id: 0,
										src: address.trim(),
										title: '',
										artist: '',
										thumbnail: '',
										duration: 0,
									},
								] );
								setAddress( '' );
							} }
						>
							{ __( 'Add to the list', 'imagina-player' ) }
						</Button>
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __(
								'They are live radio stations',
								'imagina-player'
							) }
							help={ __(
								'Every one in the list. Each shows that it is live and what it is playing, and is dialled again when it drops.',
								'imagina-player'
							) }
							checked={ Boolean( attributes.stations ) }
							onChange={ ( value: boolean ) =>
								setAttributes( { stations: value } )
							}
						/>
					</PanelBody>
				) }

				{ ! attributes.stations && (
					<PanelBody
						title={ __( 'Course', 'imagina-player' ) }
						initialOpen={ false }
					>
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __(
								'This list is a course',
								'imagina-player'
							) }
							help={ __(
								'Each lesson is marked once it has been watched, the list says how many are done, and coming back carries on where the student stopped — on another device too, for a student who is signed in.',
								'imagina-player'
							) }
							checked={ Boolean( attributes.course ) }
							onChange={ ( value: boolean ) =>
								setAttributes( {
									course: value,
									// Named once, so the progress survives lessons
									// being added, removed or moved.
									...( value && ! attributes.courseKey
										? {
												courseKey: Math.random()
													.toString( 36 )
													.slice( 2, 12 ),
										  }
										: {} ),
								} )
							}
						/>
						{ Boolean( attributes.course ) && (
							<ToggleControl
								__nextHasNoMarginBottom
								label={ __(
									'One lesson at a time',
									'imagina-player'
								) }
								help={ __(
									'A lesson opens once the one before it has been watched. It guides; it does not protect — use “Who can play it” for that.',
									'imagina-player'
								) }
								checked={ Boolean(
									attributes.courseSequential
								) }
								onChange={ ( value: boolean ) =>
									setAttributes( { courseSequential: value } )
								}
							/>
						) }
						{ Boolean( attributes.course ) && (
							<LessonToggle
								checked={ Boolean( attributes.completeLesson ) }
								onChange={ ( value ) =>
									setAttributes( { completeLesson: value } )
								}
								list
							/>
						) }
					</PanelBody>
				) }

				<AccessPanel
					attributes={ attributes }
					setAttributes={ setAttributes }
					files={
						automatic
							? []
							: items.map( ( item ) => Number( item.id ?? 0 ) )
					}
					list
				/>

				{ ! automatic && ! attributes.stations && (
					<PanelBody title={ __( 'Waveforms', 'imagina-player' ) }>
						{ /*
					     In the sidebar, like every other editing tool. On the
					     block it read as something the visitors would see.
					*/ }
						<WaveformNotice
							attachmentIds={ items.map(
								( item ) => item.id ?? 0
							) }
							urls={ items
								.filter( ( item ) => ! item.id )
								.map( ( item ) => item.src ?? '' ) }
							onMeasured={ () => setRefresh( ( n ) => n + 1 ) }
						/>
					</PanelBody>
				) }
			</InspectorControls>

			{ automatic && (
				<AutomaticList
					attributes={ attributes }
					setAttributes={ setAttributes }
				/>
			) }

			{ ! automatic && (
				<ol className="imgp-playlist-editor__items" key={ refresh }>
					{ items.map( ( item, index ) => (
						// The position and the file together: the same file can be
						// in the list twice, and two rows with one key made React
						// mix their fields up.
						<li key={ `${ index }-${ item.id || item.src }` }>
							{ item.thumbnail ? (
								// eslint-disable-next-line jsx-a11y/alt-text -- decorative cover art beside its own title.
								<img
									className="imgp-playlist-editor__art"
									src={ item.thumbnail }
									alt=""
								/>
							) : (
								// Holds the column, so a row without a cover lines up.
								<span className="imgp-playlist-editor__art imgp-playlist-editor__art--blank" />
							) }

							<TextControl
								__nextHasNoMarginBottom
								label={ sprintf(
									/* translators: %d: track number. */
									__( 'Track %d', 'imagina-player' ),
									index + 1
								) }
								value={ item.title ?? '' }
								onChange={ ( value: string ) => {
									const next = items.slice();

									next[ index ] = { ...item, title: value };
									replace( next );
								} }
							/>

							<div className="imgp-playlist-editor__actions">
								<Button
									size="small"
									icon={ gear }
									label={ __( 'Details', 'imagina-player' ) }
									isPressed={ open === index }
									onClick={ () => {
										setOpen( open === index ? -1 : index );
										setTyped( '' );
									} }
								/>
								<Button
									size="small"
									icon={ up }
									label={ __( 'Move up', 'imagina-player' ) }
									disabled={ 0 === index }
									onClick={ () => move( index, -1 ) }
								/>
								<Button
									size="small"
									icon={ down }
									label={ __(
										'Move down',
										'imagina-player'
									) }
									disabled={ index === items.length - 1 }
									onClick={ () => move( index, 1 ) }
								/>
								<Button
									size="small"
									isDestructive
									variant="tertiary"
									onClick={ () =>
										replace(
											items.filter(
												( _x, i ) => i !== index
											)
										)
									}
								>
									{ __( 'Remove', 'imagina-player' ) }
								</Button>
							</div>

							{ open === index && (
								<div className="imgp-playlist-editor__details">
									<TextControl
										__nextHasNoMarginBottom
										label={ __(
											'Artist',
											'imagina-player'
										) }
										value={ item.artist ?? '' }
										onChange={ ( value: string ) =>
											patch( index, { artist: value } )
										}
									/>
									<div className="imgp-editor__media-picker">
										<MediaUploadCheck>
											<MediaUpload
												allowedTypes={ [ 'image' ] }
												onSelect={ ( media: {
													url?: string;
													sizes?: Record<
														string,
														{ url?: string }
													>;
												} ) =>
													patch( index, {
														thumbnail:
															media.sizes?.medium
																?.url ??
															media.url ??
															'',
													} )
												}
												render={ ( {
													open: choose,
												}: {
													open: () => void;
												} ) => (
													<Button
														variant="secondary"
														size="small"
														onClick={ choose }
													>
														{ item.thumbnail
															? __(
																	'Replace cover',
																	'imagina-player'
															  )
															: __(
																	'Choose a cover',
																	'imagina-player'
															  ) }
													</Button>
												) }
											/>
										</MediaUploadCheck>
										{ item.thumbnail && (
											<Button
												variant="tertiary"
												size="small"
												isDestructive
												onClick={ () =>
													patch( index, {
														thumbnail: '',
													} )
												}
											>
												{ __(
													'Remove cover',
													'imagina-player'
												) }
											</Button>
										) }
									</div>
									{ ! item.id && (
										<>
											<TextControl
												__nextHasNoMarginBottom
												label={ __(
													'Address',
													'imagina-player'
												) }
												value={ item.src ?? '' }
												onChange={ ( value: string ) =>
													patch( index, {
														src: value,
													} )
												}
											/>
											<TextControl
												__nextHasNoMarginBottom
												label={ __(
													'Length',
													'imagina-player'
												) }
												help={ __(
													'As in 3:14. Files from the media library know their own.',
													'imagina-player'
												) }
												placeholder="3:14"
												value={
													typed ||
													clock( item.duration ?? 0 )
												}
												onChange={ (
													value: string
												) => {
													setTyped( value );
													patch( index, {
														duration:
															seconds( value ),
													} );
												} }
											/>
										</>
									) }
									<Texts
										item={ item }
										onChange={ ( next ) =>
											patch( index, next )
										}
									/>
								</div>
							) }
						</li>
					) ) }
				</ol>
			) }
		</div>
	);
}
