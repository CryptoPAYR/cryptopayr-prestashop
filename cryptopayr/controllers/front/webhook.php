<?php
/** Validates the order from a signed CryptoPayr webhook. */
class CryptoPayrWebhookModuleFrontController extends ModuleFrontController
{
    public function initContent()
    {
        parent::initContent();

        $raw = file_get_contents('php://input');
        $sig = isset($_SERVER['HTTP_X_CRYPTOPAYR_SIGNATURE']) ? $_SERVER['HTTP_X_CRYPTOPAYR_SIGNATURE'] : '';
        $apiKey = Configuration::get('CRYPTOPAYR_API_KEY');

        if (!$sig || !hash_equals(hash_hmac('sha256', $raw, $apiKey), $sig)) {
            header('HTTP/1.1 400 Bad Request');
            die('bad signature');
        }

        $event = json_decode($raw, true);
        $cartId = isset($event['metadata']) ? (int) $event['metadata'] : 0;
        $cart = $cartId ? new Cart($cartId) : null;

        if ($cart && Validate::isLoadedObject($cart)
            && strtoupper(isset($event['status']) ? $event['status'] : '') === 'COMPLETED'
            && !Order::getIdByCartId($cartId)) {
            // The paid amount/currency must match the cart before the order is validated.
            $total = (float) $cart->getOrderTotal(true, Cart::BOTH);
            $currency = new Currency($cart->id_currency);
            $paidAmount = isset($event['amount']) ? (float) $event['amount'] : 0;
            $paidCurrency = isset($event['currency']) ? strtoupper((string) $event['currency']) : '';
            if ($paidCurrency !== strtoupper($currency->iso_code) || $paidAmount < $total - 0.01) {
                header('HTTP/1.1 400 Bad Request');
                die('amount mismatch');
            }
            // A payment CryptoPayr accepted under the merchant's underpayment
            // tolerance still arrives as COMPLETED, with `amount` = the order
            // total. `underpaid` / `amount_paid` say what really arrived;
            // absent (older payments, customer credit) means paid in full.
            $tid = isset($event['tid']) ? preg_replace('/[^A-Za-z0-9_\-]/', '', (string) $event['tid']) : '';
            $underpaid = !empty($event['underpaid']) && filter_var($event['underpaid'], FILTER_VALIDATE_BOOLEAN);
            $received = isset($event['amount_paid']) && is_numeric($event['amount_paid']) ? (float) $event['amount_paid'] : $total;
            $iso = strtoupper($currency->iso_code);

            $state = (int) Configuration::get('PS_OS_PAYMENT');
            $message = null;
            if ($underpaid && !Configuration::get('CRYPTOPAYR_COMPLETE_UNDERPAID')) {
                $state = $this->module->getUnderpaidStateId() ?: (int) Configuration::get('PS_OS_ERROR');
                $message = sprintf(
                    'CryptoPayr: paid short. Received %s of %s %s (%s). Not completed: collect the rest or refund, then complete the order yourself.',
                    number_format($received, 2, '.', ''),
                    number_format($total, 2, '.', ''),
                    $iso,
                    $tid
                );
            } elseif ($underpaid) {
                $message = sprintf(
                    'CryptoPayr payment confirmed, paid short: received %s of %s %s (%s).',
                    number_format($received, 2, '.', ''),
                    number_format($total, 2, '.', ''),
                    $iso,
                    $tid
                );
            }

            // The order only exists once this runs, and the check above skips a
            // cart that already has one, so a re-sent webhook changes nothing.
            $customer = new Customer($cart->id_customer);
            $this->module->validateOrder(
                $cartId,
                $state,
                $total,
                $this->module->displayName,
                $message,
                $tid !== '' ? array('transaction_id' => $tid) : array(),
                (int) $cart->id_currency,
                false,
                $customer->secure_key
            );
        }

        die('OK');
    }
}
