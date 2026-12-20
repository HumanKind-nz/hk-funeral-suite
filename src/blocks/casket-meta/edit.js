/**
 * Casket meta block — editor component.
 *
 * Fields: price, construction.
 */
import { __ } from '@wordpress/i18n';
import { useEntityProp } from '@wordpress/core-data';
import { useSelect } from '@wordpress/data';
import { TextControl } from '@wordpress/components';
import { useBlockProps } from '@wordpress/block-editor';

export default function Edit() {
	const blockProps = useBlockProps( {
		className: 'hk-fs-meta-block hk-fs-product-meta',
	} );

	const postType = useSelect(
		( select ) => select( 'core/editor' ).getCurrentPostType(),
		[]
	);

	const [ meta, setMeta ] = useEntityProp( 'postType', postType, 'meta' );

	const updateMeta = ( key, value ) => {
		setMeta( { ...meta, [ key ]: value } );
	};

	return (
		<div { ...blockProps }>
			<h3 className="hk-fs-meta-block__title">
				{ __( 'Casket Details', 'hk-funeral-suite' ) }
			</h3>

			<div className="hk-fs-meta-block__fields">
				<TextControl
					label={ __( 'Price ($)', 'hk-funeral-suite' ) }
					value={ meta?._hk_fs_casket_price || '' }
					onChange={ ( value ) =>
						updateMeta( '_hk_fs_casket_price', value )
					}
					help={ __(
						'Enter a numeric price (e.g., 1295.00) or text like "P.O.A."',
						'hk-funeral-suite'
					) }
				/>

				<TextControl
					label={ __( 'Construction', 'hk-funeral-suite' ) }
					value={ meta?._hk_fs_casket_construction || '' }
					onChange={ ( value ) =>
						updateMeta( '_hk_fs_casket_construction', value )
					}
					help={ __(
						'For example "Solid wood" or "Veneer". Sites connected to the HumanKind catalogue get this from the catalogue.',
						'hk-funeral-suite'
					) }
				/>
			</div>
		</div>
	);
}
