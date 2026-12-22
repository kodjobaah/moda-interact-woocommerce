import { useEffect, useState } from '@wordpress/element';
import { createRecoveryDetailClient } from '../detail/api/recovery-detail-client';

export const cycleDetailClient = createRecoveryDetailClient();

/** A collapsed cycle unmounts its reader and aborts any in-flight request. */
export function useCyclePage(read, id, initialNavigation = null) {
	const [navigation, setNavigation] = useState(initialNavigation);
	const [revision, setRevision] = useState(0);
	const [result, setResult] = useState({ state: 'LOADING', data: null });

	useEffect(() => {
		const abort = new AbortController();
		read(id, navigation, abort.signal).then(
			(data) => {
				if (!abort.signal.aborted) setResult({ state: 'READY', data });
			},
			() => {
				if (!abort.signal.aborted)
					setResult({ state: 'ERROR', data: null });
			}
		);
		return () => abort.abort();
	}, [read, id, navigation, revision]);

	return {
		...result,
		go(cursor) {
			setResult({ state: 'LOADING', data: null });
			setNavigation({ cursor });
		},
		retry() {
			setResult({ state: 'LOADING', data: null });
			setRevision((current) => current + 1);
		},
	};
}
