<?php
namespace Opencart\System\Library\Extension\Shiplico;
/**
 * Runs a task after the answer, so neither the buyer nor Shiplico waits for it.
 */
class Background {
	public static function run(callable $task): void {
		register_shutdown_function(static function() use ($task): void {
			ignore_user_abort(true);

			if (function_exists('fastcgi_finish_request')) {
				fastcgi_finish_request();
			} elseif (function_exists('litespeed_finish_request')) {
				litespeed_finish_request();
			}

			$task();
		});
	}
}
