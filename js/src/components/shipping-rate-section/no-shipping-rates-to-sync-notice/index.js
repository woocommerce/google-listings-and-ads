/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import { createInterpolateElement } from '@wordpress/element';
import { Notice } from '@wordpress/components';

/**
 * Internal dependencies
 */
import AppDocumentationLink from '~/components/app-documentation-link';
import VerticalGapLayout from '~/components/vertical-gap-layout';

/**
 * Warns that the automatic shipping sync has nothing to send to Google,
 * because no shipping rate can be read from the WooCommerce shipping zones.
 *
 * @fires gla_documentation_link_click with `{ context: 'setup-mc-shipping', link_id: 'shipping-zones', href: 'admin.php?page=wc-settings&tab=shipping' }`
 */
const NoShippingRatesToSyncNotice = () => {
	return (
		<Notice status="warning" isDismissible={ false }>
			<VerticalGapLayout>
				<span>
					{ __(
						'No shipping rates that can be synced were found in your WooCommerce shipping zones. Nothing is sent to Google, and the shipping settings in Google Merchant Center stay as they are.',
						'google-listings-and-ads'
					) }
				</span>
				<span>
					{ createInterpolateElement(
						__(
							'To sync rates, a <link>shipping zone</link> needs a country, continent or state (postcodes alone can’t be synced) and a flat rate with a fixed cost or free shipping with no requirement. A zone’s states are synced only for Australia, Japan and the United States, and its postcodes only in some countries and set-ups. Otherwise the rate is sent for the whole country. If that doesn’t fit your shipping, select the option to enter your shipping rates and times manually in Google Merchant Center.',
							'google-listings-and-ads'
						),
						{
							link: (
								<AppDocumentationLink
									context="setup-mc-shipping"
									linkId="shipping-zones"
									href="admin.php?page=wc-settings&tab=shipping"
								/>
							),
						}
					) }
				</span>
			</VerticalGapLayout>
		</Notice>
	);
};

export default NoShippingRatesToSyncNotice;
