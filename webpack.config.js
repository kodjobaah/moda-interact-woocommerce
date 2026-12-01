const defaultConfig = require('@wordpress/scripts/config/webpack.config');
const WooCommerceDependencyExtractionWebpackPlugin = require('@woocommerce/dependency-extraction-webpack-plugin');

module.exports = {
	...defaultConfig,
	entry: {
		index: './src/index.js',
		'checkout-outreach-choice': './src/checkout-outreach-choice.js',
	},
	// The merchant admin bundle includes all management screens and both LTR
	// and RTL stylesheets. Keep warnings enabled with bounded admin budgets.
	// The production package separately enforces a smaller checkout budget.
	performance: {
		...defaultConfig.performance,
		maxAssetSize: 384 * 1024,
		maxEntrypointSize: 512 * 1024,
		hints: defaultConfig.mode === 'production' ? 'warning' : false,
	},
	plugins: [
		...defaultConfig.plugins.filter(
			(plugin) =>
				plugin.constructor.name !== 'DependencyExtractionWebpackPlugin'
		),
		new WooCommerceDependencyExtractionWebpackPlugin(),
	],
};
