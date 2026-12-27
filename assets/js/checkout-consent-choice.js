// Keep the shopper's checkbox choice across navigation in this checkout tab.
// Store a selection identifier only. WordPress owns consent evidence.
(function () {
	'use strict';

	window.modaWooConsentChoice = (scope) => {
		const key = 'modaWooCheckoutConsentChoice';
		const canPersist =
			typeof scope === 'string' && /^[a-f0-9]{32}$/.test(scope);
		function readChoice() {
			if (!canPersist) return null;
			try {
				const saved = JSON.parse(window.sessionStorage.getItem(key));
				if (
					saved?.scope === scope &&
					(saved.selectionId === null ||
						(typeof saved.selectionId === 'string' &&
							/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/.test(
								saved.selectionId
							)))
				) {
					return saved;
				}
			} catch {
				// Storage is optional. The current page still honours clicks.
			}
			return null;
		}
		return {
			read() {
				return readChoice()?.selectionId ?? null;
			},
			hasChoice() {
				return readChoice() !== null;
			},
			write(selectionId) {
				if (!canPersist) return;
				try {
					window.sessionStorage.setItem(
						key,
						JSON.stringify({ scope, selectionId })
					);
				} catch {
					// Storage is optional. The current page still honours clicks.
				}
			},
		};
	};
})();
