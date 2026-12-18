/**
 * External dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import AppModal from '~/components/app-modal';
import AppSpinner from '~/components/app-spinner';
import useTargetAudience from '~/hooks/useTargetAudience';
import MarketForm from '../market-form';
import MarketFields from '../market-fields';
import ModalFooter from './modal-footer';
import UnsupportedCountriesNotice from './unsupported-countries-notice';
import isPrimaryMarket from '../../utils/isPrimaryMarket';
import { hasOnlyUnsupportedCountries } from '~/components/unsupported-countries-notices/utils';
import './index.scss';

/**
 * @typedef {import('~/data/actions').CountryCode} CountryCode
 */

/**
 * Modal component for editing an existing market.
 *
 * @param {Object} props
 * @param {{ id: string, label: string }} props.market The market being edited. Its `countries`
 *                                                      (for the primary market) is already the
 *                                                      backend-filtered list from `mc/markets`
 *                                                      and must be used as-is, except when every
 *                                                      stored country is unsupported (see below).
 * @param {() => void} props.onRequestClose Called when the user closes the modal.
 */
const EditMarketModal = ( { market, onRequestClose } ) => {
	const isPrimary = isPrimaryMarket( market );
	const { data: targetAudience, hasFinishedResolution } = useTargetAudience();

	// When every stored country is unsupported, `mc/markets` reports the store country as a
	// fallback the merchant never chose. Start the primary market with no country instead, so
	// the form's required-country check blocks saving until a supported country is chosen.
	const initialMarket =
		isPrimary && hasOnlyUnsupportedCountries( targetAudience )
			? { ...market, countries: [] }
			: market;
	const appModalTitle = isPrimary
		? __( 'Edit primary market', 'google-listings-and-ads' )
		: sprintf(
				/* translators: %s is the name of the market being edited, e.g. "Europe". */
				__( 'Edit %s', 'google-listings-and-ads' ),
				market.label
			);

	return (
		<AppModal
			title={ appModalTitle }
			onRequestClose={ onRequestClose }
			className="gla-edit-market-modal"
		>
			{ isPrimary && ! hasFinishedResolution ? (
				<AppSpinner />
			) : (
				<>
					<MarketForm
						initialMarket={ initialMarket }
						onSubmit={ onRequestClose }
					>
						{ isPrimary && <UnsupportedCountriesNotice /> }
						<MarketFields />
						<ModalFooter onCancel={ onRequestClose } />
					</MarketForm>
				</>
			) }
		</AppModal>
	);
};

export default EditMarketModal;
