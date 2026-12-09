<?php
/**
 * Optional capability: fulfilment cost estimate before sending an order.
 *
 * @package Wareferry\Quivo
 */

namespace Wareferry\Quivo\Core\Fulfilment;

use Wareferry\Quivo\Core\Fulfilment\Dto\CostEstimate;
use Wareferry\Quivo\Core\Fulfilment\Dto\OutboundOrderRequest;

defined( 'ABSPATH' ) || exit;

/**
 * Implemented by clients whose fulfiller quotes what an outbound order would cost.
 */
interface EstimatesCostInterface {

	/**
	 * What sending this order would cost, as the fulfiller quotes it now.
	 *
	 * @param OutboundOrderRequest $request The order, as it would be sent.
	 * @throws ApiException When the call fails.
	 */
	public function estimate_cost( OutboundOrderRequest $request ): CostEstimate;
}
