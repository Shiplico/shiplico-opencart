<?php
namespace Opencart\Catalog\Controller\Extension\Shiplico\Module;

use Opencart\System\Library\Extension\Shiplico\Background;
use Opencart\System\Library\Extension\Shiplico\Queue;
use Opencart\System\Library\Extension\Shiplico\Webhook as Message;
/**
 * Listens to the orders, to the scheduled tasks and to Shiplico.
 */
class Shiplico extends \Opencart\System\Engine\Controller {
	/**
	 * Puts an order in the queue when it is paid or changed.
	 *
	 * Called using catalog/model/checkout/order?addHistory/after and catalog/model/checkout/order?editOrder/after
	 *
	 * @param array<int, mixed> $args
	 */
	public function order(string &$route, array &$args, mixed &$output): void {
		$this->load->model('extension/shiplico/module/shiplico');

		if (!$this->config->get('module_shiplico_api_key') || !$this->model_extension_shiplico_module_shiplico->isWaiting((int)$args[0])) {
			return;
		}

		$queue = new Queue($this->registry);
		$queue->add((int)$args[0]);

		// A shop without scheduled tasks sends its late orders with the next one.
		Background::run(static fn() => $queue->send(5));
	}

	/**
	 * Tries again to send the orders that Shiplico did not receive.
	 */
	public function cron(int $cron_id, string $code, string $cycle, string $date_added, string $date_modified): void {
		(new Queue($this->registry))->send(100);

		$this->load->model('extension/shiplico/module/shiplico');

		$this->model_extension_shiplico_module_shiplico->announce();
	}

	/**
	 * Receives the tracking numbers.
	 */
	public function webhook(): void {
		$body = (string)file_get_contents('php://input');

		if (!Message::isSigned((string)$this->config->get('shiplico_webhook_secret'), $_SERVER, $body)) {
			// OpenCart does not send the headers of an empty answer.
			http_response_code(401);

			return;
		}

		$message = json_decode($body, true);
		$parcel = $message['data'] ?? [];

		// The number of a specimen does not exist at the carrier.
		if (in_array($message['type'] ?? '', Message::EVENTS) && empty($parcel['simulated']) && empty($parcel['isReturn'])) {
			$this->load->model('extension/shiplico/module/shiplico');

			$this->model_extension_shiplico_module_shiplico->saveParcel($message['type'], $parcel);

			// Shiplico waits for five seconds only, and the email to the buyer can take longer.
			$model = $this->model_extension_shiplico_module_shiplico;

			Background::run(static fn() => $model->announce());
		}

		http_response_code(204);
	}
}
