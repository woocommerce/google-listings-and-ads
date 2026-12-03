/**
 * External dependencies
 */
import { getQuery } from '@woocommerce/navigation';

/**
 * Internal dependencies
 */
import {
	ISSUE_TYPE_ACCOUNT,
	ISSUE_TYPE_PRODUCT,
	ISSUE_TYPES,
} from '~/constants';
import useMCIssuesTotals from '~/hooks/useMCIssuesTotals';

/**
 * Gets the active Issue Type Filter based on the `issueType` query property.
 *
 * Only `account` and `product` are accepted from the URL, since the value is
 * used to build a REST API path. Any other value is ignored.
 *
 * @return {string} The active Issue Type Filter based on the url query. If `issueType` is not in the query
 * or is not a valid issue type, it returns the issue type account if it has any issue, or it returns issue type product otherwise.
 */
const useActiveIssueType = () => {
	const issueTotals = useMCIssuesTotals();

	const defaultIssueType = issueTotals[ ISSUE_TYPE_ACCOUNT ]
		? ISSUE_TYPE_ACCOUNT
		: ISSUE_TYPE_PRODUCT;

	const issueType = getQuery()?.issueType;

	return ISSUE_TYPES.includes( issueType ) ? issueType : defaultIssueType;
};

export default useActiveIssueType;
