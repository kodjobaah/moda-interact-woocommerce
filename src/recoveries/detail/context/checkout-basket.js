import { createElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { formatDetailMoney } from '../recovery-detail-presentation';

/** Persisted snapshot, not live WooCommerce catalogue/pricing. */
export function CheckoutBasket({ basket }) {
	return createElement(
		'section',
		{
			className: 'moda-recovery-detail__basket',
			'aria-label': __('Checkout basket', 'modainteract'),
		},
		createElement(
			'div',
			{ className: 'moda-recovery-detail__basket-total' },
			createElement(
				'span',
				null,
				__('Saved recovery total', 'modainteract')
			),
			createElement(
				'strong',
				null,
				formatDetailMoney(basket?.recoveryTotal) ||
					__('Not available', 'modainteract')
			)
		),
		basket?.items?.length
			? createElement(
					'p',
					{ className: 'moda-recovery-detail__basket-notice' },
					__(
						'Basket saved when this recovery was detected. Prices are not live.',
						'modainteract'
					)
				)
			: null,
		!basket?.items?.length
			? createElement(
					'p',
					null,
					__('Saved checkout items unavailable.', 'modainteract')
				)
			: createElement(
					'ul',
					{ className: 'moda-recovery-detail__basket-items' },
					...basket.items.map((item, index) =>
						createElement(
							'li',
							{ key: index },
							item.imageUrl
								? createElement('img', {
										src: item.imageUrl,
										alt: '',
										loading: 'lazy',
										width: 48,
										height: 48,
									})
								: null,
							createElement(
								'div',
								{
									className:
										'moda-recovery-detail__basket-product',
								},
								createElement(
									'strong',
									{ dir: 'auto' },
									item.title ||
										__('Item unavailable', 'modainteract')
								),
								item.variantTitle
									? createElement(
											'p',
											{ dir: 'auto' },
											item.variantTitle
										)
									: null,
								createElement(
									'p',
									null,
									__('Quantity', 'modainteract'),
									': ',
									item.quantity ??
										__('Unavailable', 'modainteract')
								),
								formatDetailMoney(item.lineTotal)
									? createElement(
											'p',
											null,
											__('Line total', 'modainteract'),
											': ',
											formatDetailMoney(item.lineTotal)
										)
									: null
							),
							formatDetailMoney(item.unitPrice)
								? createElement(
										'div',
										{
											className:
												'moda-recovery-detail__basket-price',
										},
										createElement(
											'span',
											null,
											__('Unit price', 'modainteract')
										),
										createElement(
											'strong',
											null,
											formatDetailMoney(item.unitPrice)
										)
									)
								: null
						)
					)
				),
		basket?.unavailableReason
			? createElement(
					'p',
					{ role: 'status' },
					__(
						'Some saved checkout details are unavailable.',
						'modainteract'
					)
				)
			: null
	);
}
