<?php
// Buys the given products, then pays the order, as the checkout does.
$input = json_decode(getenv('SHIPLICO_INPUT'), true);

$loader->model('checkout/order');

$address = [
	'address_id'     => 0,
	'firstname'      => 'Alix',
	'lastname'       => 'O&#039;Example',
	'company'        => '',
	'address_1'      => '1 Test Street',
	'address_2'      => '',
	'city'           => 'Austin',
	'postcode'       => '78701',
	'country'        => 'United States',
	'country_id'     => 223,
	'zone'           => 'Texas',
	'zone_id'        => 3669,
	'address_format' => '',
	'custom_field'   => [],
	'method'         => ['name' => 'Method', 'code' => 'test.test']
];

$order = [
	'subscription_id'   => 0,
	'invoice_prefix'    => 'INV-',
	'store_id'          => 0,
	'store_name'        => 'Test',
	'store_url'         => 'http://127.0.0.1:18080/',
	'customer_id'       => 0,
	'customer_group_id' => 1,
	'firstname'         => 'Alix',
	'lastname'          => 'Example',
	'email'             => 'buyer@example.com',
	'telephone'         => '+15125550100',
	'comment'           => '',
	'total'             => 10,
	'affiliate_id'      => 0,
	'commission'        => 0,
	'marketing_id'      => 0,
	'tracking'          => '',
	'language_id'       => 1,
	'language_code'     => 'en-gb',
	'currency_id'       => 2,
	'currency_code'     => 'USD',
	'currency_value'    => 1,
	'ip'                => '127.0.0.1',
	'forwarded_ip'      => '',
	'user_agent'        => '',
	'accept_language'   => '',
	'products'          => [],
	'totals'            => []
];

foreach ($address as $key => $value) {
	$order['payment_' . $key] = $value;
	$order['shipping_' . $key] = $value;
}

$order['shipping_method'] = $input['method'];

foreach ($input['products'] as $product) {
	$order['products'][] = $product + [
		'master_id'    => 0,
		'name'         => 'Product',
		'model'        => 'product',
		'price'        => 10,
		'total'        => 10,
		'tax'          => 0,
		'reward'       => 0,
		'option'       => [],
		'subscription' => []
	];
}

$order_id = $registry->get('model_checkout_order')->addOrder($order);

$registry->get('model_checkout_order')->addHistory($order_id, $input['status']);

echo 'RESULT ' . $order_id . "\n";
