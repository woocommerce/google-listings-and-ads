/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import classnames from 'classnames';
import { Icon, store as storeIcon } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import Section from '~/components/section';
import Subsection from '~/components/subsection';
import googleLogoURL from '~/images/logo/google-g-logo.svg';
import googleMCLogoURL from '~/images/logo/google-merchant-center-logo.svg';
import googleAdsLogoURL from '~/images/logo/google-ads-logo.svg';
import wpLogoURL from '~/images/logo/wp-logo.svg';
import youTubeLogoURL from '~/images/logo/youtube-logo.svg';
import googleBusinessProfileLogoURL from '~/images/logo/google-business-profile-logo.svg';
import googleTagManagerLogoURL from '~/images/logo/tag-manager-logo.svg';
import googleSearchConsoleLogoURL from '~/images/logo/google-search-console-logo.svg';
import finalUrlIconURL from '~/images/final-url-icon.svg';
import DetailedError from '~/components/detailed-error';
import './index.scss';

/**
 * Enum of account card appearances.
 *
 * @enum {string}
 */
export const APPEARANCE = {
	EMPTY: 'empty',
	WPCOM: 'wpcom',
	GOOGLE: 'google',
	GOOGLE_MERCHANT_CENTER: 'google_merchant_center',
	GOOGLE_ADS: 'google_ads',
	ADDRESS: 'address',
	FINAL_URL: 'final_url',
	YOUTUBE: 'youtube',
	GOOGLE_BUSINESS_PROFILE: 'google_business_profile',
	GOOGLE_TAG_MANAGER: 'google_tag_manager',
	GOOGLE_SEARCH_CONSOLE: 'google_search_console',
};

const googleLogo = (
	<img
		src={ googleLogoURL }
		alt={ __( 'Google Logo', 'google-listings-and-ads' ) }
		width="40"
		height="40"
	/>
);

const googleMCLogo = (
	<img
		src={ googleMCLogoURL }
		alt={ __( 'Google Merchant Center Logo', 'google-listings-and-ads' ) }
		width="40"
		height="40"
	/>
);

const googleAdsLogo = (
	<img
		src={ googleAdsLogoURL }
		alt={ __( 'Google Ads Logo', 'google-listings-and-ads' ) }
		width="40"
		height="40"
	/>
);

const wpLogo = (
	<img
		src={ wpLogoURL }
		alt={ __( 'WordPress.com Logo', 'google-listings-and-ads' ) }
		width="40"
		height="40"
	/>
);

const youTubeLogo = (
	<img
		src={ youTubeLogoURL }
		alt={ __( 'YouTube Logo', 'google-listings-and-ads' ) }
		width="39"
		height="28"
	/>
);

const googleBusinessProfileLogo = (
	<img
		src={ googleBusinessProfileLogoURL }
		alt={ __( 'Google Business Profile Logo', 'google-listings-and-ads' ) }
		width="38"
		height="34"
	/>
);

const googleTagManagerLogo = (
	<img
		src={ googleTagManagerLogoURL }
		alt={ __( 'Google Tag Manager Logo', 'google-listings-and-ads' ) }
		width="40"
		height="40"
	/>
);

const finalUrlIcon = (
	<img
		src={ finalUrlIconURL }
		alt={ __( 'Final URL icon', 'google-listings-and-ads' ) }
		width="50"
	/>
);

const googleSearchConsoleLogo = (
	<img
		src={ googleSearchConsoleLogoURL }
		alt={ __( 'Google Search Console Logo', 'google-listings-and-ads' ) }
		width="40"
		height="40"
	/>
);

const appearanceDict = {
	[ APPEARANCE.EMPTY ]: {},
	[ APPEARANCE.WPCOM ]: {
		icon: wpLogo,
		title: 'WordPress.com',
	},
	[ APPEARANCE.GOOGLE ]: {
		icon: googleLogo,
		title: __( 'Google', 'google-listings-and-ads' ),
	},
	[ APPEARANCE.GOOGLE_MERCHANT_CENTER ]: {
		icon: googleMCLogo,
		title: __( 'Google Merchant Center', 'google-listings-and-ads' ),
		description: __(
			'Required to sync products and list on Google.',
			'google-listings-and-ads'
		),
	},
	[ APPEARANCE.GOOGLE_ADS ]: {
		icon: googleAdsLogo,
		title: __( 'Google Ads', 'google-listings-and-ads' ),
		description: __(
			'Required to set up conversion measurement and create campaigns.',
			'google-listings-and-ads'
		),
	},
	[ APPEARANCE.ADDRESS ]: {
		icon: <Icon icon={ storeIcon } size={ 32 } />,
		title: __( 'Store address', 'google-listings-and-ads' ),
	},
	[ APPEARANCE.FINAL_URL ]: {
		icon: finalUrlIcon,
		title: __( 'Final URL', 'google-listings-and-ads' ),
	},
	[ APPEARANCE.YOUTUBE ]: {
		icon: youTubeLogo,
		title: __( 'YouTube', 'google-listings-and-ads' ),
	},
	[ APPEARANCE.GOOGLE_BUSINESS_PROFILE ]: {
		icon: googleBusinessProfileLogo,
		title: __( 'Google Business Profile', 'google-listings-and-ads' ),
	},
	[ APPEARANCE.GOOGLE_TAG_MANAGER ]: {
		icon: googleTagManagerLogo,
		title: __( 'Google Tag Manager', 'google-listings-and-ads' ),
	},
	[ APPEARANCE.GOOGLE_SEARCH_CONSOLE ]: {
		icon: googleSearchConsoleLogo,
		title: __( 'Google Search Console', 'google-listings-and-ads' ),
	},
};

// The `center` is the default alignment, and no need to append any additional class name.
const alignStyleName = {
	center: false,
	top: 'gla-account-card__styled--align-top',
};

const indicatorAlignStyleName = {
	...alignStyleName,
	toDetail: 'gla-account-card__indicator--align-to-detail',
};

/**
 * Renders a Card component with account info and status.
 *
 * @param {Object} props React props.
 * @param {string} [props.className] Additional CSS class name to be appended.
 * @param {boolean} [props.disabled=false] Whether display the Card in disabled style.
 * @param {APPEARANCE} [props.appearance=APPEARANCE.EMPTY]
 *   Kind of account to indicate the default card appearance, which could include icon, title, and description.
 *   If didn't specify this prop, all properties of appearance will be `undefined` (nothing shown),
 *   and it's usually used for full customization.
 * @param {JSX.Element} [props.icon] Card icon. It will fall back to the icon of respective `appearance` config if not specified.
 * @param {JSX.Element} [props.title] Card title. It will fall back to the title of respective `appearance` config if not specified.
 * @param {JSX.Element} [props.description] Description content below the card title. It will fall back to the description of respective `appearance` config if not specified.
 * @param {JSX.Element} [props.helper] Helper content below the card description.
 * @param {JSX.Element} [props.indicator] Indicator of actions or status on the right side of the card.
 * @param {'center'|'top'} [props.alignIcon='center'] Specify the vertical alignment of leading icon.
 * @param {'center'|'top'} [props.alignIndicator='center'] Specify the vertical alignment of `indicator`.
 * @param {JSX.Element} [props.detail] Detail content below the card description.
 * @param {boolean} [props.expandedDetail=false] Whether to expand the detail content.
 * @param {JSX.Element} [props.actions] Actions content below the card detail.
 * @param {Array<string>} [props.errorSlots] Error slots passed to DetailedError component.
 * @param {Function} [props.ErrorComponent] Custom component to render instead of DetailedError when there's an error. Receives `errorSlots` as a prop. Falls back to DetailedError if not provided.
 * @param {Array<JSX.Element>} [props.children] Children to be rendered if needs more content within the card.
 * @param {Object} [props.restProps] Props to be forwarded to Section.Card.
 */
export default function AccountCard( {
	className,
	disabled = false,
	appearance = APPEARANCE.EMPTY,
	icon = appearanceDict[ appearance ].icon,
	title = appearanceDict[ appearance ].title,
	description = appearanceDict[ appearance ].description,
	helper,
	alignIcon = 'center',
	indicator,
	alignIndicator = 'center',
	detail,
	expandedDetail = false,
	actions,
	errorSlots,
	ErrorComponent,
	children,
	...restProps
} ) {
	const cardClassName = classnames(
		'gla-account-card',
		disabled ? 'gla-account-card--is-disabled' : false,
		expandedDetail ? 'gla-account-card--is-expanded-detail' : false,
		className
	);

	const iconClassName = classnames(
		'gla-account-card__icon',
		alignStyleName[ alignIcon ]
	);

	const indicatorClassName = classnames(
		'gla-account-card__indicator',
		indicatorAlignStyleName[ alignIndicator ]
	);

	const ErrorRenderer = ErrorComponent || DetailedError;

	return (
		<Section.Card className={ cardClassName } { ...restProps }>
			<Section.Card.Body>
				<div className="gla-account-card__body-layout">
					{ icon && <div className={ iconClassName }>{ icon }</div> }
					<div className="gla-account-card__subject">
						{ title && (
							<Subsection.Title className="gla-account-card__title">
								{ title }
							</Subsection.Title>
						) }
						{ description && (
							<div className="gla-account-card__description">
								{ description }
							</div>
						) }
						{ helper && (
							<div className="gla-account-card__helper">
								{ helper }
							</div>
						) }
					</div>
					{ detail && (
						<div className="gla-account-card__detail">
							{ detail }
						</div>
					) }
					{ indicator && (
						<div className={ indicatorClassName }>
							{ indicator }
						</div>
					) }
					{ errorSlots && errorSlots.length > 0 && (
						<div className="gla-account-card__error">
							<ErrorRenderer errorSlots={ errorSlots } />
						</div>
					) }
					{ actions && (
						<div className="gla-account-card__actions">
							{ actions }
						</div>
					) }
				</div>
			</Section.Card.Body>
			{ children }
		</Section.Card>
	);
}
