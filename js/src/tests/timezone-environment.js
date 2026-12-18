/**
 * External dependencies
 */
const { TestEnvironment } = require( 'jest-environment-jsdom' );

/**
 * A jsdom test environment that runs a test file in a given timezone.
 *
 * Jest fixes the timezone when a test worker starts, and a test only gets a copy of
 * `process.env`, so setting `process.env.TZ` inside a test changes nothing. This
 * environment sets the worker's real `process.env.TZ` before the test file runs, and
 * restores it afterwards. Node applies the new value to every `Date` straight away.
 *
 * Usage, in a plain comment at the very top of a test file. Jest reads a `/*` comment as
 * well as a `/**` one, and JSDoc lint rules reject these tags in a `/**` comment.
 *
 * ```
 * @jest-environment ./js/src/tests/timezone-environment.js
 * @jest-environment-options {"timezone": "America/Santiago"}
 * ```
 */
class TimezoneEnvironment extends TestEnvironment {
	constructor( config, context ) {
		super( config, context );
		this.timezone = config.projectConfig.testEnvironmentOptions.timezone;
	}

	async setup() {
		this.originalTimezone = process.env.TZ;
		process.env.TZ = this.timezone;
		await super.setup();
	}

	async teardown() {
		if ( this.originalTimezone === undefined ) {
			delete process.env.TZ;
		} else {
			process.env.TZ = this.originalTimezone;
		}
		await super.teardown();
	}
}

module.exports = TimezoneEnvironment;
