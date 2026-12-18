/**
 * Internal dependencies
 */
import MainPageHeader from '~/components/main-page-header';
import MigrationBanners from '~/components/migration-banners';
import MarketsDashboard from './components/markets-dashboard';
import './index.scss';

const Markets = () => {
	return (
		<div className="gla-markets">
			<MainPageHeader />
			<MigrationBanners />
			<MarketsDashboard />
		</div>
	);
};

export default Markets;
