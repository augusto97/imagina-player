/**
 * Live preview of a preset.
 *
 * The markup comes from the real renderer over REST, and runs inside an iframe
 * with the real front-end stylesheet and script. Two reasons: the preview is
 * then the actual player rather than a lookalike that drifts, and the admin
 * stylesheet cannot leak into it and flatter the result.
 */

import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import { inlineAssets } from '../shared/frame-assets';
import {
	FRAME_HEIGHT_SCRIPT,
	listenForFrameHeight,
} from '../shared/frame-height';
import { boot, previewOther, renderPreview } from './api';
import type { Preset } from './types';

export function PreviewFrame( {
	preset,
	medium = 'audio',
	video,
	other,
}: {
	preset?: Preset;
	/*
	 * Which player to draw. A preset carries the accent, the corner radius, the
	 * button colour and a skin, and every one of those shows on a video — but
	 * this only ever rendered audio, so the half of the plugin most people
	 * install it for could not be seen without publishing a post first.
	 */
	medium?: 'audio' | 'video';
	/** Unsaved video settings, so the Video section can preview a change. */
	video?: Record< string, unknown >;
	/** One of another plugin's players instead of a preset. */
	other?: { source: string; id: number };
} ) {
	const [ doc, setDoc ] = useState( '' );
	const [ failed, setFailed ] = useState( false );
	const frame = useRef< HTMLIFrameElement | null >( null );
	const [ height, setHeight ] = useState( 180 );

	useEffect( () => {
		let cancelled = false;

		// Debounced: dragging a colour picker would otherwise fire a request per
		// pixel of travel.
		const timer = window.setTimeout( () => {
			( other
				? previewOther( other.source, other.id )
				: renderPreview( preset as Preset, medium, video )
			)
				.then( async ( result ) => {
					const {
						frontendCss,
						frontendJs,
						frameCss,
						restUrl,
						assetUrl,
						frontendChunks,
					} = boot();

					// As text, not as links: from inside the sandboxed frame the
					// files are cross-origin requests, which some hosts refuse.
					const inlined = await inlineAssets(
						[ frameCss, frontendCss ],
						frontendJs,
						frontendChunks ?? []
					);

					if ( cancelled ) {
						return;
					}
					const html = result.html.replace(
						'data-imagina-player=',
						`data-peaks="${ result.peaks }" data-imagina-player=`
					);

					setFailed( false );
					setDoc(
						`<!doctype html><html><head><meta charset="utf-8">
						${ inlined.head }
						<style>body { padding: ${ ! other && 'video' === medium ? 0 : 24 }px; }</style>
						</head><body>${ html }
						<script>window.imaginaPlayer = { restUrl: "${ restUrl }", assetUrl: "${
							assetUrl ?? ''
						}", lazyInit: false, maxComputeBytes: 0, i18n: {} };</script>
						${ inlined.tail }
						<script>${ FRAME_HEIGHT_SCRIPT }</script>
						</body></html>`
					);
				} )
				.catch( () => {
					if ( ! cancelled ) {
						setFailed( true );
					}
				} );
		}, 250 );

		return () => {
			cancelled = true;
			window.clearTimeout( timer );
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ preset, medium, JSON.stringify( [ video, other ] ) ] );

	// Match the frame to its content so tall skins — and a 16:9 picture — are
	// not cropped. The frame is sandboxed, so its document cannot be read from
	// here; it reports its own height.
	useEffect(
		() =>
			listenForFrameHeight(
				() => frame.current,
				( reported ) => setHeight( Math.max( 140, reported ) )
			),
		[]
	);

	if ( failed ) {
		return (
			<div className="imgpa-preview imgpa-preview--failed">
				{ __( 'The preview could not be loaded.', 'imagina-player' ) }
			</div>
		);
	}

	return (
		<div className="imgpa-preview">
			<span className="imgpa-preview__label">
				{ __( 'Live preview', 'imagina-player' ) }
			</span>
			<iframe
				ref={ frame }
				title={ __( 'Player preview', 'imagina-player' ) }
				className="imgpa-preview__frame"
				style={ { height: `${ height }px` } }
				srcDoc={ doc }
				// Scripts, and nothing else: an opaque origin, so the preview
				// cannot reach admin cookies or the parent document if the
				// renderer ever lets something through unescaped.
				sandbox="allow-scripts"
			/>
		</div>
	);
}
