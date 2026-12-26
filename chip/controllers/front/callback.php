<?php
/**
 * CHIP for PrestaShop - Callback controller.
 *
 * Receives the CHIP webhook (success_callback) with the X-Signature header, and
 * is also the success/failure/cancel redirect target. Handles order validation
 * idempotently (no double validateOrder) and redirects the customer to the
 * order-confirmation page (or back to the order page on failure).
 *
 * @author CHIPAsia
 * @license http://opensource.org/licenses/osl-3.0.php Open Software License (OSL 3.0)
 */

declare(strict_types=1);

if (!defined('_PS_VERSION_')) {
    exit;
}

class ChipCallbackModuleFrontController extends ModuleFrontController
{
    public $ssl = true;

    /**
     * Verify the webhook signature (X-Signature) against the raw body.
     * Falls back to GET /purchases/{id}/ when the header is missing or invalid.
     *
     * @return array|false payment data, or false
     */
    protected function getPaymentData(): array|false
    {
        $chip = $this->module->getApi();

        $content = file_get_contents('php://input');
        if ($content === false) {
            $content = '';
        }
        $signature = (string) ($_SERVER['HTTP_X_SIGNATURE'] ?? '');

        // Prefer the signed payload; when the signature is missing or fails,
        // fall back to the purchase id (cookie -> query -> webhook body) and
        // fetch the actual status from the API.
        if ($signature !== '' && $chip->verifySignature($content, $signature)) {
            $payment = json_decode($content, true);
            if (is_array($payment) && !empty($payment['id'])) {
                return $payment;
            }
        } elseif ($signature !== '') {
            PrestaShopLogger::addLog(
                'CHIP: callback signature verification failed - falling back to API',
                2,
                null,
                'ChipCallback',
                null,
                true
            );
        }

        $payment_id = (string) $this->context->cookie->chip_payment_id;
        if ($payment_id === '') {
            $payment_id = (string) Tools::getValue('payment_id', '');
        }
        if ($payment_id === '') {
            $payment_id = (string) Tools::getValue('id', '');
        }
        if ($payment_id === '' && $content !== '') {
            $body = json_decode($content, true);
            if (is_array($body) && !empty($body['id'])) {
                $payment_id = (string) $body['id'];
            }
        }

        // Fallback: fetch the actual status from the API.
        if ($payment_id !== '') {
            $payment = $chip->getPurchase($payment_id);
            if (is_array($payment) && !empty($payment['id'])) {
                return $payment;
            }
        }

        return false;
    }

    /**
     * Acquire a MySQL advisory lock for the cart.
     *
     * @param int $id_cart Cart id.
     * @return bool true when the lock was acquired
     */
    protected function acquireCartLock(int $id_cart): bool
    {
        $lock_name = 'chip_cart_' . $id_cart;
        $result = Db::getInstance()->getValue(
            "SELECT GET_LOCK('" . pSQL($lock_name) . "', 10)",
            false
        );

        return (string) $result === '1';
    }

    /**
     * Release the MySQL advisory lock for the cart.
     *
     * @param int $id_cart Cart id.
     */
    protected function releaseCartLock(int $id_cart): void
    {
        $lock_name = 'chip_cart_' . $id_cart;
        Db::getInstance()->getValue(
            "SELECT RELEASE_LOCK('" . pSQL($lock_name) . "')",
            false
        );
    }

    /**
     * Validate the order for a paid purchase (idempotent - never double validate).
     *
     * @return bool true when validated (or already validated)
     */
    protected function validatePaidOrder(int $id_cart, float $total_paid, string $purchase_id): bool
    {
        if ($id_cart <= 0) {
            return false;
        }

        if (!$this->acquireCartLock($id_cart)) {
            PrestaShopLogger::addLog('CHIP: could not acquire lock for cart ' . $id_cart, 3, null, 'Cart', $id_cart, true);

            return false;
        }

        try {
            // Idempotency: an order for this cart already exists -> skip validateOrder.
            $existing_id = (int) Order::getIdByCartId($id_cart);
            if ($existing_id > 0) {
                $existing_order = new Order($existing_id);
                if (!Validate::isLoadedObject($existing_order) || $existing_order->module !== $this->module->name) {
                    PrestaShopLogger::addLog('CHIP: existing order ' . $existing_id . ' for cart ' . $id_cart . ' is not a CHIP order', 3, null, 'Cart', $id_cart, true);

                    return false;
                }
                PrestaShopLogger::addLog(
                    'CHIP: order ' . $existing_id . ' already exists for cart ' . $id_cart . ' - skip validateOrder',
                    1,
                    null,
                    'Cart',
                    $id_cart,
                    true
                );

                return true;
            }

            $cart = new Cart($id_cart);
            if (!Validate::isLoadedObject($cart) || !(int) $cart->id_customer) {
                PrestaShopLogger::addLog('CHIP: cannot load cart ' . $id_cart . ' for validation', 3, null, 'Cart', $id_cart, true);

                return false;
            }

            $customer = new Customer((int) $cart->id_customer);
            $secure_key = Validate::isLoadedObject($customer) ? $customer->secure_key : false;

            try {
                $this->module->validateOrder(
                    $id_cart,
                    (int) Configuration::get('PS_OS_PAYMENT'),
                    $total_paid,
                    $this->module->displayName,
                    null,
                    ['transaction_id' => $purchase_id],
                    null,
                    false,
                    $secure_key
                );
            } catch (Exception $e) {
                PrestaShopLogger::addLog(
                    'CHIP: validateOrder failed for cart ' . $id_cart . ': ' . $e->getMessage(),
                    3,
                    null,
                    'Cart',
                    $id_cart,
                    true
                );

                return false;
            }

            PrestaShopLogger::addLog(
                'CHIP: order validated for cart ' . $id_cart . ' (purchase ' . $purchase_id . ')',
                1,
                null,
                'Cart',
                $id_cart,
                true
            );

            return true;
        } finally {
            $this->releaseCartLock($id_cart);
        }
    }

    /**
     * Extract the purchase reference so the callback can be bound to the cart.
     *
     * @param array $payment
     */
    protected function getPaymentReference(array $payment): string
    {
        if (isset($payment['reference']) && $payment['reference'] !== '') {
            return (string) $payment['reference'];
        }
        if (isset($payment['purchase']['reference'])) {
            return (string) $payment['purchase']['reference'];
        }

        return '';
    }

    /**
     * Read the CHIP brand id from the callback payload.
     *
     * @param array $payment
     */
    protected function getPaymentBrand(array $payment): string
    {
        if (isset($payment['brand_id']) && is_scalar($payment['brand_id'])) {
            return trim((string) $payment['brand_id']);
        }

        return '';
    }

    /**
     * Bind a paid CHIP payload to the local cart: brand, currency and amount.
     *
     * @param array $payment
     */
    protected function validatePaymentForCart(array $payment, Cart $cart): bool
    {
        $configured_brand = trim((string) Configuration::get('CHIP_BRAND_ID'));
        $payment_brand = $this->getPaymentBrand($payment);
        if ($configured_brand === '' || $payment_brand === '' || strtolower($configured_brand) !== strtolower($payment_brand)) {
            PrestaShopLogger::addLog(
                'CHIP: brand mismatch - payment ' . (isset($payment['id']) ? (string) $payment['id'] : '') . ' for brand ' . $payment_brand,
                3,
                null,
                'Cart',
                (int) $cart->id,
                true
            );

            return false;
        }

        $currency = new Currency((int) $cart->id_currency);
        $cart_currency = Validate::isLoadedObject($currency) ? strtoupper((string) $currency->iso_code) : '';
        $cart_total_sen = (int) round((float) $cart->getOrderTotal(true, Cart::BOTH) * 100);
        if ($cart_currency === '' || $cart_total_sen <= 0) {
            PrestaShopLogger::addLog('CHIP: invalid cart currency or total for cart ' . (int) $cart->id, 3, null, 'Cart', (int) $cart->id, true);

            return false;
        }

        $purchase = (isset($payment['purchase']) && is_array($payment['purchase'])) ? $payment['purchase'] : [];
        $paid_currency = (isset($purchase['currency']) && is_scalar($purchase['currency'])) ? strtoupper(trim((string) $purchase['currency'])) : '';
        if ($paid_currency === '' || $paid_currency !== $cart_currency) {
            PrestaShopLogger::addLog(
                'CHIP: currency mismatch - payment ' . $paid_currency . ', cart ' . $cart_currency . ' for cart ' . (int) $cart->id,
                3,
                null,
                'Cart',
                (int) $cart->id,
                true
            );

            return false;
        }

        $candidate_totals = [];
        foreach (['total_override', 'total'] as $field) {
            if (isset($purchase[$field]) && is_numeric($purchase[$field])) {
                $candidate_totals[] = (int) round((float) $purchase[$field]);
            }
        }
        if ($candidate_totals === [] || !in_array($cart_total_sen, $candidate_totals, true)) {
            PrestaShopLogger::addLog(
                'CHIP: amount mismatch - payment ' . implode(',', $candidate_totals) . ', cart ' . $cart_total_sen . ' for cart ' . (int) $cart->id,
                3,
                null,
                'Cart',
                (int) $cart->id,
                true
            );

            return false;
        }

        return true;
    }

    public function postProcess(): void
    {
        $id_cart = (int) Tools::getValue('id_cart', 0);
        if (!$id_cart) {
            $id_cart = (int) $this->context->cookie->chip_purchase_cart;
        }

        $payment = $this->getPaymentData();

        if ($payment === false) {
            PrestaShopLogger::addLog('CHIP: callback with no valid payment data (cart ' . $id_cart . ')', 3, null, 'Cart', $id_cart, true);
            $this->context->cookie->chip_payment_error = $this->module->l('Payment could not be verified. Please contact support.');
            $this->context->cookie->write();
            Tools::redirect($this->context->link->getPageLink('order', true));

            return;
        }

        $purchase_id = (isset($payment['id']) && is_scalar($payment['id'])) ? (string) $payment['id'] : '';
        if ($purchase_id === '') {
            PrestaShopLogger::addLog('CHIP: callback with empty purchase id (cart ' . $id_cart . ')', 3, null, 'Cart', $id_cart, true);
            $this->context->cookie->chip_payment_error = $this->module->l('Payment could not be verified. Please contact support.');
            $this->context->cookie->write();
            Tools::redirect($this->context->link->getPageLink('order', true));

            return;
        }
        $status = (string) ($payment['status'] ?? '');

        // Security: the purchase must reference the cart being validated.
        $payment_reference = $this->getPaymentReference($payment);
        if ($id_cart <= 0 || $payment_reference === '' || $payment_reference !== (string) $id_cart) {
            PrestaShopLogger::addLog(
                'CHIP: reference mismatch - payment ' . $purchase_id . ' is for reference ' . $payment_reference . ', cart ' . $id_cart,
                3,
                null,
                'Cart',
                $id_cart,
                true
            );
            $this->context->cookie->chip_payment_error = $this->module->l('Payment could not be verified. Please contact support.');
            $this->context->cookie->write();
            Tools::redirect($this->context->link->getPageLink('order', true));

            return;
        }

        if ($status === 'paid') {
            $cart = new Cart($id_cart);
            if (!Validate::isLoadedObject($cart) || !$this->validatePaymentForCart($payment, $cart)) {
                $this->context->cookie->chip_payment_error = $this->module->l('Payment could not be verified. Please contact support.');
                $this->context->cookie->write();
                Tools::redirect($this->context->link->getPageLink('order', true));

                return;
            }
            $total_paid = (float) $cart->getOrderTotal(true, Cart::BOTH);

            if (!$this->validatePaidOrder($id_cart, $total_paid, $purchase_id)) {
                $this->context->cookie->chip_payment_error = $this->module->l('Payment received but the order could not be confirmed. Please contact support.');
                $this->context->cookie->write();
                Tools::redirect($this->context->link->getPageLink('order', true));

                return;
            }

            $id_order = (int) Order::getIdByCartId($id_cart);
            $secure_key = '';
            $order_owner = 0;
            if ($id_order > 0) {
                $order = new Order($id_order);
                if (Validate::isLoadedObject($order)) {
                    $secure_key = (string) $order->secure_key;
                    $order_owner = (int) $order->id_customer;
                }
            }

            // Clear session purchase markers.
            unset($this->context->cookie->chip_payment_id);
            unset($this->context->cookie->chip_purchase_cart);
            unset($this->context->cookie->chip_purchase_total);
            $this->context->cookie->write();

            $current_customer = (int) $this->context->customer->id;
            if (!$this->context->customer->isLogged(true) || $current_customer <= 0 || $current_customer !== $order_owner || $secure_key === '') {
                $reason = 'requester is not the logged-in order customer';
                if (!$this->context->customer->isLogged(true)) {
                    $reason = 'requester is not logged in';
                } elseif ($current_customer <= 0 || $current_customer !== $order_owner) {
                    $reason = 'requester is not the order customer';
                } elseif ($secure_key === '') {
                    $reason = 'order secure_key unavailable';
                }
                PrestaShopLogger::addLog(
                    'CHIP: order-confirmation redirect skipped for cart ' . $id_cart . ' - ' . $reason,
                    1,
                    null,
                    'Cart',
                    $id_cart,
                    true
                );
                Tools::redirect($this->context->link->getPageLink('order', true));

                return;
            }

            Tools::redirect(
                $this->context->link->getPageLink(
                    'order-confirmation',
                    true,
                    null,
                    'id_cart=' . (int) $id_cart . '&id_module=' . (int) $this->module->id . '&key=' . $secure_key
                )
            );

            return;
        }

        PrestaShopLogger::addLog(
            'CHIP: callback status ' . $status . ' for cart ' . $id_cart . ' (purchase ' . $purchase_id . ')',
            1,
            null,
            'Cart',
            $id_cart,
            true
        );

        // Not paid -> send the customer back to the payment step with an error.
        $this->context->cookie->chip_payment_error = $this->module->l('The payment was not completed. Please try again.');
        $this->context->cookie->write();
        Tools::redirect($this->context->link->getPageLink('order', true));
    }

    public function initContent(): void
    {
        parent::initContent();
    }
}
