/**
 * External dependencies
 */
import '@testing-library/jest-dom';
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import MigrationBanners from './migration-banners';

jest.mock( '~/components/gtin-migration-banner', () => () => (
	<div data-testid="gtin-migration-banner" />
) );
jest.mock( '~/components/mpn-migration-banner', () => () => (
	<div data-testid="mpn-migration-banner" />
) );

describe( 'MigrationBanners', () => {
	it( 'renders the GTIN and MPN migration banners', () => {
		render( <MigrationBanners /> );

		expect(
			screen.getByTestId( 'gtin-migration-banner' )
		).toBeInTheDocument();
		expect(
			screen.getByTestId( 'mpn-migration-banner' )
		).toBeInTheDocument();
	} );
} );
