/**
 * External dependencies
 */
import { dispatch } from '@wordpress/data';

/**
 * Internal dependencies
 */
import queueSettingsSync from './queueSettingsSync';

jest.mock( '@wordpress/data', () => ( {
	dispatch: jest.fn(),
} ) );

describe( 'queueSettingsSync', () => {
	let syncSettings;

	beforeEach( () => {
		syncSettings = jest.fn().mockResolvedValue();
		dispatch.mockReturnValue( { syncSettings } );
	} );

	it( 'runs the syncSettings action of the wc/gla store', async () => {
		await queueSettingsSync();

		expect( dispatch ).toHaveBeenCalledWith( 'wc/gla' );
		expect( syncSettings ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'resolves with the response of the sync', async () => {
		const response = { status: 'success', shipping_synced: false };
		syncSettings.mockResolvedValue( response );

		await expect( queueSettingsSync() ).resolves.toBe( response );
	} );

	it( 'rejects with the error of a failed sync', async () => {
		const error = new Error( 'sync failed' );
		syncSettings.mockRejectedValue( error );

		await expect( queueSettingsSync() ).rejects.toBe( error );
	} );

	it( 'starts a new sync only after the previous one ends', async () => {
		let resolveFirst;
		syncSettings.mockReturnValueOnce(
			new Promise( ( resolve ) => {
				resolveFirst = resolve;
			} )
		);

		queueSettingsSync();
		const secondRun = queueSettingsSync();

		// Let the queue start the first sync.
		await Promise.resolve();
		await Promise.resolve();
		expect( syncSettings ).toHaveBeenCalledTimes( 1 );

		resolveFirst();
		await secondRun;

		expect( syncSettings ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'runs the next sync after a failed one', async () => {
		syncSettings.mockRejectedValueOnce( new Error( 'sync failed' ) );

		const failed = queueSettingsSync();
		const next = queueSettingsSync();

		await expect( failed ).rejects.toThrow( 'sync failed' );
		await next;

		expect( syncSettings ).toHaveBeenCalledTimes( 2 );
	} );
} );
