/**
 * Keepsake meta block — editor component.
 *
 * Fields: price, product code, metal, stones.
 */
import { __ } from '@wordpress/i18n';
import { useEntityProp } from '@wordpress/core-data';
import { useSelect } from '@wordpress/data';
import { TextControl, SelectControl } from '@wordpress/components';
import { useBlockProps } from '@wordpress/block-editor';

export default function Edit() {
	const blockProps = useBlockProps( {
		className: 'hk-fs-meta-block hk-fs-keepsake-meta',
	} );

	const postType = useSelect(
		( select ) => select( 'core/editor' ).getCurrentPostType(),
		[]
	);

	const [ meta, setMeta ] = useEntityProp( 'postType', postType, 'meta' );

	const updateMeta = ( key, value ) => {
		setMeta( { ...meta, [ key ]: value } );
	};

	const metalOptions = [
		{ label: __( '— Select —', 'hk-funeral-suite' ), value: '' },
		{ label: __( 'Sterling Silver', 'hk-funeral-suite' ), value: 'sterling_silver' },
		{ label: __( 'Gold', 'hk-funeral-suite' ), value: 'gold' },
		{ label: __( 'Rose Gold', 'hk-funeral-suite' ), value: 'rose_gold' },
		{ label: __( 'Stainless Steel', 'hk-funeral-suite' ), value: 'stainless_steel' },
		{ label: __( 'Other', 'hk-funeral-suite' ), value: 'other' },
	];

	const stonesOptions = [
		{ label: __( '— Select —', 'hk-funeral-suite' ), value: '' },
		{ label: __( 'None', 'hk-funeral-suite' ), value: 'none' },
		{ label: __( 'Crystal', 'hk-funeral-suite' ), value: 'crystal' },
		{ label: __( 'Cubic Zirconia', 'hk-funeral-suite' ), value: 'cubic_zirconia' },
		{ label: __( 'Other', 'hk-funeral-suite' ), value: 'other' },
	];

	return (
		<div { ...blockProps }>
			<h3 className="hk-fs-meta-block__title">
				{ __( 'Keepsake Details', 'hk-funeral-suite' ) }
			</h3>

			<div className="hk-fs-meta-block__fields">
				<TextControl
					label={ __( 'Price ($)', 'hk-funeral-suite' ) }
					value={ meta?._hk_fs_keepsake_price || '' }
					onChange={ ( value ) =>
						updateMeta( '_hk_fs_keepsake_price', value )
					}
					help={ __(
						'Enter a numeric price (e.g., 95.00) or text like "P.O.A."',
						'hk-funeral-suite'
					) }
				/>

				<TextControl
					label={ __( 'Product Code', 'hk-funeral-suite' ) }
					value={ meta?._hk_fs_keepsake_product_code || '' }
					onChange={ ( value ) =>
						updateMeta( '_hk_fs_keepsake_product_code', value )
					}
				/>

				<SelectControl
					label={ __( 'Metal', 'hk-funeral-suite' ) }
					value={ meta?._hk_fs_keepsake_metal || '' }
					options={ metalOptions }
					onChange={ ( value ) =>
						updateMeta( '_hk_fs_keepsake_metal', value )
					}
				/>

				<SelectControl
					label={ __( 'Stones', 'hk-funeral-suite' ) }
					value={ meta?._hk_fs_keepsake_stones || '' }
					options={ stonesOptions }
					onChange={ ( value ) =>
						updateMeta( '_hk_fs_keepsake_stones', value )
					}
				/>
			</div>
		</div>
	);
}
