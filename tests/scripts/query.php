<?php
// Runs queries in the database of the shop, and gives the rows of the last one.
foreach (json_decode(getenv('SHIPLICO_INPUT'), true)['sql'] as $sql) {
	$result = $registry->get('db')->query($sql);
}

echo 'RESULT ' . json_encode($result->rows ?? []) . "\n";
