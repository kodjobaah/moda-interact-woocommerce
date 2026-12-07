export function safeRecoveryMessageUrl(value, image = false) {
	if (
		typeof value !== 'string' ||
		value.length > 16384 ||
		/[\s\\]/u.test(value)
	) {
		return false;
	}
	try {
		const url = new URL(value);
		return (
			(url.protocol === 'https:' ||
				(!image && url.protocol === 'http:')) &&
			!url.username &&
			!url.password
		);
	} catch {
		return false;
	}
}
