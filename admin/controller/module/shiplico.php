<?php
namespace Opencart\Admin\Controller\Extension\Shiplico\Module;

use Opencart\System\Library\Extension\Shiplico\Api;
use Opencart\System\Library\Extension\Shiplico\ApiException;
use Opencart\System\Library\Extension\Shiplico\DeliveryModes;
use Opencart\System\Library\Extension\Shiplico\Queue;
use Opencart\System\Library\Extension\Shiplico\Webhook;
/**
 * The page of the settings.
 */
class Shiplico extends \Opencart\System\Engine\Controller {
	public function index(): void {
		$this->load->language('extension/shiplico/module/shiplico');

		$this->document->setTitle($this->language->get('heading_title'));

		$token = 'user_token=' . $this->session->data['user_token'];

		$data['breadcrumbs'] = [
			['text' => $this->language->get('text_home'), 'href' => $this->url->link('common/dashboard', $token)],
			['text' => $this->language->get('text_extension'), 'href' => $this->url->link('marketplace/extension', $token . '&type=module')],
			['text' => $this->language->get('heading_title'), 'href' => $this->url->link('extension/shiplico/module/shiplico', $token)]
		];

		$data['save'] = $this->url->link('extension/shiplico/module/shiplico.save', $token);
		$data['back'] = $this->url->link('marketplace/extension', $token . '&type=module');

		$data['has_key'] = (bool)$this->config->get('module_shiplico_api_key');
		$data['order_status'] = (array)$this->config->get('module_shiplico_order_status');
		$data['shipped_status_id'] = (int)$this->config->get('module_shiplico_shipped_status_id');
		$data['notify'] = (bool)$this->config->get('module_shiplico_notify');

		$data['map_tiles'] = (string)$this->config->get('module_shiplico_map_tiles');
		$data['map_attribution'] = (string)$this->config->get('module_shiplico_map_attribution');

		$this->load->model('localisation/order_status');

		$data['order_statuses'] = $this->model_localisation_order_status->getOrderStatuses();

		$data['list'] = $this->getList();

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('extension/shiplico/module/shiplico', $data));
	}

	public function list(): void {
		$this->load->language('extension/shiplico/module/shiplico');

		$this->response->setOutput($this->getList());
	}

	/**
	 * Checks the key, then saves the settings.
	 */
	public function save(): void {
		$this->load->language('extension/shiplico/module/shiplico');

		$json = [];

		$key = trim((string)($this->request->post['api_key'] ?? '')) ?: (string)$this->config->get('module_shiplico_api_key');
		$statuses = array_map('intval', (array)($this->request->post['order_status'] ?? []));

		if (!$this->user->hasPermission('modify', 'extension/shiplico/module/shiplico')) {
			$json['error']['warning'] = $this->language->get('error_permission');
		}

		if (!$key) {
			$json['error']['api-key'] = $this->language->get('error_api_key');
		}

		if (!$statuses) {
			$json['error']['order-status'] = $this->language->get('error_order_status');
		}

		if (!$json) {
			try {
				$json['success'] = $this->language->get($this->connect($key) ? 'text_success' : 'text_success_http');

				(new DeliveryModes($this->registry))->refresh(new Api($key, $this->language->get('code')));
			} catch (ApiException $exception) {
				unset($json['success']);

				$json['error']['api-key'] = $this->explain($exception->getCode(), $exception->getMessage());
			}
		}

		if (isset($json['success'])) {
			$this->load->model('setting/setting');

			$this->model_setting_setting->editSetting('module_shiplico', [
				'module_shiplico_status'            => 1,
				'module_shiplico_api_key'           => $key,
				'module_shiplico_order_status'      => $statuses,
				'module_shiplico_shipped_status_id' => (int)($this->request->post['shipped_status_id'] ?? 0),
				'module_shiplico_notify'            => (int)($this->request->post['notify'] ?? 0),
				'module_shiplico_map_tiles'         => trim((string)($this->request->post['map_tiles'] ?? '')),
				'module_shiplico_map_attribution'   => trim((string)($this->request->post['map_attribution'] ?? ''))
			]);
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	/**
	 * Sends again the orders of the list, after the merchant corrected them.
	 */
	public function retry(): void {
		$this->load->language('extension/shiplico/module/shiplico');

		$json = [];

		if (!$this->user->hasPermission('modify', 'extension/shiplico/module/shiplico')) {
			$json['error'] = $this->language->get('error_permission');
		} else {
			$this->load->model('extension/shiplico/module/shiplico');

			$orders = $this->model_extension_shiplico_module_shiplico->getOrders();

			$queue = new Queue($this->registry);

			foreach ($orders as $order) {
				$queue->add((int)$order['order_id']);
			}

			$queue->send(20);

			$json['success'] = $this->language->get('text_retry');
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}

	public function install(): void {
		if (!$this->user->hasPermission('modify', 'extension/module')) {
			return;
		}

		$this->load->model('extension/shiplico/module/shiplico');

		$this->model_extension_shiplico_module_shiplico->install();

		$this->load->model('setting/event');

		$this->model_setting_event->deleteEventByCode('shiplico');

		// OpenCart 4.0 names the methods "order/addHistory" and OpenCart 4.1 names them "order.addHistory".
		foreach (['addHistory', 'editOrder'] as $method) {
			$this->model_setting_event->addEvent([
				'code'        => 'shiplico',
				'description' => 'Sends the paid orders to Shiplico.',
				'trigger'     => 'catalog/model/checkout/order?' . $method . '/after',
				'action'      => 'extension/shiplico/module/shiplico.order',
				'status'      => true,
				'sort_order'  => 0
			]);
		}

		$this->model_setting_event->addEvent([
			'code'        => 'shiplico',
			'description' => 'Shows the delivery modes of Shiplico at the checkout.',
			'trigger'     => 'catalog/model/checkout/shipping_method?getMethods/after',
			'action'      => 'extension/shiplico/module/shiplico.methods',
			'status'      => true,
			'sort_order'  => 0
		]);

		$pages = [
			'catalog/controller/checkout/success/before' => 'success',
			'catalog/view/common/success/before'         => 'showSuccess',
			'catalog/view/account/order_info/before'     => 'showOrder'
		];

		foreach ($pages as $trigger => $method) {
			$this->model_setting_event->addEvent([
				'code'        => 'shiplico',
				'description' => 'Lets the buyer choose a pickup point.',
				'trigger'     => $trigger,
				'action'      => 'extension/shiplico/module/shiplico.' . $method,
				'status'      => true,
				'sort_order'  => 0
			]);
		}

		$this->load->model('setting/cron');

		$this->model_setting_cron->deleteCronByCode('shiplico');
		$this->model_setting_cron->addCron('shiplico', 'Sends again the orders that Shiplico did not receive.', 'hour', 'extension/shiplico/module/shiplico.cron', true);
		$this->model_setting_cron->addCron('shiplico', 'Reads the delivery modes of Shiplico again.', 'day', 'extension/shiplico/module/shiplico.cronModes', true);

		$this->load->model('setting/setting');

		$this->model_setting_setting->editSetting('module_shiplico', [
			'module_shiplico_order_status'      => [2],
			'module_shiplico_shipped_status_id' => 3
		]);
	}

	public function uninstall(): void {
		if (!$this->user->hasPermission('modify', 'extension/module')) {
			return;
		}

		if ($this->config->get('shiplico_webhook_id')) {
			try {
				(new Api((string)$this->config->get('module_shiplico_api_key')))->deleteWebhook($this->config->get('shiplico_webhook_id'));
			} catch (ApiException) {
				// Shiplico pauses an address that does not answer any more.
			}
		}

		$this->load->model('extension/shiplico/module/shiplico');
		$this->load->model('setting/event');
		$this->load->model('setting/cron');
		$this->load->model('setting/setting');

		$this->model_extension_shiplico_module_shiplico->uninstall();
		$this->model_setting_event->deleteEventByCode('shiplico');
		$this->model_setting_cron->deleteCronByCode('shiplico');
		$this->model_setting_setting->deleteSetting('module_shiplico');
		$this->model_setting_setting->deleteSetting('shiplico_webhook');
	}

	/**
	 * Checks the key and asks Shiplico to send the tracking numbers to this shop.
	 *
	 * @return bool Whether the tracking numbers can come back
	 *
	 * @throws ApiException
	 */
	private function connect(string $key): bool {
		$api = new Api($key, $this->language->get('code'));
		$url = HTTP_CATALOG . 'index.php?route=extension/shiplico/module/shiplico.webhook';

		if (parse_url($url, PHP_URL_SCHEME) != 'https') {
			$api->check();

			return false;
		}

		$webhook_id = (string)$this->config->get('shiplico_webhook_id');

		if ($webhook_id) {
			try {
				$api->updateWebhook($webhook_id, $url, Webhook::EVENTS);

				return true;
			} catch (ApiException $exception) {
				// The address was deleted in Shiplico, or the key opens another shop.
				if ($exception->getCode() != 404) {
					throw $exception;
				}
			}
		}

		$webhook = $api->createWebhook($url, Webhook::EVENTS);

		$this->load->model('setting/setting');

		$this->model_setting_setting->editSetting('shiplico_webhook', [
			'shiplico_webhook_id'     => (string)($webhook['id'] ?? ''),
			'shiplico_webhook_secret' => (string)($webhook['secret'] ?? '')
		]);

		return true;
	}

	private function getList(): string {
		$this->load->model('extension/shiplico/module/shiplico');

		$token = 'user_token=' . $this->session->data['user_token'];

		$data['retry'] = $this->url->link('extension/shiplico/module/shiplico.retry', $token);
		$data['list'] = $this->url->link('extension/shiplico/module/shiplico.list', $token);
		$data['orders'] = [];

		foreach ($this->model_extension_shiplico_module_shiplico->getOrders() as $order) {
			$problems = [];

			foreach ($order['problems'] as $problem) {
				$problems[] = isset($problem['status']) ? $this->explain($problem['status'], $problem['action']) : $problem['field'] . ': ' . $problem['action'];
			}

			$data['orders'][] = [
				'order_id' => $order['order_id'],
				'problems' => $problems ?: [$this->language->get('text_waiting')],
				'href'     => $this->url->link('sale/order.info', $token . '&order_id=' . $order['order_id'])
			];
		}

		return $this->load->view('extension/shiplico/module/shiplico_list', $data);
	}

	/**
	 * Explains an error of the API to the merchant.
	 */
	private function explain(int $status, string $message): string {
		return match ($status) {
			0       => sprintf($this->language->get('error_no_answer'), $message),
			401     => $this->language->get('error_key'),
			403     => $this->language->get('error_plan'),
			default => $message ?: sprintf($this->language->get('error_status'), $status)
		};
	}
}
