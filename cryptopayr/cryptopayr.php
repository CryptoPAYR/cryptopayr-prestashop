<?php
/**
 * CryptoPayr — PrestaShop 1.7 / 8 payment module.
 * Redirects to the CryptoPayr hosted checkout and validates the order from a
 * signed webhook.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class CryptoPayr extends PaymentModule
{
    public function __construct()
    {
        $this->name = 'cryptopayr';
        $this->tab = 'payments_gateways';
        $this->version = '1.1.0';
        $this->author = 'CryptoPayr';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = array('min' => '1.7', 'max' => _PS_VERSION_);
        $this->controllers = array('redirect', 'webhook');
        $this->currencies = true;
        $this->bootstrap = true;

        parent::__construct();

        $this->displayName = $this->l('CryptoPayr');
        $this->description = $this->l('Accept Bitcoin, Ethereum, USDT, USDC and 110+ cryptocurrencies via CryptoPayr.');
        $this->confirmUninstall = $this->l('Are you sure you want to uninstall CryptoPayr?');
    }

    public function install()
    {
        return parent::install()
            && $this->registerHook('paymentOptions')
            && $this->registerHook('paymentReturn')
            && Configuration::updateValue('CRYPTOPAYR_API_BASE', 'https://cryptopayr.com')
            && Configuration::updateValue('CRYPTOPAYR_COMPLETE_UNDERPAID', 0)
            && $this->getUnderpaidStateId() > 0;
    }

    public function uninstall()
    {
        Configuration::deleteByName('CRYPTOPAYR_API_KEY');
        Configuration::deleteByName('CRYPTOPAYR_API_BASE');
        Configuration::deleteByName('CRYPTOPAYR_COMPLETE_UNDERPAID');
        // The order state stays: orders already in it still need a name.
        return parent::uninstall();
    }

    /** Simple settings page: API key, base URL, underpaid handling. */
    public function getContent()
    {
        $out = '';
        if (Tools::isSubmit('submit' . $this->name)) {
            Configuration::updateValue('CRYPTOPAYR_API_KEY', trim(Tools::getValue('CRYPTOPAYR_API_KEY')));
            Configuration::updateValue('CRYPTOPAYR_API_BASE', rtrim(Tools::getValue('CRYPTOPAYR_API_BASE'), '/'));
            Configuration::updateValue('CRYPTOPAYR_COMPLETE_UNDERPAID', Tools::getValue('CRYPTOPAYR_COMPLETE_UNDERPAID') ? 1 : 0);
            $out .= $this->displayConfirmation($this->l('Settings updated'));
        }
        $key = Tools::safeOutput(Configuration::get('CRYPTOPAYR_API_KEY'));
        $base = Tools::safeOutput(Configuration::get('CRYPTOPAYR_API_BASE'));
        $completeUnderpaid = (bool) Configuration::get('CRYPTOPAYR_COMPLETE_UNDERPAID');
        $out .= '<form method="post"><h3>CryptoPayr</h3>'
            . '<p><label>API key (sk_live_…)</label><br><input type="text" name="CRYPTOPAYR_API_KEY" value="' . $key . '" size="60"></p>'
            . '<p><label>API base URL</label><br><input type="text" name="CRYPTOPAYR_API_BASE" value="' . $base . '" size="60"></p>'
            . '<p><label><input type="checkbox" name="CRYPTOPAYR_COMPLETE_UNDERPAID" value="1"' . ($completeUnderpaid ? ' checked' : '') . '> '
            . $this->l('Complete underpaid orders') . '</label><br><small>'
            . $this->l('Off (recommended): a payment accepted short, within your CryptoPayr underpayment tolerance, creates the order in the "Paid short - review (CryptoPayr)" state with the amount received in a private message, so nothing ships until you decide. On: the order is created as paid, with the amount received in the message.')
            . '</small></p>'
            . '<button type="submit" name="submit' . $this->name . '" class="btn btn-default">' . $this->l('Save') . '</button></form>';
        return $out;
    }

    /**
     * The order state an underpaid order is created in: not paid, not
     * logable (so no payment is recorded), no customer email. Created on
     * install, or on first use for a store that upgraded without reinstalling.
     */
    public function getUnderpaidStateId()
    {
        $id = (int) Configuration::get('CRYPTOPAYR_OS_UNDERPAID');
        if ($id > 0) {
            $state = new OrderState($id);
            if (Validate::isLoadedObject($state) && empty($state->deleted)) {
                return $id;
            }
        }

        $state = new OrderState();
        $state->name = array();
        foreach (Language::getLanguages(false) as $lang) {
            $state->name[(int) $lang['id_lang']] = 'Paid short - review (CryptoPayr)';
        }
        $state->module_name = $this->name;
        $state->color = '#FF8C00';
        $state->send_email = false;
        $state->hidden = false;
        $state->delivery = false;
        $state->logable = false;
        $state->invoice = false;
        $state->paid = false;
        $state->shipped = false;
        $state->unremovable = true;
        try {
            if ($state->add()) {
                Configuration::updateValue('CRYPTOPAYR_OS_UNDERPAID', (int) $state->id);
                return (int) $state->id;
            }
        } catch (Exception $e) {
            // Fall through to the stock "payment error" state below.
        }
        return 0;
    }

    public function hookPaymentOptions($params)
    {
        if (!$this->active) {
            return array();
        }
        $option = new \PrestaShop\PrestaShop\Core\Payment\PaymentOption();
        $option->setCallToActionText($this->l('Pay with cryptocurrency'))
            ->setAction($this->context->link->getModuleLink($this->name, 'redirect', array(), true))
            ->setAdditionalInformation($this->l('Bitcoin, Ethereum, USDT, USDC and more.'));
        return array($option);
    }

    public function hookPaymentReturn($params)
    {
        if (!$this->active) {
            return '';
        }
        return $this->l('Thank you — your crypto payment is being confirmed. Your order will update automatically.');
    }
}
