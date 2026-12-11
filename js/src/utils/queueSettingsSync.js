/**
 * The end of the most recent settings sync, shared by every caller.
 *
 * It never rejects, so a failed sync does not stop the next one.
 *
 * @type {Promise<void>}
 */
let lastSync = Promise.resolve();

/**
 * Runs a settings sync after every sync started before it has ended.
 *
 * Each sync sends the whole shipping configuration and Google Merchant Center
 * replaces what it holds. If two syncs ran at the same time, a slow earlier
 * sync could finish last and send older settings. Every caller of the
 * `syncSettings` action should go through this function.
 *
 * @param {() => Promise<void>} sync The function that runs the sync, usually the `syncSettings` action.
 * @return {Promise<void>} Resolves when this sync succeeds, and rejects with its error when it fails.
 */
const queueSettingsSync = ( sync ) => {
	const run = lastSync.then( () => sync() );

	lastSync = run.catch( () => {} );

	return run;
};

export default queueSettingsSync;
