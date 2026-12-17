/**
 * Internal dependencies
 */
import UnsupportedCountriesRemovedNotice from './unsupported-countries-removed-notice';
import UnsupportedCountriesPendingNotice from './unsupported-countries-pending-notice';
import './index.scss';

/**
 * Shows the notices about target countries that Google Merchant Center does not support.
 */
const UnsupportedCountriesNotices = () => (
	<>
		<UnsupportedCountriesRemovedNotice />
		<UnsupportedCountriesPendingNotice />
	</>
);

export default UnsupportedCountriesNotices;
