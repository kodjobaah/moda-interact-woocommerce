import { useEffect, useRef, useState } from '@wordpress/element';
import { RecoveriesController } from '../recoveries-controller';
import { readRecoveryListQuery } from '../detail/detail-navigation';

/** One controller per mounted Recoveries page; no transport in React components. */
export function useRecoveries() {
	const controllerRef = useRef(null);
	if (!controllerRef.current) {
		const query = readRecoveryListQuery(globalThis.location?.search ?? '');
		controllerRef.current = new RecoveriesController(undefined, {
			...query,
			delivery: query.delivery ?? 'confirmed',
		});
	}
	const [state, setState] = useState(controllerRef.current.state);

	useEffect(() => {
		const controller = controllerRef.current;
		const unsubscribe = controller.subscribe(setState);
		controller.setActive(true);
		return () => {
			unsubscribe();
			controller.setActive(false);
		};
	}, []);

	return {
		state,
		refresh: () => controllerRef.current.refresh(),
		applyFilters: (filters) => controllerRef.current.applyFilters(filters),
		clearFilters: () => controllerRef.current.clearFilters(),
		selectDelivery: (delivery) =>
			controllerRef.current.selectDelivery(delivery),
		goToPage: (page) => controllerRef.current.goToPage(page),
	};
}
