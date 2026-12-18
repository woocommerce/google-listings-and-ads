/**
 * Internal dependencies
 */
import GtinMigrationBanner from '~/components/gtin-migration-banner';
import MpnMigrationBanner from '~/components/mpn-migration-banner';

/**
 * The GTIN and MPN migration banners. Render it on each main page, so that they show
 * wherever the merchant is. The MPN one also opens the confirmation dialog that the
 * MPN migration notification links to.
 */
const MigrationBanners = () => {
	return (
		<>
			<GtinMigrationBanner />
			<MpnMigrationBanner />
		</>
	);
};

export default MigrationBanners;
