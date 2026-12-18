/**
 * External dependencies
 */
import { Flex } from '@wordpress/components';

/**
 * Internal dependencies
 */
import UnsupportedCountriesRemovedNotice from './unsupported-countries-removed-notice';
import UnsupportedCountriesPendingNotice from './unsupported-countries-pending-notice';

/**
 * Shows the notices about target countries that Google Merchant Center does not support.
 *
 * The notices keep the 12px bottom margin that `.gla-admin-page` gives every notice,
 * so the stack adds no gap of its own.
 */
const UnsupportedCountriesNotices = () => (
	<Flex direction="column" align="stretch" gap={ 0 }>
		<UnsupportedCountriesRemovedNotice />
		<UnsupportedCountriesPendingNotice />
	</Flex>
);

export default UnsupportedCountriesNotices;
