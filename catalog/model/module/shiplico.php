<?php
namespace Opencart\Catalog\Model\Extension\Shiplico\Module;

use Opencart\System\Library\Extension\Shiplico\DeliveryModes;
use Opencart\System\Library\Extension\Shiplico\OrderData;
/**
 * Can be loaded using $this->load->model('extension/shiplico/module/shiplico');
 */
class Shiplico extends \Opencart\System\Engine\Model {
	/**
	 * Gives the delivery modes that fit the cart, in the format of the shipping methods of OpenCart.
	 *
	 * @param array<string, mixed> $address
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function getQuotes(array $address): array {
		$country = $this->db->query("SELECT `iso_code_2` FROM `" . DB_PREFIX . "country` WHERE `country_id` = '" . (int)($address['country_id'] ?? 0) . "'")->row;
		$unit = (new OrderData($this->registry))->unit();

		// Without a known unit of weight, every price can be wrong.
		if (!$country || !$unit) {
			return [];
		}

		$weight = $this->weight->convert($this->cart->getWeight(), $this->config->get('config_weight_class_id'), $unit['weight_class_id']) * OrderData::GRAMS[$unit['unit']];
		$modes = (new DeliveryModes($this->registry))->quote($country['iso_code_2'], (string)($address['postcode'] ?? ''), (string)$this->config->get('config_currency'), round($weight, 3), (int)round($this->cart->getTotal() * 100));

		$quotes = [];

		foreach ($modes as $mode) {
			$quotes[$mode['id']] = [
				'code'          => 'shiplico.' . $mode['id'],
				'name'          => $this->escape($mode['name'] . ($mode['description'] === '' ? '' : ' (' . $mode['description'] . ')')),
				// Shiplico finds the service of the contract with this name.
				'shiplico_mode' => $this->escape($mode['name']),
				'cost'          => $mode['price'] / 100,
				// The price of Shiplico includes the tax.
				'tax_class_id'  => 0,
				'text'          => $this->currency->format($mode['price'] / 100, $this->session->data['currency'])
			];
		}

		return $quotes;
	}

	/**
	 * Tells whether the order is paid and waits for its label.
	 */
	public function isWaiting(int $order_id): bool {
		$order = $this->db->query("SELECT `order_status_id` FROM `" . DB_PREFIX . "order` WHERE `order_id` = '" . (int)$order_id . "'")->row;
		$parcels = $this->db->query("SELECT `tracking_number` FROM `" . DB_PREFIX . "shiplico_parcel` WHERE `order_id` = '" . (int)$order_id . "' AND `cancelled` = '0'")->num_rows;

		return $order && !$parcels && in_array($order['order_status_id'], (array)$this->config->get('module_shiplico_order_status'));
	}

	/**
	 * Tells whether the parcel can still go to another point. An order without a payment gets its point early.
	 */
	public function canChoose(int $order_id): bool {
		if ($this->isWaiting($order_id)) {
			return true;
		}

		return !$this->db->query("SELECT `order_id` FROM `" . DB_PREFIX . "shiplico_order` WHERE `order_id` = '" . (int)$order_id . "'")->num_rows;
	}

	/**
	 * @return array<string, string> The point, its network and its label, or an empty array
	 */
	public function getChoice(int $order_id): array {
		return $this->db->query("SELECT `point`, `network`, `label` FROM `" . DB_PREFIX . "shiplico_pickup` WHERE `order_id` = '" . (int)$order_id . "'")->row;
	}

	/**
	 * @param array<string, string> $choice The point, its network and its label, or an empty array to forget them
	 */
	public function saveChoice(int $order_id, array $choice): void {
		if (!$choice) {
			$this->db->query("DELETE FROM `" . DB_PREFIX . "shiplico_pickup` WHERE `order_id` = '" . (int)$order_id . "'");

			return;
		}

		$this->db->query("REPLACE INTO `" . DB_PREFIX . "shiplico_pickup` SET `order_id` = '" . (int)$order_id . "', `point` = '" . $this->db->escape($choice['point']) . "', `network` = '" . $this->db->escape($choice['network']) . "', `label` = '" . $this->db->escape($choice['label']) . "'");
	}

	/**
	 * Tells whether the visitor bought the order: in this visit, or with the account that is open.
	 */
	public function isBuyer(int $order_id): bool {
		if ($order_id && $order_id === (int)($this->session->data['shiplico_order_id'] ?? 0)) {
			return true;
		}

		return $this->customer->isLogged() && $this->db->query("SELECT `order_id` FROM `" . DB_PREFIX . "order` WHERE `order_id` = '" . (int)$order_id . "' AND `customer_id` = '" . (int)$this->customer->getId() . "' AND `customer_id` > '0'")->num_rows;
	}

	/**
	 * Saves the change of a parcel. The method "announce" writes it in the order later.
	 *
	 * @param array<string, mixed> $parcel
	 */
	public function saveParcel(string $event, array $parcel): void {
		$order_id = (int)($parcel['order']['id'] ?? 0);
		$number = (string)($parcel['trackingNumber'] ?? '');

		$sent = $this->db->query("SELECT `order_id` FROM `" . DB_PREFIX . "shiplico_order` WHERE `order_id` = '" . (int)$order_id . "'")->num_rows;

		// Another shop can use the same key, so the order must come from this one.
		if (!$sent || $number === '' || (string)$order_id !== ($parcel['order']['reference'] ?? null)) {
			return;
		}

		if ($event == 'label.created') {
			$this->db->query("INSERT IGNORE INTO `" . DB_PREFIX . "shiplico_parcel` SET `tracking_number` = '" . $this->db->escape($number) . "', `order_id` = '" . (int)$order_id . "', `carrier` = '" . $this->db->escape((string)($parcel['carrierName'] ?? '')) . "', `url` = '" . $this->db->escape((string)($parcel['trackingPage'] ?? $parcel['trackingUrl'] ?? '')) . "', `cancelled` = '0', `announced` = '0'");
		} else {
			$this->db->query("UPDATE `" . DB_PREFIX . "shiplico_parcel` SET `cancelled` = '1', `announced` = '0' WHERE `tracking_number` = '" . $this->db->escape($number) . "' AND `cancelled` = '0'");
		}
	}

	/**
	 * Writes the new tracking numbers in the history of the orders.
	 */
	public function announce(): void {
		$this->load->model('checkout/order');

		$parcels = $this->db->query("SELECT * FROM `" . DB_PREFIX . "shiplico_parcel` WHERE `announced` = '0'")->rows;

		foreach ($parcels as $parcel) {
			$this->db->query("UPDATE `" . DB_PREFIX . "shiplico_parcel` SET `announced` = '1' WHERE `tracking_number` = '" . $this->db->escape($parcel['tracking_number']) . "' AND `announced` = '0'");

			// Another message at the same time has already written this number.
			if (!$this->db->countAffected()) {
				continue;
			}

			$order = $this->model_checkout_order->getOrder((int)$parcel['order_id']);

			if ($order) {
				$this->write($order, $parcel);
			}
		}
	}

	/**
	 * @param array<string, mixed> $order
	 * @param array<string, mixed> $parcel
	 */
	private function write(array $order, array $parcel): void {
		$order_id = (int)$order['order_id'];
		$status = (int)$order['order_status_id'];
		$number = $this->escape($parcel['tracking_number']);

		// The buyer does not need to know that the merchant cancelled a label.
		if ($parcel['cancelled']) {
			$this->model_checkout_order->addHistory($order_id, $status, sprintf($this->text('text_cancelled', $order['language_code']), $number));

			return;
		}

		$shipped = (int)$this->config->get('module_shiplico_shipped_status_id');

		if ($shipped && in_array($status, (array)$this->config->get('module_shiplico_order_status'))) {
			$status = $shipped;
		}

		$carrier = $this->escape($parcel['carrier']);
		$comment = sprintf($this->text('text_shipped', $order['language_code']), $carrier, $number, $this->escape($parcel['url']));

		$this->model_checkout_order->addHistory($order_id, $status, trim($comment), (bool)$this->config->get('module_shiplico_notify'));
	}

	/**
	 * Gives a text in the language of the buyer, or in English.
	 */
	private function text(string $key, string $language): string {
		$this->language->load('extension/shiplico/module/shiplico', 'shiplico', 'en-gb');
		$this->language->load('extension/shiplico/module/shiplico', 'shiplico', $language);

		return $this->language->get('shiplico_' . $key);
	}

	private function escape(string $value): string {
		return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
	}
}
