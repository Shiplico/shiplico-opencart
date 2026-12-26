<?php
// Starts the test shop and a server that replaces the API of Shiplico, then installs the extension as a merchant does.
require __DIR__ . '/../vendor/autoload.php';

foreach (['127.0.0.1:18080 -t .cache/shop/upload', '127.0.0.1:18081 tests/api.php'] as $server) {
	$process = proc_open('exec ' . PHP_BINARY . ' -S ' . $server, [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, dirname(__DIR__));

	register_shutdown_function(static fn() => proc_terminate($process));

	[$host, $port] = explode(':', strtok($server, ' '));

	for ($i = 0; $i < 100 && !@fsockopen($host, (int)$port); $i++) {
		usleep(50000);
	}
}

Shop::logIn();
Shop::install();

file_put_contents(__DIR__ . '/../.cache/shop/upload/system/storage/logs/error.log', '');
