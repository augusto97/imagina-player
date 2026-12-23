/**
 * Form primitives.
 *
 * Written here rather than pulled from @wordpress/components on purpose: the
 * point of this screen is that it does not look like a WordPress options page,
 * and the WordPress components carry that look with them.
 */

import { createContext, useContext, useId, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import type { ComponentProps, ReactNode } from 'react';

interface FieldProps {
	label: string;
	help?: string;
	children: ReactNode;
	wide?: boolean;
}

interface Named {
	/** The field's words, for a control that needs to add some of its own. */
	label: string;
	props: { 'aria-labelledby'?: string; 'aria-describedby'?: string };
}

const FieldContext = createContext< Named >( { label: '', props: {} } );

/**
 * What ties a control to the words of the field it sits in.
 *
 * They were only side by side: a screen reader landed on "edit text, blank"
 * in eight of the ten sections, and a colour was "#1f2937".
 */
export function useField(): Named {
	return useContext( FieldContext );
}

export function Field( { label, help, children, wide }: FieldProps ) {
	const id = useId();

	return (
		<div className={ `imgpa-field${ wide ? ' imgpa-field--wide' : '' }` }>
			<div className="imgpa-field__label">
				<span id={ id }>{ label }</span>
				{ help && <small id={ `${ id }help` }>{ help }</small> }
			</div>
			<FieldContext.Provider
				value={ {
					label,
					props: {
						'aria-labelledby': id,
						'aria-describedby': help ? `${ id }help` : undefined,
					},
				} }
			>
				<div className="imgpa-field__control">{ children }</div>
			</FieldContext.Provider>
		</div>
	);
}

/**
 * A box for more than a line of text, named by its field like the rest.
 * @param props What a textarea takes.
 */
export function TextArea( props: ComponentProps< 'textarea' > ) {
	return <textarea { ...useField().props } { ...props } />;
}

interface ToggleProps {
	checked: boolean;
	onChange: ( value: boolean ) => void;
	label: string;
	help?: string;
}

export function Toggle( { checked, onChange, label, help }: ToggleProps ) {
	// Nesting the input inside the label associates the two for a browser, but
	// not for every assistive technology, and not for a test that looks for the
	// pairing. An explicit id says it outright.
	const id = useId();

	return (
		<label className="imgpa-toggle" htmlFor={ id }>
			<input
				id={ id }
				type="checkbox"
				checked={ checked }
				onChange={ ( event ) => onChange( event.target.checked ) }
			/>
			<span className="imgpa-toggle__track" aria-hidden="true">
				<span className="imgpa-toggle__thumb" />
			</span>
			<span className="imgpa-toggle__text">
				{ label }
				{ help && <small>{ help }</small> }
			</span>
		</label>
	);
}

interface SelectProps {
	value: string;
	options: Array< { value: string; label: string } >;
	onChange: ( value: string ) => void;
	id?: string;
	/** What it is for, when it stands outside a field. */
	name?: string;
}

export function Select( { value, options, onChange, id, name }: SelectProps ) {
	const field = useField();

	return (
		<select
			{ ...field.props }
			aria-label={ name }
			id={ id }
			className="imgpa-select"
			value={ value }
			onChange={ ( event ) => onChange( event.target.value ) }
		>
			{ options.map( ( option ) => (
				<option key={ option.value } value={ option.value }>
					{ option.label }
				</option>
			) ) }
		</select>
	);
}

interface NumberProps {
	value: number;
	onChange: ( value: number ) => void;
	min?: number;
	max?: number;
	step?: number;
	suffix?: string;
}

export function NumberInput( {
	value,
	onChange,
	min,
	max,
	step = 1,
	suffix,
}: NumberProps ) {
	/*
	 * What is being typed, while it is being typed. The field used to hand
	 * every keystroke straight to the number, so clearing it to type a new one
	 * stored zero — and "Bars per waveform" came back from the server as the
	 * smallest it allows.
	 */
	const [ typed, setTyped ] = useState< string | null >( null );
	const field = useField();
	const shown = typed ?? String( value );
	const number = Number( shown );
	const outside =
		'' !== shown.trim() &&
		( Number.isNaN( number ) ||
			( undefined !== min && number < min ) ||
			( undefined !== max && number > max ) );

	const clamp = ( n: number ): number =>
		Math.min( max ?? n, Math.max( min ?? n, n ) );

	return (
		<span className="imgpa-number">
			<input
				{ ...field.props }
				type="number"
				value={ shown }
				min={ min }
				max={ max }
				step={ step }
				aria-invalid={ outside || undefined }
				onChange={ ( event ) => {
					const raw = event.target.value;

					setTyped( raw );

					if (
						'' !== raw.trim() &&
						! Number.isNaN( Number( raw ) )
					) {
						onChange( Number( raw ) );
					}
				} }
				// Left empty or out of range, it goes back to a number the
				// site will keep, where the person can see it.
				onBlur={ () => {
					if ( '' === shown.trim() || Number.isNaN( number ) ) {
						onChange( value );
					} else if ( outside ) {
						onChange( clamp( number ) );
					}

					setTyped( null );
				} }
			/>
			{ suffix && <em>{ suffix }</em> }
			{ outside && undefined !== min && undefined !== max && (
				<span className="imgpa-number__hint">
					{ sprintf(
						/* translators: 1: the smallest value, 2: the largest. */
						__( 'Between %1$s and %2$s.', 'imagina-player' ),
						String( min ),
						String( max )
					) }
				</span>
			) }
		</span>
	);
}

interface ColorProps {
	value: string;
	onChange: ( value: string ) => void;
}

const HEX = /^#[0-9a-fA-F]{6}$/;

export function ColorInput( { value, onChange }: ColorProps ) {
	const field = useField();

	return (
		<span className="imgpa-color">
			<input
				type="color"
				// A custom property or a short hex is valid but not something the
				// native swatch can show; it falls back rather than blanking the
				// text field the user actually edits.
				value={ HEX.test( value ) ? value : '#000000' }
				onChange={ ( event ) => onChange( event.target.value ) }
				aria-label={ sprintf(
					/* translators: %s: what the colour is for, as in "Accent". */
					__( '%s: colour picker', 'imagina-player' ),
					field.label
				) }
			/>
			<input
				{ ...field.props }
				type="text"
				className="imgpa-color__text"
				value={ value }
				spellCheck={ false }
				onChange={ ( event ) => onChange( event.target.value ) }
			/>
		</span>
	);
}

/**
 * A colour that is also allowed to be "no colour at all".
 *
 * A plain text field could express both, but it left the common case — pick a
 * colour — without a picker, and left "transparent" looking like an empty box.
 * The choice is explicit here, and the picker appears once it is relevant.
 * @param root0
 * @param root0.value
 * @param root0.onChange
 */
export function ColorOrTransparent( { value, onChange }: ColorProps ) {
	const field = useField();
	const transparent = '' === value || 'transparent' === value;

	return (
		<span className="imgpa-colorset">
			<span className="imgpa-segment" role="group" { ...field.props }>
				<button
					type="button"
					className={ `imgpa-segment__option${
						transparent ? ' is-active' : ''
					}` }
					aria-pressed={ transparent }
					onClick={ () => onChange( 'transparent' ) }
				>
					{ __( 'Transparent', 'imagina-player' ) }
				</button>
				<button
					type="button"
					className={ `imgpa-segment__option${
						transparent ? '' : ' is-active'
					}` }
					aria-pressed={ ! transparent }
					// Starting from white rather than black: a player dropped onto a
					// page is far more often on a light background.
					onClick={ () =>
						onChange( transparent ? '#ffffff' : value )
					}
				>
					{ __( 'Colour', 'imagina-player' ) }
				</button>
			</span>

			{ ! transparent && (
				<ColorInput value={ value } onChange={ onChange } />
			) }
		</span>
	);
}

/**
 * A colour that is also allowed to be "work it out for me".
 *
 * The same shape as the control above, for the two video colours whose right
 * answer follows another setting: the buttons on the bar read against the bar's
 * own colour, and the played part of the seek bar takes the accent. Both were
 * fixed in the stylesheet before this — white icons and the waveform's colour —
 * so a pale control bar hid its own buttons and the played line could not be
 * reached from a video block at all.
 *
 * @param root0
 * @param root0.value
 * @param root0.onChange
 * @param root0.fallback  What the picker opens on when leaving automatic.
 * @param root0.autoLabel What automatic means here, in words.
 */
export function ColorOrAuto( {
	value,
	onChange,
	fallback = '#ffffff',
	autoLabel,
}: ColorProps & { fallback?: string; autoLabel?: string } ) {
	const auto = '' === value || 'auto' === value;
	const field = useField();

	return (
		<span className="imgpa-colorset">
			<span className="imgpa-segment" role="group" { ...field.props }>
				<button
					type="button"
					className={ `imgpa-segment__option${
						auto ? ' is-active' : ''
					}` }
					aria-pressed={ auto }
					onClick={ () => onChange( 'auto' ) }
				>
					{ __( 'Automatic', 'imagina-player' ) }
				</button>
				<button
					type="button"
					className={ `imgpa-segment__option${
						auto ? '' : ' is-active'
					}` }
					aria-pressed={ ! auto }
					onClick={ () => onChange( auto ? fallback : value ) }
				>
					{ __( 'Colour', 'imagina-player' ) }
				</button>
			</span>

			{ auto ? (
				Boolean( autoLabel ) && (
					<span className="imgpa-hint">{ autoLabel }</span>
				)
			) : (
				<ColorInput value={ value } onChange={ onChange } />
			) }
		</span>
	);
}

interface TextProps {
	value: string;
	onChange: ( value: string ) => void;
	placeholder?: string;
	mono?: boolean;
}

export function TextInput( { value, onChange, placeholder, mono }: TextProps ) {
	const field = useField();

	return (
		<input
			{ ...field.props }
			type="text"
			className={ `imgpa-text${ mono ? ' imgpa-text--mono' : '' }` }
			value={ value }
			placeholder={ placeholder }
			spellCheck={ false }
			onChange={ ( event ) => onChange( event.target.value ) }
		/>
	);
}

export function Card( {
	title,
	description,
	children,
}: {
	title?: string;
	description?: string;
	children?: ReactNode;
} ) {
	return (
		<section className="imgpa-card">
			{ title && (
				<header className="imgpa-card__head">
					<h2>{ title }</h2>
					{ description && <p>{ description }</p> }
				</header>
			) }
			{ children && <div className="imgpa-card__body">{ children }</div> }
		</section>
	);
}

export function Notice( {
	tone,
	children,
}: {
	tone: 'info' | 'good' | 'warn';
	children: ReactNode;
} ) {
	return (
		<div className={ `imgpa-notice imgpa-notice--${ tone }` }>
			{ children }
		</div>
	);
}

/**
 * The media library, opened from a plain admin screen.
 *
 * The block editor has `MediaUpload` for this; a settings page does not — it
 * gets `wp.media`, the frame the rest of wp-admin uses, which is only present
 * once the screen calls `wp_enqueue_media()`. If it is missing the field still
 * works as a URL box rather than showing a button that does nothing.
 */
interface MediaFrame {
	on: ( event: string, handler: () => void ) => void;
	open: () => void;
	state: () => {
		get: ( key: string ) => {
			first: () => { toJSON: () => MediaAttachment };
		};
	};
}

interface MediaAttachment {
	url?: string;
	sizes?: Record< string, { url?: string } >;
}

type MediaFactory = ( args: Record< string, unknown > ) => MediaFrame;

function mediaFactory(): MediaFactory | null {
	const media = ( window as unknown as { wp?: { media?: MediaFactory } } ).wp
		?.media;

	return 'function' === typeof media ? media : null;
}

export function hasMediaLibrary(): boolean {
	return null !== mediaFactory();
}

interface MediaProps {
	value: string;
	onChange: ( url: string ) => void;
	placeholder?: string;
	/** Restricted to this MIME family, e.g. `image`. */
	type?: string;
	title?: string;
	/** Preferred registered image size; falls back to the full URL. */
	size?: string;
}

export function MediaInput( {
	value,
	onChange,
	placeholder,
	type = 'image',
	title,
	size,
}: MediaProps ) {
	const factory = mediaFactory();
	const field = useField();

	const open = (): void => {
		if ( ! factory ) {
			return;
		}

		const frame = factory( {
			title: title ?? __( 'Choose an image', 'imagina-player' ),
			library: { type },
			button: { text: __( 'Use this image', 'imagina-player' ) },
			multiple: false,
		} );

		frame.on( 'select', () => {
			const attachment = frame
				.state()
				.get( 'selection' )
				.first()
				.toJSON();
			const scaled = size ? attachment.sizes?.[ size ]?.url : undefined;

			onChange( scaled ?? attachment.url ?? '' );
		} );

		frame.open();
	};

	return (
		<span className="imgpa-media">
			{ '' !== value && (
				<span className="imgpa-media__preview">
					{ /* eslint-disable-next-line jsx-a11y/alt-text -- decorative echo of the field's own value. */ }
					<img src={ value } alt="" />
				</span>
			) }

			<input
				{ ...field.props }
				type="text"
				className="imgpa-text imgpa-text--mono"
				value={ value }
				placeholder={ placeholder }
				spellCheck={ false }
				onChange={ ( event ) => onChange( event.target.value ) }
			/>

			{ factory && (
				<button
					type="button"
					className="imgpa-btn imgpa-btn--ghost"
					onClick={ open }
				>
					{ __( 'Media library', 'imagina-player' ) }
				</button>
			) }

			{ '' !== value && (
				<button
					type="button"
					className="imgpa-btn imgpa-btn--ghost"
					onClick={ () => onChange( '' ) }
				>
					{ __( 'Remove', 'imagina-player' ) }
				</button>
			) }
		</span>
	);
}
