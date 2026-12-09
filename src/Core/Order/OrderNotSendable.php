<?php
/**
 * Raised when an order cannot be turned into an outbound order.
 *
 * @package Wareferry\Huboo
 */

namespace Wareferry\Huboo\Core\Order;

use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * A local problem (no lines, missing SKU, missing settings): fixable in the store, never sent.
 * The message is translated and meant for the shop manager.
 */
final class OrderNotSendable extends RuntimeException {
}
