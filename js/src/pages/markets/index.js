/**
 * Internal dependencies
 */
import MainTabNav from '~/components/main-tab-nav';
import UnsupportedCountriesNotices from '~/components/unsupported-countries-notices';
import MarketsDashboard from './components/markets-dashboard';
import './index.scss';

const Markets = () => {
	return (
		<div className="gla-markets">
			<UnsupportedCountriesNotices />
			<MainTabNav />
			<MarketsDashboard />
		</div>
	);
};

export default Markets;
