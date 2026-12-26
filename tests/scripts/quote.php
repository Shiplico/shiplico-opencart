<?php
// Fills a cart, then asks for the shipping methods, as the checkout does.
$input = json_decode(getenv('SHIPLICO_INPUT'), true);

$session = new \Opencart\System\Library\Session($config->get('session_engine'), $registry);
$session->start(str_repeat('0', 26));
$session->data = ['currency' => $config->get('config_currency')];
$registry->set('session', $session);
$registry->set('request', new \Opencart\System\Library\Request());
$registry->set('customer', new \Opencart\System\Library\Cart\Customer($registry));
$registry->set('currency', new \Opencart\System\Library\Cart\Currency($registry));
$registry->set('tax', new \Opencart\System\Library\Cart\Tax($registry));
$registry->set('weight', new \Opencart\System\Library\Cart\Weight($registry));
$registry->set('length', new \Opencart\System\Library\Cart\Length($registry));
$registry->set('cart', new \Opencart\System\Library\Cart\Cart($registry));

$registry->get('cart')->clear();

foreach ($input['products'] as $product) {
	$registry->get('cart')->add($product['product_id'], $product['quantity']);
}

$loader->model('checkout/shipping_method');

$methods = $registry->get('model_checkout_shipping_method')->getMethods($input['address']);

$registry->get('cart')->clear();

echo 'RESULT ' . json_encode($methods['shiplico'] ?? null) . "\n";
