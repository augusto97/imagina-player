/**
 * Another plugin's block or shortcode, in a page that Imagina Player answers
 * for: what it is, and a button to put one of this plugin's in its place.
 *
 * The editor says of such a block that the site does not support it, which is
 * not what visitors see. The block itself is left to the editor, which keeps
 * it exactly as it was saved.
 */

import apiFetch from '@wordpress/api-fetch';
import { store as blockEditorStore } from '@wordpress/block-editor';
import { parse } from '@wordpress/blocks';
import { Button } from '@wordpress/components';
import { createHigherOrderComponent } from '@wordpress/compose';
import { useDispatch } from '@wordpress/data';
import { useState } from '@wordpress/element';
import { addFilter } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';

import type { ComponentType } from 'react';

interface Props {
	name: string;
	clientId: string;
	attributes: Record< string, unknown >;
}

const answered = (
	window as unknown as {
		imaginaPlayerEditor?: {
			takeover?: { blocks: string[]; shortcodes: string[] } | null;
		};
	}
 ).imaginaPlayerEditor?.takeover;

/**
 * What of theirs this block is, as it was saved, or nothing.
 *
 * @param props            Any block's.
 * @param props.name
 * @param props.attributes
 */
function theirs( { name, attributes }: Props ): string {
	if ( ! answered ) {
		return '';
	}

	if ( 'core/missing' === name ) {
		return answered.blocks.includes( String( attributes.originalName ) )
			? String( attributes.originalContent ?? '' )
			: '';
	}

	if ( 'core/shortcode' === name ) {
		const text = String( attributes.text ?? '' ).trim();
		const tag = /^\[([\w-]+)[^\]]*\]$/.exec( text )?.[ 1 ] ?? '';

		return answered.shortcodes.includes( tag ) ? text : '';
	}

	return '';
}

function Offer( { clientId, content }: { clientId: string; content: string } ) {
	const [ busy, setBusy ] = useState( false );
	const [ failed, setFailed ] = useState( false );
	const { replaceBlocks } = useDispatch( blockEditorStore );

	const convert = (): void => {
		setBusy( true );
		setFailed( false );

		(
			apiFetch( {
				path: '/imagina-player/v1/takeover/convert',
				method: 'POST',
				data: { content },
			} ) as Promise< { block: string } >
		 )
			.then( ( { block } ) => {
				if ( ! block ) {
					throw new Error( 'nothing' );
				}

				replaceBlocks( clientId, parse( block ) );
			} )
			.catch( () => {
				setBusy( false );
				setFailed( true );
			} );
	};

	return (
		<div className="imgp-takeover">
			<p role={ failed ? 'alert' : undefined }>
				{ failed
					? __(
							'It could not be converted: the player it names is not among the saved ones, or its file is on SoundCloud or Google Drive.',
							'imagina-player'
					  )
					: __(
							'A player of another plugin. Your visitors see it played by Imagina Player.',
							'imagina-player'
					  ) }
			</p>
			<Button
				variant="primary"
				size="compact"
				isBusy={ busy }
				disabled={ busy }
				onClick={ convert }
			>
				{ __( 'Turn it into an Imagina block', 'imagina-player' ) }
			</Button>
		</div>
	);
}

if ( answered ) {
	addFilter(
		'editor.BlockEdit',
		'imagina-player/takeover',
		createHigherOrderComponent(
			( BlockEdit: ComponentType< Props > ) =>
				function WithOffer( props: Props ) {
					const content = theirs( props );

					return (
						<>
							{ content && (
								<Offer
									clientId={ props.clientId }
									content={ content }
								/>
							) }
							<BlockEdit { ...props } />
						</>
					);
				},
			'WithOffer'
		)
	);
}
