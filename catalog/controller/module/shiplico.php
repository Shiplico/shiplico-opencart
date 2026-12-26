<?php
namespace Opencart\Catalog\Controller\Extension\Shiplico\Module;

use Opencart\System\Library\Extension\Shiplico\Api;
use Opencart\System\Library\Extension\Shiplico\ApiException;
use Opencart\System\Library\Extension\Shiplico\Background;
use Opencart\System\Library\Extension\Shiplico\DeliveryModes;
use Opencart\System\Library\Extension\Shiplico\OrderData;
use Opencart\System\Library\Extension\Shiplico\Queue;
use Opencart\System\Library\Extension\Shiplico\Webhook as Message;
/**
 * Listens to the orders, to the scheduled tasks, to the buyers and to Shiplico.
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
	 * Adds the delivery modes to the shipping methods of the checkout.
	 *
	 * Called using catalog/model/checkout/shipping_method?getMethods/after
	 *
	 * @param array<int, mixed>    $args
	 * @param array<string, mixed> $output
	 */
	public function methods(string &$route, array &$args, mixed &$output): void {
		if (!$this->config->get('module_shiplico_api_key')) {
			return;
		}

		$this->load->model('extension/shiplico/module/shiplico');

		$quotes = $this->model_extension_shiplico_module_shiplico->getQuotes((array)$args[0]);

		if ($quotes) {
			$this->language->load('extension/shiplico/module/shiplico', 'shiplico');

			$output['shiplico'] = [
				'code'       => 'shiplico',
				'name'       => $this->language->get('shiplico_text_delivery'),
				'quote'      => $quotes,
				'sort_order' => 0,
				'error'      => false
			];
		}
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
	 * Reads the delivery modes again, in case a message of Shiplico did not arrive.
	 */
	public function cronModes(int $cron_id, string $code, string $cycle, string $date_added, string $date_modified): void {
		$this->refresh();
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

		if (($message['type'] ?? '') == DeliveryModes::EVENT) {
			Background::run(fn() => $this->refresh());

			http_response_code(204);

			return;
		}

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

	/**
	 * Remembers the order before OpenCart forgets it.
	 *
	 * Called using catalog/controller/checkout/success/before
	 *
	 * @param array<int, mixed> $args
	 */
	public function success(string &$route, array &$args): void {
		if (isset($this->session->data['order_id'])) {
			$this->session->data['shiplico_order_id'] = (int)$this->session->data['order_id'];
		}
	}

	/**
	 * Adds the map to the page that thanks the buyer.
	 *
	 * Called using catalog/view/common/success/before
	 *
	 * @param array<string, mixed> $data
	 */
	public function showSuccess(string &$route, array &$data): void {
		// Other pages use the same template.
		if (($this->request->get['route'] ?? '') == 'checkout/success' && !empty($this->session->data['shiplico_order_id'])) {
			$data['text_message'] = ($data['text_message'] ?? '') . $this->map((int)$this->session->data['shiplico_order_id']);
		}
	}

	/**
	 * Adds the map to the page of an order.
	 *
	 * Called using catalog/view/account/order_info/before
	 *
	 * @param array<string, mixed> $data
	 */
	public function showOrder(string &$route, array &$data): void {
		if (!empty($data['order_id'])) {
			$data['content_top'] = ($data['content_top'] ?? '') . $this->map((int)$data['order_id']);
		}
	}

	/**
	 * Gives the pickup points near the buyer, or saves the choice of the buyer.
	 */
	public function points(): void {
		$order_id = (int)($this->request->get['order_id'] ?? 0);

		$this->load->model('extension/shiplico/module/shiplico');

		$model = $this->model_extension_shiplico_module_shiplico;

		if (!$model->isBuyer($order_id)) {
			$this->answer([], 404);

			return;
		}

		$is_choice = $this->request->server['REQUEST_METHOD'] == 'POST';
		$order = $this->config->get('module_shiplico_api_key') && $model->canChoose($order_id) ? (new OrderData($this->registry))->build($order_id) : [];
		$choice = $model->getChoice($order_id);

		// Another extension can have its own points.
		if (!$order || (!$choice && isset($order['pickupPoint']))) {
			$this->answer(['status' => 'none'], $is_choice ? 409 : 200);

			return;
		}

		// Another site cannot send this type without the permission of the shop.
		$body = $is_choice && strpos($this->request->server['CONTENT_TYPE'] ?? '', 'application/json') === 0 ? json_decode((string)file_get_contents('php://input'), true) : [];
		$typed = $is_choice ? $body['postalCode'] ?? '' : html_entity_decode((string)($this->request->get['postalCode'] ?? ''), ENT_QUOTES, 'UTF-8');
		$postal_code = mb_substr(is_string($typed) ? trim($typed) : '', 0, 20) ?: ($order['recipient']['postalCode'] ?? '');

		try {
			$points = $this->search($order, $postal_code);
		} catch (ApiException $exception) {
			// The status 404 means that the delivery mode does not go to a pickup point.
			$this->answer(['status' => 'none'], $exception->getCode() == 404 && !$is_choice ? 200 : 503);

			return;
		}

		if (!$is_choice) {
			$this->answer(['status' => 'choice', 'points' => $points, 'postalCode' => $postal_code, 'chosen' => $choice['label'] ?? null]);

			return;
		}

		// The browser of the buyer sends the number, so it must be one of the real points.
		foreach ($points as $point) {
			if ($point['id'] === ($body['point'] ?? null)) {
				$this->choose($order_id, $point, $choice);

				return;
			}
		}

		$this->answer([], 422);
	}

	/**
	 * Reads the delivery modes again. A failure is not serious, because the old ones stay.
	 */
	private function refresh(): void {
		if (!$this->config->get('module_shiplico_api_key')) {
			return;
		}

		try {
			(new DeliveryModes($this->registry))->refresh(new Api($this->config->get('module_shiplico_api_key')));
		} catch (ApiException $exception) {
			$this->log->write('Shiplico does not give the delivery modes: ' . $exception->getMessage());
		}
	}

	/**
	 * Saves the point, then sends it to Shiplico if the order is paid.
	 *
	 * @param array<string, mixed>  $point
	 * @param array<string, string> $previous
	 */
	private function choose(int $order_id, array $point, array $previous): void {
		$model = $this->model_extension_shiplico_module_shiplico;
		$label = $point['name'] . ', ' . $point['address'];

		$model->saveChoice($order_id, ['point' => $point['id'], 'network' => $point['network'], 'label' => $label]);

		if ($model->isWaiting($order_id)) {
			$queue = new Queue($this->registry);
			$queue->add($order_id);

			if (!$queue->sendOne($order_id)) {
				// The parcel goes to the previous point.
				$model->saveChoice($order_id, $previous);

				$this->answer([], 409);

				return;
			}
		}

		$this->answer(['chosen' => $label]);
	}

	/**
	 * @param array<string, mixed> $order
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @throws ApiException
	 */
	private function search(array $order, string $postal_code): array {
		$recipient = $order['recipient'] ?? [];

		if ($postal_code === '' || empty($recipient['country'])) {
			return [];
		}

		$search = ['deliveryMode' => $order['deliveryMode'], 'country' => $recipient['country'], 'postalCode' => $postal_code];

		// The city belongs to the postal code of the order only.
		if ($postal_code === ($recipient['postalCode'] ?? '') && isset($recipient['city'])) {
			$search['city'] = $recipient['city'];
		}

		if (isset($order['weight'])) {
			$grams = OrderData::GRAMS[$order['weightUnit']];

			$search['weight'] = min(999999, (int)ceil(round($order['weight'] * $grams, 3)));
		}

		return array_map(static fn(array $point): array => [
			'id'        => (string)$point['id'],
			'network'   => (string)$point['network'],
			'name'      => (string)$point['name'],
			'address'   => $point['address'] . ', ' . $point['postalCode'] . ' ' . $point['city'],
			'latitude'  => $point['latitude'] ?? null,
			'longitude' => $point['longitude'] ?? null
		], (new Api($this->config->get('module_shiplico_api_key'), $this->language->get('code')))->getPickupPoints($search));
	}

	private function map(int $order_id): string {
		if (!$this->config->get('module_shiplico_api_key')) {
			return '';
		}

		$this->language->load('extension/shiplico/module/shiplico', 'shiplico');

		$texts = [];

		foreach (['title', 'explanation', 'postalCode', 'search', 'map', 'points', 'empty', 'save', 'saved', 'change', 'late', 'failure'] as $key) {
			$texts[$key] = $this->language->get('shiplico_pickup_' . ($key == 'postalCode' ? 'postal_code' : $key));
		}

		return $this->load->view('extension/shiplico/module/pickup_point', [
			'assets'      => 'extension/shiplico/catalog/view/',
			'url'         => $this->url->link('extension/shiplico/module/shiplico.points', 'language=' . $this->config->get('config_language') . '&order_id=' . $order_id),
			'texts'       => json_encode($texts),
			// OpenCart saves the settings with HTML entities.
			'tiles'       => html_entity_decode((string)$this->config->get('module_shiplico_map_tiles'), ENT_QUOTES, 'UTF-8'),
			'attribution' => html_entity_decode((string)$this->config->get('module_shiplico_map_attribution'), ENT_QUOTES, 'UTF-8')
		]);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function answer(array $data, int $status = 200): void {
		http_response_code($status);

		$this->response->addHeader('Content-Type: application/json');
		$this->response->addHeader('Cache-Control: no-store');
		$this->response->setOutput(json_encode($data));
	}
}
