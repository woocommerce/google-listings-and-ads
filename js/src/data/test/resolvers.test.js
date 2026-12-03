/**
 * Internal dependencies
 */
import { getMCIssues } from '../resolvers';

describe( 'getMCIssues', () => {
	it.each( [ 'account', 'product' ] )(
		'requests the issues of the "%s" type',
		( issueType ) => {
			const generator = getMCIssues( {
				issue_type: issueType,
				page: 1,
				per_page: 5,
			} );

			const { value } = generator.next();

			expect( value.request.path ).toBe(
				`/wc/gla/mc/issues/${ issueType }?page=1&per_page=5`
			);
		}
	);

	it.each( [ undefined, '' ] )(
		'requests the account issues when the issue type is %p',
		( issueType ) => {
			const generator = getMCIssues( { issue_type: issueType } );

			const { value } = generator.next();

			expect( value.request.path ).toBe( '/wc/gla/mc/issues/account' );
		}
	);

	it.each( [
		'../../jetpack/connect',
		'../../../../wp/v2/users?_method=POST&username=poc',
		'ACCOUNT',
		[ 'account' ],
	] )(
		'does not send any request when the issue type is %p',
		( issueType ) => {
			const generator = getMCIssues( {
				issue_type: issueType,
				page: 1,
			} );

			expect( generator.next() ).toEqual( {
				done: true,
				value: undefined,
			} );
		}
	);
} );
