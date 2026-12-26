<?php
namespace Opencart\System\Library\Extension\Shiplico;
/**
 * Keeps a copy of the delivery modes in the shop, so the checkout never waits for Shiplico.
 */
class DeliveryModes {
	public const EVENT = 'delivery_modes.updated';

	/** A buyer can choose the country France for an overseas territory, which has its own prices. */
	private const TERRITORIES = ['97133' => 'BL', '97150' => 'MF', '971' => 'GP', '972' => 'MQ', '973' => 'GF', '974' => 'RE', '975' => 'PM', '976' => 'YT', '986' => 'WF', '987' => 'PF', '988' => 'NC'];

	private object $db;

	public function __construct(\Opencart\System\Engine\Registry $registry) {
		$this->db = $registry->get('db');
	}

	/**
	 * Reads the modes again. The old ones stay when Shiplico does not answer.
	 *
	 * @throws ApiException
	 */
	public function refresh(Api $api): void {
		$modes = $api->getDeliveryModes();

		$this->db->query("DELETE FROM `" . DB_PREFIX . "shiplico_delivery_mode`");

		foreach ($modes as $position => $mode) {
			$this->db->query("REPLACE INTO `" . DB_PREFIX . "shiplico_delivery_mode` SET `delivery_mode_id` = '" . $this->db->escape((string)$mode['id']) . "', `position` = '" . (int)$position . "', `data` = '" . $this->db->escape(json_encode($mode)) . "'");
		}
	}

	/**
	 * Gives the modes that go to an address, with what the buyer pays in cents.
	 *
	 * @param float $weight In grams
	 * @param int   $goods  The amount of the goods, in cents
	 *
	 * @return array<int, array{id: string, name: string, description: string, price: int}>
	 */
	public function quote(string $country, string $postal_code, string $currency, float $weight, int $goods): array {
		$postal_code = str_replace(' ', '', $postal_code);

		if ($country == 'FR') {
			$country = self::TERRITORIES[$postal_code] ?? self::TERRITORIES[substr($postal_code, 0, 3)] ?? $country;
		}

		$quotes = [];

		foreach ($this->db->query("SELECT `data` FROM `" . DB_PREFIX . "shiplico_delivery_mode` ORDER BY `position`")->rows as $row) {
			$mode = json_decode($row['data'], true);
			$price = $mode['currency'] == $currency ? self::price($mode['prices'], $country, $weight) : null;

			if ($price !== null) {
				$quotes[] = [
					'id'          => (string)$mode['id'],
					'name'        => (string)$mode['name'],
					'description' => (string)($mode['description'] ?? ''),
					'price'       => isset($mode['freeFrom']) && $goods >= $mode['freeFrom'] ? 0 : $price
				];
			}
		}

		return $quotes;
	}

	/**
	 * Finds the price of the smallest weight that holds the parcel.
	 *
	 * @param array<int, array{country: string, maxWeight: int, amount: int}> $prices
	 */
	private static function price(array $prices, string $country, float $weight): ?int {
		$found = null;

		foreach ($prices as $price) {
			if ($price['country'] == $country && $weight <= $price['maxWeight'] && (!$found || $price['maxWeight'] < $found['maxWeight'])) {
				$found = $price;
			}
		}

		return $found ? (int)$found['amount'] : null;
	}
}
