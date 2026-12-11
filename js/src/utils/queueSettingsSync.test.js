/**
 * Internal dependencies
 */
import queueSettingsSync from './queueSettingsSync';

describe( 'queueSettingsSync', () => {
	it( 'resolves when the sync succeeds', async () => {
		const sync = jest.fn().mockResolvedValue();

		await queueSettingsSync( sync );

		expect( sync ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'rejects with the error of a failed sync', async () => {
		const error = new Error( 'sync failed' );

		await expect(
			queueSettingsSync( jest.fn().mockRejectedValue( error ) )
		).rejects.toBe( error );
	} );

	it( 'starts a new sync only after the previous one ends', async () => {
		let resolveFirst;
		const first = jest.fn(
			() =>
				new Promise( ( resolve ) => {
					resolveFirst = resolve;
				} )
		);
		const second = jest.fn().mockResolvedValue();

		queueSettingsSync( first );
		const secondRun = queueSettingsSync( second );

		// Let the queue start the first sync.
		await Promise.resolve();
		await Promise.resolve();
		expect( first ).toHaveBeenCalledTimes( 1 );
		expect( second ).not.toHaveBeenCalled();

		resolveFirst();
		await secondRun;

		expect( second ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'runs the next sync after a failed one', async () => {
		const failed = queueSettingsSync(
			jest.fn().mockRejectedValue( new Error( 'sync failed' ) )
		);
		const next = jest.fn().mockResolvedValue();

		await expect( failed ).rejects.toThrow( 'sync failed' );
		await queueSettingsSync( next );

		expect( next ).toHaveBeenCalledTimes( 1 );
	} );
} );
