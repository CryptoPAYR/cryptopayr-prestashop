<?php
/** Creates the CryptoPayr payment for the current cart and redirects to checkout. */
class CryptoPayrRedirectModuleFrontController extends ModuleFrontController
{
    public function postProcess()
    {
        $cart = $this->context->cart;
        if (!$cart->id_customer || !$cart->id_address_delivery || !$cart->id_address_invoice || !$this->module->active) {
            Tools::redirect('index.php?controller=order&step=1');
        }

        $customer = new Customer($cart->id_customer);
        $currency = new Currency($cart->id_currency);
        $total = (float) $cart->getOrderTotal(true, Cart::BOTH);

        $apiBase = rtrim(Configuration::get('CRYPTOPAYR_API_BASE') ?: 'https://cryptopayr.com', '/');
        $apiKey = Configuration::get('CRYPTOPAYR_API_KEY');

        $payload = json_encode(array(
            'amount'      => $total,
            'currency'    => $currency->iso_code,
            'metadata'    => (string) $cart->id,
            'webhook_url' => $this->context->link->getModuleLink($this->module->name, 'webhook', array(), true),
            'success_url' => $this->context->link->getPageLink('order-confirmation', true, null, array(
                'id_cart'   => (int) $cart->id,
                'id_module' => (int) $this->module->id,
                'key'       => $customer->secure_key,
            )),
        ));

        $ch = curl_init($apiBase . '/api/v1/payment/create');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array('Authorization: Bearer ' . $apiKey, 'Content-Type: application/json'));
        $res = json_decode(curl_exec($ch), true);
        curl_close($ch);

        if (!empty($res['data']['checkout_url'])) {
            Tools::redirect($res['data']['checkout_url']);
        }
        $this->errors[] = $this->module->l('Could not start the crypto checkout. Please try again.');
        $this->redirectWithNotifications('index.php?controller=order&step=1');
    }
}
