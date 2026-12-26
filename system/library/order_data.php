<?php
namespace Opencart\System\Library\Extension\Shiplico;
/**
 * Describes an order of OpenCart in the format of the API of Shiplico.
 */
class OrderData {
	public const GRAMS = ['kg' => 1000, 'g' => 1, 'lb' => 453.59237, 'oz' => 28.349523125];

	private object $db;
	private object $config;
	private object $event;

	public function __construct(\Opencart\System\Engine\Registry $registry) {
		$this->db = $registry->get('db');
		$this->config = $registry->get('config');
		$this->event = $registry->get('event');
	}

	/**
	 * Gives the body of the call that sends the order, or an empty array when no parcel must leave.
	 *
	 * @return array<string, mixed>
	 */
	public function build(int $order_id): array {
		$query = $this->db->query("SELECT `o`.*, `c`.`iso_code_2`, `z`.`code` AS `zone_code` FROM `" . DB_PREFIX . "order` `o` LEFT JOIN `" . DB_PREFIX . "country` `c` ON (`c`.`country_id` = `o`.`shipping_country_id`) LEFT JOIN `" . DB_PREFIX . "zone` `z` ON (`z`.`zone_id` = `o`.`shipping_zone_id`) WHERE `o`.`order_id` = '" . (int)$order_id . "'");

		$order = $query->row;
		$method = json_decode($order['shipping_method'] ?? '', true);

		// An order of downloads has no shipping method. The buyer collects an order with the method "pickup".
		if (empty($method['code']) || strpos($method['code'], 'pickup.') === 0) {
			return [];
		}

		$data = [
			'reference'    => (string)$order_id,
			'deliveryMode' => $this->text($method['shiplico_mode'] ?? $method['name'] ?? $method['code']),
			'placedAt'     => date(DATE_ATOM, strtotime($order['date_added'])),
			'recipient'    => $this->filled([
				'name'       => $this->text($order['shipping_firstname'] . ' ' . $order['shipping_lastname']),
				'company'    => $this->text($order['shipping_company']),
				'line1'      => $this->text($order['shipping_address_1']),
				'line2'      => $this->text($order['shipping_address_2']),
				'postalCode' => $this->text($order['shipping_postcode']),
				'city'       => $this->text($order['shipping_city']),
				// OpenCart has its own codes for the regions of the other countries.
				'state'      => in_array($order['iso_code_2'], ['US', 'CA']) ? (string)$order['zone_code'] : '',
				'country'    => (string)$order['iso_code_2'],
				'phone'      => $this->text($order['telephone']),
				'email'      => $this->text($order['email'])
			])
		] + $this->weight($order_id) + $this->customs($order_id, $order) + $this->pickup($order_id);

		// Another extension can listen to this event, for example to add its own pickup point.
		$route = 'extension/shiplico/order_data';
		$args = [$order_id];

		$this->event->trigger('system/library/extension/shiplico/order_data/after', [&$route, &$args, &$data]);

		return $this->filled($data);
	}

	/**
	 * Gives the pickup point that the buyer chose.
	 *
	 * @return array<string, string>
	 */
	private function pickup(int $order_id): array {
		return $this->db->query("SELECT `point` AS `pickupPoint`, `network` AS `pickupNetwork` FROM `" . DB_PREFIX . "shiplico_pickup` WHERE `order_id` = '" . (int)$order_id . "'")->row;
	}

	/**
	 * Describes the articles for the customs declaration, with their price without the taxes.
	 *
	 * @param array<string, mixed> $order
	 *
	 * @return array<string, mixed>
	 */
	private function customs(int $order_id, array $order): array {
		$rate = (float)$order['currency_value'] ?: 1.0;
		$products = $this->db->query("SELECT `op`.`name`, `op`.`model`, `op`.`quantity`, `op`.`price`, `p`.`shipping` FROM `" . DB_PREFIX . "order_product` `op` LEFT JOIN `" . DB_PREFIX . "product` `p` ON (`p`.`product_id` = `op`.`product_id`) WHERE `op`.`order_id` = '" . (int)$order_id . "'")->rows;

		$articles = [];

		foreach ($products as $product) {
			if ($product['shipping'] === null || $product['shipping']) {
				$articles[] = $this->filled([
					'name'      => mb_substr($this->text($product['name']), 0, 255),
					'quantity'  => (int)$product['quantity'],
					'unitPrice' => (int)round($product['price'] * $rate * 100),
					'reference' => mb_substr($this->text($product['model']), 0, 190)
				]);
			}
		}

		$shipping = $this->db->query("SELECT SUM(`value`) AS `value` FROM `" . DB_PREFIX . "order_total` WHERE `order_id` = '" . (int)$order_id . "' AND `code` = 'shipping'")->row;

		return [
			'articles'      => $articles,
			'currency'      => (string)$order['currency_code'],
			'shippingPrice' => ($shipping['value'] ?? null) === null ? null : max(0, (int)round($shipping['value'] * $rate * 100))
		];
	}

	/**
	 * Adds the weights of the products. One unknown weight makes the total unknown, never too low.
	 *
	 * @return array<string, string>
	 */
	private function weight(int $order_id): array {
		$products = $this->db->query("SELECT `op`.`order_product_id`, `op`.`quantity`, `p`.`weight`, `p`.`shipping`, `wc`.`value` FROM `" . DB_PREFIX . "order_product` `op` LEFT JOIN `" . DB_PREFIX . "product` `p` ON (`p`.`product_id` = `op`.`product_id`) LEFT JOIN `" . DB_PREFIX . "weight_class` `wc` ON (`wc`.`weight_class_id` = `p`.`weight_class_id`) WHERE `op`.`order_id` = '" . (int)$order_id . "'")->rows;

		$total = 0.0;

		foreach ($products as $product) {
			if ($product['shipping'] !== null && !$product['shipping']) {
				continue;
			}

			$weight = (float)$product['weight'];

			$options = $this->db->query("SELECT `pov`.`weight`, `pov`.`weight_prefix` FROM `" . DB_PREFIX . "order_option` `oo` JOIN `" . DB_PREFIX . "product_option_value` `pov` ON (`pov`.`product_option_value_id` = `oo`.`product_option_value_id`) WHERE `oo`.`order_product_id` = '" . (int)$product['order_product_id'] . "'")->rows;

			foreach ($options as $option) {
				$weight += $option['weight_prefix'] == '-' ? -$option['weight'] : $option['weight'];
			}

			if ($weight <= 0 || (float)$product['value'] <= 0) {
				return [];
			}

			$total += $weight / $product['value'] * $product['quantity'];
		}

		$units = $this->unit();

		if (!$total || !$units) {
			return [];
		}

		return [
			'weight'     => rtrim(rtrim(number_format($total * $units['value'], 6, '.', ''), '0'), '.'),
			'weightUnit' => $units['unit']
		];
	}

	/**
	 * Gives the unit of the weights. OpenCart lets the merchant rename the units, so it is the first one that Shiplico knows.
	 *
	 * @return array<string, string> Its number, its value and its symbol, or an empty array
	 */
	public function unit(): array {
		return $this->db->query("SELECT `wc`.`weight_class_id`, `wc`.`value`, LOWER(`wcd`.`unit`) AS `unit` FROM `" . DB_PREFIX . "weight_class` `wc` JOIN `" . DB_PREFIX . "weight_class_description` `wcd` ON (`wcd`.`weight_class_id` = `wc`.`weight_class_id`) WHERE LOWER(`wcd`.`unit`) IN ('kg', 'g', 'lb', 'oz') AND `wc`.`value` > 0 ORDER BY `wc`.`weight_class_id` = '" . (int)$this->config->get('config_weight_class_id') . "' DESC, `wc`.`weight_class_id` LIMIT 1")->row;
	}

	/**
	 * OpenCart saves the texts of the forms with HTML entities.
	 */
	private function text(?string $value): string {
		return trim(html_entity_decode((string)$value, ENT_QUOTES, 'UTF-8'));
	}

	/**
	 * @param array<string, mixed> $data
	 *
	 * @return array<string, mixed>
	 */
	private function filled(array $data): array {
		return array_filter($data, static fn($value): bool => $value !== null && $value !== '' && $value !== []);
	}
}
