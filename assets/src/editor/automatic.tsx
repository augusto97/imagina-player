/**
 * A list that fills itself: where to look, and what is there now.
 *
 * What it finds is the site's to say, so it is asked rather than guessed at,
 * and shown as it will be: a feed that cannot be read or a category without a
 * single player in it is told here, not by an empty page.
 */

import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	FormTokenField,
	Notice,
	PanelBody,
	RangeControl,
	SelectControl,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { clock } from './playlist-items';

export interface Term {
	id: number;
	name: string;
}

// A type and not an interface: the block's attributes are open-ended, and
// only this kind can be handed to them.
export type Ask = {
	source?: string;
	postType?: string;
	terms?: Term[];
	number?: number;
	order?: string;
	field?: string;
	feed?: string;
};

/** As plain strings, so the controls accept whatever was saved. */
type Choice = Array< { value: string; label: string } >;

interface PanelProps {
	attributes: Ask;
	setAttributes: ( next: Ask ) => void;
}

interface Found {
	items: Array< {
		title: string;
		artist: string;
		thumbnail: string;
		duration: number;
	} >;
	others: number;
	trouble: string;
}

/** Long enough to have stopped typing. */
const PAUSE = 700;

function postTypes(): Array< { value: string; label: string } > {
	return (
		window.imaginaPlayerEditor?.postTypes ?? [
			{ value: 'post', label: __( 'Posts', 'imagina-player' ) },
		]
	);
}

/**
 * The categories and tags to choose among, found by typing.
 * @param props
 * @param props.postType
 * @param props.value
 * @param props.onChange
 */
function Terms( {
	postType,
	value,
	onChange,
}: {
	postType: string;
	value: Term[];
	onChange: ( next: Term[] ) => void;
} ) {
	const [ search, setSearch ] = useState( '' );
	const [ found, setFound ] = useState< Term[] >( [] );
	// Every one seen, so that a name chosen keeps its number.
	const known = useRef( new Map< string, number >() );

	value.forEach( ( term ) => known.current.set( term.name, term.id ) );

	useEffect( () => {
		let gone = false;

		const wait = window.setTimeout(
			() => {
				const query = new URLSearchParams( { postType, search } );

				apiFetch< Term[] >( {
					path: `/imagina-player/v1/list/terms?${ query }`,
				} )
					.then( ( terms ) => {
						if ( ! gone ) {
							terms.forEach( ( term ) =>
								known.current.set( term.name, term.id )
							);
							setFound( terms );
						}
					} )
					.catch( () => setFound( [] ) );
			},
			search ? 300 : 0
		);

		return () => {
			gone = true;
			window.clearTimeout( wait );
		};
	}, [ postType, search ] );

	return (
		<FormTokenField
			__nextHasNoMarginBottom
			__experimentalExpandOnFocus
			label={ __( 'Only from these categories', 'imagina-player' ) }
			value={ value.map( ( term ) => term.name ) }
			suggestions={ found.map( ( term ) => term.name ) }
			onInputChange={ setSearch }
			onChange={ ( tokens ) =>
				onChange(
					tokens
						.map( ( token ) =>
							'string' === typeof token ? token : token.value
						)
						.filter( ( name ) => known.current.has( name ) )
						.map( ( name ) => ( {
							id: known.current.get( name ) as number,
							name,
						} ) )
				)
			}
		/>
	);
}

const SOURCES: Choice = [
	{ value: '', label: __( 'Chosen one by one', 'imagina-player' ) },
	{ value: 'posts', label: __( 'The posts of this site', 'imagina-player' ) },
	{
		value: 'feed',
		label: __( 'A podcast or a YouTube channel', 'imagina-player' ),
	},
];

const orders = ( feed: boolean ): Choice => [
	{ value: 'new', label: __( 'Newest first', 'imagina-player' ) },
	{ value: 'old', label: __( 'Oldest first', 'imagina-player' ) },
	{ value: 'title', label: __( 'By title', 'imagina-player' ) },
	{
		value: 'menu',
		label: feed
			? __( 'As in the feed', 'imagina-player' )
			: __( 'By their “Order” field', 'imagina-player' ),
	},
];

export function SourcePanel( { attributes, setAttributes }: PanelProps ) {
	const source = attributes.source ?? '';
	const feed = 'feed' === source;

	return (
		<PanelBody
			title={ __( 'Where its tracks come from', 'imagina-player' ) }
		>
			<SelectControl
				__nextHasNoMarginBottom
				label={ __( 'Tracks', 'imagina-player' ) }
				value={ source }
				options={ SOURCES }
				onChange={ ( value: string ) =>
					setAttributes( { source: value } )
				}
			/>

			{ feed && (
				<TextControl
					__nextHasNoMarginBottom
					type="url"
					label={ __( 'Its address', 'imagina-player' ) }
					help={ __(
						'The podcast’s RSS feed, or the page of the YouTube channel or playlist. YouTube gives the latest fifteen videos.',
						'imagina-player'
					) }
					placeholder="https://…"
					value={ attributes.feed ?? '' }
					onChange={ ( value: string ) =>
						setAttributes( { feed: value.trim() } )
					}
				/>
			) }

			{ 'posts' === source && (
				<>
					{ postTypes().length > 1 && (
						<SelectControl
							__nextHasNoMarginBottom
							label={ __( 'Kind of post', 'imagina-player' ) }
							value={ attributes.postType ?? 'post' }
							options={ postTypes() }
							onChange={ ( value: string ) =>
								// The categories of one are not the other's.
								setAttributes( { postType: value, terms: [] } )
							}
						/>
					) }
					<Terms
						postType={ attributes.postType ?? 'post' }
						value={ attributes.terms ?? [] }
						onChange={ ( terms ) => setAttributes( { terms } ) }
					/>
				</>
			) }

			{ '' !== source && (
				<>
					<SelectControl
						__nextHasNoMarginBottom
						label={ __( 'Order', 'imagina-player' ) }
						value={ attributes.order ?? 'new' }
						options={ orders( feed ) }
						onChange={ ( value: string ) =>
							setAttributes( { order: value } )
						}
					/>
					<RangeControl
						__nextHasNoMarginBottom
						label={ __( 'How many at most', 'imagina-player' ) }
						value={ attributes.number ?? 10 }
						min={ 1 }
						max={ 50 }
						onChange={ ( value?: number ) =>
							setAttributes( { number: value ?? 10 } )
						}
					/>
				</>
			) }

			{ 'posts' === source && (
				<TextControl
					__nextHasNoMarginBottom
					label={ __(
						'Custom field with the file',
						'imagina-player'
					) }
					help={ __(
						'Only if the posts keep their file in a field, as with ACF or JetEngine: its name. Left empty, the first player in each post is used.',
						'imagina-player'
					) }
					value={ attributes.field ?? '' }
					onChange={ ( value: string ) =>
						setAttributes( { field: value.trim() } )
					}
				/>
			) }
		</PanelBody>
	);
}

/**
 * Offered beside the media library when there is nothing in the list yet.
 * @param props
 * @param props.onChoose
 */
export function FillItself( {
	onChoose,
}: {
	onChoose: ( source: string ) => void;
} ) {
	return (
		<div className="imgp-playlist-editor__fill">
			<p>{ __( 'Or let it fill itself:', 'imagina-player' ) }</p>
			<Button variant="secondary" onClick={ () => onChoose( 'posts' ) }>
				{ __( 'With the posts of this site', 'imagina-player' ) }
			</Button>
			<Button variant="secondary" onClick={ () => onChoose( 'feed' ) }>
				{ __(
					'With a podcast or a YouTube channel',
					'imagina-player'
				) }
			</Button>
		</div>
	);
}

/**
 * What it has in it now. Nothing to edit: each is changed where it is.
 * @param props
 * @param props.attributes
 * @param props.setAttributes
 */
export function AutomaticList( { attributes, setAttributes }: PanelProps ) {
	const [ found, setFound ] = useState< Found | null >( null );
	const [ busy, setBusy ] = useState( true );
	const [ failed, setFailed ] = useState( '' );

	const feed = attributes.feed ?? '';
	const waiting =
		'feed' === attributes.source && ! /^https?:\/\/\S+\.\S+/.test( feed );
	const ask = JSON.stringify( {
		source: attributes.source,
		postType: attributes.postType,
		terms: attributes.terms,
		number: attributes.number,
		order: attributes.order,
		field: attributes.field,
		feed,
	} );

	useEffect( () => {
		if ( waiting ) {
			setBusy( false );
			setFound( null );
			return;
		}

		let gone = false;

		setBusy( true );
		setFailed( '' );

		const wait = window.setTimeout( () => {
			apiFetch< Found >( {
				path: '/imagina-player/v1/list',
				method: 'POST',
				data: JSON.parse( ask ),
			} )
				.then( ( answer ) => ! gone && setFound( answer ) )
				.catch(
					( error: { message?: string } ) =>
						! gone &&
						setFailed(
							error.message ||
								__(
									'The site did not answer. Try again in a moment.',
									'imagina-player'
								)
						)
				)
				.finally( () => ! gone && setBusy( false ) );
		}, PAUSE );

		return () => {
			gone = true;
			window.clearTimeout( wait );
		};
	}, [ ask, waiting ] );

	const items = found?.items ?? [];

	return (
		<div className="imgp-playlist-editor__auto">
			<p className="imgp-playlist-editor__auto-note">
				<strong>
					{ __( 'This list fills itself.', 'imagina-player' ) }
				</strong>{ ' ' }
				{ __(
					'What is published from now on appears in it on its own.',
					'imagina-player'
				) }
				{ busy && <Spinner /> }
			</p>

			{ 'feed' === attributes.source && ( waiting || found?.trouble ) && (
				<TextControl
					__nextHasNoMarginBottom
					type="url"
					label={ __(
						'Address of the podcast’s feed, or of the YouTube channel or playlist',
						'imagina-player'
					) }
					placeholder="https://…"
					value={ feed }
					onChange={ ( value: string ) =>
						setAttributes( { feed: value.trim() } )
					}
				/>
			) }

			{ ! busy && ( failed || found?.trouble ) && ! waiting && (
				<Notice status="warning" isDismissible={ false }>
					{ failed || found?.trouble }
				</Notice>
			) }

			{ ! busy && found && ! found.trouble && 0 === items.length && (
				<Notice status="info" isDismissible={ false }>
					{ __(
						'None of those posts has a player that everybody can see yet. Posts with a password, private ones and the ones a membership plugin closes are left out.',
						'imagina-player'
					) }
				</Notice>
			) }

			{ items.length > 0 && (
				<ol
					className={ `imgp-playlist-editor__items is-automatic${
						busy ? ' is-busy' : ''
					}` }
				>
					{ items.map( ( item, index ) => (
						<li key={ index }>
							{ item.thumbnail ? (
								<img
									className="imgp-playlist-editor__art"
									src={ item.thumbnail }
									alt=""
								/>
							) : (
								<span className="imgp-playlist-editor__art imgp-playlist-editor__art--blank" />
							) }
							<span className="imgp-playlist-editor__name">
								{ item.title }
								{ item.artist && (
									<small>{ item.artist }</small>
								) }
							</span>
							<span className="imgp-playlist-editor__time">
								{ clock( item.duration ) }
							</span>
						</li>
					) ) }
				</ol>
			) }

			{ ! busy && Boolean( found?.others ) && (
				<p className="imgp-playlist-editor__auto-note">
					{ sprintf(
						/* translators: %d: how many tracks were left out. */
						_n(
							'%d more was left out: one list plays one kind of thing, and that one is of another (sound, video, YouTube or Vimeo).',
							'%d more were left out: one list plays one kind of thing, and those are of another (sound, video, YouTube or Vimeo).',
							found?.others ?? 0,
							'imagina-player'
						),
						found?.others ?? 0
					) }
				</p>
			) }
		</div>
	);
}
