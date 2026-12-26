<?php
namespace Opencart\Catalog\Model\Extension\Shiplico\Module;
/**
 * Can be loaded using $this->load->model('extension/shiplico/module/shiplico');
 */
class Shiplico extends \Opencart\System\Engine\Model {
	private const CARRIERS = [
		'chronopost'    => 'Chronopost',
		'colissimo'     => 'Colissimo',
		'dhl_express'   => 'DHL Express',
		'dpd'           => 'DPD',
		'fedex'         => 'FedEx',
		'gls'           => 'GLS',
		'mondial_relay' => 'Mondial Relay',
		'ups'           => 'UPS'
	];

	/**
	 * Tells whether the order is paid and waits for its label.
	 */
	public function isWaiting(int $order_id): bool {
		$order = $this->db->query("SELECT `order_status_id` FROM `" . DB_PREFIX . "order` WHERE `order_id` = '" . (int)$order_id . "'")->row;
		$parcels = $this->db->query("SELECT `tracking_number` FROM `" . DB_PREFIX . "shiplico_parcel` WHERE `order_id` = '" . (int)$order_id . "' AND `cancelled` = '0'")->num_rows;

		return $order && !$parcels && in_array($order['order_status_id'], (array)$this->config->get('module_shiplico_order_status'));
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
			$this->db->query("INSERT IGNORE INTO `" . DB_PREFIX . "shiplico_parcel` SET `tracking_number` = '" . $this->db->escape($number) . "', `order_id` = '" . (int)$order_id . "', `carrier` = '" . $this->db->escape((string)($parcel['carrier'] ?? '')) . "', `url` = '" . $this->db->escape((string)($parcel['trackingPage'] ?? $parcel['trackingUrl'] ?? '')) . "', `cancelled` = '0', `announced` = '0'");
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

		$carrier = $this->escape(self::CARRIERS[$parcel['carrier']] ?? $parcel['carrier']);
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
