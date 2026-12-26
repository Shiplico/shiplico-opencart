<?php
namespace Opencart\System\Library\Extension\Shiplico;
/**
 * Sends the orders that wait in the table "shiplico_order".
 */
class Queue {
	/** The number of seconds before each new attempt. */
	private const DELAYS = [60, 300, 1800, 7200, 21600];

	private object $db;
	private object $config;

	public function __construct(private \Opencart\System\Engine\Registry $registry) {
		$this->db = $registry->get('db');
		$this->config = $registry->get('config');
	}

	/**
	 * Adds an order to the queue. An order that is already in Shiplico is updated.
	 */
	public function add(int $order_id): void {
		$this->db->query("INSERT INTO `" . DB_PREFIX . "shiplico_order` SET `order_id` = '" . (int)$order_id . "', `next_at` = NOW() ON DUPLICATE KEY UPDATE `attempts` = '0', `next_at` = NOW()");
	}

	/**
	 * Sends the orders whose time has come, the oldest first.
	 */
	public function send(int $limit): void {
		if (!$this->config->get('module_shiplico_api_key')) {
			return;
		}

		$rows = $this->db->query("SELECT `order_id`, `attempts` FROM `" . DB_PREFIX . "shiplico_order` WHERE `next_at` <= NOW() ORDER BY `next_at` LIMIT " . (int)$limit)->rows;

		foreach ($rows as $row) {
			$this->sendOne((int)$row['order_id'], (int)$row['attempts']);
		}
	}

	/**
	 * Sends an order now. A temporary failure keeps the order in the queue.
	 *
	 * @return bool false when the order is in a batch or has a label in Shiplico, so the changes come too late
	 */
	public function sendOne(int $order_id, int $attempts = 0): bool {
		$data = (new OrderData($this->registry))->build($order_id);

		if (!$data) {
			$this->db->query("DELETE FROM `" . DB_PREFIX . "shiplico_order` WHERE `order_id` = '" . (int)$order_id . "'");

			return true;
		}

		try {
			$answer = (new Api($this->config->get('module_shiplico_api_key'), $this->registry->get('language')->get('code')))->sendOrder($order_id, $data);
		} catch (ApiException $exception) {
			if ($exception->getCode() == 409) {
				$this->close($order_id, []);

				return false;
			}

			if ($exception->isTemporary() && isset(self::DELAYS[$attempts])) {
				$delay = max(self::DELAYS[$attempts], $exception->getRetryAfter());

				$this->db->query("UPDATE `" . DB_PREFIX . "shiplico_order` SET `attempts` = '" . ($attempts + 1) . "', `next_at` = DATE_ADD(NOW(), INTERVAL " . (int)$delay . " SECOND) WHERE `order_id` = '" . (int)$order_id . "'");
			} else {
				$this->close($order_id, [['status' => $exception->getCode(), 'action' => $exception->getMessage()]]);
			}

			return true;
		}

		$problems = [];

		foreach ($answer['problems'] ?? [] as $problem) {
			if (!empty($problem['blocking'])) {
				$problems[] = ['field' => $problem['field'] ?? '', 'action' => $problem['action'] ?? ''];
			}
		}

		$this->close($order_id, $problems);

		return true;
	}

	/**
	 * Takes the order out of the queue and keeps what the merchant must correct.
	 *
	 * @param array<int, array<string, mixed>> $problems
	 */
	private function close(int $order_id, array $problems): void {
		$this->db->query("UPDATE `" . DB_PREFIX . "shiplico_order` SET `attempts` = '0', `next_at` = NULL, `problems` = '" . $this->db->escape($problems ? json_encode($problems) : '') . "' WHERE `order_id` = '" . (int)$order_id . "'");
	}
}
