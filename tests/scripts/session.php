<?php
// Puts an order in the session of a visitor, as the checkout does.
$input = json_decode(getenv('SHIPLICO_INPUT'), true);

$session = new \Opencart\System\Library\Session($config->get('session_engine'), $registry);
$session->start($input['id']);
$session->data['order_id'] = $input['order_id'];
$session->close();

echo 'RESULT ' . json_encode($session->data) . "\n";
